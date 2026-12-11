<?php

namespace App\Models;

use App\Enums\AuditAction;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Who did something destructive, to what, and why. Append-only.
 *
 * @property int $id
 * @property int|null $user_id
 * @property string $actor_name
 * @property AuditAction $action
 * @property string $subject
 * @property string $reason
 * @property Carbon $created_at
 */
#[Fillable(['user_id', 'actor_name', 'action', 'subject', 'reason'])]
class AuditLog extends Model
{
    public const ?string UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['action' => AuditAction::class, 'created_at' => 'datetime'];
    }

    public static function record(User $actor, AuditAction $action, string $subject, string $reason): void
    {
        self::create([
            'user_id' => $actor->id,
            'actor_name' => $actor->name,
            'action' => $action,
            'subject' => mb_substr($subject, 0, 255),
            'reason' => $reason,
        ]);
    }
}
