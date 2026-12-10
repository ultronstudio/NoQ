@extends('layouts.app')

@section('title', $virtualQueue->name.' – Obslužná místa')

@section('content')
    <div class="container py-4">
        <x-queue-header :virtual-queue="$virtualQueue" />

        <livewire:queue.service-points :virtual-queue="$virtualQueue" />
    </div>
@endsection
