<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\Room;
use App\Services\Availability;
use App\Services\RoomMonitoring;
use App\Services\Supabase\Client;
use App\Services\Supabase\ReadQuery;
use Illuminate\Http\Request;

class MonitoringController extends Controller
{
    public function index()
    {
        return view('monitoring.index');
    }

    public function snapshot(Request $request, RoomMonitoring $monitor, Availability $availability)
    {
        $now = now()->toImmutable();
        $admin = $request->user()->isAdmin();
        $rooms = (new ReadQuery(Room::class))->orderBy('name')->get();
        $bookings = collect();
        // Students receive occupancy intervals only, including bookings hidden by row RLS.
        foreach ($rooms as $room) {
            $slots = app(Client::class)->rpc('room_schedule', ['p_room' => $room->id, 'p_start' => $now->toIso8601String(), 'p_end' => $now->addDay()->toIso8601String()]);
            foreach ($slots as $slot) {
                $bookings->push(ReadQuery::hydrate(Booking::class, [...$slot, 'room_id' => $room->id, 'status' => 'approved']));
            }
        }
        if ($admin) {
            $bookings = (new ReadQuery(Booking::class))->where('status', 'approved')->where('ends_at', '>', $now)->get();
        }

        return response()->json($monitor->snapshot($rooms, $bookings, $now, $admin))->header('Cache-Control', 'private, no-store');
    }
}
