<?php

namespace App\Http\Controllers;

use App\Models\Room;
use App\Services\SmartRoomPlanner;
use App\Services\Supabase\ReadQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PlannerController extends Controller
{
    public function show(Request $request, SmartRoomPlanner $planner): View
    {
        $selected = $request->validate([
            'room' => ['nullable', 'uuid'],
            'participants' => ['nullable', 'integer', 'between:1,500'],
            'committee' => ['nullable', 'integer', 'between:0,500'],
            'eventType' => ['nullable', 'in:Workshop,Seminar'],
            'arrangement' => ['nullable', 'in:'.implode(',', SmartRoomPlanner::ARRANGEMENTS)],
        ]);
        $allRooms = (new ReadQuery(Room::class))->where('active', true)->orderBy('name')->orderBy('id')->get();
        $selectedRoom = $allRooms->firstWhere('id', $selected['room'] ?? null);
        abort_if(isset($selected['room']) && ! $selectedRoom, 404);
        abort_if($selectedRoom && ! $selectedRoom->supportsFlexibleLayout(), 404);
        $rooms = $allRooms->filter(fn (Room $option) => $option->supportsFlexibleLayout())->values();
        $room = $selectedRoom ?? $rooms->first();
        $input = array_replace(SmartRoomPlanner::DEFAULTS, array_intersect_key(array_filter($selected, fn ($value) => $value !== null), SmartRoomPlanner::DEFAULTS));
        if (isset($selected['arrangement'])) {
            $input['arrangement'] = $selected['arrangement'];
        }
        $plan = $room ? $planner->estimateForRoom($room, $input) : null;

        return view('planner.show', [
            'rooms' => $rooms,
            'room' => $room,
            'result' => $room ? $planner->generate($room, $plan) : null,
            'events' => SmartRoomPlanner::EVENTS,
            'suggestions' => SmartRoomPlanner::SUGGESTIONS,
        ]);
    }

    public function preview(Request $request, SmartRoomPlanner $planner): JsonResponse
    {
        $data = $request->validate(['room_id' => ['required', 'uuid'], ...SmartRoomPlanner::rules()]);
        $room = (new ReadQuery(Room::class))->where('active', true)->findOrFail($data['room_id']);
        abort_unless($room->supportsFlexibleLayout(), 404);

        return response()->json($planner->generate($room, $planner->estimateForRoom($room, $data)))
            ->header('Cache-Control', 'private, no-store');
    }
}
