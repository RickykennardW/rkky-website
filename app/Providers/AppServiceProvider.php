<?php

namespace App\Providers;

use App\Models\Booking;
use App\Models\Equipment;
use App\Models\Room;
use App\Models\User;
use App\Policies\BookingPolicy;
use App\Services\Supabase\AuthSession;
use App\Services\Supabase\ReadQuery;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Auth::viaRequest('supabase', fn ($request) => app(AuthSession::class)->user($request));
        foreach (['room' => Room::class, 'equipment' => Equipment::class, 'booking' => Booking::class] as $name => $model) {
            Route::bind($name, fn ($id) => (new ReadQuery($model))->findOrFail($id));
        }
        Gate::policy(Booking::class, BookingPolicy::class);
        Gate::define('admin', fn (User $user): bool => $user->isAdmin());
    }
}
