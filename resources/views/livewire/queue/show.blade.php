<div wire:poll.4s.visible>
    <div class="card mb-4">
        <div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div class="d-flex align-items-center gap-3 flex-wrap">
                <x-queue-status :session="$session" :archived="$virtualQueue->isArchived()" />

                @if ($session)
                    <span class="text-body-secondary small">
                        Otevřeno {{ $virtualQueue->localTime($session->opened_at) }},
                        {{ $session->openedBy?->name ?? 'automaticky' }}
                    </span>
                @endif

                @if (! $withinHours && ! $virtualQueue->isArchived())
                    <span class="badge text-bg-warning">Mimo provozní dobu</span>
                @endif

                @if ($session && $canCallNext && $hasAvailableServicePoint && ! $hasFreeServicePoint && $stats['waiting'] > 0)
                    <span class="badge text-bg-secondary">Žádná volná přepážka</span>
                @endif
            </div>

            <div class="d-flex gap-2 flex-wrap">
                @if ($session && $canCallNext && ! $manualSelection && $stats['waiting'] > 0 && $hasFreeServicePoint)
                    <button type="button" class="btn btn-primary"
                        wire:click="callNext"
                        wire:loading.attr="disabled"
                        wire:target="callNext">
                        <i class="fa-solid fa-bullhorn me-1" aria-hidden="true"></i> Zavolat dalšího
                    </button>
                @endif

                @can('update', $virtualQueue)
                    @if (! $session && ! $virtualQueue->isArchived())
                        <button type="button" class="btn btn-success"
                            wire:click="openSession"
                            wire:loading.attr="disabled"
                            wire:target="openSession">
                            <i class="fa-solid fa-play me-1" aria-hidden="true"></i> Otevřít frontu
                        </button>
                    @elseif ($session)
                        @if ($session->status === \App\Enums\QueueSessionStatus::Open)
                            <x-reason-button method="pauseSession" class="btn-outline-warning" title="Pozastavit frontu?"
                                :reasons="\App\Support\Reasons::PAUSE_RUN" confirm="Pozastavit">
                                <i class="fa-solid fa-pause me-1" aria-hidden="true"></i> Pozastavit
                            </x-reason-button>
                        @else
                            <button type="button" class="btn btn-success"
                                wire:click="resumeSession" wire:loading.attr="disabled">
                                <i class="fa-solid fa-play me-1" aria-hidden="true"></i> Obnovit
                            </button>
                        @endif

                        @if ($currentEntries->isEmpty())
                        <x-reason-button method="closeSession" class="btn-outline-danger"
                            title="Zavřít frontu?"
                            :text="'Provozní běh bude uzavřen. '.\App\Support\Czech::cancelledTickets($stats['waiting'])"
                            :reasons="\App\Support\Reasons::CLOSE_RUN" confirm="Zavřít">
                            <i class="fa-solid fa-stop me-1" aria-hidden="true"></i> Zavřít
                        </x-reason-button>
                        @endif
                    @endif
                @endcan
            </div>
        </div>
    </div>

    @if (! $hasAvailableServicePoint && ! $virtualQueue->isArchived())
        <div class="alert alert-warning d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>Žádné aktivní obslužné místo nemá pracovníka.</span>
            @can('update', $virtualQueue)
                <a class="btn btn-sm btn-outline-dark" href="{{ route('queue.service-points', $virtualQueue) }}">
                    Obslužná místa
                </a>
            @endcan
        </div>
    @endif

    <div class="queue-stats mb-4">
        @foreach ([
            'Čeká' => $virtualQueue->max_waiting ? "{$stats['waiting']} / {$virtualQueue->max_waiting}" : $stats['waiting'],
            'Přivoláno' => $stats['called'],
            'V obsluze' => $stats['serving'],
            'Obslouženo' => $stats['completed'],
            'Nepřišlo' => $stats['no_show'],
            'Zrušeno' => $stats['cancelled'],
            'Vydáno' => $stats['issued'],
        ] as $label => $value)
            <div class="card text-center">
                <div class="card-body py-3 px-2">
                    <div class="h3 mb-0">{{ $value }}</div>
                    <div class="small text-body-secondary">{{ $label }}</div>
                </div>
            </div>
        @endforeach
    </div>

    <div class="card mb-4">
        <div class="card-body">
            <h2 class="h6 mb-3">U obslužných míst</h2>

            @if ($currentEntries->isEmpty())
                <p class="text-body-secondary mb-0">Nikdo není přivolán ani obsluhován.</p>
            @else
                <div class="table-responsive">
                    <table class="table queue-table align-middle mb-0">
                        <thead>
                            <tr>
                                <th scope="col">Číslo</th>
                                <th scope="col">Stav</th>
                                <th scope="col">Obslužné místo</th>
                                <th scope="col" class="text-end">Akce</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($currentEntries as $entry)
                                <tr wire:key="current-{{ $entry->id }}">
                                    <th scope="row">{{ $entry->label() }}</th>
                                    <td>
                                        <x-entry-status :status="$entry->status" />
                                        @if ($entry->status === \App\Enums\QueueEntryStatus::Called && $entry->expiresAt())
                                            <x-countdown :until="$entry->expiresAt()" class="small text-body-secondary ms-1" />
                                        @endif
                                    </td>
                                    <td>{{ $entry->servicePoint?->name }}</td>
                                    <td class="text-end">
                                        @can('manage', $entry)
                                            <div class="d-inline-flex gap-2 flex-wrap justify-content-end">
                                                @if ($entry->status === \App\Enums\QueueEntryStatus::Called)
                                                    <button type="button" class="btn btn-sm btn-primary"
                                                        wire:click="startServing({{ $entry->id }})" wire:loading.attr="disabled">
                                                        <i class="fa-solid fa-user-check me-1" aria-hidden="true"></i> Dostavil se
                                                    </button>
                                                    @unless ($entry->noShowAllowedAt()?->isFuture())
                                                    <x-reason-button method="noShowEntry" :args="[$entry->id]" class="btn-sm btn-outline-danger"
                                                        title="Návštěvník nepřišel?" :reasons="\App\Support\Reasons::NO_SHOW" confirm="Potvrdit">
                                                        <i class="fa-solid fa-user-xmark me-1" aria-hidden="true"></i> Nepřišel
                                                    </x-reason-button>
                                                    @endunless
                                                @else
                                                    <button type="button" class="btn btn-sm btn-success"
                                                        wire:click="completeEntry({{ $entry->id }})" wire:loading.attr="disabled">
                                                        <i class="fa-solid fa-check me-1" aria-hidden="true"></i> Dokončit
                                                    </button>
                                                @endif
                                                <x-reason-button method="cancelEntry" :args="[$entry->id]" class="btn-sm btn-outline-secondary"
                                                    :title="'Zrušit lístek '.$entry->label().'?'" :reasons="\App\Support\Reasons::CANCEL_TICKET" confirm="Zrušit lístek">
                                                    <i class="fa-solid fa-ban me-1" aria-hidden="true"></i> Zrušit
                                                </x-reason-button>
                                            </div>
                                        @endcan
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h2 class="h6 mb-0">Čekající fronta</h2>
                <span class="badge text-bg-secondary">{{ $stats['waiting'] }}</span>
            </div>

            @if ($waitingEntries->isEmpty())
                <p class="text-body-secondary mb-0">Nikdo nečeká.</p>
            @else
                <div class="table-responsive">
                    <table class="table queue-table align-middle mb-0">
                        <thead>
                            <tr>
                                <th scope="col">{{ $manualSelection ? 'Řádek' : 'Pozice' }}</th>
                                <th scope="col">Číslo</th>
                                <th scope="col">Čeká od</th>
                                <th scope="col" class="text-end">Akce</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($waitingEntries as $entry)
                                <tr wire:key="waiting-{{ $entry->id }}">
                                    <td>{{ $loop->iteration }}</td>
                                    <th scope="row">{{ $entry->label() }}</th>
                                    <td>{{ $entry->created_at->diffForHumans() }}</td>
                                    <td class="text-end">
                                        <div class="d-inline-flex gap-2">
                                            @if ($manualSelection && $canCallNext && $hasFreeServicePoint)
                                                <button type="button" class="btn btn-sm btn-primary"
                                                    wire:click="callEntry({{ $entry->id }})" wire:loading.attr="disabled">
                                                    <i class="fa-solid fa-bullhorn me-1" aria-hidden="true"></i> Zavolat
                                                </button>
                                            @endif
                                            @can('manage', $entry)
                                                <x-reason-button method="cancelEntry" :args="[$entry->id]" class="btn-sm btn-outline-secondary"
                                                    :title="'Zrušit lístek '.$entry->label().'?'" :reasons="\App\Support\Reasons::CANCEL_TICKET" confirm="Zrušit lístek">
                                                    <i class="fa-solid fa-ban me-1" aria-hidden="true"></i> Zrušit
                                                </x-reason-button>
                                            @endcan
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($stats['waiting'] > $waitingEntries->count())
                    <p class="text-body-secondary small mt-2 mb-0">
                        Zobrazeno prvních {{ $waitingEntries->count() }} z {{ $stats['waiting'] }} čekajících.
                    </p>
                @endif
            @endif
        </div>
    </div>
</div>
