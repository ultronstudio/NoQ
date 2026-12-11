<div>
    <div class="d-flex align-items-center gap-2 flex-wrap mt-1 mb-4">
        <h1 class="h2 mb-0 text-break">{{ $user->name }}</h1>
        <x-account-status :user="$user" />
        @if ($user->is_super_admin) <span class="badge text-bg-primary">Superadministrátor</span> @endif
    </div>

    <x-hand-over-link :url="$handOverUrl" />

    <div class="row g-4">
        <div class="col-lg-6">
            <div class="card mb-4">
                <div class="card-body">
                    <h2 class="h6 mb-3">Údaje účtu</h2>
                    <form wire:submit="saveProfile" novalidate>
                        <div class="mb-3">
                            <label for="name" class="form-label">Jméno</label>
                            <input type="text" id="name" class="form-control @error('name') is-invalid @enderror" wire:model="name" autocomplete="off">
                            @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        <div class="mb-3">
                            <label for="email" class="form-label">E-mail</label>
                            <input type="email" id="email" class="form-control @error('email') is-invalid @enderror" wire:model="email" autocomplete="off">
                            @error('email') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        @unless ($isProtected)
                            <button type="submit" class="btn btn-primary btn-sm">Uložit</button>
                        @endunless
                    </form>
                </div>
            </div>

            <div class="card border-danger-subtle">
                <div class="card-body">
                    <h2 class="h6 mb-3">Heslo, přístup a oprávnění</h2>

                    @if ($user->activation_pending && $user->isActive())
                        <p class="small mb-2">
                            @if ($invitationExpiresAt)
                                Pozvánka platí do {{ $invitationExpiresAt->setTimezone(config('noq.default_timezone'))->format('j. n. Y H:i') }}.
                            @else
                                Pozvánka není platná. Pošlete novou.
                            @endif
                        </p>
                    @endif

                    @if ($user->account_mail_status)
                        <p class="small {{ $user->account_mail_status === \App\Enums\AccountMailStatus::Sent ? 'text-body-secondary' : 'text-danger' }}">
                            {{ $user->account_mail_status->label() }}
                        </p>
                    @endif

                    @if ($isProtected)
                        <p class="small text-body-secondary mb-0">Demonstrační účet nelze měnit.</p>
                    @elseif ($isSelf)
                        <a class="btn btn-sm btn-outline-secondary" href="{{ route('account.password') }}">Změnit heslo</a>
                    @else
                        <label for="currentPassword" class="form-label">Vaše heslo</label>
                        <input type="password" id="currentPassword" class="form-control form-control-sm mb-2 @error('currentPassword') is-invalid @enderror" wire:model="currentPassword" autocomplete="current-password">
                        @error('currentPassword') <div class="text-danger small mb-2">{{ $message }}</div> @enderror

                        <div class="d-flex flex-wrap gap-2 mb-3">
                            @if ($user->activation_pending)
                                @if ($user->isActive())
                                    <button type="button" class="btn btn-sm btn-outline-primary" wire:click="resendInvitation" wire:loading.attr="disabled">Odeslat pozvánku znovu</button>
                                    <x-confirm-button action="handOverInvitation()" class="btn-sm btn-outline-secondary" title="Zobrazit odkaz pozvánky?"
                                        text="Vznikne nový odkaz, dříve odeslaný přestane platit. Kdo ho má, nastaví heslo k účtu." confirm="Zobrazit">Zobrazit odkaz k předání</x-confirm-button>
                                    <x-reason-button method="revokeInvitation" class="btn-sm btn-outline-danger" title="Zneplatnit pozvánku?"
                                        text="Odkaz přestane fungovat, účet zůstane neaktivovaný." :reasons="\App\Support\Reasons::ACCESS" confirm="Zneplatnit">Zneplatnit pozvánku</x-reason-button>
                                @endif
                            @elseif ($user->isActive())
                                <x-confirm-button action="resetPassword()" class="btn-sm btn-outline-secondary" title="Vynutit reset hesla?"
                                    text="Stávající heslo přestane platit a uživatel bude odhlášen. Dostane odkaz pro nastavení nového." confirm="Resetovat">Resetovat heslo</x-confirm-button>
                            @endif

                            @if ($user->is_super_admin)
                                <x-reason-button method="revokeSuperAdmin" class="btn-sm btn-outline-danger" title="Odebrat superadmina?"
                                    text="Uživatel přijde o globální administrační oprávnění." :reasons="\App\Support\Reasons::ACCESS" confirm="Odebrat">Odebrat superadmina</x-reason-button>
                            @elseif ($canGrantSuperAdmin)
                                <x-confirm-button action="grantSuperAdmin()" class="btn-sm btn-outline-danger" title="Přidělit superadmina?"
                                    text="Uživatel získá plný přístup ke všem frontám a účtům." confirm="Přidělit">Přidělit superadmina</x-confirm-button>
                            @endif
                        </div>

                        <div class="d-flex flex-wrap gap-2">
                            @if ($user->isActive())
                                <x-reason-button method="deactivate" class="btn-sm btn-outline-danger" title="Deaktivovat účet?"
                                    text="Uživatel bude okamžitě odhlášen a nepřihlásí se." :reasons="\App\Support\Reasons::ACCOUNT" confirm="Deaktivovat">Deaktivovat účet</x-reason-button>
                            @else
                                <button type="button" class="btn btn-sm btn-outline-success" wire:click="activate">Aktivovat účet</button>
                            @endif

                            @unless ($hasHistory)
                                <x-reason-button method="delete" class="btn-sm btn-danger" title="Odstranit účet?"
                                    text="Účet a jeho delegované role budou nevratně smazány." :reasons="\App\Support\Reasons::ACCOUNT" confirm="Odstranit">Odstranit účet</x-reason-button>
                            @endunless
                        </div>
                    @endif
                </div>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="card mb-4">
                <div class="card-body">
                    <h2 class="h6 mb-3">Členství v organizacích</h2>
                    @forelse ($user->memberships as $membership)
                        <div class="small" wire:key="membership-{{ $membership->id }}">
                            <a href="{{ route('platform.organization', $membership->organization) }}">{{ $membership->organization->name }}</a>
                            <span class="text-body-secondary">{{ $membership->role->label() }}</span>
                        </div>
                    @empty
                        <p class="text-body-secondary mb-0">Účet nepatří do žádné organizace.</p>
                    @endforelse
                </div>
            </div>

            @if ($context)
                <p class="small text-body-secondary">Fronty a role níže patří organizaci <strong>{{ $context->name }}</strong>.</p>
            @endif

            <div class="card mb-4">
                <div class="card-body">
                    <h2 class="h6 mb-3">Vlastněné fronty</h2>
                    @forelse ($user->virtualQueues as $queue)
                        <div><a href="{{ route('queue.show', $queue) }}">{{ $queue->name }}</a>
                            @if ($queue->isArchived()) <span class="text-body-secondary small">(archivovaná)</span> @endif
                        </div>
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
                                <span class="text-body-secondary">{{ $assignment->role->label() }}</span>
                                @if ($assignment->servicePoint) <span class="text-body-secondary">{{ $assignment->servicePoint->name }}</span> @endif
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
                            <select class="form-select form-select-sm" wire:model.live="role" aria-label="Role">
                                @foreach (\App\Enums\Role::cases() as $case)
                                    <option value="{{ $case->value }}">{{ $case->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        @if ($role === \App\Enums\Role::ServicePointWorker->value)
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
