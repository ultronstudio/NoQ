@extends('layouts.app')

@section('title', $virtualQueue->name.' – Nastavení')

@section('content')
    <div class="container py-4">
        <x-queue-header :virtual-queue="$virtualQueue" />

        <livewire:queue.settings :virtual-queue="$virtualQueue" />

        @can('delete', $virtualQueue)
            <div class="mt-4">
                <livewire:queue.lifecycle :virtual-queue="$virtualQueue" />
            </div>
        @endcan
    </div>
@endsection
