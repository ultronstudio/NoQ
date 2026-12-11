<nav class="navbar navbar-expand-lg bg-white border-bottom" data-bs-theme="light">
    <div class="container">
        <a href="{{ route('home') }}" class="navbar-brand p-0">
            @logo('auto', ['width' => 100])
        </a>

        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNavDropdown"
            aria-controls="navbarNavDropdown" aria-expanded="false" aria-label="Zobrazit navigaci">
            <span class="navbar-toggler-icon"></span>
        </button>

        <div class="collapse navbar-collapse" id="navbarNavDropdown">
            <ul class="navbar-nav">
                @auth
                    <li class="nav-item">
                        <a href="{{ route('dashboard') }}" class="nav-link {{ request()->routeIs('dashboard') ? 'text-primary' : '' }}">
                            Administrace
                        </a>
                    </li>
                    @can('manage-current-organization')
                        <li class="nav-item">
                            <a href="{{ route('organization.members') }}" class="nav-link {{ request()->routeIs('organization.member*') ? 'text-primary' : '' }}">
                                Uživatelé
                            </a>
                        </li>
                        <li class="nav-item">
                            <a href="{{ route('audit.index') }}" class="nav-link {{ request()->routeIs('audit.index') ? 'text-primary' : '' }}">
                                Záznamy
                            </a>
                        </li>
                        <li class="nav-item">
                            <a href="{{ route('organization.settings') }}" class="nav-link {{ request()->routeIs('organization.settings') ? 'text-primary' : '' }}">
                                Organizace
                            </a>
                        </li>
                    @endcan
                    @can('platform')
                        <li class="nav-item">
                            <a href="{{ route('platform.index') }}" class="nav-link {{ request()->routeIs('platform.*', 'users.*') ? 'text-primary' : '' }}">
                                Platforma
                            </a>
                        </li>
                    @endcan
                @endauth
            </ul>

            <div class="ms-auto d-flex align-items-center gap-2">
                @auth
                    <x-organization-switcher />

                    <a href="{{ route('account.password') }}" class="btn btn-link text-decoration-none">
                        Změnit heslo
                    </a>

                    <form method="POST" action="{{ route('logout') }}" class="m-0">
                        @csrf

                        <button type="submit" class="btn btn-outline-secondary">
                            Odhlásit se
                        </button>
                    </form>
                @else
                    <a href="{{ route('login') }}" class="btn btn-primary">
                        Přihlásit se
                    </a>
                @endauth
            </div>
        </div>
    </div>
</nav>
