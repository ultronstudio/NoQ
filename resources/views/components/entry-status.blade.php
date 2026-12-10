{{-- "actor" distinguishes an automatic no-show from one confirmed by an operator. --}}
@props(['status', 'actor' => null])

<span {{ $attributes->class([
    'entry-status',
    'entry-status--'.$status->value,
    'entry-status--system' => $actor === \App\Enums\StatusChangeActor::System,
]) }}>{{ $status->label() }}</span>
