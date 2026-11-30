<?php

namespace App\Services;

use App\Models\Room;
use App\Models\User;
use App\Services\Supabase\Client;
use Carbon\CarbonImmutable;

class Availability
{
    public function __construct(private readonly Client $client) {}

    public function resources(User $user, BookingPeriod $period): array
    {
        [$start,$end] = $period->bindings();

        return $this->client->rpc('resource_availability', ['p_start' => $start, 'p_end' => $end]);
    }

    public function resourcesFor(User $user, array $periods): array
    {
        $result = [];
        foreach ($periods as $key => $period) {
            $result[$key] = $this->resources($user, $period);
        }

        return $result;
    }

    public function week(User $user, Room $room, CarbonImmutable $start): array
    {
        $period = new BookingPeriod($start, $start->addDays(7));
        [$begins,$ends] = $period->bindings();
        $slots = $this->client->rpc('room_schedule', ['p_room' => $room->id, 'p_start' => $begins, 'p_end' => $ends]);

        $zone = $start->timezoneName;
        $intervals = array_map(fn (array $slot): array => [
            CarbonImmutable::parse($slot['starts_at'])->timezone($zone),
            CarbonImmutable::parse($slot['ends_at'])->timezone($zone),
        ], $slots);
        $days = [];

        for ($index = 0; $index < 7; $index++) {
            $day = $start->addDays($index);
            $tomorrow = $day->addDay();
            $occupied = [];

            foreach ($intervals as [$begins, $ends]) {
                if ($begins < $tomorrow && $ends > $day) {
                    $occupied[] = ($begins < $day ? '00:00' : $begins->format('H:i')).'–'
                        .($ends >= $tomorrow ? '24:00' : $ends->format('H:i'));
                }
            }

            $days[] = ['date' => $day, 'occupied' => $occupied];
        }

        return $days;
    }
}
