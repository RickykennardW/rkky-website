<?php

namespace App\Services\Supabase;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class AuthSession
{
    public function __construct(private Client $client) {}

    public function login(string $email, string $password): void
    {
        $this->store($this->client->request('POST', 'auth/v1/token', ['email' => $email, 'password' => $password, 'grant_type' => 'password']));
    }

    public function register(string $name, string $email, string $password): bool
    {
        $result = $this->client->request('POST', 'auth/v1/signup', ['email' => $email, 'password' => $password, 'data' => ['full_name' => $name]]);
        if (! empty($result['access_token'])) {
            $this->store($result);

            return true;
        }

        return false;
    }

    public function store(array $result): void
    {
        abort_unless(is_string($result['access_token'] ?? null) && is_string($result['refresh_token'] ?? null), 503);
        session()->put('supabase', [
            'access_token' => $result['access_token'], 'refresh_token' => $result['refresh_token'],
            'expires_at' => now()->timestamp + (int) ($result['expires_in'] ?? 3600),
        ]);
        session()->regenerate();
    }

    public function user(Request $request): ?User
    {
        if (! $request->hasSession() || ! $request->session()->has('supabase.access_token')) {
            return null;
        }
        try {
            if ((int) session('supabase.expires_at') <= now()->timestamp + 60) {
                $this->store($this->client->request('POST', 'auth/v1/token', [
                    'grant_type' => 'refresh_token', 'refresh_token' => session('supabase.refresh_token'),
                ]));
            }
            $identity = $this->client->request('GET', 'auth/v1/user', [], $this->client->token());
            $id = $identity['id'] ?? null;
            abort_unless(is_string($id) && Str::isUuid($id), 401);
            $profiles = $this->client->request('GET', 'rest/v1/profiles', ['id' => 'eq.'.$id, 'select' => '*', 'limit' => 1], $this->client->token());
            // Only a database-managed profile grants a role; metadata is never authorization.
            abort_unless(isset($profiles[0]) && $profiles[0]['id'] === $id, 403, 'Your existing profile needs administrator review.');
            $user = new User;
            $user->setRawAttributes(['id' => $id, 'email' => $identity['email'], 'email_verified_at' => $identity['email_confirmed_at'] ?? null]);
            $user->setRelation('profile', (new Profile)->newFromBuilder($profiles[0]));

            return $user;
        } catch (ValidationException $exception) {
            session()->forget('supabase');

            return null;
        } catch (HttpException $exception) {
            if ($exception->getStatusCode() !== 401) {
                throw $exception;
            }
            session()->forget('supabase');

            return null;
        }
    }

    public function logout(): void
    {
        try {
            if (session()->has('supabase.access_token')) {
                $this->client->request('POST', 'auth/v1/logout', [], $this->client->token());
            }
        } finally {
            session()->invalidate();
            session()->regenerateToken();
        }
    }
}
