<?php

namespace App\Services\Compliance;

use App\Models\BusinessSetting;
use App\Models\ProductCertificate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Where an item's SABER certificate stands (spec §5.10, S7 2.2, 2.4, 6). A PC is issued for an
 * item made by a factory: the current one for (item, factory) is the newest not voided, and one
 * recorded without a factory stands for the item from any factory. Read-only.
 */
class CertificateQueries
{
    public const VALID = 'valid';

    public const EXPIRING = 'expiring';

    public const EXPIRED = 'expired';

    public const MISSING = 'missing';

    /** The current certificate of an item from a factory: the factory's own first, then one for any factory. */
    public function current(int $productId, ?int $supplierId): ?ProductCertificate
    {
        $query = ProductCertificate::query()->where('product_id', $productId)->whereNull('voided_at');
        if ($supplierId !== null) {
            $own = (clone $query)->where('supplier_id', $supplierId)->orderByDesc('id')->first();
            if ($own) {
                return $own;
            }
        }

        return $query->whereNull('supplier_id')->orderByDesc('id')->first();
    }

    /**
     * The state of an item's certificate on a date: valid, expiring (within the warning days of
     * Lists & options), expired or missing.
     *
     * @return array{state: string, certificate: ?ProductCertificate}
     */
    public function stateFor(int $productId, ?int $supplierId, ?string $onDate = null): array
    {
        $certificate = $this->current($productId, $supplierId);
        $on = $onDate ?? Carbon::today()->toDateString();
        if (! $certificate) {
            return ['state' => self::MISSING, 'certificate' => null];
        }
        $expires = $certificate->expires_on->toDateString();
        if ($expires < $on) {
            return ['state' => self::EXPIRED, 'certificate' => $certificate];
        }
        $warnFrom = Carbon::parse($on)->addDays(BusinessSetting::current()->pc_warning_days)->toDateString();

        return ['state' => $expires <= $warnFrom ? self::EXPIRING : self::VALID, 'certificate' => $certificate];
    }

    /**
     * Current certificates of active items that need one, expired or expiring within the warning
     * days, each with the clients who have the item on an open order (a current PI not cancelled
     * whose cartons are not all loaded): S7 tells them and the staff that a new PC is needed.
     */
    public function expiring(int $limit = 50): Collection
    {
        $today = Carbon::today()->toDateString();
        $until = Carbon::today()->addDays(BusinessSetting::current()->pc_warning_days)->toDateString();

        $rows = collect(DB::select(<<<'SQL'
            SELECT c.id, c.number, c.expires_on, c.supplier_id, p.id AS product_id, p.code, p.name,
                   (c.expires_on - ?::date) AS days_left
            FROM product_certificates c
            JOIN products p ON p.id = c.product_id
            WHERE c.voided_at IS NULL AND p.active AND p.needs_pc AND c.expires_on <= ?
              AND NOT EXISTS (
                  SELECT 1 FROM product_certificates n
                  WHERE n.product_id = c.product_id AND n.supplier_id IS NOT DISTINCT FROM c.supplier_id
                    AND n.voided_at IS NULL AND n.id > c.id)
            ORDER BY c.expires_on, p.code
            LIMIT ?
        SQL, [$today, $until, $limit]));

        return $rows->map(function ($row) {
            $row->client_ids = $this->clientsWithOpenOrders((int) $row->product_id);

            return $row;
        });
    }

    /** @return list<int> clients with the item on a current, live PI whose cartons are not all loaded */
    public function clientsWithOpenOrders(int $productId): array
    {
        return array_map('intval', DB::table('pi_lines as l')
            ->join('proforma_invoices as pi', 'pi.id', '=', 'l.proforma_invoice_id')
            ->where('l.product_id', $productId)
            ->where('pi.is_current', true)
            ->whereIn('pi.status', ['draft', 'issued', 'accepted', 'confirmed'])
            ->whereRaw('l.cartons > (SELECT COALESCE(SUM(cl.cartons), 0) FROM supplier_order_lines sol JOIN container_loads cl ON cl.supplier_order_line_id = sol.id WHERE sol.pi_line_id = l.id)')
            ->distinct()->pluck('pi.client_id')->all());
    }
}
