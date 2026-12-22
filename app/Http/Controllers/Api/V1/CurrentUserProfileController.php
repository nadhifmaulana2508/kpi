<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Services\DemoAccessContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

class CurrentUserProfileController extends Controller
{
    public function __invoke(Request $request, DemoAccessContext $context): JsonResponse
    {
        /** @var Employee $employee */
        $employee = $request->user();
        $localProfile = $context->for($employee);

        if (! $request->session()->has('sso_identity_id')) {
            return response()->json(['data' => array_merge($localProfile, [
                'auth_source' => 'DEMO',
                'profile_source' => 'LOCAL',
            ])]);
        }

        $encryptedToken = $request->session()->get('sso_access_token');
        if (! is_string($encryptedToken) || $encryptedToken === '') {
            return $this->failure('Sesi SSO perlu diperbarui untuk membaca profil. Silakan keluar lalu masuk kembali.', 409, 'SSO_TOKEN_MISSING');
        }

        try {
            $accessToken = Crypt::decryptString($encryptedToken);
        } catch (DecryptException) {
            $request->session()->forget('sso_access_token');

            return $this->failure('Sesi SSO perlu diperbarui. Silakan masuk kembali.', 401, 'SSO_TOKEN_INVALID');
        }

        $baseUrl = rtrim((string) config('services.sso.base_url'), '/');
        $app = (string) config('services.sso.app');
        $appToken = (string) config('services.sso.app_token');
        if ($baseUrl === '' || $app === '' || $appToken === '') {
            return $this->failure('Konfigurasi layanan identitas belum lengkap.', 503, 'SSO_NOT_CONFIGURED');
        }

        try {
            $response = Http::acceptJson()
                ->withHeaders(['App' => $app, 'X-App-Token' => $appToken])
                ->withOptions(['verify' => config('services.sso.ca_bundle')])
                ->withToken($accessToken)
                ->timeout(12)
                ->get($baseUrl.'/api/auth/whoami');
        } catch (ConnectionException) {
            return $this->failure('Profil SSO tidak dapat dijangkau saat ini.', 503, 'SSO_PROFILE_UNAVAILABLE');
        }

        $status = $response->json('status');
        if (! $response->successful() || ($status !== null && (int) $status !== 200)) {
            if ($response->status() === 401 || (int) $status === 401) {
                $request->session()->forget('sso_access_token');

                return $this->failure('Sesi SSO sudah kedaluwarsa. Silakan masuk kembali.', 401, 'SSO_TOKEN_EXPIRED');
            }

            return $this->failure('Profil dari layanan SSO belum dapat dibaca. Silakan masuk kembali.', 502, 'SSO_PROFILE_FAILED');
        }

        $profile = $response->json('data');
        if (! is_array($profile)) {
            return $this->failure('Respons profil dari layanan SSO belum valid.', 502, 'SSO_PROFILE_INVALID');
        }

        $subject = $profile['employee_id'] ?? null;
        if (! is_string($subject) || ! hash_equals($employee->id, trim($subject))) {
            return $this->failure('ID pegawai pada profil SSO tidak sesuai dengan sesi aktif.', 502, 'SSO_SUBJECT_MISMATCH');
        }

        return response()->json(['data' => array_merge($localProfile, [
            'display_name' => $this->profileValue($profile, 'full_name') ?? $localProfile['display_name'],
            'position_name' => $localProfile['position_name'] ?? $this->profileValue($profile, 'job_position'),
            'position_code' => $localProfile['position_code'] ?? null,
            'org_unit_name' => $localProfile['org_unit_name'] ?? $this->profileValue($profile, 'unit_kerja'),
            'branch_name' => $this->profileValue($profile, 'branch_name'),
            'level' => $this->profileValue($profile, 'level'),
            'group_jabatan' => $localProfile['group_jabatan'] ?? $this->profileValue($profile, 'group_jabatan'),
            'email' => $this->profileValue($profile, 'email'),
            'telp' => $this->profileValue($profile, 'telp'),
            'auth_source' => 'SSO',
            'profile_source' => 'SSO_WHOAMI',
        ])]);
    }

    private function profileValue(array $profile, string $field): ?string
    {
        $value = $profile[$field] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function failure(string $message, int $status, string $code): JsonResponse
    {
        return response()->json(['error' => [
            'code' => $code,
            'message' => $message,
        ]], $status);
    }
}
