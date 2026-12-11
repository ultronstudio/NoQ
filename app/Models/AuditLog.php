<?php

namespace App\Models;

use App\Enums\AuditAction;
use App\Support\Tenancy\Tenancy;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Who did something destructive, to what, and why. Append-only.
 *
 * A record belongs to one organization, or to the platform (is_platform), and
 * is only ever shown there.
 *
 * @property int $id
 * @property int|null $organization_id
 * @property bool $is_platform
 * @property int|null $user_id
 * @property string $actor_name
 * @property AuditAction $action
 * @property string $subject
 * @property string $reason
 * @property Carbon $created_at
 */
#[Fillable(['organization_id', 'is_platform', 'user_id', 'actor_name', 'action', 'subject', 'reason'])]
class AuditLog extends Model
{
    public const ?string UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['action' => AuditAction::class, 'created_at' => 'datetime', 'is_platform' => 'boolean'];
    }

    /**
     * @param  User|null  $actor  Null for the system itself.
     * @param  int|null  $organizationId  Null for a platform event.
     */
    public static function record(?User $actor, AuditAction $action, string $subject, string $reason, ?int $organizationId): void
    {
        $name = $actor === null ? 'Systém' : $actor->name;

        // An administrator working inside somebody else's organization is always named as such.
        if ($actor !== null && $organizationId !== null && app(Tenancy::class)->supportOrganizationId($actor) === $organizationId) {
            $name .= ' (správce platformy)';
        }

        self::create([
            'organization_id' => $organizationId,
            'is_platform' => $organizationId === null,
            'user_id' => $actor?->id,
            'actor_name' => mb_substr($name, 0, 255),
            'action' => $action,
            'subject' => mb_substr($subject, 0, 255),
            'reason' => mb_substr($reason, 0, 500),
        ]);
    }

    /**
     * Something that happened to an account as a whole: recorded for the
     * platform and for every organization the account belongs to.
     */
    public static function recordForAccount(?User $actor, AuditAction $action, User $account, string $reason, ?string $subject = null): void
    {
        $subject ??= $account->email;

        self::record($actor, $action, $subject, $reason, null);

        foreach ($account->memberships()->pluck('organization_id') as $organizationId) {
            self::record($actor, $action, $subject, $reason, (int) $organizationId);
        }
    }
}
