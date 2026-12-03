<?php

namespace App\Services\Supabase;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Log;

final class Client
{
    public function request(string $method, string $path, array $data = [], ?string $token = null, bool $withCount = false): mixed
    {
        $url = rtrim((string) config('supabase.url'), '/');
        $key = config('supabase.publishable_key');
        if (! preg_match('~^https://[a-z0-9-]+\.supabase\.co$~D', $url) || ! is_string($key) || $key === '') {
            throw new ServiceException(503, 'Supabase is not configured.');
        }
        if (! preg_match('~^(auth/v1/(token|signup|user|logout|resend|verify|settings)|rest/v1/(rpc/[a-z_]+|[a-z_]+))$~D', $path)) {
            throw new \InvalidArgumentException('Unsupported Supabase endpoint.');
        }
        try {
            // Never retry writes: a timeout can occur after a committed transaction.
            $response = Http::acceptJson()->asJson()->withHeaders(['apikey' => $key])
                ->when($withCount, fn ($http) => $http->withHeaders(['Prefer' => 'count=exact']))
                ->when($token !== null, fn ($http) => $http->withToken($token))
                ->withoutRedirecting()->connectTimeout(5)->timeout(20)
                ->send($method, $url.'/'.$path.($path === 'auth/v1/token' ? '?grant_type='.rawurlencode($data['grant_type'] ?? 'password') : ''), strtoupper($method) === 'GET' ? ['query' => $data] : ['json' => $data]);
        } catch (ConnectionException $error) {
            if (str_contains($error->getMessage(), 'cURL error 28')) {
                Log::notice('Supabase request timed out', ['endpoint' => $path]);
                throw new ServiceException(504, 'Waktu koneksi habis. Periksa status sebelum mengulang transaksi.');
            }
            throw new ServiceException(503, 'Supabase could not be reached. Check the operation status before retrying.');
        }
        if ($response->successful()) {
            if ($withCount) {
                $rows = $response->json();
                $range = $response->header('Content-Range');
                abort_unless(is_array($rows) && ($rows === [] || preg_match('~/([0-9]+)$~D', $range)), 503);

                return ['rows' => $rows, 'total' => preg_match('~/([0-9]+)$~D', $range, $match) ? (int) $match[1] : 0];
            }

            return $response->status() === 204 ? null : $response->json();
        }
        // Do not propagate raw responses, URLs with tokens, request payloads or credentials into logs.
        $status = $response->status();
        $code = $response->json('error_code') ?? $response->json('code');
        Log::notice('Supabase request failed', [
            'endpoint' => $path, 'status' => $status,
            'category' => is_string($code) && preg_match('/^PGRST[0-9]{3}$/D', $code) ? $code : null,
        ]);
        if ($status === 429) {
            $retry = (string) $response->header('Retry-After');
            $deadline = \DateTimeImmutable::createFromFormat(DATE_RFC7231, $retry, new \DateTimeZone('UTC'));
            $seconds = ctype_digit($retry) ? min((int) $retry, 86400)
                : ($deadline ? max(0, min(86400, $deadline->getTimestamp() - time())) : null);
            throw new ServiceException(429, 'Terlalu banyak permintaan. '.($seconds === null
                ? 'Coba lagi nanti.' : "Coba lagi dalam {$seconds} detik."), null,
                $seconds === null ? [] : ['Retry-After' => (string) $seconds]);
        }
        if ($path === 'auth/v1/verify' && in_array($status, [400, 401, 403, 422], true)) {
            throw new ServiceException($status, 'Tautan verifikasi tidak valid atau kedaluwarsa.');
        }
        if ($path === 'auth/v1/signup' && $status >= 500) {
            $upstreamMessage = (string) ($response->json('msg') ?? $response->json('message', ''));
            $safe = str_contains($upstreamMessage, 'Error sending confirmation email')
                ? 'Pendaftaran gagal: email verifikasi belum dapat dikirim. Hubungi pengelola.'
                : 'Pendaftaran gagal diproses oleh layanan autentikasi. Hubungi pengelola.';
            throw new ServiceException(502, $safe);
        }
        if ($path === 'auth/v1/token' && ($data['grant_type'] ?? '') === 'refresh_token'
            && in_array($code, ['refresh_token_not_found', 'refresh_token_already_used', 'session_not_found'], true)) {
            throw new ServiceException(401, 'Sesi telah berakhir. Silakan masuk kembali.');
        }
        if (($path === 'auth/v1/signup' || ($path === 'auth/v1/token' && ($data['grant_type'] ?? '') === 'password'))
            && in_array($status, [400, 401, 422], true)) {
            $message = match ($code) {
                'email_address_invalid' => 'Alamat email tidak valid. Periksa alamat yang Anda masukkan.',
                'email_not_confirmed' => 'Verifikasi email Anda sebelum masuk.',
                'weak_password' => 'Pilih kata sandi yang lebih kuat.',
                'invalid_credentials' => 'Email atau kata sandi tidak cocok.',
                default => 'Periksa email dan kata sandi Anda.',
            };
            throw ValidationException::withMessages(['email' => $message]);
        }
        if ($code === 'PGRST200' || ($status === 400 && (strtoupper($method) === 'GET' || (request()->route() && request()->isMethod('GET'))))) {
            throw new ServiceException(502, 'Data CampusSpace belum dapat dimuat. Hubungi pengelola jika masalah berlanjut.');
        }
        if ($response->status() === 401) {
            throw new ServiceException(401, 'Please sign in again.');
        }
        if ($response->status() === 403) {
            throw new ServiceException(403, 'This operation is not permitted.');
        }
        $messages = [
            'app_room_conflict' => 'Jadwal ruangan bentrok. Sisakan minimal 30 menit sebelum atau sesudah booking yang disetujui.',
            'app_equipment_conflict' => 'Stok peralatan tidak mencukupi pada jadwal ini.',
            'app_facilities' => 'Fasilitas ruangan tidak sesuai kebutuhan.',
            'app_admin' => 'Administrator access is required.',
            'app_auth' => 'Please sign in again.',
            'app_state' => 'This action is no longer available.',
        ];
        $message = (string) $response->json('message', '');
        foreach ($messages as $code => $safe) {
            if ($message === $code) {
                if (request()->route() && request()->isMethod('GET')) {
                    throw new ServiceException(502, 'Data belum dapat dimuat.');
                }
                throw ValidationException::withMessages(['operation' => $safe]);
            }
        }
        if ($status === 404) {
            throw new ServiceException(404, 'Data tidak ditemukan.');
        }
        if ($status === 409) {
            throw new ServiceException(409, 'Data berubah atau bertentangan dengan permintaan ini.');
        }
        if ($status >= 500) {
            throw new ServiceException($status === 503 ? 503 : 502, 'Layanan Supabase sedang mengalami gangguan.');
        }
        if (request()->isMethod('GET') || ($data['grant_type'] ?? '') === 'refresh_token') {
            throw new ServiceException(502, 'Layanan tidak dapat menyelesaikan permintaan.');
        }
        if (in_array($response->status(), [400, 422], true)) {
            throw ValidationException::withMessages(['operation' => 'The request could not be accepted. Check your details and current resource availability.']);
        }
        throw new ServiceException(503, 'Supabase is temporarily unavailable.');
    }

    public function token(): string
    {
        $token = session('supabase.access_token');
        abort_unless(is_string($token) && $token !== '', 401);

        return $token;
    }

    public function rpc(string $function, array $parameters = []): mixed
    {
        return $this->request('POST', 'rest/v1/rpc/'.$function, $parameters, $this->token());
    }
}
