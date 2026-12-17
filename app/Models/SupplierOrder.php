<?php

namespace App\Models;

use App\Models\Concerns\HasAttachments;
use App\Services\SupplierOrders\FollowUpBoard;
use App\Support\Access\Visibility;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * One factory's part of a client order — one row of the follow-up sheet (spec §5.3, S2).
 * Written only by App\Services\SupplierOrders\SupplierOrderService.
 */
class SupplierOrder extends Model
{
    use HasAttachments, HasFactory;

    public const STATUSES = ['open', 'completed', 'cancelled'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['confirmation_date' => 'date', 'delivery_date' => 'date', 'deposit_percent' => 'decimal:2', 'payment_days' => 'integer'];
    }

    /** What an order's files are (S7 2.6: the factory's packing photos and shipping marks are asked for by kind). */
    public function attachmentKinds(): array
    {
        return [
            'contract' => __('Order contract'), 'packing_photos' => __('Packing photos'), 'shipping_marks' => __('Shipping marks'),
            'tax_invoice' => __('Tax invoice'), 'document' => __('Document'),
        ];
    }

    /** When the factory is paid for goods received on $receivedOn, once a payment term is set. */
    public function paymentDueOn(\DateTimeInterface|string $receivedOn): ?Carbon
    {
        return $this->payment_days === null ? null : Carbon::parse($receivedOn)->startOfDay()->addDays($this->payment_days);
    }

    public function attachmentModule(): string
    {
        return 'supplier_orders';
    }

    /**
     * An order's files (the stamped contract names the factory and its prices) follow who may
     * see suppliers and supplier prices, and which orders the user may open at all.
     */
    public function attachmentAllows(User $user, string $level): bool
    {
        $screen = 'supplier_orders.'.($level === 'delete' ? 'edit' : $level);

        return $user->can($screen)
            && Visibility::canSeeSupplierPrices($user)
            && app(FollowUpBoard::class)->visibleTo($this, $user);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'supplier_id');
    }

    public function merchandiser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'merchandiser_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SupplierOrderLine::class);
    }

    public function stepEvents(): HasMany
    {
        return $this->hasMany(SupplierOrderStepEvent::class)->orderBy('id');
    }

    public function dateChanges(): HasMany
    {
        return $this->hasMany(SupplierOrderDateChange::class)->orderBy('id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    /**
     * The first delivery date the supplier promised: the first date the change history
     * starts from, else the current delivery date. Pass the order's changes (in id order) to
     * avoid a query.
     *
     * @param  Collection<int, SupplierOrderDateChange>|null  $changes
     */
    public function firstPromisedDate(?Collection $changes = null): ?Carbon
    {
        $changes ??= $this->dateChanges;
        foreach ($changes as $change) {
            if ($change->old_date !== null) {
                return $change->old_date;
            }
            if ($change->new_date !== null) {
                return $change->new_date;
            }
        }

        return $this->delivery_date;
    }

    /** S5 1.7: where its goods load — "At the factory", a warehouse's name, or null when not decided. */
    public function loadFromLabel(): ?string
    {
        return match ($this->load_from) {
            null => null,
            'factory' => __('At the factory'),
            default => Lookup::label('warehouse', $this->load_from),
        };
    }

    /** @return array<string, string> the choices: the factory, then each warehouse on the list */
    public static function loadFromOptions(): array
    {
        return ['factory' => __('At the factory')] + Lookup::options('warehouse');
    }
}
