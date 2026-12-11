{{-- A platform administrator inside an organization is never inconspicuous. --}}
@auth
    @php
        $tenancy = app(\App\Support\Tenancy\Tenancy::class);
        $supported = $tenancy->supportOrganizationId(auth()->user()) === null ? null : $tenancy->current();
    @endphp

    @if ($supported)
        <div class="alert alert-danger rounded-0 mb-0 py-2 d-flex justify-content-center align-items-center gap-3 flex-wrap" role="alert">
            <span>Jako <strong>správce platformy</strong> pracujete v organizaci <strong>{{ $supported->name }}</strong>.</span>
            <form method="POST" action="{{ route('platform.support.exit') }}" class="m-0">
                @csrf
                <button type="submit" class="btn btn-sm btn-danger">Ukončit podporu</button>
            </form>
        </div>
    @endif
@endauth
