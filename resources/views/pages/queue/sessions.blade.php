@extends('layouts.app')

@section('title', $virtualQueue->name.' – Historie')

@section('content')
    <div class="container py-4">
        <x-queue-header :virtual-queue="$virtualQueue" />

        <livewire:queue.session-history :virtual-queue="$virtualQueue" />
    </div>
@endsection
