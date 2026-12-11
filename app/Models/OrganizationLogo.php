<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Stored in the database, so it needs no public storage link and is covered by
 * the database backup.
 *
 * @property int $organization_id
 * @property string $mime
 * @property string $data Base64.
 * @property Carbon|null $updated_at
 */
#[Fillable(['organization_id', 'mime', 'data'])]
class OrganizationLogo extends Model
{
    public const ?string CREATED_AT = null;

    protected $primaryKey = 'organization_id';

    public $incrementing = false;
}
