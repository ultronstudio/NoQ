{{-- A button that asks for confirmation before calling a Livewire action.
     "action" is always built by the server, never from user input. --}}
@props(['action', 'title', 'text', 'confirm' => 'Potvrdit'])

<button type="button" {{ $attributes->class(['btn']) }}
    wire:loading.attr="disabled"
    x-on:click="Swal.fire({
        titleText: @js($title),
        text: @js($text),
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: @js($confirm),
        cancelButtonText: 'Zpět',
        confirmButtonColor: '#dc3545',
    }).then((result) => {
        if (result.isConfirmed) {
            $wire.{{ $action }}
        }
    })">{{ $slot }}</button>
