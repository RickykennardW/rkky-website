<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Room extends Model
{
    use HttpReadModel;

    public const FACILITIES = ['Projector', 'Air conditioning', 'Whiteboard', 'Audio system', 'Wi-Fi', 'Accessible entry'];

    private const PRESENTATION = [
        'classroom a101' => ['image' => 'classroom.png', 'type' => 'Classroom'],
        'classroom a102' => ['image' => 'classroom-fixed.jpg', 'type' => 'Fixed lecture classroom'],
        'workshop room b201' => ['image' => 'workshop.jpg', 'type' => 'Workshop room'],
        'seminar room b202' => ['image' => 'seminar-room.jpg', 'type' => 'Seminar room'],
        'theater room' => ['image' => 'seminar.png', 'type' => 'Lecture theater'],
        'main auditorium' => ['image' => 'auditorium.jpg', 'type' => 'Auditorium'],
        'computer lab c301' => ['image' => 'computer-lab.jpg', 'type' => 'Computer lab'],
        'multimedia lab c302' => ['image' => 'multimedia-lab.jpg', 'type' => 'Multimedia lab'],
        'creative studio' => ['image' => 'creative-studio.jpg', 'type' => 'Creative studio'],
        'multipurpose hall' => ['image' => 'hall.png', 'type' => 'Multipurpose hall'],
    ];

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['layout' => 'array', 'active' => 'boolean'];
    }

    public function facilities(): HasMany
    {
        return $this->hasMany(RoomFacility::class)->orderBy('facility');
    }

    public function photoPath(): ?string
    {
        $image = $this->presentation()['image'] ?? match ($this->photo) {
            'seminar' => 'seminar.png',
            'classroom' => 'classroom.png',
            'hall' => 'hall.png',
            default => null,
        };

        return $image ? 'images/rooms/'.$image : null;
    }

    public function layoutLabel(): string
    {
        return $this->presentation()['type'] ?? $this->layout['type'] ?? 'Ruang kampus';
    }

    public function supportsFlexibleLayout(): bool
    {
        return ($this->layout['flexible'] ?? false) === true;
    }

    private function presentation(): array
    {
        return self::PRESENTATION[mb_strtolower(trim((string) $this->name))] ?? [];
    }
}
