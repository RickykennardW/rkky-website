<?php

namespace App\Services;

use App\Models\Room;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use JsonException;

class SmartRoomPlanner
{
    public const EVENTS = ['Workshop', 'Seminar'];

    public const ARRANGEMENTS = ['Theater', 'Classroom', 'U-Shape', 'Group / Cluster', 'Face-to-Face', 'Semi Circle'];

    public const QUANTITIES = ['chairs', 'tables', 'microphones', 'projectors', 'cables'];

    public const SUGGESTIONS = [
        'Workshop' => [
            ['label' => 'Cluster Group', 'arrangement' => 'Group / Cluster'],
            ['label' => 'Face-to-Face Workshop', 'arrangement' => 'Face-to-Face'],
            ['label' => 'U-Shape Workshop', 'arrangement' => 'U-Shape'],
        ],
        'Seminar' => [
            ['label' => 'Center Speaker', 'arrangement' => 'Theater'],
            ['label' => 'Semi Circle', 'arrangement' => 'Semi Circle'],
            ['label' => 'Front Seminar', 'arrangement' => 'Classroom'],
        ],
    ];

    public const DEFAULTS = [
        'eventType' => 'Seminar', 'participants' => 24, 'committee' => 4,
        'presentation' => true, 'registrationDesk' => false,
    ];

    public static function rules(): array
    {
        return [
            'eventType' => ['required', Rule::in(self::EVENTS)],
            'participants' => ['required', 'integer', 'between:1,500'],
            'committee' => ['required', 'integer', 'between:0,500'],
            'presentation' => ['required', 'boolean'],
            'registrationDesk' => ['required', 'boolean'],
            'arrangement' => ['nullable', Rule::in(self::ARRANGEMENTS)],
            ...array_fill_keys(self::QUANTITIES, ['nullable', 'integer', 'between:0,500']),
        ];
    }

    public function estimate(array $input): array
    {
        $participants = (int) $input['participants'];
        $committee = (int) $input['committee'];
        $presentation = (bool) $input['presentation'];
        $registration = (bool) $input['registrationDesk'];
        $arrangement = $input['arrangement'] ?? ($input['eventType'] === 'Workshop' ? 'Group / Cluster' : 'Theater');

        $chairs = $this->quantity($input, 'chairs', $participants + (int) ceil($committee / 2));
        $tableSeats = in_array($arrangement, ['Theater', 'Semi Circle'], true) ? 0 : 2;

        return [
            'eventType' => $input['eventType'], 'participants' => $participants, 'committee' => $committee,
            'presentation' => $presentation, 'registrationDesk' => $registration,
            'arrangement' => $arrangement,
            'chairs' => $chairs,
            'tables' => $this->quantity($input, 'tables', ($tableSeats === 0 ? 0 : (int) ceil($chairs / $tableSeats)) + (int) $registration),
            'microphones' => $this->quantity($input, 'microphones', $presentation ? ($participants >= 50 ? 2 : 1) : 0),
            'projectors' => $this->quantity($input, 'projectors', (int) $presentation),
            'cables' => $this->quantity($input, 'cables', (int) $presentation + (int) $registration),
        ];
    }

    public function estimateForRoom(Room $room, array $input): array
    {
        $plan = $this->estimate($input);
        $plan['chairs'] = $this->quantity($input, 'chairs', $room->chairs);
        $defaultTables = in_array($plan['arrangement'], ['Theater', 'Semi Circle'], true)
            ? (int) $plan['registrationDesk']
            : $room->tables_count;
        $plan['tables'] = $this->quantity($input, 'tables', $defaultTables);

        return $plan;
    }

