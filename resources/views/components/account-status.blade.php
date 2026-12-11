@props(['user'])

@php
    [$class, $label] = match (true) {
        ! $user->isActive() => ['text-bg-secondary', 'Deaktivovaný'],
        $user->activation_pending => ['text-bg-warning', 'Čeká na aktivaci'],
        $user->password_reset_required => ['text-bg-warning', 'Čeká na nové heslo'],
        default => ['text-bg-success', 'Aktivní'],
    };
@endphp

<span {{ $attributes->class(['badge', $class]) }}>{{ $label }}</span>
