@extends('layouts.app')

@section('title', 'Silakan masuk kembali — SALUANG')

@section('content')
    @include('errors.content', [
        'title' => 'Silakan masuk kembali',
        'message' => 'Sesi Anda mungkin telah berakhir. Masuk kembali untuk melanjutkan.',
    ])
@endsection
