@extends('layouts.app')

@section('title', 'Akses belum tersedia — SALUANG')

@section('content')
    @include('errors.content', [
        'title' => 'Akses belum tersedia',
        'message' => 'Maaf, akun Anda belum memiliki izin untuk mengakses fitur ini.',
    ])
@endsection
