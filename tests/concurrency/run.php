<?php

/**
 * Real concurrency test: many separate PHP processes, each with its own
 * database connection, hit the domain actions at the same instant.
 *
 * Usage: configure DB_* for a THROWAWAY database whose name contains
 * "concurrency", then run `php tests/concurrency/run.php`. The database is
 * wiped (migrate:fresh).
 */

use App\Actions\Organizations\ChangeOrganizationStatus;
use App\Actions\Organizations\Memberships;
use App\Actions\Queue\ArchiveQueue;
use App\Actions\Queue\CallNextEntry;
use App\Actions\Queue\CloseQueueSession;
use App\Actions\Queue\JoinQueue;
use App\Actions\Queue\OpenQueueSession;
use App\Actions\Users\AccountLinks;
use App\Actions\Users\UserAdministration;
use App\Enums\AccountLinkPurpose;
use App\Enums\OrganizationStatus;
use App\Enums\QueueEntryStatus;
use App\Enums\QueueSessionStatus;
use App\Exceptions\Queue\QueueDomainException;
use App\Exceptions\UserAdministrationException;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\QueueEntry;
use App\Models\QueueSession;
use App\Models\ServicePoint;
use App\Models\User;
use App\Models\VirtualQueue;
use Database\Factories\OrganizationFactory;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$database = (string) DB::connection()->getDatabaseName();

if (! str_contains(basename($database), 'concurrency')) {
    fwrite(STDERR, "Refusing to wipe [{$database}]: the database name must contain \"concurrency\".\n");
    exit(2);
}

// ---------------------------------------------------------------- worker ---

if (($argv[1] ?? '') === 'worker') {
    [, , $operation, $first, $second, $startAt] = $argv;
    DB::connection()->getPdo();
    @time_sleep_until((float) $startAt);

    try {
        match ($operation) {
            'join' => (new JoinQueue)(QueueSession::findOrFail($first), $second === '-' ? null : $second),
            'call' => (new CallNextEntry)(QueueSession::findOrFail($first), candidates: ServicePoint::query()->get()->where('virtual_queue_id', (int) $second)->toBase()),
            'call-without-point' => (new CallNextEntry)(QueueSession::findOrFail($first)),
            'open' => (new OpenQueueSession)(VirtualQueue::findOrFail($first), User::findOrFail($second)),
            'close' => (new CloseQueueSession)(QueueSession::findOrFail($first), User::findOrFail($second)),
            'archive' => (new ArchiveQueue)(VirtualQueue::findOrFail($first), User::findOrFail($second), true),
            'deactivate' => app(UserAdministration::class)->deactivate(User::findOrFail($first), User::findOrFail($second)),
            'archive-organization' => app(ChangeOrganizationStatus::class)(
                Organization::findOrFail($first), OrganizationStatus::Archived, User::findOrFail($second), 'race'),
            'remove-admin' => app(Memberships::class)->remove(
                Organization::query()->where('slug', 'default')->firstOrFail(), User::findOrFail($first), User::findOrFail($second), 'race'),
            'use-link' => app(AccountLinks::class)->use((int) $first, AccountLinkPurpose::Invitation, $second, 'Soubezne-Heslo-123')
                ?? throw new UserAdministrationException('used'),
        };
        echo 'ok';
    } catch (QueueDomainException|UserAdministrationException $e) {
        echo 'refused';
    } catch (Throwable $e) {
        echo 'error: '.$e::class.': '.$e->getMessage();
    }

    exit(0);
}

// --------------------------------------------------------------- harness ---

/**
 * @param  list<array{0: string, 1: int|string, 2?: int|string}>  $jobs
 * @return array<string, int> Outcome => count.
 */
function race(array $jobs): array
{
    $startAt = (string) (microtime(true) + 3.0);
    $running = [];

    foreach ($jobs as $job) {
        $command = [PHP_BINARY, __FILE__, 'worker', $job[0], (string) $job[1], (string) ($job[2] ?? '-'), $startAt];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $running[] = [$process, $pipes];
    }

    $outcomes = [];

    foreach ($running as [$process, $pipes]) {
        $output = trim((string) stream_get_contents($pipes[1]).(string) stream_get_contents($pipes[2]));
        proc_close($process);
        $outcomes[$output] = ($outcomes[$output] ?? 0) + 1;
    }

    return $outcomes;
}

$failures = 0;

function check(string $name, bool $passed, array $outcomes): void
{
    global $failures;
    $failures += $passed ? 0 : 1;
    echo ($passed ? 'PASS' : 'FAIL')."  {$name}  ".json_encode($outcomes)."\n";
}

function noErrors(array $outcomes): bool
{
    return array_diff(array_keys($outcomes), ['ok', 'refused']) === [];
}

// The upgrade from the single-organization release, on this database server.
Artisan::call('db:wipe', ['--force' => true]);
(require __DIR__.'/../upgrade/seed_previous_release.php')();
Artisan::call('migrate', ['--force' => true]);
$problems = (require __DIR__.'/../upgrade/verify_organizations.php')();
check('upgrade keeps existing data', $problems === [], $problems);
Artisan::call('migrate:rollback', ['--step' => 1, '--force' => true]);
Artisan::call('migrate', ['--force' => true]);
check('the migration can be rolled back and reapplied', DB::table('queue_entries')->count() === 2, []);

$workers = (int) (getenv('WORKERS') ?: 20);
$rounds = (int) (getenv('ROUNDS') ?: 3);

Artisan::call('migrate:fresh', ['--force' => true]);
echo 'Driver: '.DB::connection()->getDriverName().", {$workers} workers, {$rounds} rounds\n";

