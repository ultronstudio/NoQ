<?php

namespace App\Livewire\Queue;

use App\Enums\NumberResetRule;
use App\Enums\QueueOperationMode;
use App\Enums\ServiceStrategy;
use App\Models\VirtualQueue;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Full configuration of a VirtualQueue. Every setting here is enforced by
 * the domain actions, not just displayed.
 */
class Settings extends Component
{
    private const string DATETIME_INPUT = 'Y-m-d\TH:i';

    #[Locked]
    public int $virtualQueueId;

    public string $name = '';

    public string $description = '';

    public ?int $maxWaiting = null;

    public string $operationMode = '';

    public string $timezone = '';

    public string $startsAt = '';

    public string $endsAt = '';

    /** @var array<int, array{enabled: bool, from: string, to: string}> */
    public array $hours = [];

    public bool $autoSession = false;

    public ?int $startNumber = 1;

    public string $numberReset = '';

    public string $ticketPrefix = '';

    public string $serviceStrategy = '';

    public function mount(VirtualQueue $virtualQueue): void
    {
        $this->authorize('update', $virtualQueue);

        $this->virtualQueueId = $virtualQueue->id;
        $this->name = $virtualQueue->name;
        $this->description = $virtualQueue->description ?? '';
        $this->maxWaiting = $virtualQueue->max_waiting;
        $this->operationMode = $virtualQueue->operation_mode->value;
        $this->timezone = $virtualQueue->timezone;
        $this->startsAt = $this->toInput($virtualQueue->starts_at, $virtualQueue->timezone);
        $this->endsAt = $this->toInput($virtualQueue->ends_at, $virtualQueue->timezone);
        $this->autoSession = $virtualQueue->auto_session;
        $this->startNumber = $virtualQueue->start_number;
        $this->numberReset = $virtualQueue->number_reset->value;
        $this->ticketPrefix = $virtualQueue->ticket_prefix ?? '';
        $this->serviceStrategy = $virtualQueue->service_strategy->value;

        foreach (range(1, 7) as $weekday) {
            $stored = $virtualQueue->openingHours->firstWhere('weekday', $weekday);
            $this->hours[$weekday] = [
                'enabled' => $stored !== null,
                'from' => $stored !== null ? $stored->opens_at : '08:00',
                'to' => $stored !== null ? $stored->closes_at : '16:00',
            ];
        }
    }

    public function save(): RedirectResponse
    {
        $virtualQueue = $this->virtualQueue();

        $this->authorize('update', $virtualQueue);
        abort_if($virtualQueue->isArchived(), 403, 'Archivovanou frontu nelze upravovat.');

        $data = $this->validate($this->rules(), $this->messages());
        $oneTime = $data['operationMode'] === QueueOperationMode::OneTime->value;
        $openingHours = $oneTime ? [] : $this->openingHours();
        $startsAt = $oneTime ? $this->fromInput($this->startsAt) : null;
        $endsAt = $oneTime ? $this->fromInput($this->endsAt) : null;

        if ($startsAt !== null && $endsAt !== null && $endsAt <= $startsAt) {
            throw ValidationException::withMessages(['endsAt' => 'Konec musí být později než začátek.']);
        }

        if ($data['autoSession'] && ($oneTime ? $startsAt === null || $endsAt === null : $openingHours === [])) {
            throw ValidationException::withMessages([
                'autoSession' => $oneTime
                    ? 'Pro automatický provoz vyplňte začátek i konec.'
                    : 'Pro automatický provoz zadejte provozní dobu alespoň jednoho dne.',
            ]);
        }

        DB::transaction(function () use ($virtualQueue, $data, $startsAt, $endsAt, $openingHours): void {
            VirtualQueue::query()->whereKey($virtualQueue->id)->lockForUpdate()->firstOrFail();

            $virtualQueue->update([
                'name' => $data['name'],
                'description' => $data['description'] ?: null,
                'max_waiting' => $data['maxWaiting'],
                'operation_mode' => $data['operationMode'],
                'timezone' => $data['timezone'],
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'auto_session' => $data['autoSession'],
                'start_number' => $data['startNumber'],
                'number_reset' => $data['numberReset'],
                'ticket_prefix' => $data['ticketPrefix'] ?: null,
                'service_strategy' => $data['serviceStrategy'],
            ]);

            $virtualQueue->openingHours()->delete();
            $virtualQueue->openingHours()->createMany($openingHours);
        });

        return redirect()->route('queue.show', $virtualQueue);
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'maxWaiting' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'operationMode' => ['required', Rule::enum(QueueOperationMode::class)],
            'timezone' => ['required', 'timezone:all'],
            'startsAt' => ['nullable', 'date_format:'.self::DATETIME_INPUT],
            'endsAt' => ['nullable', 'date_format:'.self::DATETIME_INPUT],
            'autoSession' => ['boolean'],
            'startNumber' => ['required', 'integer', 'min:1', 'max:1000000'],
            'numberReset' => ['required', Rule::enum(NumberResetRule::class)],
            'ticketPrefix' => ['nullable', 'string', 'max:5', 'regex:/^[\p{L}\p{N}\-]+$/u'],
            'serviceStrategy' => ['required', Rule::enum(ServiceStrategy::class)],
            'hours.*.enabled' => ['boolean'],
            'hours.*.from' => ['required', 'date_format:H:i'],
            'hours.*.to' => ['required', 'date_format:H:i'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'name.required' => 'Zadejte název fronty.',
            'name.max' => 'Název smí mít nejvýše 120 znaků.',
            'description.max' => 'Popis smí mít nejvýše 500 znaků.',
            'maxWaiting.integer' => 'Maximální počet čekajících musí být celé číslo.',
            'maxWaiting.min' => 'Maximální počet čekajících musí být alespoň 1.',
            'ticketPrefix.regex' => 'Prefix smí obsahovat jen písmena, číslice a pomlčku.',
            'ticketPrefix.max' => 'Prefix smí mít nejvýše 5 znaků.',
        ];
    }

    /**
     * @return list<array{weekday: int, opens_at: string, closes_at: string}>
     */
    private function openingHours(): array
    {
        $result = [];

        foreach (range(1, 7) as $weekday) {
            $day = $this->hours[$weekday] ?? null;

            if (! ($day['enabled'] ?? false)) {
                continue;
            }

            if ($day['to'] <= $day['from']) {
                throw ValidationException::withMessages(["hours.{$weekday}.to" => 'Konec musí být později než začátek.']);
            }

            $result[] = ['weekday' => $weekday, 'opens_at' => $day['from'], 'closes_at' => $day['to']];
        }

        return $result;
    }

    private function toInput(?\DateTimeInterface $moment, string $timezone): string
    {
        return $moment === null ? '' : Carbon::instance($moment)->setTimezone($timezone)->format(self::DATETIME_INPUT);
    }

    private function fromInput(string $value): ?Carbon
    {
        return $value === '' ? null : Carbon::createFromFormat('!'.self::DATETIME_INPUT, $value, $this->timezone)?->utc();
    }

    private function virtualQueue(): VirtualQueue
    {
        return VirtualQueue::query()->findOrFail($this->virtualQueueId);
    }

    public function render(): View
    {
        $virtualQueue = $this->virtualQueue();

        $this->authorize('update', $virtualQueue);

        return view('livewire.queue.settings', [
            'virtualQueue' => $virtualQueue,
            'timezones' => timezone_identifiers_list(),
            'hasActiveSession' => $virtualQueue->activeSession()->exists(),
        ]);
    }
}
