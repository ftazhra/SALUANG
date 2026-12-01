@extends('layouts.app')

@section('title', 'Permintaan belum dapat diproses — SALUANG')

@section('content')
    @include('errors.content', [
        'title' => 'Permintaan belum dapat diproses',
        'message' => 'Periksa kembali informasi yang dimasukkan, lalu coba lagi.',
    ])
@endsection
