<div wire:poll.10s.visible>
    @if ($organization === null)
        <div class="alert alert-info" role="status">
            Nemáte přístup k žádné aktivní organizaci. Požádejte o přidání správce, nebo je provoz vaší organizace pozastavený.
        </div>
    @endif

    <div class="card">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h2 class="h5 mb-0">
                    Přehled front
                </h2>

                @can('create', [\App\Models\VirtualQueue::class, $organization])
                    <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#createQueueModal">
                        Nová fronta
                    </button>
                @endcan
            </div>

            <div class="row g-2 mb-3">
                <div class="col-12 col-md">
                    <input type="search" class="form-control form-control-sm" placeholder="Hledat podle názvu"
                        aria-label="Hledat frontu podle názvu" wire:model.live.debounce.300ms="search">
                </div>
                <div class="col-auto">
                    <select class="form-select form-select-sm" wire:model.live="status" aria-label="Filtr podle stavu">
                        <option value="all">Všechny nearchivované</option>
                        <option value="running">S aktivním během</option>
                        <option value="idle">Bez aktivního běhu</option>
                        <option value="archived">Archivované</option>
                    </select>
                </div>
                <div class="col-auto d-flex align-items-center">
                    <div class="form-check mb-0">
                        <input class="form-check-input" type="checkbox" id="ownedOnly" wire:model.live="ownedOnly">
                        <label class="form-check-label small" for="ownedOnly">Jen vlastní</label>
                    </div>
                </div>
            </div>

            @if ($queues->isEmpty())
                <p class="text-body-secondary mb-0">
                    {{ $search !== '' || $status !== 'all' || $ownedOnly
                        ? 'Žádná fronta neodpovídá zadaným filtrům.'
                        : 'Zatím nemáte vytvořenou žádnou frontu.' }}
                </p>
            @else
                <div class="table-responsive">
                    <table class="table queue-table align-middle mb-0">
                        <thead>
                            <tr>
                                <th scope="col">Fronta</th>
                                <th scope="col">Stav</th>
                                <th scope="col">Čeká</th>
                                <th scope="col">Obslužná místa</th>
                                <th scope="col" class="text-end">Akce</th>
                            </tr>
                        </thead>

                        <tbody>
                            @foreach ($queues as $queue)
                                @php $session = $queue->activeSession; @endphp

                                <tr wire:key="queue-{{ $queue->id }}">
                                    <th scope="row">
                                        <a class="text-decoration-none" href="{{ route('queue.show', $queue) }}">
                                            {{ $queue->name }}
                                        </a>
                                    </th>
                                    <td><x-queue-status :session="$session" :archived="$queue->isArchived()" /></td>
                                    <td>{{ $session?->waiting_count ?? 0 }}</td>
                                    <td>{{ $queue->active_service_points_count ?? 0 }}</td>
                                    <td class="text-end">
                                        <div class="d-inline-flex gap-2">
                                            @can('update', $queue)
                                                @if ($queue->isArchived())
                                                    <a class="btn btn-sm btn-outline-secondary"
                                                        href="{{ route('queue.settings', $queue) }}">Spravovat</a>
                                                @elseif (! $session)
                                                    <button type="button" class="btn btn-sm btn-outline-success"
                                                        wire:click="openSession({{ $queue->id }})"
                                                        wire:loading.attr="disabled">Otevřít</button>
                                                @else
                                                    @if ($session->status === \App\Enums\QueueSessionStatus::Open)
                                                        <x-reason-button method="pauseSession" :args="[$session->id]" class="btn-sm btn-outline-warning"
                                                            title="Pozastavit frontu?" :reasons="\App\Support\Reasons::PAUSE_RUN" confirm="Pozastavit">Pozastavit</x-reason-button>
                                                    @else
                                                        <button type="button" class="btn btn-sm btn-outline-success"
                                                            wire:click="resumeSession({{ $session->id }})"
                                                            wire:loading.attr="disabled">Obnovit</button>
                                                    @endif

                                                    @unless ($session->busy_count)
                                                    <x-reason-button method="closeSession" :args="[$session->id]" class="btn-sm btn-outline-danger" title="Zavřít frontu?"
                                                        :text="'Provozní běh fronty „'.$queue->name.'“ bude uzavřen. '.\App\Support\Czech::cancelledTickets($session->waiting_count)"
                                                        :reasons="\App\Support\Reasons::CLOSE_RUN" confirm="Zavřít">Zavřít</x-reason-button>
                                                    @endunless
                                                @endif
                                            @endcan
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="mt-3">{{ $queues->links() }}</div>
            @endif
        </div>
    </div>

    @can('create', [\App\Models\VirtualQueue::class, $organization])
        <div class="modal fade" id="createQueueModal" tabindex="-1" aria-hidden="true" wire:ignore.self>
            <div class="modal-dialog">
                <div class="modal-content">
                    <form wire:submit.prevent="createQueue">
                        <div class="modal-header">
                            <h2 class="modal-title h5 mb-0">
                                Nová fronta
                            </h2>

                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zavřít"></button>
                        </div>

                        <div class="modal-body">
                            <div class="mb-3">
                                <label for="createQueueName" class="form-label">
                                    Název
                                </label>

                                <input type="text" class="form-control" id="createQueueName" wire:model="name" maxlength="120" autofocus>

                                @error('name')
                                    <div class="text-danger small mt-1">
                                        {{ $message }}
                                    </div>
                                @enderror
                            </div>

                            <div class="mb-0">
                                <label for="createQueueDescription" class="form-label">
                                    Popis <span class="text-body-secondary">(nepovinné)</span>
                                </label>

                                <textarea class="form-control" id="createQueueDescription" rows="3" maxlength="500" wire:model="description"></textarea>

                                @error('description')
                                    <div class="text-danger small mt-1">
                                        {{ $message }}
                                    </div>
                                @enderror
                            </div>
                        </div>

                        <div class="modal-footer">
                            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">
                                Zrušit
                            </button>

                            <button type="submit" class="btn btn-primary" wire:loading.attr="disabled" wire:target="createQueue">
                                Vytvořit frontu
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endcan
</div>
