@extends('layouts.auth')

@section('title', 'Přihlášení')

@section('auth-title')
    <livewire:auth.time-welcome />
@endsection

@section('auth-info')
    {{--
        Tady není nic k vidění.
    --}}
@endsection

@section('content')
    @if (\App\Enums\Instance::configured() === \App\Enums\Instance::Demo)
        <div class="mb-4">
            <h2 class="h5">Vyzkoušejte NoQ</h2>
            <p class="small text-body-secondary mb-2">
                Heslo demo účtů: <code class="user-select-all">{{ config('noq.demo.password') }}</code>
            </p>

            <div class="d-grid gap-2">
                @foreach (\App\Support\Demo\DemoAccounts::ALL as $role => $account)
                    <form method="POST" action="{{ route('demo.login', $role) }}">
                        @csrf
                        <button type="submit" class="btn btn-outline-primary w-100 text-start">
                            <strong>{{ $account['label'] }}</strong>
                            <span class="d-block small">{{ $account['description'] }} ({{ $account['email'] }})</span>
                        </button>
                    </form>
                @endforeach

                <a class="btn btn-outline-secondary text-start"
                    href="{{ route('queue.public', \App\Support\Demo\SampleData::OFFICE_PUBLIC_ID) }}">
                    <strong>Návštěvník</strong>
                    <span class="d-block small">Vstup do virtuální fronty bez přihlášení</span>
                </a>
            </div>
        </div>
    @endif

    @if (session('status'))
        <div class="alert alert-success" role="status">{{ session('status') }}</div>
    @endif

    @if (app(\App\Support\InstallationState::class)->isCompleted())
        <livewire:auth.login />
    @else
        <x-installation-notice />
    @endif
@endsection
