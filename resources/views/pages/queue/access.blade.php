@extends('layouts.app')

@section('title', $virtualQueue->name.' – Přístupy')

@section('content')
    <div class="container py-4">
        <x-queue-header :virtual-queue="$virtualQueue" />

        <livewire:queue.team-access :virtual-queue="$virtualQueue" />
    </div>
@endsection
