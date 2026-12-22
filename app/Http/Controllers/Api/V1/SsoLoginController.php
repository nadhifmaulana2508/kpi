<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\KpiCycle;
use App\Services\DemoAccessContext;
use App\Services\SimpegApiClient;
use App\Services\SimpegApiException;
use App\Services\SimpegPositionCatalogSynchronizer;
use App\Services\SsoProfileProvisioner;
use App\Services\SsoSessionEstablisher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

class SsoLoginController extends Controller
{
    public function store(
        Request $request,
        DemoAccessContext $context,
        SimpegApiClient $simpeg,
        SimpegPositionCatalogSynchronizer $positionCatalog,
        SsoProfileProvisioner $profiles,
        SsoSessionEstablisher $sessions,
    ): JsonResponse {
        $validated = $request->validate([
            'id_peg' => ['required', 'string', 'max:80'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $baseUrl = rtrim((string) config('services.sso.base_url'), '/');
        $app = (string) config('services.sso.app');
        $appToken = (string) config('services.sso.app_token');

        if ($baseUrl === '' || $app === '' || $appToken === '') {
            return $this->failure('Konfigurasi layanan identitas belum lengkap.', 503, 'SSO_NOT_CONFIGURED');
        }

        try {
            $headers = [
                'App' => $app,
                'X-App-Token' => $appToken,
            ];

            $loginResponse = Http::acceptJson()
                ->withHeaders($headers)
                ->withOptions(['verify' => config('services.sso.ca_bundle')])
                ->timeout(12)
                ->post($baseUrl.'/api/auth/login', [
                    'id_peg' => $validated['id_peg'],
                    'password' => $validated['password'],
                    'type' => config('services.sso.login_type', 'prod'),
                ]);

            $loginStatus = $loginResponse->json('status');
            if (
                in_array($loginResponse->status(), [401, 422], true)
                || in_array((int) $loginStatus, [401, 422], true)
            ) {
                return $this->failure('ID pegawai atau password belum cocok.', 401, 'SSO_CREDENTIALS_INVALID');
            }

            if (! $loginResponse->successful() || ($loginStatus !== null && (int) $loginStatus !== 200)) {
                return $this->failure('Layanan identitas belum dapat memproses login.', 502, 'SSO_LOGIN_FAILED');
            }

            $accessToken = $loginResponse->json('data.token');
            if (! is_string($accessToken) || $accessToken === '') {
                return $this->failure('Respons login dari layanan identitas belum lengkap.', 502, 'SSO_TOKEN_MISSING');
            }

            $whoamiResponse = Http::acceptJson()
                ->withHeaders($headers)
                ->withOptions(['verify' => config('services.sso.ca_bundle')])
                ->withToken($accessToken)
                ->timeout(12)
                ->get($baseUrl.'/api/auth/whoami');

            $whoamiStatus = $whoamiResponse->json('status');
            if (! $whoamiResponse->successful() || ($whoamiStatus !== null && (int) $whoamiStatus !== 200)) {
                return $this->failure('Token berhasil dibuat, tetapi profil pegawai belum dapat dibaca.', 502, 'SSO_PROFILE_FAILED');
            }

            $profile = $whoamiResponse->json('data');
            if (! is_array($profile)) {
                return $this->failure('Profil dari layanan identitas belum berbentuk data pegawai.', 502, 'SSO_PROFILE_INVALID');
            }

            $subject = $profile['employee_id'] ?? null;
            if (! is_string($subject) || trim($subject) === '') {
                return $this->failure('Profil dari layanan identitas belum memuat employee_id.', 502, 'SSO_SUBJECT_MISSING');
            }
            if (! hash_equals(trim($validated['id_peg']), trim($subject))) {
                return $this->failure('ID pegawai pada profil SSO tidak sesuai dengan akun yang dimasukkan.', 403, 'SSO_SUBJECT_MISMATCH');
            }

            $issuer = (string) (config('services.sso.issuer') ?: $baseUrl);
            $today = now()->toDateString();
            try {
                $currentHierarchy = $simpeg->employeeHierarchy($subject, $today);
            } catch (SimpegApiException $exception) {
                if ($this->canUseExistingIdentity($exception)) {
                    $employee = $sessions->establishFromVerifiedIdentity($request, $issuer, $subject);
                    if (! $employee) {
                        $identity = $profiles->provision($issuer, $profile);
                        if ($identity) {
                            $employee = $sessions->establishFromVerifiedIdentity($request, $issuer, $subject);
                        }
                    }

                    if ($employee) {
                        return $this->authenticatedResponse($request, $employee, $accessToken, $context);
                    }

                    return $this->failure(
                        'Login SSO berhasil, tetapi profil KPI lokal belum dapat dibuat. Periksa data nama, jabatan, unit, dan cabang pada profil SSO.',
                        403,
                        'SSO_PROFILE_MAPPING_FAILED',
                    );
                }

                throw $exception;
            }

            $hierarchiesByDate = [$today => $currentHierarchy];
            $currentStatus = trim((string) data_get($hierarchiesByDate[$today], 'pegawai.status_aktif_saat_ini', ''));
            if ($currentStatus !== '1') {
                return $this->failure('Status pegawai pada SIMPEG tidak aktif.', 403, 'SIMPEG_EMPLOYEE_INACTIVE');
            }

            $employee = $sessions->establishFromVerifiedIdentity($request, $issuer, $subject);
            if ($employee) {
                return $this->authenticatedResponse($request, $employee, $accessToken, $context);
            }

            $positionCatalog->synchronize();
            $cycleDates = KpiCycle::query()
                ->where('demo_only', true)
                ->where('status', 'OPEN')
                ->whereDate('starts_at', '<=', $today)
                ->get(['starts_at'])
                ->map(fn (KpiCycle $cycle): string => $cycle->starts_at->toDateString())
                ->unique()
                ->values();
            foreach ($cycleDates as $asOf) {
                if ($asOf === $today) {
                    continue;
                }

                try {
                    $hierarchiesByDate[$asOf] = $simpeg->employeeHierarchy($subject, $asOf);
                } catch (SimpegApiException $exception) {
                    if (! $this->isHistoricalPlacementUnavailable($exception)) {
                        throw $exception;
                    }

                    // A new hire may not have a placement effective when an older cycle began.
                }
            }

            $identity = $profiles->provision($issuer, $profile, $hierarchiesByDate, $today);

            if (! $identity) {
                return $this->failure(
                    'Profil SSO sudah terbaca, tetapi identitas KPI tidak dapat dibuat. Pastikan pegawai aktif dan memiliki penempatan efektif pada tanggal periode KPI di SIMPEG.',
                    403,
                    'SSO_PROFILE_MAPPING_FAILED',
                );
            }

            $employee = $sessions->establishFromVerifiedIdentity($request, $issuer, $subject);
            if (! $employee) {
                return $this->failure('Identitas KPI tidak aktif atau penugasan utamanya sudah berakhir.', 403, 'SSO_IDENTITY_INACTIVE');
            }

            return $this->authenticatedResponse($request, $employee, $accessToken, $context);
        } catch (SimpegApiException $exception) {
            return $this->failure($exception->getMessage(), $exception->httpStatus, $exception->errorCode);
        } catch (ConnectionException $exception) {
            $detail = strtolower($exception->getMessage());
            $certificateFailure = str_contains($detail, 'certificate')
                || str_contains($detail, 'trust anchor')
                || str_contains($detail, 'curl error 60')
                || str_contains($detail, 'curl error 77');

            if ($certificateFailure) {
                return $this->failure(
                    'Sertifikat HTTPS SSO tidak bisa diverifikasi. Periksa CA bundle PHP Herd dan rantai sertifikat server SSO.',
                    503,
                    'SSO_TLS_CERTIFICATE_INVALID',
                );
            }

            return $this->failure('Layanan identitas tidak dapat dijangkau saat ini.', 503, 'SSO_UNAVAILABLE');
        }
    }

    private function failure(string $message, int $status, string $code): JsonResponse
    {
        return response()->json([
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ], $status);
    }

    private function isHistoricalPlacementUnavailable(SimpegApiException $exception): bool
    {
        return $exception->httpStatus === 422
            && in_array($exception->errorCode, ['SIMPEG_PLACEMENT_NOT_FOUND', 'SIMPEG_API_FAILED'], true);
    }

    private function canUseExistingIdentity(SimpegApiException $exception): bool
    {
        return in_array($exception->errorCode, [
            'SIMPEG_PLACEMENT_NOT_FOUND',
            'SIMPEG_API_FAILED',
            'SIMPEG_NOT_CONFIGURED',
            'SIMPEG_UNAVAILABLE',
        ], true);
    }

    private function authenticatedResponse(
        Request $request,
        Employee $employee,
        string $accessToken,
        DemoAccessContext $context,
    ): JsonResponse {
        $request->session()->put('sso_access_token', Crypt::encryptString($accessToken));

        return response()->json([
            'data' => $context->for($employee) + ['auth_source' => 'SSO'],
        ]);
    }
}
