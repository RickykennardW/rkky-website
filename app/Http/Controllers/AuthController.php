<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Services\Supabase\AuthSession;
use App\Services\Supabase\Client;
use Illuminate\Http\Request;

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
        $active = $auth->register($data['full_name'], $data['email'], $data['password']);

        return redirect()->route($active ? 'dashboard' : 'login')->with('status', $active ? 'Akun siap digunakan.' : 'Periksa email untuk verifikasi, lalu masuk.');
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

    public function verify(Request $request, Client $client, AuthSession $auth)
    {
        $data = $request->validate(['token_hash' => ['required', 'string', 'max:2048'], 'type' => ['required', 'in:signup,email']]);
        $auth->store($client->request('POST', 'auth/v1/verify', $data));

        return redirect()->route('dashboard');
    }
}
