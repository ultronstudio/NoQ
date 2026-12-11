<?php

namespace App\Support\Demo;

use App\Actions\Queue\CallNextEntry;
use App\Actions\Queue\CancelEntry;
use App\Actions\Queue\CloseQueueSession;
use App\Actions\Queue\CompleteEntry;
use App\Actions\Queue\JoinQueue;
use App\Actions\Queue\MarkEntryNoShow;
use App\Actions\Queue\OpenQueueSession;
use App\Actions\Queue\StartServingEntry;
use App\Enums\QueueOperationMode;
use App\Enums\Role;
use App\Enums\ServiceStrategy;
use App\Models\Organization;
use App\Models\QueueEntry;
use App\Models\QueueSession;
use App\Models\RoleAssignment;
use App\Models\ServicePoint;
use App\Models\User;
use App\Models\VirtualQueue;
use Illuminate\Support\Carbon;

/**
 * Fictitious queues for the staging and demo instances, built through the
 * real domain actions so that their history is consistent.
 */
final class SampleData
{
    /** Fixed public identifiers keep demo links and QR codes valid across resets. */
    public const string OFFICE_PUBLIC_ID = '01JD0000000000000000000001';

    public const string PICKUP_PUBLIC_ID = '01JD0000000000000000000002';

    public const string EVENT_PUBLIC_ID = '01JD0000000000000000000003';

    private int $organizationId;

    /**
     * The three people must already be members of the organization.
     */
    public function create(Organization $organization, User $owner, User $supervisor, User $worker): void
    {
        $this->organizationId = $organization->id;

        $office = $this->queue(self::OFFICE_PUBLIC_ID, $owner, [
            'name' => 'Studijní oddělení',
            'description' => 'Podání žádostí a konzultace ke studiu.',
            'max_waiting' => 40,
        ]);
        $counters = [
            $this->servicePoint($office, 'Přepážka 1', 'Přízemí, dveře 12', 1),
            $this->servicePoint($office, 'Přepážka 2', 'Přízemí, dveře 14', 2),
        ];
        $this->servicePoint($office, 'Přepážka 3', null, 3)->update(['is_active' => false]);

        $this->assign($office, $supervisor, Role::QueueSupervisor);
        $this->assign($office, $worker, Role::ServicePointWorker, $counters[0]);
        $this->assign($office, $supervisor, Role::ServicePointWorker, $counters[1]);

        $this->finishedRun($office, $owner, $counters[0]);

        $session = (new OpenQueueSession)($office, $owner);
        $this->visitors($session, 7);
        $this->serve((new CallNextEntry)($session, $supervisor, $counters[0]), $supervisor);
        (new StartServingEntry)((new CallNextEntry)($session, $worker, $counters[0]), $worker);
        (new CallNextEntry)($session, $supervisor, $counters[1]);
        (new CancelEntry)($session->entries()->where('number', 6)->firstOrFail(), reason: 'Změna plánů');

        $pickup = $this->queue(self::PICKUP_PUBLIC_ID, $owner, [
            'name' => 'Výdej dokumentů',
            'description' => 'Obsluha si vybírá lístek podle připravených dokumentů.',
            'ticket_prefix' => 'V',
            'start_number' => 100,
            'service_strategy' => ServiceStrategy::Manual,
        ]);
        $window = $this->servicePoint($pickup, 'Výdejní okénko', '1. patro', 1);
        $this->assign($pickup, $owner, Role::ServicePointWorker, $window);
        $this->visitors((new OpenQueueSession)($pickup, $owner), 3);

        $this->queue(self::EVENT_PUBLIC_ID, $owner, [
            'name' => 'Den otevřených dveří',
            'description' => 'Jednorázová akce s komentovanou prohlídkou.',
            'operation_mode' => QueueOperationMode::OneTime,
            'starts_at' => now()->addWeek()->setTime(8, 0),
            'ends_at' => now()->addWeek()->setTime(15, 0),
            'ticket_prefix' => 'D',
        ]);
    }

    /**
     * Yesterday's closed run, so the history pages have something to show.
     */
    private function finishedRun(VirtualQueue $queue, User $owner, ServicePoint $counter): void
    {
        $previousTestNow = Carbon::getTestNow();
        Carbon::setTestNow(now()->subDay());

        try {
            $session = (new OpenQueueSession)($queue, $owner);
            $this->visitors($session, 4);
            $this->serve((new CallNextEntry)($session, $owner, $counter), $owner);
            $this->serve((new CallNextEntry)($session, $owner, $counter), $owner);
            $absent = (new CallNextEntry)($session, $owner, $counter);
            Carbon::setTestNow(now()->addMinutes(config()->integer('noq.no_show.operator_after_minutes')));
            (new MarkEntryNoShow)($absent, $owner);
            (new CloseQueueSession)($session, $owner);
        } finally {
            Carbon::setTestNow($previousTestNow);
        }
    }

    private function serve(QueueEntry $entry, User $operator): void
    {
        (new CompleteEntry)((new StartServingEntry)($entry, $operator), $operator);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function queue(string $publicId, User $owner, array $attributes): VirtualQueue
    {
        $queue = new VirtualQueue($attributes + ['organization_id' => $this->organizationId, 'user_id' => $owner->id]);
        $queue->public_id = $publicId;
        $queue->save();

        return $queue;
    }

    private function servicePoint(VirtualQueue $queue, string $name, ?string $location, int $order): ServicePoint
    {
        return $queue->servicePoints()->create([
            'name' => $name,
            'location' => $location,
            'sort_order' => $order,
            'is_active' => true,
        ]);
    }

    private function assign(VirtualQueue $queue, User $user, Role $role, ?ServicePoint $point = null): void
    {
        RoleAssignment::create([
            'user_id' => $user->id,
            'role' => $role,
            'virtual_queue_id' => $queue->id,
            'service_point_id' => $point?->id,
        ]);
    }

    private function visitors(QueueSession $session, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            (new JoinQueue)($session);
        }
    }
}
