@extends('layouts.app')

@section('title', 'Nastavení organizace')

@section('content')
    <div class="container py-4">
        <h1 class="h2 mb-4">Nastavení organizace</h1>
        <livewire:organization.settings />
    </div>
@endsection
