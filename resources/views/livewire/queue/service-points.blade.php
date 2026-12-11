<div wire:poll.10s.visible>
    @if ($virtualQueue->isArchived())
        <div class="alert alert-secondary">Fronta je archivovaná.</div>
    @endif

    <fieldset @disabled($virtualQueue->isArchived())>
        <div class="row g-3">
            @forelse ($points as $point)
                @php
                    $current = $point->entries->first(fn ($entry) => $entry->session->status !== \App\Enums\QueueSessionStatus::Closed);
                    $deletable = ! $current && ! $point->entries_exists && ! $point->status_changes_exists;
                    $editable = ! $virtualQueue->isArchived();
                                @endphp

                <div class="col-lg-6" wire:key="point-{{ $point->id }}">
                    <div class="card h-100">
                        <div class="card-body">
                            @if ($editingId === $point->id)
                                <form wire:submit="save" class="mb-3">
                                    <label for="editName" class="form-label small mb-1">Název</label>
                                    <input type="text" id="editName" maxlength="80" class="form-control form-control-sm mb-2 @error('editName') is-invalid @enderror" wire:model="editName">
                                    @error('editName') <div class="text-danger small mb-2">{{ $message }}</div> @enderror

                                    <label for="editLocation" class="form-label small mb-1">Umístění</label>
                                    <input type="text" id="editLocation" maxlength="120" class="form-control form-control-sm mb-2" wire:model="editLocation">

                                    <button type="submit" class="btn btn-sm btn-primary">Uložit</button>
                                    <button type="button" class="btn btn-sm btn-outline-secondary" wire:click="cancelEdit">Zrušit</button>
                                </form>
                            @else
                                <div class="d-flex justify-content-between gap-2">
                                    <div class="text-break">
                                        <h2 class="h6 mb-0">{{ $point->name }}</h2>
                                        @if ($point->location)
                                            <div class="small text-body-secondary">{{ $point->location }}</div>
                                        @endif
                                    </div>
                                    <div>
                                        @if (! $point->is_active)
                                            <span class="badge text-bg-secondary">Neaktivní</span>
                                        @elseif (! $current && $point->roleAssignments->every(fn ($assignment) => ! $assignment->user->isActive()))
                                            <span class="badge text-bg-danger">Bez pracovníka</span>
                                        @elseif ($current)
                                            <span class="badge text-bg-warning">Obsazené {{ $current->label() }}</span>
                                        @else
                                            <span class="badge text-bg-success">Volné</span>
                                        @endif
                                    </div>
                                </div>

                                @if ($editable)
                                    <div class="d-flex flex-wrap gap-1 my-3">
                                        @unless ($loop->first)
                                            <button type="button" class="btn btn-sm btn-outline-secondary" wire:click="move({{ $point->id }}, -1)"
                                                aria-label="Posunout výš: {{ $point->name }}"><i class="fa-solid fa-arrow-up" aria-hidden="true"></i></button>
                                        @endunless
                                        @unless ($loop->last)
                                            <button type="button" class="btn btn-sm btn-outline-secondary" wire:click="move({{ $point->id }}, 1)"
                                                aria-label="Posunout níž: {{ $point->name }}"><i class="fa-solid fa-arrow-down" aria-hidden="true"></i></button>
                                        @endunless
                                        <button type="button" class="btn btn-sm btn-outline-secondary" wire:click="edit({{ $point->id }})"><i class="fa-solid fa-pen me-1" aria-hidden="true"></i>Upravit</button>
                                        @if (! $point->is_active)
                                            <button type="button" class="btn btn-sm btn-outline-success" wire:click="activate({{ $point->id }})">
                                                <i class="fa-solid fa-power-off me-1" aria-hidden="true"></i>Aktivovat
                                            </button>
                                        @elseif (! $current)
                                            <x-reason-button method="deactivate" :args="[$point->id]" class="btn-sm btn-outline-secondary"
                                                title="Deaktivovat obslužné místo?" :reasons="\App\Support\Reasons::PAUSE_SERVICE_POINT" confirm="Deaktivovat">
                                                <i class="fa-solid fa-power-off me-1" aria-hidden="true"></i>Deaktivovat
                                            </x-reason-button>
                                        @endif
                                        @unless ($current)
                                            <x-reason-button method="archive" :args="[$point->id]" class="btn-sm btn-outline-danger"
                                                title="Archivovat obslužné místo?" text="Historie místa zůstane zachovaná." :reasons="\App\Support\Reasons::REMOVE_SERVICE_POINT"
                                                confirm="Archivovat"><i class="fa-solid fa-box-archive me-1" aria-hidden="true"></i>Archivovat</x-reason-button>
                                        @endunless
                                        @if ($deletable)
                                            <x-reason-button method="delete" :args="[$point->id]" class="btn-sm btn-outline-danger"
                                                title="Odstranit obslužné místo?" :reasons="\App\Support\Reasons::REMOVE_SERVICE_POINT"
                                                confirm="Odstranit"><i class="fa-solid fa-trash me-1" aria-hidden="true"></i>Odstranit</x-reason-button>
                                        @endif
                                    </div>
                                @endif
                            @endif

                            <h3 class="small fw-semibold mb-1">Pracovníci</h3>
                            <ul class="list-unstyled mb-2">
                                @forelse ($point->roleAssignments as $assignment)
                                    <li class="d-flex justify-content-between align-items-center gap-2 mb-1" wire:key="worker-{{ $assignment->id }}">
                                        <span class="small text-break">{{ $assignment->user->name }} ({{ $assignment->user->email }})</span>
                                        @if ($editable)
                                        <x-reason-button method="removeWorker" :args="[$assignment->id]" class="btn-sm btn-link text-danger p-0"
                                            title="Odebrat pracovníka?" :reasons="\App\Support\Reasons::ACCESS" confirm="Odebrat">Odebrat</x-reason-button>
                                        @endif
                                    </li>
                                @empty
                                    <li class="small text-body-secondary">Nikdo není přidělen.</li>
                                @endforelse
                            </ul>

                            @if ($editable)
                            <form wire:submit="addWorker({{ $point->id }})" class="input-group input-group-sm">
                                <input type="email" class="form-control" placeholder="E-mail pracovníka"
                                    aria-label="E-mail pracovníka pro {{ $point->name }}" wire:model="workerEmails.{{ $point->id }}">
                                <button type="submit" class="btn btn-outline-primary">Přidělit</button>
                            </form>
                            @endif
                            @error('workerEmails.'.$point->id) <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                        </div>
                    </div>
                </div>
            @empty
                <div class="col-12"><p class="text-body-secondary mb-0">Zatím žádná obslužná místa.</p></div>
            @endforelse
        </div>

        @unless ($virtualQueue->isArchived())
        <div class="card mt-4">
            <div class="card-body">
                <h2 class="h6 mb-3">Nové obslužné místo</h2>
                <form wire:submit="add" class="row g-2 align-items-start">
                    <div class="col-md">
                        <input type="text" maxlength="80" class="form-control form-control-sm @error('name') is-invalid @enderror" wire:model="name" placeholder="Název (např. Přepážka 3)" aria-label="Název">
                        @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    </div>
                    <div class="col-md">
                        <input type="text" maxlength="120" class="form-control form-control-sm" wire:model="location" placeholder="Umístění (nepovinné)" aria-label="Umístění">
                    </div>
                    <div class="col-auto">
                        <button type="submit" class="btn btn-sm btn-primary" wire:loading.attr="disabled" wire:target="add">Přidat místo</button>
                    </div>
                </form>
            </div>
        </div>
        @endunless

        @if ($archivedPoints->isNotEmpty())
            <div class="card mt-4">
                <div class="card-body">
                    <h2 class="h6 mb-2">Archivovaná místa</h2>
                    @foreach ($archivedPoints as $point)
                        <div class="d-flex justify-content-between align-items-center gap-2 py-1" wire:key="archived-{{ $point->id }}">
                            <span class="text-break">{{ $point->name }}</span>
                            @unless ($virtualQueue->isArchived())
                                <button type="button" class="btn btn-sm btn-outline-secondary" wire:click="restore({{ $point->id }})">Obnovit</button>
                            @endunless
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    </fieldset>
</div>
