{{-- Shows where you are; offers switching only to people in several organizations. --}}
@php
    $tenancy = app(\App\Support\Tenancy\Tenancy::class);
    $current = $tenancy->current();
    $organizations = $tenancy->supportOrganizationId(auth()->user()) === null ? $tenancy->organizationsOf(auth()->user()) : collect();
@endphp

@if ($organizations->count() > 1)
    <div class="dropdown">
        <button class="btn btn-outline-secondary dropdown-toggle text-truncate" style="max-width: 16rem" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Přepnout organizaci">
            {{ $current?->name }}
        </button>
        <ul class="dropdown-menu dropdown-menu-end">
            @foreach ($organizations as $organization)
                <li>
                    <form method="POST" action="{{ route('organization.switch', $organization) }}" class="m-0">
                        @csrf
                        <button type="submit" class="dropdown-item {{ $organization->is($current) ? 'active' : '' }}">{{ $organization->name }}</button>
                    </form>
                </li>
            @endforeach
        </ul>
    </div>
@elseif ($current)
    <span class="text-body-secondary small text-truncate" style="max-width: 16rem">{{ $current->name }}</span>
@endif
