@extends('layouts.app')

@section('title', 'Sesi Anda berakhir — SALUANG')

@section('content')
    @include('errors.content', [
        'title' => 'Sesi Anda berakhir',
        'message' => 'Muat ulang halaman dan masuk kembali jika diminta.',
    ])
@endsection
