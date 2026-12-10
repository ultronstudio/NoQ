<form wire:submit="save" novalidate>
    @if ($virtualQueue->isArchived())
        <div class="alert alert-secondary">Fronta je archivovaná.</div>
    @endif

    <fieldset @disabled($virtualQueue->isArchived())>
        <div class="card mb-4">
            <div class="card-body">
                <h2 class="h6 mb-3">Základní údaje</h2>

                <div class="mb-3">
                    <label for="name" class="form-label">Název</label>
                    <input type="text" id="name" class="form-control @error('name') is-invalid @enderror" wire:model="name" maxlength="120">
                    @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>

                <div class="mb-3">
                    <label for="description" class="form-label">Popis <span class="text-body-secondary">(nepovinné)</span></label>
                    <textarea id="description" rows="3" class="form-control @error('description') is-invalid @enderror" wire:model="description" maxlength="500"></textarea>
                    @error('description') <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>

                <div class="mb-0">
                    <label for="maxWaiting" class="form-label">Maximální počet čekajících <span class="text-body-secondary">(nepovinné)</span></label>
                    <input type="number" min="1" id="maxWaiting" class="form-control @error('maxWaiting') is-invalid @enderror" wire:model="maxWaiting" placeholder="Bez omezení">
                    @error('maxWaiting') <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-body">
                <h2 class="h6 mb-3">Provoz a časová dostupnost</h2>

                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label for="operationMode" class="form-label">Typ provozu</label>
                        <select id="operationMode" class="form-select" wire:model.live="operationMode">
                            @foreach (\App\Enums\QueueOperationMode::cases() as $mode)
                                <option value="{{ $mode->value }}">{{ $mode->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label for="timezone" class="form-label">Časové pásmo</label>
                        <select id="timezone" class="form-select @error('timezone') is-invalid @enderror" wire:model="timezone">
                            @foreach ($timezones as $zone)
                                <option value="{{ $zone }}">{{ $zone }}</option>
                            @endforeach
                        </select>
                        @error('timezone') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    </div>
                </div>

                @if ($operationMode === \App\Enums\QueueOperationMode::OneTime->value)
                    <div class="row g-3" wire:key="one-time">
                        <div class="col-md-6">
                            <label for="startsAt" class="form-label">Zahájení <span class="text-body-secondary">(nepovinné)</span></label>
                            <input type="datetime-local" id="startsAt" class="form-control @error('startsAt') is-invalid @enderror" wire:model="startsAt">
                            @error('startsAt') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        <div class="col-md-6">
                            <label for="endsAt" class="form-label">Ukončení <span class="text-body-secondary">(nepovinné)</span></label>
                            <input type="datetime-local" id="endsAt" class="form-control @error('endsAt') is-invalid @enderror" wire:model="endsAt">
                            @error('endsAt') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                    </div>
                @else
                    <div wire:key="recurring">
                        <p class="form-label">Provozní doba</p>

                        @foreach (['Pondělí', 'Úterý', 'Středa', 'Čtvrtek', 'Pátek', 'Sobota', 'Neděle'] as $index => $dayName)
                            @php $day = $index + 1; @endphp
                            <div class="row g-2 align-items-center mb-2" wire:key="day-{{ $day }}">
                                <div class="col-12 col-sm-3">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" id="day-{{ $day }}" wire:model="hours.{{ $day }}.enabled">
                                        <label class="form-check-label" for="day-{{ $day }}">{{ $dayName }}</label>
                                    </div>
                                </div>
                                <div class="col-5 col-sm-3">
                                    <input type="time" class="form-control form-control-sm @error('hours.'.$day.'.from') is-invalid @enderror"
                                        wire:model="hours.{{ $day }}.from" aria-label="{{ $dayName }} od">
                                </div>
                                <div class="col-5 col-sm-3">
                                    <input type="time" class="form-control form-control-sm @error('hours.'.$day.'.to') is-invalid @enderror"
                                        wire:model="hours.{{ $day }}.to" aria-label="{{ $dayName }} do">
                                </div>
                                @error('hours.'.$day.'.to') <div class="col-12 text-danger small">{{ $message }}</div> @enderror
                            </div>
                        @endforeach
                    </div>
                @endif

                <div class="form-check form-switch mt-3 mb-0">
                    <input class="form-check-input @error('autoSession') is-invalid @enderror" type="checkbox" role="switch" id="autoSession" wire:model="autoSession">
                    <label class="form-check-label" for="autoSession">Otevírat a zavírat provozní běh automaticky</label>
                    @error('autoSession') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                </div>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-body">
                <h2 class="h6 mb-3">Pořadová čísla a odbavování</h2>

                @if ($hasActiveSession)
                    <p class="small text-body-secondary">Prefix a číslování se změní až od příštího běhu.</p>
                @endif

                <div class="row g-3">
                    <div class="col-sm-6 col-md-3">
                        <label for="ticketPrefix" class="form-label">Prefix</label>
                        <input type="text" id="ticketPrefix" maxlength="5" class="form-control @error('ticketPrefix') is-invalid @enderror" wire:model="ticketPrefix" placeholder="např. A">
                        @error('ticketPrefix') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    </div>
                    <div class="col-sm-6 col-md-3">
                        <label for="startNumber" class="form-label">První číslo</label>
                        <input type="number" min="1" id="startNumber" class="form-control @error('startNumber') is-invalid @enderror" wire:model="startNumber">
                        @error('startNumber') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    </div>
                    <div class="col-md-6">
                        <label for="numberReset" class="form-label">Číslování začíná znovu</label>
                        <select id="numberReset" class="form-select" wire:model="numberReset">
                            @foreach (\App\Enums\NumberResetRule::cases() as $rule)
                                <option value="{{ $rule->value }}">{{ $rule->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-12">
                        <label for="serviceStrategy" class="form-label">Způsob odbavování</label>
                        <select id="serviceStrategy" class="form-select" wire:model="serviceStrategy">
                            @foreach (\App\Enums\ServiceStrategy::cases() as $strategy)
                                <option value="{{ $strategy->value }}">{{ $strategy->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
            </div>
        </div>

        @unless ($virtualQueue->isArchived())
            <button type="submit" class="btn btn-primary" wire:loading.attr="disabled" wire:target="save">Uložit změny</button>
        @endunless
    </fieldset>
</form>
