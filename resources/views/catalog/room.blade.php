@extends('layouts.shell')
@section('title', 'Detail Ruangan')

@section('content')
@php
    $dates = Arr::only($filter, ['date', 'start', 'end_date', 'end']);
    $search = isset($filter['participants']) ? ['capacity' => $filter['participants'] + ($filter['committee'] ?? 0), 'committee' => $filter['committee'] ?? 0] : [];
@endphp
<x-breadcrumb :href="route('rooms.index', [...$dates, ...$search, 'facility' => $filter['required_facilities'] ?? [], 'quantities' => $filter['quantities'] ?? []])" label="Cari Ruangan" :current="$room->name" />
<x-heading :title="$room->name" :description="$room->location">
    @if($room->active)
        <a href="{{ route('bookings.create', ['room' => $room->id, ...Arr::except($filter, 'week')]) }}" class="button button-primary"><x-icon name="calendar-plus" class="size-4" /> Pilih ruangan</a>
    @endif
</x-heading>
<div class="grid min-w-0 items-start gap-4 lg:grid-cols-[minmax(0,1.15fr)_minmax(20rem,0.85fr)]">
    <div class="grid min-w-0 gap-4">
        <section class="panel overflow-hidden">
            @if($room->photoPath())
                <div class="relative aspect-[2.1] bg-raised"><img src="{{ asset($room->photoPath()) }}" alt="Foto {{ $room->name }}" class="absolute inset-0 size-full object-cover"></div>
            @endif
            <div class="grid gap-4 p-5">
                <div class="flex flex-wrap items-center justify-between gap-2"><h2 class="section-title">Tentang ruangan</h2><x-status :status="$room->active ? 'check schedule' : 'unavailable'" /></div>
                <p class="muted">{{ $room->description }}</p>
                <div class="flex flex-wrap gap-2">
                    <span class="chip"><x-icon name="users" class="size-3.5" />{{ $room->capacity }} orang</span>
                    <span class="chip">{{ $room->layoutLabel() }}</span>
                    <span class="chip">{{ $room->supportsFlexibleLayout() ? 'Layout fleksibel' : 'Layout tetap' }}</span>
                    <span class="chip">{{ $room->chairs }} kursi</span>
                    <span class="chip">{{ $room->tables_count }} meja</span>
                </div>
                @if($room->facilities->isNotEmpty())
                    <div class="grid gap-2">
                        <h3 class="text-sm font-semibold">Fasilitas</h3>
                        <div class="flex flex-wrap gap-2">@foreach($room->facilities as $entry)<span class="chip">{{ __('campusspace.facilities.'.$entry->facility) }}</span>@endforeach</div>
                    </div>
                @endif
            </div>
        </section>
        @if($room->supportsFlexibleLayout())
            <section class="panel grid gap-3 p-5">
                <div>
                    <h2 class="section-title">Smart Layout Assistant</h2>
                    <p class="muted mt-1">Pilih jenis kegiatan untuk melihat susunan yang sesuai dengan inventaris ruangan.</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    @foreach(['Workshop', 'Seminar'] as $eventType)
                        <a href="{{ route('planner.show', ['room' => $room->id, 'eventType' => $eventType, ...Arr::only($filter, ['participants', 'committee'])]) }}" class="button button-secondary">Atur {{ $eventType }}</a>
                    @endforeach
                </div>
            </section>
        @endif
    </div>
    <section class="panel grid content-start gap-4 p-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="section-title flex items-center gap-2"><x-icon name="calendar-days" class="text-accent" /> Kalender ruangan</h2>
            <div class="flex gap-2">
                <a href="{{ route('rooms.show', [$room, ...$filter, 'week' => $week->subWeek()->format('Y-m-d')]) }}" aria-label="Minggu sebelumnya" class="button button-ghost px-2"><x-icon name="chevron-left" class="size-4" /></a>
                <a href="{{ route('rooms.show', [$room, ...$filter, 'week' => $week->addWeek()->format('Y-m-d')]) }}" aria-label="Minggu berikutnya" class="button button-ghost px-2"><x-icon name="chevron-right" class="size-4" /></a>
            </div>
        </div>
        <p class="text-xs text-muted">Jadwal yang sudah disetujui · jeda 30 menit antar peminjaman · WIB</p>
        <ul class="grid gap-2">
            @foreach($calendar as $day)
                <li class="grid gap-1 rounded-lg border border-line bg-[#0e141c] px-3 py-2 text-xs sm:grid-cols-[100px_1fr]">
                    <strong class="font-medium">{{ $day['date']->locale('id')->translatedFormat('D, d M') }}</strong>
                    <span class="flex flex-wrap items-center gap-2 text-muted">
                        @if(!$room->active)
                            <span class="text-negative">Tidak tersedia</span>
                        @elseif($day['occupied'])
                            <span class="text-warning">Sudah dipesan</span>
                            <span>{{ implode(', ', $day['occupied']) }}</span>
                        @else
                            <span class="text-positive">Tersedia</span>
                            <span>Belum ada peminjaman</span>
                        @endif
                    </span>
                </li>
            @endforeach
        </ul>
    </section>
</div>
@endsection
