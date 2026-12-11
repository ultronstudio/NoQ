<div>
    <div class="d-flex align-items-center gap-2 flex-wrap mt-1 mb-1">
        <h1 class="h2 mb-0 text-break">{{ $user->name }}</h1>
        <x-account-status :user="$user" />
    </div>
    <p class="text-body-secondary mb-4 text-break">{{ $user->email }}</p>

    <x-hand-over-link :url="$handOverUrl" />

    <div class="row g-4">
        <div class="col-lg-6">
            <div class="card mb-4">
                <div class="card-body">
                    <h2 class="h6 mb-3">Role v organizaci</h2>
                    @if ($isProtected || $isSelf)
                        <p class="small text-body-secondary mb-0">{{ $isSelf ? 'Vlastní roli změnit nelze.' : 'Demonstrační účet nelze měnit.' }}</p>
                    @else
                        <form wire:submit="saveRole" class="d-flex gap-2">
                            <select class="form-select form-select-sm" wire:model="organizationRole" aria-label="Role v organizaci">
                                @foreach (\App\Enums\OrganizationRole::cases() as $case)
                                    <option value="{{ $case->value }}">{{ $case->label() }}</option>
                                @endforeach
                            </select>
                            <button type="submit" class="btn btn-sm btn-primary">Uložit</button>
                        </form>
                    @endif
                </div>
            </div>

            @unless ($isSelf || $isProtected)
                <div class="card border-danger-subtle">
                    <div class="card-body">
                        <h2 class="h6 mb-3">Přihlášení a členství</h2>

                        @if ($user->activation_pending && $invitationExpiresAt)
                            <p class="small">Pozvánka platí do {{ $invitationExpiresAt->setTimezone($timezone)->format('j. n. Y H:i') }}.</p>
                        @elseif ($user->activation_pending)
                            <p class="small">Pozvánka není platná. Pošlete novou.</p>
                        @endif

                        @if ($user->account_mail_status && $controls)
                            <p class="small {{ $user->account_mail_status === \App\Enums\AccountMailStatus::Sent ? 'text-body-secondary' : 'text-danger' }}">{{ $user->account_mail_status->label() }}</p>
                        @endif

                        @if ($controls && $user->isActive())
                            <label for="currentPassword" class="form-label small">Vaše heslo (pro odkaz nebo vynucený reset)</label>
                            <input type="password" id="currentPassword" class="form-control form-control-sm mb-2 @error('currentPassword') is-invalid @enderror" wire:model="currentPassword" autocomplete="current-password">
                            @error('currentPassword') <div class="text-danger small mb-2">{{ $message }}</div> @enderror
                        @endif

                        <div class="d-flex flex-wrap gap-2 mb-3">
                            @if (! $user->isActive())
                                <span class="small text-body-secondary">Účet je deaktivovaný.</span>
                            @elseif ($user->activation_pending)
                                <button type="button" class="btn btn-sm btn-outline-primary" wire:click="resendInvitation" wire:loading.attr="disabled">Odeslat pozvánku znovu</button>
                                @if ($controls)
                                    <x-confirm-button action="handOverInvitation()" class="btn-sm btn-outline-secondary" title="Zobrazit odkaz pozvánky?"
                                        text="Vznikne nový odkaz, dříve odeslaný přestane platit. Kdo ho má, nastaví heslo k účtu." confirm="Zobrazit">Zobrazit odkaz k předání</x-confirm-button>
                                    <x-reason-button method="revokeInvitation" class="btn-sm btn-outline-danger" title="Zneplatnit pozvánku?"
                                        text="Odkaz přestane fungovat, účet zůstane neaktivovaný." :reasons="\App\Support\Reasons::ACCESS" confirm="Zneplatnit">Zneplatnit pozvánku</x-reason-button>
                                @endif
                            @else
                                <button type="button" class="btn btn-sm btn-outline-primary" wire:click="sendPasswordReset" wire:loading.attr="disabled">Poslat odkaz pro nové heslo</button>
                                @if ($controls)
                                    <x-confirm-button action="forcePasswordReset()" class="btn-sm btn-outline-secondary" title="Vynutit reset hesla?"
                                        text="Stávající heslo přestane platit a uživatel bude odhlášen." confirm="Resetovat">Resetovat heslo</x-confirm-button>
                                @endif
                            @endif
                        </div>

                        @unless ($controls)
                            <p class="small text-body-secondary">Heslo a pozvánku tohoto účtu spravuje správce platformy.</p>
                        @endunless

                        <x-reason-button method="removeMember" class="btn-sm btn-danger" title="Odebrat z organizace?"
                            text="Účet zůstane. Přijde o přístup k této organizaci, jeho fronty převezme správce."
                            :reasons="\App\Support\Reasons::ACCOUNT" confirm="Odebrat">Odebrat z organizace</x-reason-button>
                    </div>
                </div>
            @endunless
        </div>

        <div class="col-lg-6">
            <div class="card mb-4">
                <div class="card-body">
                    <h2 class="h6 mb-3">Vlastněné fronty</h2>
                    @forelse ($user->virtualQueues as $queue)
                        <div><a href="{{ route('queue.show', $queue) }}">{{ $queue->name }}</a></div>
                    @empty
                        <p class="text-body-secondary mb-0">Žádné.</p>
                    @endforelse
                </div>
            </div>

            <div class="card">
                <div class="card-body">
                    <h2 class="h6 mb-3">Delegovaná oprávnění a obslužná místa</h2>
                    @forelse ($user->roleAssignments as $assignment)
                        <div class="d-flex justify-content-between align-items-center gap-2 mb-2" wire:key="assignment-{{ $assignment->id }}">
                            <span class="small text-break">
                                <a href="{{ route('queue.show', $assignment->virtualQueue) }}">{{ $assignment->virtualQueue->name }}</a>
                                <span class="text-body-secondary">{{ $assignment->role->label() }} {{ $assignment->servicePoint?->name }}</span>
                            </span>
                            <x-reason-button method="revokeRole" :args="[$assignment->id]" class="btn-sm btn-outline-danger"
                                title="Odebrat oprávnění?" :reasons="\App\Support\Reasons::ACCESS" confirm="Odebrat">Odebrat</x-reason-button>
                        </div>
                    @empty
                        <p class="text-body-secondary">Žádná delegovaná oprávnění.</p>
                    @endforelse

                    <form wire:submit="assignRole" class="row g-2 mt-2">
                        <div class="col-12">
                            <select class="form-select form-select-sm @error('queueId') is-invalid @enderror" wire:model.live="queueId" aria-label="Fronta">
                                <option value="">Vyberte frontu</option>
                                @foreach ($queues as $queue)
                                    <option value="{{ $queue->id }}">{{ $queue->name }}</option>
                                @endforeach
                            </select>
                            @error('queueId') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        <div class="col-sm-6">
                            <select class="form-select form-select-sm" wire:model.live="queueRole" aria-label="Role">
                                @foreach (\App\Enums\Role::cases() as $case)
                                    <option value="{{ $case->value }}">{{ $case->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        @if ($queueRole === \App\Enums\Role::ServicePointWorker->value)
                            <div class="col-sm-6">
                                <select class="form-select form-select-sm" wire:model="servicePointId" aria-label="Obslužné místo">
                                    <option value="">Vyberte obslužné místo</option>
                                    @foreach ($servicePoints as $point)
                                        <option value="{{ $point->id }}">{{ $point->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endif
                        <div class="col-12">
                            <button type="submit" class="btn btn-sm btn-outline-primary">Přidělit oprávnění</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
