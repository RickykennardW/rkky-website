<?php

namespace Tests\Unit;

use App\Models\Room;
use App\Services\RoomGeometry;
use App\Services\SmartRoomPlanner;
use Tests\TestCase;

class PlannerEstimateTest extends TestCase
{
    public function test_workshop_estimate_includes_registration_and_half_the_committee(): void
    {
        $plan = (new SmartRoomPlanner)->estimate([
            ...SmartRoomPlanner::DEFAULTS,
            'eventType' => 'Workshop', 'participants' => 23, 'committee' => 5, 'registrationDesk' => true,
        ]);

        $this->assertSame('Group / Cluster', $plan['arrangement']);
        $this->assertSame(26, $plan['chairs']);
        $this->assertSame(14, $plan['tables']);
        $this->assertSame(2, $plan['cables']);
    }

    public function test_named_rooms_use_distinct_photos_and_only_flexible_rooms_support_layouts(): void
    {
        $rooms = [
            'Classroom A101' => ['classroom.png', true],
            'Classroom A102' => ['classroom-fixed.jpg', false],
            'Workshop Room B201' => ['workshop.jpg', true],
            'Seminar Room B202' => ['seminar-room.jpg', true],
            'Theater Room' => ['seminar.png', false],
            'Main Auditorium' => ['auditorium.jpg', false],
            'Computer Lab C301' => ['computer-lab.jpg', false],
            'Multimedia Lab C302' => ['multimedia-lab.jpg', false],
            'Creative Studio' => ['creative-studio.jpg', true],
            'Multipurpose Hall' => ['hall.png', true],
        ];
        $images = [];

        foreach ($rooms as $name => [$image, $flexible]) {
            $room = new Room;
            $room->setRawAttributes(['name' => $name, 'layout' => json_encode(['flexible' => $flexible], JSON_THROW_ON_ERROR)]);
            $images[] = $room->photoPath();

            $this->assertSame('images/rooms/'.$image, $room->photoPath());
            $assetPath = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'public'.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $room->photoPath());
            $this->assertFileExists($assetPath);
            $this->assertSame($flexible, $room->supportsFlexibleLayout());
        }

        $this->assertCount(count($rooms), array_unique($images));
    }

    public function test_workshop_layout_uses_all_fifteen_tables_and_thirty_chairs(): void
    {
        $room = new Room;
        $room->setRawAttributes([
            'name' => 'Classroom A101', 'capacity' => 30, 'chairs' => 30,
            'tables_count' => 15,
            'layout' => json_encode([
                'type' => 'Classroom', 'flexible' => true,
                'chairs_movable' => true, 'tables_movable' => true,
            ], JSON_THROW_ON_ERROR),
        ]);
        $planner = new SmartRoomPlanner;
        $input = [...SmartRoomPlanner::DEFAULTS, 'eventType' => 'Workshop', 'participants' => 30, 'committee' => 0];
        $plan = $planner->estimateForRoom($room, $input);
        $result = $planner->generate($room, $plan);
        $counts = array_count_values(array_column($result['items'], 'kind'));

        $this->assertSame(30, $plan['chairs']);
        $this->assertSame(15, $plan['tables']);
        $this->assertNull($result['error']);
        $this->assertSame(12.0, $result['layout']['width']);
        $this->assertSame(10.0, $result['layout']['depth']);
        $this->assertSame(30, $counts['chair'] ?? 0);
        $this->assertSame(15, $counts['table'] ?? 0);
        $this->assertSame(3, count(SmartRoomPlanner::SUGGESTIONS['Workshop']));
        $this->assertSame(3, count(SmartRoomPlanner::SUGGESTIONS['Seminar']));
    }

    public function test_every_workshop_and_seminar_suggestion_generates_a_usable_layout(): void
    {
        $room = new Room;
        $room->setRawAttributes([
            'name' => 'Classroom A101', 'capacity' => 30, 'chairs' => 30,
            'tables_count' => 15, 'layout' => json_encode(RoomGeometry::DEFAULT, JSON_THROW_ON_ERROR),
        ]);
        $planner = new SmartRoomPlanner;

        foreach (SmartRoomPlanner::SUGGESTIONS as $eventType => $suggestions) {
            foreach ($suggestions as $suggestion) {
                $plan = $planner->estimateForRoom($room, [
                    ...SmartRoomPlanner::DEFAULTS,
                    'eventType' => $eventType, 'participants' => 30, 'committee' => 0,
                    'arrangement' => $suggestion['arrangement'],
                ]);
                $result = $planner->generate($room, $plan);

                $this->assertNull($result['error'], $suggestion['label'].': '.$result['error']);
                $this->assertSame(30, count(array_filter($result['items'], fn (array $item) => $item['kind'] === 'chair')), $suggestion['label']);
                if ($plan['tables'] > 0) {
                    $this->assertSame($plan['tables'], count(array_filter($result['items'], fn (array $item) => $item['kind'] === 'table')), $suggestion['label']);
                }
            }
        }
    }
}
