<ul class="nav nav-pills mb-4">
    <li class="nav-item"><a class="nav-link {{ request()->routeIs('platform.index', 'platform.organization') ? 'active' : '' }}" href="{{ route('platform.index') }}">Organizace</a></li>
    <li class="nav-item"><a class="nav-link {{ request()->routeIs('users.*') ? 'active' : '' }}" href="{{ route('users.index') }}">Účty</a></li>
    <li class="nav-item"><a class="nav-link {{ request()->routeIs('platform.audit') ? 'active' : '' }}" href="{{ route('platform.audit') }}">Záznamy platformy</a></li>
</ul>
