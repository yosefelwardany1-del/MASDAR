<?php

namespace App\Models;

use App\Models\Concerns\HasAttachments;
use App\Services\Shipping\ShippingQueries;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A container of a shipment: its status is its latest event; its contents are its loads.
 * Written only by App\Services\Shipping\ShipmentService.
 */
class Container extends Model
{
    use HasAttachments, HasFactory;

    protected $guarded = ['id'];

    public function attachmentModule(): string
    {
        return 'containers';
    }

    /** A container's files follow the screen and which containers the user may open (own clients). */
    public function attachmentAllows(User $user, string $level): bool
    {
        $screen = 'containers.'.($level === 'delete' ? 'edit' : $level);

        return $user->can($screen) && app(ShippingQueries::class)->canSeeContainer($user, $this);
    }

    /**
     * S7 2.13: what the container's files are. The release documents are what the client needs to
     * clear the goods; staff are told to prepare them before the container arrives.
     */
    public function attachmentKinds(): array
    {
        return [
            'bl' => __('Bill of lading'), 'release_documents' => __('Release documents'), 'document' => __('Document'),
        ];
    }

    /** S7 2.10: the client the container is for. */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'client_id');
    }

    /** S7 2.10: permissions for other clients' goods to go in. */
    public function permissions(): HasMany
    {
        return $this->hasMany(ContainerPermission::class)->orderBy('id');
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(ContainerEvent::class)->orderBy('id');
    }

    public function loads(): HasMany
    {
        return $this->hasMany(ContainerLoad::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** The container's current status: its latest event (I8), correction or not. */
    public function latestEvent(): HasOne
    {
        return $this->hasOne(ContainerEvent::class)->latestOfMany('id');
    }
}
