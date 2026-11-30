<?php

namespace App\Http\Controllers;

use App\Models\Booking;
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

        $bookings = (new ReadQuery(Booking::class))->ownedBy($user)
            ->orderByDesc('starts_at')->limit(3)->get();

        return view('dashboard', [
            'user' => $user,
            'bookings' => $bookings,
        ]);
    }
}
