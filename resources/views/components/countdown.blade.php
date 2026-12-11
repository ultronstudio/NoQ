@props(['until'])

@php $seconds = max(0, (int) ceil(now()->diffInSeconds($until, false))); @endphp

<span {{ $attributes->class(['text-nowrap']) }}>
    <i class="fa-regular fa-clock" aria-hidden="true"></i>
    <span role="timer" data-countdown="{{ $seconds }}">{{ gmdate('i:s', $seconds) }}</span>
</span>
