@extends('layouts.app')

@section('title', $virtualQueue->name)

@section('content')
    <div class="container py-4">
        <x-queue-header :virtual-queue="$virtualQueue" />

        <livewire:queue.show :virtual-queue="$virtualQueue" />

        @can('update', $virtualQueue)
            @unless ($virtualQueue->isArchived())
                @php $publicUrl = route('queue.public', $virtualQueue); @endphp

                <div class="card mt-4" x-data="{ copied: false }">
                    <div class="card-body">
                        <h2 class="h6 mb-3">Veřejný vstup do fronty</h2>

                        <div class="d-flex flex-wrap align-items-center gap-4">
                            <canvas x-ref="qr" role="img" aria-label="QR kód veřejného vstupu do fronty"
                                x-init="QRCode.toCanvas($refs.qr, @js($publicUrl), { width: 160, margin: 1 })"></canvas>

                            <div class="flex-grow-1 public-link">
                                <div class="input-group input-group-sm">
                                    <input type="text" class="form-control" readonly value="{{ $publicUrl }}" x-ref="link"
                                        aria-label="Veřejný odkaz">

                                    <button type="button" class="btn btn-outline-secondary"
                                        x-on:click="navigator.clipboard.writeText($refs.link.value); copied = true; setTimeout(() => copied = false, 1500)">
                                        <span x-show="!copied">Kopírovat</span>
                                        <span x-show="copied" x-cloak>Zkopírováno</span>
                                    </button>
                                </div>

                                <div class="d-flex gap-3 mt-2 small">
                                    <a href="{{ $publicUrl }}" target="_blank" rel="noopener">Otevřít veřejnou stránku</a>
                                    <button type="button" class="btn btn-link btn-sm p-0"
                                        x-on:click="const a = document.createElement('a'); a.href = $refs.qr.toDataURL('image/png'); a.download = @js('noq-qr-'.$virtualQueue->public_id.'.png'); a.click()">
                                        Stáhnout QR kód (PNG)
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            @endunless
        @endcan
    </div>
@endsection
