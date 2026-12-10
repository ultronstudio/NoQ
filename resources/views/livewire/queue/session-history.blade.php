<div class="card">
    <div class="card-body">
        <div class="d-flex justify-content-between align-items-center gap-2 mb-3 flex-wrap">
            <h2 class="h6 mb-0">Provozní běhy</h2>
            <select class="form-select form-select-sm w-auto" wire:model.live="filter" aria-label="Filtr běhů">
                <option value="all">Všechny</option>
                <option value="active">Aktivní</option>
                <option value="closed">Historické</option>
            </select>
        </div>

        @if ($sessions->isEmpty())
            <p class="text-body-secondary mb-0">Žádný provozní běh.</p>
        @else
            <div class="table-responsive">
                <table class="table queue-table align-middle mb-0">
                    <thead>
                        <tr>
                            <th scope="col">Otevřeno</th>
                            <th scope="col">Uzavřeno</th>
                            <th scope="col">Stav</th>
                            <th scope="col">Lístky</th>
                            <th scope="col">Obslouženo</th>
                            <th scope="col">Zrušeno</th>
                            <th scope="col">Nedostavili se</th>
                            <th scope="col" class="text-end">Detail</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($sessions as $session)
                            <tr wire:key="session-{{ $session->id }}">
                                <th scope="row">{{ $virtualQueue->localTime($session->opened_at) }}</th>
                                <td>{{ $virtualQueue->localTime($session->closed_at) }}</td>
                                <td><x-queue-status :session="$session" /></td>
                                <td>{{ $session->entries_count }}</td>
                                <td>{{ $session->completed_count }}</td>
                                <td>{{ $session->cancelled_count }}</td>
                                <td>{{ $session->no_show_count }}</td>
                                <td class="text-end">
                                    <a class="btn btn-sm btn-outline-secondary" href="{{ route('queue.session', [$virtualQueue, $session]) }}">Lístky</a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="mt-3">{{ $sessions->links() }}</div>
        @endif
    </div>
</div>
