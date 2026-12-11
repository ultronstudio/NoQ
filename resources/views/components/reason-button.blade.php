{{-- Destructive action: asks for a mandatory reason, then calls the Livewire
     method with it as the last argument. Render it only when the action is
     possible; the server checks both the action and the reason again. --}}
@props(['method', 'title', 'reasons', 'args' => [], 'text' => '', 'confirm' => 'Potvrdit'])

<button type="button" {{ $attributes->class(['btn']) }}
    wire:loading.attr="disabled"
    x-on:click="confirmWithReason({
        title: @js($title),
        text: @js($text),
        confirm: @js($confirm),
        reasons: @js($reasons),
    }).then((reason) => reason && $wire.$call(@js($method), ...@js(array_values($args)), reason).catch(() => {}))">{{ $slot }}</button>
