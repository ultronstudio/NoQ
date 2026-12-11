@extends('layouts.app')

@section('title', 'Účty')

@section('content')
    <div class="container py-4">
        <h1 class="h2 mb-3">Platforma NoQ</h1>
        <x-platform-tabs />
        <livewire:users.index />
    </div>
@endsection
