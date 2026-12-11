<div class="card border-danger-subtle">
    <div class="card-body">
        <h2 class="h6 mb-3">Vlastnictví a životní cyklus</h2>

        <p class="small mb-2">Vlastník: <strong>{{ $virtualQueue->user->name }}</strong> ({{ $virtualQueue->user->email }})</p>

        <form wire:submit="transferOwnership" class="row g-2 align-items-start mb-4">
            <div class="col-12 col-md-6">
                <input type="email" class="form-control form-control-sm @error('ownerEmail') is-invalid @enderror"
                    wire:model="ownerEmail" placeholder="E-mail nového vlastníka" aria-label="E-mail nového vlastníka">
                @error('ownerEmail') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>
            <div class="col-auto">
                <x-reason-button method="transferOwnership" class="btn-sm btn-outline-secondary"
                    title="Převést vlastnictví?" text="Současný vlastník ztratí svá vlastnická oprávnění k frontě."
                    :reasons="\App\Support\Reasons::ACCESS" confirm="Převést">Převést vlastnictví</x-reason-button>
            </div>
        </form>

        <div class="d-flex flex-wrap gap-2 align-items-center">
            @if ($virtualQueue->isArchived())
                <button type="button" class="btn btn-sm btn-outline-success" wire:click="restore" wire:loading.attr="disabled">
                    Obnovit z archivu
                </button>
            @elseif (! $isServing)
                <x-reason-button method="archive" :args="[$hasActiveSession]" class="btn-sm btn-outline-danger"
                    title="Archivovat frontu?"
                    :text="$hasActiveSession ? 'Probíhající běh se uzavře a čekající lístky se zruší. Historie zůstane.' : 'Historie fronty zůstane.'"
                    :reasons="\App\Support\Reasons::REMOVE_QUEUE" confirm="Archivovat">Archivovat frontu</x-reason-button>
            @endif

            @unless ($hasHistory)
                <x-reason-button method="destroy" class="btn-sm btn-danger" title="Trvale odstranit frontu?"
                    text="Fronta, její obslužná místa a přístupy budou nevratně smazány."
                    :reasons="\App\Support\Reasons::REMOVE_QUEUE" confirm="Odstranit">
                    Trvale odstranit
                </x-reason-button>
            @endunless
        </div>
    </div>
</div>
