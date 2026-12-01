@extends('layouts.app')

@section('title', 'Layanan belum tersedia — SALUANG')

@section('content')
    @include('errors.content', [
        'title' => 'Layanan belum tersedia',
        'message' => 'Silakan coba kembali beberapa saat lagi.',
    ])
@endsection
