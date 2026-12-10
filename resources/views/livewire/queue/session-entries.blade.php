<div class="card">
    <div class="card-body">
        <div class="row g-2 mb-3">
            <div class="col-auto">
                <select class="form-select form-select-sm" wire:model.live="status" aria-label="Filtr podle stavu">
                    <option value="">Všechny stavy</option>
                    @foreach (\App\Enums\QueueEntryStatus::cases() as $case)
                        <option value="{{ $case->value }}">{{ $case->label() }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-auto">
                <input type="search" inputmode="numeric" class="form-control form-control-sm" placeholder="Číslo lístku"
                    aria-label="Číslo lístku" wire:model.live.debounce.300ms="number">
            </div>
        </div>

        @if ($entries->isEmpty())
            <p class="text-body-secondary mb-0">Žádné lístky.</p>
        @else
            <div class="table-responsive">
                <table class="table queue-table align-middle mb-0">
                    <thead>
                        <tr>
                            <th scope="col">Číslo</th>
                            <th scope="col">Stav</th>
                            <th scope="col">Obslužné místo</th>
                            <th scope="col">Průběh</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($entries as $entry)
                            <tr wire:key="entry-{{ $entry->id }}">
                                <th scope="row">{{ $entry->label() }}</th>
                                <td><x-entry-status :status="$entry->status" :actor="$entry->statusChanges->last()?->actor" /></td>
                                <td>{{ $entry->servicePoint?->name }}</td>
                                <td class="small">
                                    @foreach ($entry->statusChanges as $change)
                                        <div>
                                            {{ $virtualQueue->localTime($change->created_at) }} –
                                            {{ $change->to_status->label() }}
                                            ({{ $change->changedBy?->name ?? ($change->actor === \App\Enums\StatusChangeActor::Visitor ? 'návštěvník' : 'systém') }})
                                            @if ($change->reason)
                                                <div class="text-body-secondary text-break">{{ $change->reason }}</div>
                                            @endif
                                        </div>
                                    @endforeach
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="mt-3">{{ $entries->links() }}</div>
        @endif
    </div>
</div>
