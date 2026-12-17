<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * S7 2.10: a permission for another client's goods to go into a container — management's, or the
 * container's client's agreement (who agreed, when). Append-only (trigger); written only by
 * Shipping\ContainerPermissionService.
 */
class ContainerPermission extends Model
{
    public const KINDS = ['management' => 'Management', 'client' => 'The client'];

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['given_on' => 'date'];

    public function container(): BelongsTo
    {
        return $this->belongsTo(Container::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'client_id');
    }

    public function giver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'given_by');
    }
}
