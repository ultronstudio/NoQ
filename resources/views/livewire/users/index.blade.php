<div>
    @if ($created)
        <div class="alert {{ $created['status'] === \App\Enums\AccountMailStatus::Sent ? 'alert-success' : 'alert-warning' }}" role="alert">
            Účet <strong>{{ $created['email'] }}</strong> čeká na aktivaci. {{ $created['status']->label() }}
        </div>
        <x-hand-over-link :url="$created['url']" />
    @endif

    <div class="card mb-4">
        <div class="card-body">
            <h2 class="h6 mb-3">Nový účet</h2>
            <p class="small text-body-secondary">Uživatel dostane e-mail s odkazem a heslo si nastaví sám.</p>
            <form wire:submit="create" class="row g-2 align-items-start" novalidate>
                <div class="col-md">
                    <input type="text" class="form-control form-control-sm @error('name') is-invalid @enderror" wire:model="name" placeholder="Jméno" aria-label="Jméno" autocomplete="off">
                    @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>
                <div class="col-md">
                    <input type="email" class="form-control form-control-sm @error('email') is-invalid @enderror" wire:model="email" placeholder="E-mail" aria-label="E-mail" autocomplete="off">
                    @error('email') <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>
                <div class="col-md">
                    <select class="form-select form-select-sm" wire:model="organizationId" aria-label="Organizace nového účtu">
                        <option value="">Bez organizace</option>
                        @foreach ($organizations as $organization)
                            <option value="{{ $organization->id }}">{{ $organization->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-sm btn-primary" wire:loading.attr="disabled" wire:target="create">Pozvat uživatele</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <div class="row g-2 mb-3">
                <div class="col-12 col-md">
                    <input type="search" class="form-control form-control-sm" placeholder="Hledat jméno nebo e-mail" aria-label="Hledat uživatele" wire:model.live.debounce.300ms="search">
                </div>
                <div class="col-auto">
                    <select class="form-select form-select-sm" wire:model.live="status" aria-label="Filtr podle stavu">
                        <option value="all">Všechny stavy</option>
                        <option value="active">Aktivní</option>
                        <option value="pending">Čekají na aktivaci</option>
                        <option value="inactive">Deaktivované</option>
                    </select>
                </div>
                <div class="col-auto">
                    <select class="form-select form-select-sm" wire:model.live="type" aria-label="Filtr podle oprávnění">
                        <option value="all">Všechna oprávnění</option>
                        <option value="super_admin">Superadministrátoři</option>
                        <option value="owner">Vlastníci front</option>
                        <option value="delegated">S delegovanou rolí</option>
                    </select>
                </div>
            </div>

            @if ($users->isEmpty())
                <p class="text-body-secondary mb-0">Žádný účet neodpovídá zadaným filtrům.</p>
            @else
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead>
                            <tr>
                                <th scope="col">Jméno</th>
                                <th scope="col">E-mail</th>
                                <th scope="col">Stav</th>
                                <th scope="col">Superadmin</th>
                                <th scope="col">Organizace</th>
                                <th scope="col">Vlastní fronty</th>
                                <th scope="col">Role ve frontách</th>
                                <th scope="col" class="text-end">Akce</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($users as $user)
                                <tr wire:key="user-{{ $user->id }}">
                                    <th scope="row">{{ $user->name }}</th>
                                    <td>{{ $user->email }}</td>
                                    <td>
                                        <x-account-status :user="$user" />
                                    </td>
                                    <td>{{ $user->is_super_admin ? 'Ano' : 'Ne' }}</td>
                                    <td class="small">
                                        @forelse ($user->memberships as $membership)
                                            <div>{{ $membership->organization->name }}</div>
                                        @empty
                                            <span class="text-body-secondary">Žádná</span>
                                        @endforelse
                                    </td>
                                    <td>{{ $user->virtual_queues_count }}</td>
                                    <td>
                                        @forelse ($user->roleAssignments as $assignment)
                                            <div class="small">
                                                <a href="{{ route('queue.show', $assignment->virtualQueue) }}" class="text-decoration-none">{{ $assignment->virtualQueue->name }}</a>
                                                <span class="text-body-secondary">{{ $assignment->role->label() }}</span>
                                                @if ($assignment->servicePoint) <span class="text-body-secondary">{{ $assignment->servicePoint->name }}</span> @endif
                                            </div>
                                        @empty
                                            <span class="text-body-secondary small">Žádné</span>
                                        @endforelse
                                    </td>
                                    <td class="text-end">
                                        <a class="btn btn-sm btn-outline-secondary" href="{{ route('users.edit', $user) }}">Spravovat</a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="mt-3">{{ $users->links() }}</div>
            @endif
        </div>
    </div>
</div>
