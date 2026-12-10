@extends('layouts.app')

@section('title', $virtualQueue->name.' – provozní běh')

@section('content')
    <div class="container py-4">
        <x-queue-header :virtual-queue="$virtualQueue" />

        <div class="card mb-4">
            <div class="card-body d-flex flex-wrap align-items-center gap-3">
                <x-queue-status :session="$session" />
                <span>Otevřeno {{ $virtualQueue->localTime($session->opened_at) }},
                    {{ $session->openedBy?->name ?? 'automaticky' }}</span>
                @if ($session->closed_at)
                    <span>Uzavřeno {{ $virtualQueue->localTime($session->closed_at) }},
                        {{ $session->closedBy?->name ?? 'automaticky' }}</span>
                @endif
            </div>
        </div>

        <livewire:queue.session-entries :session="$session" />
    </div>
@endsection
