@extends('layouts.app')

@section('title', 'Tunggu sebentar — SALUANG')

@section('content')
    @include('errors.content', [
        'title' => 'Terlalu banyak percobaan',
        'message' => 'Silakan tunggu sebentar sebelum mencoba kembali.',
    ])
@endsection
