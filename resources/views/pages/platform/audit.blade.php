@extends('layouts.app')

@section('title', 'Záznamy platformy')

@section('content')
    <div class="container py-4">
        <h1 class="h2 mb-3">Platforma NoQ</h1>
        <x-platform-tabs />
        <livewire:platform.audit-trail />
    </div>
@endsection
