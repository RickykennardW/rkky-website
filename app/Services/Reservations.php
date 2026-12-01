<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\User;
use App\Services\Supabase\Client;
use Illuminate\Support\Facades\Gate;

class Reservations
{
    public function __construct(private Client $client) {}

    public function reserve(User $user, array $details, BookingPeriod $period, array $items, ?array $plan): string
    {
        [$start,$end] = $period->bindings();

        return $this->client->rpc('create_booking_with_facilities', [
            'p_room' => $details['room_id'] ?? null, 'p_title' => $details['title'], 'p_description' => $details['description'],
            'p_participants' => (int) $details['participants'], 'p_committee' => (int) $details['committee'],
            'p_start' => $start, 'p_end' => $end, 'p_items' => $items, 'p_planner' => $plan,
            'p_facilities' => array_values($details['required_facilities'] ?? []),
        ]);
    }

    public function cancel(User $user, Booking $booking): void
    {
        Gate::forUser($user)->authorize('cancel', $booking);
        $this->client->rpc('cancel_booking', ['p_booking' => $booking->id]);
    }

    public function review(User $admin, Booking $booking, bool $approved, ?string $reason): void
    {
        Gate::forUser($admin)->authorize('manage', $booking);
        $this->client->rpc('review_booking', ['p_booking' => $booking->id, 'p_approve' => $approved, 'p_reason' => $reason]);
    }

    public function completeRoom(User $admin, Booking $booking): void
    {
        Gate::forUser($admin)->authorize('manage', $booking);
        $this->client->rpc('complete_room_booking', ['p_booking' => $booking->id]);
    }
}
