@extends('layouts.app')

@section('title', 'Terjadi kendala — SALUANG')

@section('content')
    @include('errors.content', [
        'title' => 'Terjadi kendala',
        'message' => 'Layanan belum dapat memproses permintaan ini. Silakan coba kembali beberapa saat lagi.',
    ])
@endsection
