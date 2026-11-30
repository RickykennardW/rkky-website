<?php

namespace App\Http\Controllers;

use App\Services\Supabase\ReadQuery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(Request $request): View|RedirectResponse
    {
        $user = $request->user();

        if (! $user) {
            return view('dashboard', ['user' => null]);
        }
        if (! $user->hasVerifiedEmail()) {
            return redirect()->route('verification.notice');
        }

        if ($user->isAdmin()) {
            return redirect()->route('admin.dashboard');
        }

        $bookings = ReadQuery::dashboardBookings()->ownedBy($user)
            ->orderByDesc('starts_at')->limit(3)->get();

        $active = ReadQuery::dashboardBookings()->ownedBy($user)->where('status', 'approved')
            ->where('ends_at', '>', now())->orderBy('starts_at')->limit(3)->get();

        return view('dashboard', [
            'active' => $active,
            'user' => $user,
            'bookings' => $bookings,
        ]);
    }
}
