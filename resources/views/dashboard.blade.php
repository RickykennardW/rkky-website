@extends('layouts.shell')
@section('title', 'Beranda')

@section('content')
<section class="panel flex min-w-0 flex-col gap-5 border-brand/20 bg-linear-to-br from-brand/10 to-panel p-5 sm:flex-row sm:items-center sm:justify-between sm:p-6" aria-labelledby="dashboard-welcome">
    <div class="grid min-w-0 gap-2">
        <h1 id="dashboard-welcome" class="page-title break-words">
            @if($user)Halo, {{ Str::of($user->profile->full_name)->trim()->before(' ') }}!@else Cari ruangan untuk kegiatanmu @endif
        </h1>
        <p class="muted">Cari ruangan dan peralatan kampus untuk kegiatanmu.</p>
    </div>
</section>
@if($user)
    <section class="grid gap-4 sm:grid-cols-2" aria-label="Mulai peminjaman">
        <a class="panel grid gap-3 p-5 hover:border-brand/50" href="{{ route('rooms.index') }}">
            <x-icon name="building-2" class="size-7 text-accent" /><h2 class="section-title">Pinjam Ruangan</h2>
            <p class="muted">Lihat katalog, pilih jadwal, lalu ajukan peminjaman.</p>
            <span class="text-sm font-semibold text-accent">Cari Ruangan</span>
        </a>
        <a class="panel grid gap-3 p-5 hover:border-brand/50" href="{{ route('equipment.index') }}">
            <x-icon name="boxes" class="size-7 text-accent" /><h2 class="section-title">Pinjam Peralatan</h2>
            <p class="muted">Pilih peralatan mandiri dan tentukan waktu pengambilan.</p>
            <span class="text-sm font-semibold text-accent">Lihat Peralatan</span>
        </a>
    </section>
    <section class="panel grid gap-3 p-4" aria-labelledby="dashboard-active">
        <h2 id="dashboard-active" class="section-title">Peminjaman aktif dan mendatang</h2>
        @forelse($active as $booking)
            <a href="{{ route('bookings.show', $booking) }}" class="button button-ghost justify-start">
                {{ $booking->room?->name ?? 'Peminjaman peralatan' }} · {{ $booking->period_label }}
            </a>
        @empty
            <p class="muted">Belum ada peminjaman disetujui dengan jadwal yang masih berjalan atau mendatang.</p>
        @endforelse
        <a href="{{ route('notifications.index') }}" class="text-accent">Lihat notifikasi peminjaman</a>
    </section>
    <section class="grid min-w-0 gap-3" aria-labelledby="dashboard-bookings">
        <div class="flex min-w-0 flex-wrap items-baseline justify-between gap-x-5">
            <h2 id="dashboard-bookings" class="section-title">Peminjaman Saya</h2>
            <a class="inline-flex min-h-11 items-center gap-2 text-sm font-medium text-accent hover:underline" href="{{ route('bookings.index') }}">Lihat Semua Peminjaman <x-icon name="arrow-right" class="size-4" /></a>
        </div>
        @if($bookings->isEmpty())
            <div class="panel flex flex-wrap items-center justify-between gap-3 p-4 sm:p-5">
                <p class="muted">Kamu belum punya peminjaman.</p>
                <a class="button button-ghost" href="{{ route('rooms.index') }}">Cari Ruangan</a>
            </div>
        @else
            <ul class="panel divide-y divide-line">
                @foreach($bookings as $booking)
                    <li>
                        <a class="grid min-w-0 grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-2 rounded-lg p-4 hover:bg-raised sm:flex sm:gap-4 sm:px-5" href="{{ route('bookings.show', $booking) }}">
                            <span class="col-span-2 grid min-w-0 flex-1 gap-1">
                                <span class="break-words text-sm font-semibold">{{ $booking->room?->name ?? 'Peminjaman peralatan' }}</span>
                                <span class="text-xs leading-relaxed text-muted">{{ $booking->period_label }}</span>
                            </span>
                            <x-status :status="$booking->status" class="w-fit" />
                            <span class="inline-flex min-h-8 items-center gap-1.5 text-sm font-medium text-accent">Lihat detail <x-icon name="chevron-right" class="size-4" /></span>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
@endif
@endsection
