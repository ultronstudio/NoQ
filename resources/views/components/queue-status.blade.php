@props(['session' => null, 'archived' => false])

@if ($archived)
    <span {{ $attributes->class(['queue-status', 'queue-status--archived']) }}>Archivovaná</span>
@elseif ($session?->status === \App\Enums\QueueSessionStatus::Open)
    <span {{ $attributes->class(['queue-status', 'queue-status--open']) }}>Otevřená</span>
@elseif ($session?->status === \App\Enums\QueueSessionStatus::Paused)
    <span {{ $attributes->class(['queue-status', 'queue-status--paused']) }}>Pozastavená</span>
@else
    <span {{ $attributes->class(['queue-status', 'queue-status--closed']) }}>Zavřená</span>
@endif