for ($round = 1; $round <= $rounds; $round++) {
    echo "--- round {$round}\n";
    $owner = User::factory()->create();
    $newSession = function (array $attributes = []) use ($owner): array {
        $queue = VirtualQueue::factory()->for($owner)->create($attributes);

        return [$queue, (new OpenQueueSession)($queue, $owner)];
    };

    [, $session] = $newSession();
    $outcomes = race(array_fill(0, $workers, ['join', $session->id]));
    $numbers = $session->entries()->pluck('number')->sort()->values()->all();
    check('unique ticket numbers', noErrors($outcomes) && $numbers === range(1, $workers), $outcomes);

    [, $session] = $newSession(['max_waiting' => 5]);
    $outcomes = race(array_fill(0, $workers, ['join', $session->id]));
    check('capacity is never exceeded', noErrors($outcomes) && $session->entries()->count() === 5, $outcomes);

    [, $session] = $newSession();
    $token = bin2hex(random_bytes(32));
    $outcomes = race(array_fill(0, $workers, ['join', $session->id, $token]));
    check('same visitor gets one ticket', noErrors($outcomes) && $session->entries()->count() === 1, $outcomes);

    [$queue, $session] = $newSession();
    ServicePoint::factory()->count(3)->staffed()->for($queue)->create();
    QueueEntry::factory()->count($workers)->for($session, 'session')->sequence(fn ($s) => ['number' => $s->index + 1])->create();
    $outcomes = race(array_fill(0, $workers, ['call', $session->id, $queue->id]));
    $called = $session->entries()->where('status', QueueEntryStatus::Called)->get();
    check('one visitor per service point', noErrors($outcomes) && $called->count() === 3 && $called->pluck('service_point_id')->unique()->count() === 3, $outcomes);

    [, $session] = $newSession();
    QueueEntry::factory()->count($workers)->for($session, 'session')->sequence(fn ($s) => ['number' => $s->index + 1])->create();
    $outcomes = race(array_fill(0, $workers, ['call-without-point', $session->id]));
    $history = DB::table('queue_entry_status_changes')->where('to_status', 'called')
        ->whereIn('queue_entry_id', $session->entries()->pluck('id'));
    check('no entry is called twice', noErrors($outcomes) && (clone $history)->count() === $workers
        && $history->distinct()->count('queue_entry_id') === $workers, $outcomes);

    $queue = VirtualQueue::factory()->for($owner)->create();
    $outcomes = race(array_fill(0, $workers, ['open', $queue->id, $owner->id]));
    check('one active run per queue', noErrors($outcomes) && $queue->sessions()->count() === 1, $outcomes);

    foreach (['close', 'archive'] as $operation) {
        [$queue, $session] = $newSession();
        $jobs = array_fill(0, $workers, ['join', $session->id]);
        array_splice($jobs, intdiv($workers, 2), 0, [[$operation, $operation === 'close' ? $session->id : $queue->id, $owner->id]]);
        $outcomes = race($jobs);
        check("no ticket is left waiting after {$operation} racing joins", noErrors($outcomes)
            && $session->refresh()->status === QueueSessionStatus::Closed
            && ! $session->entries()->where('status', QueueEntryStatus::Waiting)->exists(), $outcomes);
    }

    $invited = app(UserAdministration::class)->invite('Pozvaný', "pozvany{$round}@example.test");
    $url = app(AccountLinks::class)->handOver($invited, AccountLinkPurpose::Invitation);
    $outcomes = race(array_fill(0, $workers, ['use-link', $invited->id, basename($url)]));
    check('an invitation works exactly once', noErrors($outcomes) && ($outcomes['ok'] ?? 0) === 1
        && ! $invited->refresh()->activation_pending, $outcomes);

    $organization = Organization::factory()->create();
    $queues = VirtualQueue::factory()->count(5)->for($owner)->create(['organization_id' => $organization->id]);
    $jobs = $queues->map(fn (VirtualQueue $queue) => ['open', $queue->id, $owner->id])->all();
    array_splice($jobs, 2, 0, [['archive-organization', $organization->id, $owner->id]]);
    $outcomes = race($jobs);
    check('nothing stays open in an archived organization', noErrors($outcomes)
        && ! QueueSession::query()->whereIn('virtual_queue_id', $queues->modelKeys())->where('status', '!=', QueueSessionStatus::Closed)->exists(), $outcomes);

    $default = OrganizationFactory::default();
    Membership::query()->where('organization_id', $default->id)->update(['role' => 'member']);
    [$a, $b] = User::factory()->count(2)->create()->all();
    Membership::query()->where('organization_id', $default->id)->whereIn('user_id', [$a->id, $b->id])->update(['role' => 'admin']);
    $outcomes = race([['remove-admin', $a->id, $b->id], ['remove-admin', $b->id, $a->id]]);
    check('two admins cannot remove each other', noErrors($outcomes)
        && Membership::query()->where('organization_id', $default->id)->where('role', 'admin')->count() === 1, $outcomes);

    User::query()->update(['is_super_admin' => false]);
    [$a, $b] = User::factory()->count(2)->create(['is_super_admin' => true])->all();
    $outcomes = race([['deactivate', $a->id, $b->id], ['deactivate', $b->id, $a->id]]);
    $left = User::query()->where('is_super_admin', true)->whereNull('deactivated_at')->count();
    check('two admins cannot deactivate each other', noErrors($outcomes) && $left === 1, $outcomes);
}

echo $failures === 0 ? "ALL PASSED\n" : "{$failures} FAILED\n";
exit($failures === 0 ? 0 : 1);
