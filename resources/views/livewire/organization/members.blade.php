<div>
    @if ($added)
        <div class="alert {{ $added['status'] === null || $added['status'] === \App\Enums\AccountMailStatus::Sent ? 'alert-success' : 'alert-warning' }}" role="alert">
            <strong>{{ $added['email'] }}</strong> je členem organizace.
            @if ($added['status']) {{ $added['status']->label() }} @else Účet už existuje, přihlásí se svým heslem. @endif
        </div>
        <x-hand-over-link :url="$added['url']" />
    @endif

    <div class="card mb-4">
        <div class="card-body">
            <h2 class="h6 mb-3">Přidat člověka</h2>
            <p class="small text-body-secondary">Nový uživatel dostane pozvánku a heslo si nastaví sám. Existující účet se jen přidá do organizace.</p>
            <form wire:submit="add" class="row g-2 align-items-start" novalidate>
                <div class="col-md">
                    <input type="text" class="form-control form-control-sm @error('name') is-invalid @enderror" wire:model="name" placeholder="Jméno" aria-label="Jméno" autocomplete="off">
                    @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>
                <div class="col-md">
                    <input type="email" class="form-control form-control-sm @error('email') is-invalid @enderror" wire:model="email" placeholder="E-mail" aria-label="E-mail" autocomplete="off">
                    @error('email') <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>
                <div class="col-auto">
                    <select class="form-select form-select-sm" wire:model="role" aria-label="Role v organizaci">
                        @foreach (\App\Enums\OrganizationRole::cases() as $case)
                            <option value="{{ $case->value }}">{{ $case->label() }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-sm btn-primary" wire:loading.attr="disabled" wire:target="add">Přidat</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <input type="search" class="form-control form-control-sm mb-3" placeholder="Hledat jméno nebo e-mail" aria-label="Hledat člena" wire:model.live.debounce.300ms="search">

            @if ($members->isEmpty())
                <p class="text-body-secondary mb-0">Nikdo neodpovídá hledání.</p>
            @else
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead>
                            <tr>
                                <th scope="col">Jméno</th>
                                <th scope="col">E-mail</th>
                                <th scope="col">Stav</th>
                                <th scope="col">Role</th>
                                <th scope="col">Role ve frontách</th>
                                <th scope="col" class="text-end">Akce</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($members as $member)
                                <tr wire:key="member-{{ $member->id }}">
                                    <th scope="row">{{ $member->name }}</th>
                                    <td>{{ $member->email }}</td>
                                    <td><x-account-status :user="$member" /></td>
                                    <td>{{ $member->memberships->first()?->role->label() }}</td>
                                    <td>
                                        @forelse ($member->roleAssignments as $assignment)
                                            <div class="small">
                                                {{ $assignment->virtualQueue->name }}
                                                <span class="text-body-secondary">{{ $assignment->role->label() }} {{ $assignment->servicePoint?->name }}</span>
                                            </div>
                                        @empty
                                            <span class="text-body-secondary small">Žádné</span>
                                        @endforelse
                                    </td>
                                    <td class="text-end">
                                        <a class="btn btn-sm btn-outline-secondary" href="{{ route('organization.member', $member) }}">Spravovat</a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="mt-3">{{ $members->links() }}</div>
            @endif
        </div>
    </div>
</div>
