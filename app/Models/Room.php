<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Room extends Model
{
    use HttpReadModel;

    public const FACILITIES = ['Projector', 'Air conditioning', 'Whiteboard', 'Audio system', 'Wi-Fi', 'Accessible entry'];

    public function thumbnail(): string
    {
        return match (true) {
            str_starts_with($this->name, 'Classroom') => 'classroom',
            str_starts_with($this->name, 'Workshop') => 'workshop',
            str_starts_with($this->name, 'Seminar') => 'seminar',
            str_starts_with($this->name, 'Theater') => 'theater',
            str_starts_with($this->name, 'Main Auditorium') => 'auditorium',
            str_starts_with($this->name, 'Computer Lab') => 'computer-lab',
            str_starts_with($this->name, 'Multimedia Lab') => 'multimedia-lab',
            str_starts_with($this->name, 'Creative Studio') => 'studio',
            str_starts_with($this->name, 'Multipurpose Hall') => 'hall',
            default => $this->photo ?? 'seminar',
        };
    }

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
}
