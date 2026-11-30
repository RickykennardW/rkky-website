<?php

namespace App\Services\Supabase;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class Client
{
    public function request(string $method, string $path, array $data = [], ?string $token = null, bool $withCount = false): mixed
    {
        $url = rtrim((string) config('supabase.url'), '/');
        $key = config('supabase.publishable_key');
        if (! preg_match('~^https://[a-z0-9-]+\.supabase\.co$~D', $url) || ! is_string($key) || $key === '') {
            throw new HttpException(503, 'Supabase is not configured.');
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
        } catch (ConnectionException) {
            throw new HttpException(503, 'Supabase could not be reached. Check the operation status before retrying.');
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
        if ($response->status() === 401) {
            throw new HttpException(401, 'Please sign in again.');
        }
        if ($response->status() === 403) {
            throw new HttpException(403, 'This operation is not permitted.');
        }
        $messages = [
            'app_room_conflict' => 'Ruangan sudah digunakan pada jam tersebut.',
            'app_equipment_conflict' => 'Stok peralatan tidak mencukupi pada jadwal ini.',
            'app_facilities' => 'Fasilitas ruangan tidak sesuai kebutuhan.',
            'app_admin' => 'Administrator access is required.',
            'app_auth' => 'Please sign in again.',
            'app_state' => 'This action is no longer available.',
        ];
        $message = (string) $response->json('message', '');
        foreach ($messages as $code => $safe) {
            if ($message === $code) {
                throw ValidationException::withMessages(['operation' => $safe]);
            }
        }
        if (in_array($response->status(), [400, 409, 422], true)) {
            throw ValidationException::withMessages(['operation' => 'The request could not be accepted. Check your details and current resource availability.']);
        }
        throw new HttpException(503, 'Supabase is temporarily unavailable.');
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
