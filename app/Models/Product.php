<?php

namespace App\Models;

use App\Models\Concerns\HasAttachments;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A catalog item with its photo and carton spec (spec §3.2), and what S7 asks of it (§5.10):
 * whether it needs a SABER product certificate (PC), a sample before or after production, a
 * design, and the supplier's packing photos and shipping marks. Its archive (designs, documents)
 * is its attachments. Written only by App\Services\Products\ProductService; its certificates by
 * App\Services\Compliance\CertificateService.
 */
class Product extends Model
{
    use HasAttachments, HasFactory;

    protected $guarded = ['id'];

    /** What S7 asks of an item (spec §5.10, 2.2), each a check box on the item and on a PI line. */
    public const REQUIREMENTS = [
        'needs_pc' => 'Needs a SABER product certificate (PC)',
        'sample_before' => 'Needs a sample before production',
        'sample_after' => 'Needs a sample after production',
        'needs_design' => 'Needs a design',
        'needs_marks' => 'Needs packing photos and shipping marks from the supplier',
    ];

    protected function casts(): array
    {
        return [
            'qty_per_carton' => 'decimal:4', 'cbm_per_carton' => 'decimal:4', 'kg_per_carton' => 'decimal:4',
            'carton_length_cm' => 'decimal:4', 'carton_width_cm' => 'decimal:4', 'carton_height_cm' => 'decimal:4',
            'supplier_price' => 'decimal:4', 'sale_price' => 'decimal:4', 'active' => 'boolean',
            'needs_pc' => 'boolean', 'sample_before' => 'boolean', 'sample_after' => 'boolean',
            'needs_design' => 'boolean', 'needs_marks' => 'boolean',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'supplier_id');
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(ProductCertificate::class)->orderByDesc('id');
    }

    public function attachmentModule(): string
    {
        return 'products';
    }

    /** @return array<string, string> the kinds of document an item's archive keeps (S7 2.2) */
    public function attachmentKinds(): array
    {
        return ['design' => __('Design'), 'certificate' => __('Certificate'), 'document' => __('Document')];
    }
}
