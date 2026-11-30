<?php

namespace App\Http\Controllers;

use App\Http\Requests\EquipmentRequest;
use App\Http\Requests\RoomRequest;
use App\Models\Booking;
use App\Models\Equipment;
use App\Models\EquipmentLoan;
use App\Models\Room;
use App\Services\Inventory;
use App\Services\RoomGeometry;
use App\Services\Supabase\ReadQuery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminController extends Controller
{
    public function dashboard(): View
    {
        $pending = (new ReadQuery(Booking::class))->where('status', 'pending');
        $today = now(config('campusspace.timezone'))->startOfDay()->toImmutable();
        $loans = (new ReadQuery(EquipmentLoan::class))->whereNull('returned_at');

        return view('admin.dashboard', [
            'pendingCount' => (clone $pending)->count(),
            'activeLoans' => (clone $loans)->count(),
            'overdue' => $loans->whereHas('booking', fn ($query) => $query->where('ends_at', '<=', now()->toIso8601String()))->count(),
            'losses' => (new ReadQuery(EquipmentLoan::class))->where('allocation_warning', true)->count(),
            'pending' => $pending->with(['profile', 'room'])->orderBy('starts_at')->orderBy('id')->limit(5)->get(),
            'todayBookings' => (new ReadQuery(Booking::class))->whereIn('status', ['approved', 'completed'])
                ->where('starts_at', '<', $today->addDay()->toIso8601String())->where('ends_at', '>', $today->toIso8601String())
                ->with(['profile', 'room'])->orderBy('starts_at')->orderBy('id')->limit(8)->get(),
        ]);
    }

    public function rooms(): View
    {
        return view('admin.rooms', [
            'rooms' => (new ReadQuery(Room::class))->orderBy('name')->orderBy('id')->paginate(12),
        ]);
    }

    public function roomEditor(?Room $room = null): View
    {
        return view('admin.room-editor', [
            'room' => $room,
            'layout' => $room?->layout ?? [],
            'facilities' => Room::FACILITIES,
        ]);
    }

    public function saveRoom(RoomRequest $request, Inventory $inventory, ?Room $room = null): RedirectResponse
    {
        $data = $request->validated();
        $data['layout'] = RoomGeometry::normalize($data['layout']);
        $inventory->saveRoom($request->user(), $room, $data);

        return redirect()->route('admin.rooms.index')->with('status', 'Room saved.');
    }

    public function equipment(): View
    {
        return view('admin.equipment', [
            'equipment' => (new ReadQuery(Equipment::class))->orderBy('name')->orderBy('id')->paginate(12),
        ]);
    }

    public function equipmentEditor(?Equipment $equipment = null): View
    {
        return view('admin.equipment-editor', [
            'equipment' => $equipment,
            'categories' => Equipment::CATEGORIES,
            'statuses' => Equipment::STATUSES,
        ]);
    }

    public function saveEquipment(EquipmentRequest $request, Inventory $inventory, ?Equipment $equipment = null): RedirectResponse
    {
        $inventory->saveEquipment($request->user(), $equipment, $request->validated());

        return redirect()->route('admin.equipment.index')->with('status', 'Equipment saved.');
    }

    public function loans(Request $request): View
    {
        $status = $request->validate(['status' => ['nullable', 'in:active,overdue,returned']])['status'] ?? null;
        $query = (new ReadQuery(EquipmentLoan::class))->with(['equipment', 'booking.profile'])
            ->orderByDesc('picked_up_at')->orderBy('booking_id')->orderBy('equipment_id');

        match ($status) {
            'active' => $query->whereNull('returned_at'),
            'overdue' => $query->whereNull('returned_at')->whereHas('booking', fn ($bookings) => $bookings->where('ends_at', '<=', now())),
            'returned' => $query->whereNotNull('returned_at'),
            default => null,
        };

        return view('admin.loans', ['loans' => $query->paginate(15)->withQueryString(), 'status' => $status]);
    }
}
