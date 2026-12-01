@extends('layouts.base')
@section('title', 'CampusSpace')
@section('body')
<div class="mx-auto grid min-h-dvh max-w-6xl content-start gap-12 px-5 py-6 sm:px-8 sm:py-8">
    <header class="flex flex-wrap items-center justify-between gap-4">
        <x-brand />
        <nav class="flex flex-wrap gap-3" aria-label="Akun">
            @auth
                <a class="button button-primary" href="{{ route(auth()->user()->isAdmin() ? 'admin.dashboard' : 'dashboard') }}">Dashboard</a>
            @else
                <a class="button button-ghost" href="{{ route('login') }}">Login</a>
                <a class="button button-secondary" href="{{ route('register') }}">Register</a>
            @endauth
        </nav>
    </header>
    <main class="grid gap-10">
        <section class="panel grid gap-5 p-6 sm:p-10">
            <p class="text-sm font-medium text-accent">Layanan fasilitas kampus</p>
            <h1 class="max-w-3xl text-3xl font-semibold tracking-tight sm:text-5xl">Rencanakan kegiatanmu bersama CampusSpace.</h1>
            <p class="max-w-2xl text-base leading-relaxed text-muted">Cari ruangan, pinjam peralatan, dan kelola jadwal kegiatan kampus dalam satu tempat. Ajukan peminjaman dan pantau status persetujuannya.</p>
            <a class="button button-primary justify-self-start" href="{{ route(auth()->check() ? (auth()->user()->isAdmin() ? 'admin.dashboard' : 'dashboard') : 'login') }}">Get Started <x-icon name="arrow-right" /></a>
        </section>
        <section class="grid gap-4 sm:grid-cols-2" aria-label="Fitur CampusSpace">
            @foreach([
                ['rooms.index','Peminjaman Ruangan','Temukan ruangan dan fasilitas yang sesuai kebutuhan kegiatan.'],
                ['equipment.index','Peminjaman Peralatan','Pilih peralatan dan ajukan peminjaman sesuai jadwal.'],
                ['scheduling.index','Smart Scheduling','Periksa ketersediaan dan temukan alternatif jadwal.'],
                ['planner.show','Smart Room Planner','Rencanakan susunan ruangan berdasarkan peserta dan kegiatan.'],
                ['monitoring.index','Live Room Monitoring','Lihat penggunaan ruangan dan jadwal berikutnya.'],
            ] as [$route,$title,$description])
                <a class="panel grid gap-2 p-5 hover:border-brand/50 focus-visible:outline-2 focus-visible:outline-brand" href="{{ route(auth()->check() ? $route : 'login') }}">
                    <h2 class="section-title">{{ $title }}</h2><p class="muted">{{ $description }}</p>
                </a>
            @endforeach
        </section>
    </main>
    <footer class="border-t border-line py-5 text-sm text-muted">CampusSpace · Ruang untuk kegiatan kampusmu.</footer>
</div>
@endsection
