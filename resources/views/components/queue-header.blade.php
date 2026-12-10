@props(['virtualQueue'])

<div class="mb-4">
    <div class="d-flex align-items-center gap-2 flex-wrap mt-1">
        <h1 class="h2 mb-0 text-break">{{ $virtualQueue->name }}</h1>

        @if ($virtualQueue->isArchived())
            <x-queue-status archived />
        @endif
    </div>

    @if ($virtualQueue->description)
        <p class="text-body-secondary mb-0 text-break">{{ $virtualQueue->description }}</p>
    @endif

    @can('update', $virtualQueue)
        <nav class="mt-3" aria-label="Správa fronty">
            <ul class="nav nav-tabs">
                @foreach ([
                    'queue.show' => 'Odbavování',
                    'queue.service-points' => 'Obslužná místa',
                    'queue.settings' => 'Nastavení',
                    'queue.access' => 'Přístupy',
                    'queue.sessions' => 'Historie',
                ] as $route => $label)
                    @php $current = request()->routeIs($route) || ($route === 'queue.sessions' && request()->routeIs('queue.session')); @endphp
                    <li class="nav-item">
                        <a class="nav-link {{ $current ? 'active' : '' }}" href="{{ route($route, $virtualQueue) }}"
                            @if ($current) aria-current="page" @endif>{{ $label }}</a>
                    </li>
                @endforeach
            </ul>
        </nav>
    @endcan
</div>
