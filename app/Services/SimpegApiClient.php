<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class SimpegApiClient
{
    /** @return array<int, array<string, mixed>> */
    public function positionCatalog(): array
    {
        $positions = [];
        $seenCodes = [];
        $page = 1;
        $perPage = 200;
        $hasMore = true;

        while ($hasMore) {
            $payload = $this->get('/api/simpeg/jabatan', [
                'page' => $page,
                'per_page' => $perPage,
            ]);
            $pagePositions = $payload['data'] ?? null;
            $meta = $payload['meta'] ?? null;

            if (! is_array($pagePositions) || ! is_array($meta)) {
                throw new SimpegApiException(502, 'SIMPEG_CATALOG_INVALID', 'Respons master jabatan SIMPEG belum valid.');
            }

            foreach ($pagePositions as $position) {
                if (! is_array($position)) {
                    throw new SimpegApiException(502, 'SIMPEG_CATALOG_INVALID', 'Data master jabatan SIMPEG belum valid.');
                }

                $code = trim((string) ($position['kode_jabatan'] ?? ''));
                $name = trim((string) ($position['nama_jabatan'] ?? ''));
                if (
                    preg_match('/^[A-Za-z0-9._-]{1,80}$/D', $code) !== 1
                    || $name === ''
                    || isset($seenCodes[$code])
                ) {
                    throw new SimpegApiException(502, 'SIMPEG_CATALOG_INVALID', 'Kode atau nama jabatan SIMPEG kosong atau ganda.');
                }

                $seenCodes[$code] = true;
                $positions[] = $position;
            }

            $totalPages = (int) ($meta['total_pages'] ?? $page);
            $hasMore = filter_var($meta['has_more'] ?? ($page < $totalPages), FILTER_VALIDATE_BOOLEAN);
            if ($hasMore && $page >= 100) {
                throw new SimpegApiException(502, 'SIMPEG_CATALOG_TOO_LARGE', 'Jumlah halaman master jabatan SIMPEG melebihi batas sinkronisasi.');
            }
            $page++;
        }

        if ($positions === []) {
            throw new SimpegApiException(502, 'SIMPEG_CATALOG_EMPTY', 'Master jabatan SIMPEG belum berisi data.');
        }

        return $positions;
    }

    /** @return array<string, mixed> */
    public function employeeHierarchy(string $employeeId, string $asOf): array
    {
        $payload = $this->get('/api/simpeg/pegawai/'.rawurlencode($employeeId).'/atasan', ['as_of' => $asOf]);
        $hierarchy = $payload['data'] ?? null;

        if (
            ! is_array($hierarchy)
            || ($hierarchy['as_of'] ?? null) !== $asOf
            || ! is_array($hierarchy['pegawai'] ?? null)
            || ! is_array($hierarchy['pegawai']['penempatan_efektif'] ?? null)
            || ! is_array($hierarchy['rantai_atasan'] ?? null)
        ) {
            throw new SimpegApiException(502, 'SIMPEG_HIERARCHY_INVALID', 'Respons penempatan dan hirarki SIMPEG belum valid.');
        }

        $resolvedEmployeeId = trim((string) ($hierarchy['pegawai']['id_peg'] ?? ''));
        if (! hash_equals($employeeId, $resolvedEmployeeId)) {
            throw new SimpegApiException(502, 'SIMPEG_SUBJECT_MISMATCH', 'ID pegawai pada hirarki SIMPEG tidak sesuai dengan sesi SSO.');
        }

        return $hierarchy;
    }

    /** @param array<string, int|string> $query @return array<string, mixed> */
    private function get(string $path, array $query = []): array
    {
        $baseUrl = rtrim((string) config('services.simpeg.base_url'), '/');
        $app = trim((string) (config('services.simpeg.app') ?: config('services.sso.app')));
        $appToken = trim((string) (config('services.simpeg.app_token') ?: config('services.sso.app_token')));

        if ($baseUrl === '' || $app === '' || $appToken === '') {
            throw new SimpegApiException(503, 'SIMPEG_NOT_CONFIGURED', 'Konfigurasi Bank API SIMPEG belum lengkap.');
        }

        $request = Http::acceptJson()
            ->withHeaders(['App' => $app, 'X-App-Token' => $appToken])
            ->connectTimeout(3)
            ->timeout(8);

        $caBundle = config('services.simpeg.ca_bundle');
        if (is_string($caBundle) && $caBundle !== '') {
            $request = $request->withOptions(['verify' => $caBundle]);
        }

        try {
            $response = $request->get($baseUrl.$path, $query);
        } catch (ConnectionException $exception) {
            throw new SimpegApiException(503, 'SIMPEG_UNAVAILABLE', 'Bank API SIMPEG tidak dapat dijangkau saat ini.', $exception);
        }

        $payload = $response->json();
        if (
            ! $response->successful()
            || ! is_array($payload)
            || (int) ($payload['status'] ?? $response->status()) !== 200
        ) {
            $remoteStatus = is_array($payload)
                ? (int) ($payload['status'] ?? $response->status())
                : $response->status();
            $isHierarchyRequest = str_contains($path, '/atasan');
            $status = match (true) {
                $remoteStatus === 404 && $isHierarchyRequest, $remoteStatus === 422 => 422,
                $remoteStatus === 409 => 409,
                $remoteStatus === 503 => 503,
                default => 502,
            };
            $code = $remoteStatus === 404 && $isHierarchyRequest ? 'SIMPEG_PLACEMENT_NOT_FOUND' : 'SIMPEG_API_FAILED';
            $message = match (true) {
                $remoteStatus === 404 && $isHierarchyRequest => 'Penempatan pegawai tidak ditemukan pada tanggal periode KPI.',
                $remoteStatus === 404 => 'Endpoint master jabatan Bank API SIMPEG tidak ditemukan.',
                in_array($remoteStatus, [401, 403], true) => 'Kredensial aplikasi Tera belum terdaftar atau tidak diizinkan di Bank API SIMPEG.',
                $remoteStatus === 409 => 'Data penempatan atau pemegang jabatan SIMPEG ganda dan perlu diperbaiki.',
                $remoteStatus === 422 => 'Tanggal periode atau data pegawai tidak dapat diproses oleh Bank API SIMPEG.',
                default => 'Bank API SIMPEG belum dapat memproses permintaan saat ini.',
            };

            throw new SimpegApiException($status, $code, $message);
        }

        return $payload;
    }
}