    public function decode(string $serialized): array
    {
        try {
            $plan = json_decode($serialized, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $plan = null;
        }

        if (! is_array($plan)) {
            throw ValidationException::withMessages(['planner' => 'Open the room planner and save a valid plan.']);
        }

        return $this->estimate(Validator::make($plan, self::rules())->validate());
    }

    public function generate(Room $room, array $plan): array
    {
        $layout = RoomGeometry::forPlanning($room->layout);
        if ($layout === null) {
            return $this->result($plan, [], null, 'An administrator needs to configure the room dimensions and door.');
        }

        $width = $layout['width'];
        $depth = $layout['depth'];
        $door = $layout['door'];
        $obstacles = [
            ...array_map(fn (array $zone): array => [...$zone, 'kind' => 'blocked'], $layout['blocked']),
            ...array_map(fn (array $zone): array => [...$zone, 'kind' => 'fixed'], $layout['fixed']),
        ];
        $entry = match ($door['wall']) {
            'north' => $this->rectangle('clearance', $door['offset'], 0, $door['width'], $door['clearance']),
            'south' => $this->rectangle('clearance', $door['offset'], $depth - $door['clearance'], $door['width'], $door['clearance']),
            'west' => $this->rectangle('clearance', 0, $door['offset'], $door['clearance'], $door['width']),
            'east' => $this->rectangle('clearance', $width - $door['clearance'], $door['offset'], $door['clearance'], $door['width']),
        };
        $aisleStart = $plan['presentation'] ? 1.35 : 0.25;
        $aisle = $this->rectangle('clearance', $width / 2 - 0.45, $aisleStart, 0.9, $depth - $aisleStart - 0.5);
        $corridorCenter = $entry['x'] + $entry['width'] / 2 - 0.45;
        $corridorLeft = min($corridorCenter, $aisle['x']);
        $corridor = $this->rectangle(
            'clearance',
            max(0, $corridorLeft),
            max(0, min($depth - 0.9, $entry['y'] + $entry['depth'] / 2 - 0.45)),
            min(abs($corridorCenter - $aisle['x']) + 0.9 + min($corridorLeft, 0), $width - max($corridorLeft, 0)),
            0.9,
        );
        $clearances = [$entry, $aisle, $corridor];
        $base = [...$obstacles, ...$clearances];
        $invalid = fn (string $message): array => $this->result($plan, $base, $layout, $message);

        if ($room->capacity < $plan['participants'] + $plan['committee']) {
            return $invalid('Total attendance exceeds this room’s capacity.');
        }
        if ($plan['chairs'] < $plan['participants']) {
            return $invalid('Provide at least one chair for each participant.');
        }
        if ($plan['chairs'] > $room->chairs || $plan['tables'] > $room->tables_count) {
            return $invalid('This plan exceeds the room’s furniture inventory.');
        }
        foreach ($clearances as $area) {
            foreach ($obstacles as $obstacle) {
                if ($this->overlaps($area, $obstacle)) {
                    return $invalid('The configured door clearance or aisle crosses a blocked zone.');
                }
            }
        }
        if ($plan['registrationDesk'] && $plan['tables'] < 1) {
            return $invalid('Add one table for the registration desk.');
        }

        $items = $base;
        $fits = function (array $objects) use (&$items, $width, $depth): bool {
            foreach ($objects as $object) {
                if ($object['x'] < 0.2 || $object['y'] < 0.2
                    || $width - 0.2 < $object['x'] + $object['width']
                    || $depth - 0.2 < $object['y'] + $object['depth']) {
                    return false;
                }
                foreach ($items as $existing) {
                    if ($this->overlaps($object, $existing)) {
                        return false;
                    }
                }
            }

            return true;
        };
        $place = function (string $kind, float $itemWidth, float $itemDepth, bool $nearBack = false) use (&$items, $fits, $width, $depth): bool {
            $rows = $this->positions(0.35, $depth - $itemDepth - 0.2, 0.45);
            $columns = $this->positions(0.35, $width - $itemWidth - 0.2, 0.45);

            foreach ($nearBack ? array_reverse($rows) : $rows as $y) {
                foreach ($columns as $x) {
                    $item = $this->rectangle($kind, $x, $y, $itemWidth, $itemDepth);
                    if ($fits([$item])) {
                        $items[] = $item;

                        return true;
                    }
                }
            }

            return false;
        };

        if ($plan['presentation']) {
            $stageWidth = min(3, $width / 2 - 0.7);
            $stage = $this->rectangle('stage', ($width - $stageWidth) / 2, 0.35, $stageWidth, 0.9);
            if (! $fits([$stage])) {
                return $invalid('There is no clear space for a presentation area.');
            }
            $items[] = $stage;
        }
        if ($plan['registrationDesk'] && ! $place('registration', 1.4, 0.65, $door['wall'] !== 'north')) {
            return $invalid('The registration desk cannot fit without blocking access.');
        }

        $seats = $plan['chairs'];
        $tables = $plan['tables'] - (int) $plan['registrationDesk'];
        $arrangement = $plan['arrangement'];
        $group = $arrangement === 'Group / Cluster';
        $faceToFace = $arrangement === 'Face-to-Face';
        $startY = $plan['presentation'] ? 1.6 : 0.45;
        $placeBundle = function (float $x, float $y, int $size, bool $vertical = false, bool $mirrored = false) use (&$items, &$seats, &$tables, $fits, $group, $faceToFace): void {
            if ($seats < 1 || $tables < 1) {
                return;
            }

            $bundle = [$this->rectangle('table', $x + ($vertical && ! $mirrored ? 0.56 : 0), $y + ($group || $faceToFace ? 0.54 : 0),
                $vertical ? 0.62 : 1.35, $vertical ? 1.35 : 0.64)];
            $chairCount = min($seats, $size);
            for ($index = 0; $index < $chairCount; $index++) {
                $position = $index % 2 * 0.67 + 0.08;
                $chairX = $vertical ? $x + ($mirrored ? 0.74 : 0) : $x + $position;
                $chairX = $faceToFace && ! $vertical ? $x + 0.45 : $chairX;
                $chairY = $vertical ? $y + $position : ($faceToFace ? $y + ($index % 2 === 0 ? 0 : 1.23) : $y + ($group ? ($index < 2 ? 0 : 1.31) : 0.78));
                $bundle[] = $this->rectangle('chair', $chairX, $chairY, 0.45, 0.45);
            }
            if ($fits($bundle)) {
                array_push($items, ...$bundle);
                $seats -= $chairCount;
                $tables--;
            }
        };

        if ($arrangement === 'U-Shape') {
            foreach ($this->positions(0.5, $width - 1.6, 1.65) as $x) {
                $placeBundle($x, $startY, 2);
            }
            foreach ($this->positions($startY + 1.3, $depth - 1.55, 1.35) as $y) {
                $placeBundle(0.45, $y, 2, true);
                $placeBundle($width - 1.65, $y, 2, true, true);
            }
        } elseif ($arrangement === 'Theater') {
            $columns = $this->positions(0.45, $width - 0.7, 0.65);
            foreach ($this->positions($startY, $depth - 0.7, 0.85) as $y) {
                foreach ($columns as $x) {
                    $chair = $this->rectangle('chair', $x, $y, 0.45, 0.45);
                    if ($seats > 0 && $fits([$chair])) {
                        $items[] = $chair;
                        $seats--;
                    }
                }
            }
        } elseif ($arrangement === 'Semi Circle') {
            $centerX = $width / 2;
            $centerY = $startY + 0.9;
            $maxRadius = min($width / 2 - 0.5, $depth - $centerY - 0.5);
            for ($radius = 1.75; $radius <= $maxRadius && $seats > 0; $radius += 0.75) {
                $count = max(6, (int) floor(M_PI * $radius / 0.75));
                for ($index = 0; $index < $count && $seats > 0; $index++) {
                    $angle = M_PI * ($index + 0.5) / $count;
                    $chair = $this->rectangle(
                        'chair',
                        $centerX + $radius * cos($angle) - 0.225,
                        $centerY + $radius * sin($angle) - 0.225,
                        0.45,
                        0.45,
                    );
                    if ($fits([$chair])) {
                        $items[] = $chair;
                        $seats--;
                    }
                }
            }
        } else {
            $columns = $group
                ? [
                    ...$this->positions(0.45, $width / 2 - 1.8, 1.95),
                    ...$this->positions($width / 2 + 0.75, $width - 1.55, 1.7),
                ]
                : $this->positions(0.45, $width - 1.5, 1.65);
            $rows = $group
                ? $this->positions($startY, $depth - 2.5, 2.1)
                : $this->positions($startY, $depth - 0.85, 1.55);
            foreach ($rows as $y) {
                foreach ($columns as $x) {
                    $placeBundle($x, $y, 2);
                }
            }
        }

        if ($seats > 0) {
            return $invalid("This arrangement could not place {$seats} requested seats while keeping access clear.");
        }

        while ($tables > 0) {
            if (! $place('table', 1.35, 0.65, true)) {
                return $invalid('There is insufficient clear space for all requested tables.');
            }
            $tables--;
        }

        return $this->result($plan, $items, $layout);
    }

    public function overlaps(array $first, array $second): bool
    {
        $tolerance = 0.00001;

        return $first['x'] < $second['x'] + $second['width'] - $tolerance
            && $first['x'] + $first['width'] > $second['x'] + $tolerance
            && $first['y'] < $second['y'] + $second['depth'] - $tolerance
            && $first['y'] + $first['depth'] > $second['y'] + $tolerance;
    }

    private function positions(float $start, float $end, float $step): array
    {
        $positions = [];
        for ($value = $start; $value <= $end; $value += $step) {
            $positions[] = round($value, 2);
        }

        return $positions;
    }

    private function rectangle(string $kind, float $x, float $y, float $width, float $depth): array
    {
        return compact('kind', 'x', 'y', 'width', 'depth');
    }

    private function quantity(array $input, string $key, int $default): int
    {
        return array_key_exists($key, $input) && $input[$key] !== null && $input[$key] !== ''
            ? (int) $input[$key]
            : $default;
    }

    private function result(array $plan, array $items, ?array $layout, ?string $error = null): array
    {
        return compact('plan', 'items', 'layout', 'error');
    }
}
