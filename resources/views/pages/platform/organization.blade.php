@extends('layouts.app')

@section('title', $organization->name)

@section('content')
    <div class="container py-4">
        <x-platform-tabs />
        <livewire:platform.organization-detail :organization="$organization" />
    </div>
@endsection
