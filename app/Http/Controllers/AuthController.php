<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Services\Supabase\AuthSession;
use App\Services\Supabase\Client;
use App\Services\Supabase\ServiceException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function loginForm()
    {
        return view('auth.form', ['registering' => false]);
    }

    public function registerForm()
    {
        return view('auth.form', ['registering' => true]);
    }

    public function login(LoginRequest $request, AuthSession $auth)
    {
        $auth->login($request->validated('email'), $request->validated('password'));

        return redirect()->intended(route('dashboard'));
    }

    public function register(RegisterRequest $request, AuthSession $auth)
    {
        $data = $request->validated();
        $auth->register($data['full_name'], $data['email'], $data['password']);

        return redirect()->route('login')->with('status', 'Permintaan pendaftaran diterima. Jika alamat ini dapat didaftarkan, periksa email verifikasi sebelum masuk.');
    }

    public function logout(AuthSession $auth)
    {
        $auth->logout();

        return redirect()->route('home');
    }

    public function verificationNotice()
    {
        return view('auth.verify');
    }

    public function resendVerification(Request $request, Client $client)
    {
        $client->request('POST', 'auth/v1/resend', ['type' => 'signup', 'email' => $request->user()->email]);

        return back()->with('status', 'Periksa email untuk tautan verifikasi.');
    }

    public function verify(Request $request, Client $client)
    {
        $invalid = fn () => redirect()->route('login')->withErrors([
            'verification' => 'Tautan verifikasi tidak valid, sudah digunakan, atau kedaluwarsa. Gunakan email verifikasi terbaru. Jika sudah terverifikasi, silakan masuk.',
        ])->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
        $validator = Validator::make($request->only('token_hash', 'type'), [
            'token_hash' => ['required', 'string', 'max:2048'], 'type' => ['required', 'in:signup,email'],
        ]);
        // Never flash the token or redirect to the token-bearing Referer on error.
        if ($validator->fails()) {
            return $invalid();
        }
        try {
            $result = $client->request('POST', 'auth/v1/verify', $validator->validated());
        } catch (ServiceException $error) {
            if (in_array($error->getStatusCode(), [400, 401, 403, 422], true)) {
                return $invalid();
            }
            throw $error;
        }
        $user = $result['user'] ?? null;
        if (! is_array($user) || ! is_string($user['id'] ?? null) || ! Str::isUuid($user['id'])
            || empty($user['email_confirmed_at'])) {
            throw new ServiceException(502, 'Status verifikasi belum dapat dipastikan. Silakan coba masuk atau hubungi pengelola.');
        }
        // Verification confirms ownership; password login is a separate action.
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'Email berhasil diverifikasi. Silakan masuk.')
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
