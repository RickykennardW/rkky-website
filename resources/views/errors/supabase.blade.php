@extends('layouts.base')
@section('title', 'Permintaan belum berhasil')
@section('body')
<main class="mx-auto grid min-h-dvh max-w-xl content-start gap-6 px-5 py-10">
    <x-brand />
    <h1 class="page-title">Permintaan belum berhasil</h1>
    <p role="alert">{{ $message }}</p>
    <a class="button button-secondary" href="{{ route('home') }}">Kembali ke beranda</a>
</main>
@endsection
