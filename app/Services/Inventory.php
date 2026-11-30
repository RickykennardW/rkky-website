<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Equipment;
use App\Models\Room;
use App\Models\User;
use App\Services\Supabase\Client;
use Illuminate\Support\Facades\Gate;

class Inventory
{
    public function __construct(private Client $client) {}

    public function saveRoom(User $admin, ?Room $room, array $data): string
    {
        Gate::forUser($admin)->authorize('admin');

        return $this->client->rpc('save_room', [
            'p_id' => $room?->id, 'p_name' => $data['name'], 'p_location' => $data['location'], 'p_description' => $data['description'],
            'p_capacity' => (int) $data['capacity'], 'p_chairs' => (int) $data['chairs'], 'p_tables' => (int) $data['tables_count'],
            'p_active' => (bool) $data['active'], 'p_photo' => $data['photo'] ?? null, 'p_layout' => $data['layout'], 'p_facilities' => $data['facilities'] ?? [],
        ]);
    }

    public function saveEquipment(User $admin, ?Equipment $equipment, array $data): string
    {
        Gate::forUser($admin)->authorize('admin');

        return $this->client->rpc('save_equipment', [
            'p_id' => $equipment?->id, 'p_name' => $data['name'], 'p_category' => $data['category'], 'p_description' => $data['description'],
            'p_total' => (int) $data['total_quantity'], 'p_unusable' => (int) $data['unusable_quantity'], 'p_status' => $data['status'],
        ]);
    }

    public function pickup(User $admin, Booking $booking): void
    {
        Gate::forUser($admin)->authorize('manage', $booking);
        $this->client->rpc('record_pickup', ['p_booking' => $booking->id]);
    }

    public function returnItems(User $admin, Booking $booking, array $items, ?string $note): bool
    {
        Gate::forUser($admin)->authorize('manage', $booking);

        return (bool) $this->client->rpc('record_return', ['p_booking' => $booking->id, 'p_items' => $items, 'p_note' => $note]);
    }
}
