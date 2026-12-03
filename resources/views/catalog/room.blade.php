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
<div class="grid min-w-0 gap-4 xl:grid-cols-[minmax(0,1fr)_minmax(0,0.8fr)]">
    <section class="panel overflow-hidden">
        @if($room->thumbnail())
            <div class="relative aspect-[2.1] bg-raised"><img src="{{ asset('images/rooms/'.$room->thumbnail().'.svg') }}" alt="Foto ilustrasi {{ $room->name }}" class="absolute inset-0 size-full object-cover"></div>
        @endif
        <div class="grid gap-4 p-5">
            <div class="flex flex-wrap items-center justify-between gap-2"><h2 class="section-title">Fasilitas ruangan</h2><x-status :status="$room->active ? 'check schedule' : 'unavailable'" /></div>
            <p class="muted">{{ $room->description }}</p>
            <p class="muted">{{ $room->layout['type'] ?? 'Ruangan' }}  |  {{ !empty($room->layout['flexible']) ? 'Layout fleksibel' : 'Layout tetap' }}</p>
            <div class="flex flex-wrap gap-2">
                <span class="chip"><x-icon name="users" class="size-3.5" />{{ $room->capacity }} orang</span>
            </div>
            <div class="flex flex-wrap gap-2">@foreach($room->facilities as $entry)<span class="chip">{{ __('campusspace.facilities.'.$entry->facility) }}</span>@endforeach</div>
            <details>
                <summary class="w-fit py-1.5 text-sm text-accent">Lihat detail penataan</summary>
                <p class="muted mt-2">{{ $room->chairs }} kursi · {{ $room->tables_count }} meja</p>
                <p class="muted">{{ !empty($room->layout['chairs_movable']) ? 'Kursi dapat dipindah' : 'Kursi tetap' }}  |  {{ !empty($room->layout['tables_movable']) ? 'Meja dapat dipindah' : 'Meja tetap' }}</p>

            </details>
        </div>
    </section>
    @if(!empty($room->layout['flexible']))
        <section class="panel grid gap-4 p-5 xl:col-span-2" aria-label="Smart Layout Assistant">
            <div><h2 class="section-title">Smart Layout Assistant</h2><p class="muted">Saran denah berbasis template untuk ruangan fleksibel.</p></div>
            <form method="get" action="{{ route('rooms.show', $room) }}" class="flex flex-wrap items-end gap-3">
                <label class="label">Kategori
                    <select class="input" name="layout"><option value="workshop" @selected(($filter['layout'] ?? 'workshop') === 'workshop')>Workshop</option><option value="seminar" @selected(($filter['layout'] ?? '') === 'seminar')>Seminar</option></select>
                </label>
                <button class="button button-secondary" type="submit">Lihat saran denah</button>
            </form>
            @php
                $suggestions = ($filter['layout'] ?? 'workshop') === 'seminar'
                    ? ['Center Speaker', 'Semi Circle', 'Front Seminar']
                    : ['Cluster Group', 'Face-to-Face Rows', 'U-Shape Workshop'];
            @endphp
            <div class="grid gap-3 sm:grid-cols-3">
                @foreach($suggestions as $index => $suggestion)
                    <article class="rounded-lg border border-line bg-canvas p-4">
                        <svg viewBox="0 0 180 100" class="mb-3 w-full rounded bg-raised" role="img" aria-label="Sketsa {{ $suggestion }}">
                            <rect x="70" y="5" width="40" height="10" rx="3" fill="#69b9d7" />
                            @foreach(range(0, 7) as $seat)
                                @php
                                    $x = $index === 0 ? 30 + ($seat % 4) * 40 : ($index === 1 ? 28 + ($seat % 4) * 40 : ($seat < 4 ? 30 : 140));
                                    $y = $index === 0 ? 35 + intdiv($seat, 4) * 35 : ($index === 1 ? 40 + intdiv($seat, 4) * 30 : 25 + ($seat % 4) * 20);
                                @endphp
                                <rect x="{{ $x }}" y="{{ $y }}" width="13" height="13" rx="3" fill="#95a8c3" />
                            @endforeach
                        </svg>
                        <h3 class="font-semibold">{{ $suggestion }}</h3>
                    </article>
                @endforeach
            </div>
        </section>
    @endif
    <section class="panel grid content-start gap-4 p-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="section-title flex items-center gap-2"><x-icon name="calendar-days" class="text-accent" /> Kalender ruangan</h2>
            <div class="flex gap-2">
                <a href="{{ route('rooms.show', [$room, ...$filter, 'week' => $week->subWeek()->format('Y-m-d')]) }}" aria-label="Minggu sebelumnya" class="button button-ghost px-2"><x-icon name="chevron-left" class="size-4" /></a>
                <a href="{{ route('rooms.show', [$room, ...$filter, 'week' => $week->addWeek()->format('Y-m-d')]) }}" aria-label="Minggu berikutnya" class="button button-ghost px-2"><x-icon name="chevron-right" class="size-4" /></a>
            </div>
        </div>
        <p class="text-xs text-muted">Jadwal yang sudah disetujui · WIB</p>
        <ul class="grid gap-2">
            @foreach($calendar as $day)
                <li class="grid gap-1 rounded-lg border border-line bg-[#0e141c] px-3 py-2 text-xs sm:grid-cols-[100px_1fr]">
                    <strong class="font-medium">{{ $day['date']->locale('id')->translatedFormat('D, d M') }}</strong>
                    <span class="text-muted">{{ !$room->active ? 'Tidak tersedia' : ($day['occupied'] ? implode(', ', $day['occupied']) : 'Belum ada peminjaman') }}</span>
                </li>
            @endforeach
        </ul>
    </section>
</div>
@endsection
