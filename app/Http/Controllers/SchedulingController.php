<?php

namespace App\Http\Controllers;

use App\Models\Equipment;
use App\Models\Room;
use App\Services\Availability;
use App\Services\BookingPeriod;
use App\Services\SchedulingRequestText;
use App\Services\SmartScheduling;
use App\Services\Supabase\ReadQuery;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SchedulingController extends Controller
{
    public function __invoke(Request $request, SmartScheduling $scheduling, SchedulingRequestText $interpreter, Availability $availability): View
    {
        $rooms = (new ReadQuery(Room::class))->with('facilities')->orderBy('name')->get();
        $equipment = (new ReadQuery(Equipment::class))->orderBy('name')->get();
        $fields = [...BookingPeriod::defaults(), 'participants' => 24, 'committee' => 0];
        $interpreted = false;
        $check = $request->isMethod('get') && $request->boolean('alternatives');
        $preferences = [
            ...SmartScheduling::inputRules(false),
            'room' => ['nullable', 'uuid', Rule::in($rooms->pluck('id')->all())],
        ];

        if ($check) {
            $provided = $request->validate([...BookingPeriod::rules(), ...$preferences]);
            $fields = array_replace($fields, array_filter($provided, fn ($value) => $value !== null));
        } elseif ($request->isMethod('post')) {
            $action = $request->validate(['action' => ['required', 'in:interpret,check'], 'request_text' => ['nullable', 'string', 'max:500']])['action'];
            if ($action === 'interpret') {
                $text = $request->validate(['request_text' => ['required', 'string', 'max:500']])['request_text'];
                $fields = $interpreter->interpret($text, $rooms, $equipment);
                $interpreted = true;
            } else {
                $fields = $request->validate([
                    ...BookingPeriod::rules(), ...SmartScheduling::inputRules(true),
                    'room' => $preferences['room'],
                ]);
                $check = true;
            }
        }

        $result = null;
        if ($check) {
            $requested = BookingPeriod::from($fields, future: true);
            $result = $scheduling->analyze($rooms, $equipment, $requested, $fields, fn (array $periods) => $availability->resourcesFor($request->user(), $periods));
        }

        return view('scheduling.index', [
            ...compact('rooms', 'equipment', 'fields', 'result', 'interpreted'),
            'exampleAvailable' => false,
            'requestText' => $request->string('request_text')->limit(500)->toString(),
        ]);
    }
}
