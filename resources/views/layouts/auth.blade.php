<!doctype html>
<html lang="{{ config('metadata.language') }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    @include('partials.metadata')

    @vite(['resources/scss/app.scss', 'resources/js/app.js'])

    @livewireStyles
    @stack('styles')
</head>

<body class="auth-page">
    <x-instance-banner />

    <main class="auth-layout">
        <aside class="auth-side">
            <div class="auth-side__inner">
                <a href="{{ route('home') }}" class="auth-logo">
                    @logo('mono-white')
                </a>


                <div class="auth-side__content">
                    @yield('auth-title')

                    @hasSection('auth-info')
                        <div class="auth-side__info">
                            @yield('auth-info')
                        </div>
                    @endif
                </div>


                <div class="auth-side__footer">
                    <a href="{{ route('home') }}">
                        Zpět na hlavní stránku
                    </a>

                    <span>
                        <i class="fa-regular fa-copyright" aria-hidden="true"></i> {{ date('Y') }} <a href="https://petrvurm.cz?utm_source=noq" target="_blank"
                            rel="noopener">Petr Vurm</a>
                    </span>
                </div>
            </div>
        </aside>

        <section class="auth-main">
            <div class="auth-main__inner">
                @yield('content')
            </div>
        </section>
    </main>

    @livewireScripts
    @stack('scripts')
</body>

</html>
