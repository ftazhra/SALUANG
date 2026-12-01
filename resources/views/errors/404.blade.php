@extends('layouts.app')

@section('title', 'Halaman tidak ditemukan — SALUANG')

@section('content')
    @include('errors.content', [
        'title' => 'Halaman tidak ditemukan',
        'message' => 'Periksa kembali tautan yang dibuka atau kembali ke beranda.',
    ])
@endsection
