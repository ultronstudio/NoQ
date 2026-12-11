<div wire:poll.5s class="d-flex flex-column align-items-center text-center gap-4 py-4">
    <div class="d-flex align-items-center gap-2 pb-2 {{ $organization->brand_color ? 'border-bottom border-3' : '' }}"
        @if ($organization->brand_color) style="border-color: {{ $organization->brand_color }} !important" @endif>
        @if ($hasLogo)
            <img src="{{ route('organization.logo', $organization) }}" alt="" height="40" class="rounded" style="max-width: 160px; object-fit: contain">
        @endif
        <span class="fw-semibold text-break">{{ $organization->name }}</span>
    </div>

    <div>
        <h1 class="h3 mb-1 text-break">{{ $virtualQueue->name }}</h1>

        @if ($virtualQueue->description)
            <p class="text-body-secondary mb-0 text-break">{{ $virtualQueue->description }}</p>
        @endif
    </div>

    @unless ($organization->isOperational())
        <div class="alert alert-warning w-100 mb-0" role="alert">
            @if ($organization->status === \App\Enums\OrganizationStatus::Archived)
                Provoz této organizace byl ukončen. Fronta už nepřijímá návštěvníky.
            @else
                Provoz této organizace je dočasně pozastavený. Vydané čekající lístky zůstávají uložené.
            @endif
        </div>
    @endunless

    <div class="card w-100 ticket-card" aria-live="polite">
        <div class="card-body">
            @if (! $entry)
                @if (! $organization->isOperational())
                    <p class="text-body-secondary mb-0">Do fronty teď nelze vstoupit.</p>
                @elseif ($virtualQueue->isArchived())
                    <x-queue-status archived class="mb-2" />
                    <p class="text-body-secondary mb-0">Tato fronta už byla ukončena.</p>
                @elseif (! $withinHours)
                    <span class="queue-status queue-status--closed mb-2">Mimo provozní dobu</span>
                    <p class="text-body-secondary mb-0">
                        @if ($nextOpening)
                            Fronta začne přijímat návštěvníky {{ $virtualQueue->localTime($nextOpening) }}
                            ({{ $virtualQueue->timezone }}).
                        @else
                            Provoz této fronty už skončil.
                        @endif
                    </p>
                @elseif ($session?->status === \App\Enums\QueueSessionStatus::Open && ! $isFull)
                    <p class="mb-3">
                        {{ $waiting === 0 ? 'Nikdo nečeká, budete první.' : 'Právě '.\App\Support\Czech::waiting($waiting).'.' }}
                    </p>

                    <button type="button" class="btn btn-primary btn-lg w-100"
                        wire:click="join" wire:loading.attr="disabled" wire:target="join">
                        <span wire:loading.remove wire:target="join">Vstoupit do fronty</span>
                        <span wire:loading wire:target="join">Vstupujete…</span>
                    </button>
                @elseif ($session?->status === \App\Enums\QueueSessionStatus::Open)
                    <span class="queue-status queue-status--paused mb-2">Plná kapacita</span>
                    <p class="text-body-secondary mb-0">Fronta je plná.</p>
                @elseif ($session)
                    <span class="queue-status queue-status--paused mb-2">Pozastaveno</span>
                    <p class="text-body-secondary mb-0">Fronta je dočasně pozastavená.</p>
                @else
                    <span class="queue-status queue-status--closed mb-2">Zavřeno</span>
                    <p class="text-body-secondary mb-0">Fronta momentálně nepřijímá návštěvníky.</p>
                @endif

                @error('join')
                    <div class="text-danger small mt-2" role="alert">{{ $message }}</div>
                @enderror
            @else
                @error('cancel')
                    <div class="text-danger small mb-2" role="alert">{{ $message }}</div>
                @enderror

                @switch($entry->status)
                    @case(\App\Enums\QueueEntryStatus::Waiting)
                        <div class="text-body-secondary small mb-1">Vaše pořadové číslo</div>
                        <div class="display-4 fw-bold mb-2">{{ $entry->label() }}</div>

                        @if ($position !== null)
                            <div class="mb-2">Pozice ve frontě: <strong>{{ $position }}</strong></div>
                        @else
                            <div class="mb-2">
                                Pořadí určuje obsluha. Právě {{ \App\Support\Czech::waiting($waiting) }}.
                            </div>
                        @endif

                        @if ($session?->status === \App\Enums\QueueSessionStatus::Paused)
                            <p class="small text-warning-emphasis mb-2">Odbavování je dočasně pozastavené.</p>
                        @endif

                        <x-reason-button method="cancel" class="btn-outline-danger" title="Zrušit lístek?"
                            text="Ztratíte své místo ve frontě." :reasons="\App\Support\Reasons::VISITOR_CANCEL" confirm="Zrušit lístek">
                            Zrušit lístek
                        </x-reason-button>
                    @break

                    @case(\App\Enums\QueueEntryStatus::Called)
                        <div class="ticket-card__called mb-3" role="alert">
                            <div class="fw-semibold">Jste na řadě</div>
                            <div class="display-4 fw-bold">{{ $entry->label() }}</div>
                            <div class="h5 mb-0 text-break">
                                Jděte prosím k: {{ $entry->servicePoint?->name ?? 'přepážce' }}
                            </div>
                            @if ($entry->servicePoint?->location)
                                <div class="text-break">{{ $entry->servicePoint->location }}</div>
                            @endif
                            @if ($entry->expiresAt())
                                <div class="mt-2">
                                    Dostavte se do {{ $entry->expiresAt()->setTimezone($virtualQueue->timezone)->format('H:i') }}
                                    <x-countdown :until="$entry->expiresAt()" class="d-block h4 mb-0" />
                                </div>
                            @endif
                        </div>

                        <x-reason-button method="cancel" class="btn-outline-secondary btn-sm" title="Nemůžete přijít?"
                            :reasons="\App\Support\Reasons::VISITOR_CANCEL" confirm="Zrušit lístek">
                            Nepřijdu
                        </x-reason-button>
                    @break

                    @case(\App\Enums\QueueEntryStatus::Serving)
                        <x-entry-status :status="$entry->status" class="mb-2" />
                        <div class="display-4 fw-bold mb-1">{{ $entry->label() }}</div>
                        <div class="text-break">{{ $entry->servicePoint?->name }}</div>
                    @break

                    @default
                        <x-entry-status :status="$entry->status" class="mb-2" />

                        <p class="mb-3">
                            @if ($entry->status === \App\Enums\QueueEntryStatus::Completed)
                                Děkujeme, váš lístek {{ $entry->label() }} byl vyřízen.
                            @elseif ($entry->status === \App\Enums\QueueEntryStatus::NoShow)
                                Nedostavili jste se včas.
                            @elseif ($entry->session->status === \App\Enums\QueueSessionStatus::Closed)
                                Provoz fronty byl ukončen. Lístek {{ $entry->label() }} už neplatí.
                            @else
                                Lístek {{ $entry->label() }} byl zrušen.
                            @endif
                        </p>

                        <button type="button" class="btn btn-outline-secondary btn-sm"
                            wire:click="startOver" wire:loading.attr="disabled" wire:target="startOver">
                            Zpět na vstup
                        </button>
                @endswitch
            @endif
        </div>
    </div>
</div>
