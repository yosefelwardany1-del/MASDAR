<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a container's loading plan (S5 1.6): the cartons of an order line meant to go into
 * the container. A working draft, changed until loading; written only by
 * App\Services\Shipping\ContainerPlanService.
 */
class ContainerPlanLine extends Model
{
    protected $guarded = ['id'];

    public function container(): BelongsTo
    {
        return $this->belongsTo(Container::class);
    }
}
