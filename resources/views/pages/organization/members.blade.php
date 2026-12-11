@extends('layouts.app')

@section('title', 'Uživatelé')

@section('content')
    <div class="container py-4">
        <h1 class="h2 mb-4">Uživatelé organizace</h1>
        <livewire:organization.members />
    </div>
@endsection
