<div>
    <div class="row g-3 mb-4">
        @foreach ($totals as $label => $value)
            <div class="col-6 col-md">
                <div class="card h-100">
                    <div class="card-body">
                        <div class="h3 mb-0">{{ $value }}</div>
                        <div class="small text-body-secondary">{{ $label }}</div>
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    <div class="card mb-4">
        <div class="card-body">
            <h2 class="h6 mb-3">Nová organizace</h2>
            <form wire:submit="create" class="row g-2" novalidate>
                <div class="col-md">
                    <input type="text" class="form-control form-control-sm @error('name') is-invalid @enderror" wire:model="name" placeholder="Název organizace" aria-label="Název organizace" maxlength="120">
                    @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-sm btn-primary" wire:loading.attr="disabled" wire:target="create">Založit</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th scope="col">Organizace</th>
                            <th scope="col">Stav</th>
                            <th scope="col">Pilot do</th>
                            <th scope="col">Členové</th>
                            <th scope="col">Fronty</th>
                            <th scope="col">Obslužná místa</th>
                            <th scope="col">Otevřené běhy</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($organizations as $organization)
                            <tr wire:key="organization-{{ $organization->id }}">
                                <th scope="row"><a href="{{ route('platform.organization', $organization) }}">{{ $organization->name }}</a></th>
                                <td><span class="badge {{ $organization->status->badge() }}">{{ $organization->status->label() }}</span></td>
                                <td>{{ $organization->pilot_ends_at?->setTimezone($organization->timezone)->format('j. n. Y') ?? 'bez omezení' }}</td>
                                <td>{{ $organization->memberships_count }}</td>
                                <td>{{ $organization->virtual_queues_count }}</td>
                                <td>{{ $servicePoints[$organization->id] ?? 0 }}</td>
                                <td>{{ $activeRuns[$organization->id] ?? 0 }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="text-body-secondary">Zatím žádná organizace.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="mt-3">{{ $organizations->links() }}</div>
        </div>
    </div>
</div>
