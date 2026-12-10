<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One weekly opening interval of a recurring VirtualQueue, in the queue's
 * local time.
 *
 * @property int $id
 * @property int $virtual_queue_id
 * @property int $weekday
 * @property string $opens_at
 * @property string $closes_at
 */
#[Fillable(['virtual_queue_id', 'weekday', 'opens_at', 'closes_at'])]
class QueueOpeningHour extends Model
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['weekday' => 'integer'];
    }

    /**
     * @return BelongsTo<VirtualQueue, $this>
     */
    public function virtualQueue(): BelongsTo
    {
        return $this->belongsTo(VirtualQueue::class);
    }
}
