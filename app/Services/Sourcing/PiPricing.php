<?php

namespace App\Services\Sourcing;

use App\Services\Accounting\AccountingException;
use App\Services\Accounting\Decimal;
use App\Services\Accounting\Ledger;
use Illuminate\Validation\ValidationException;

/**
 * The 2026-11-23 meeting: a PI's price is the factory quote transformed — the factory's price in the
 * PI's currency, plus MASDAR's margin, plus any other cost per unit (trucking to port for FOB,
 * freight and insurance for CIF, storage …). Read-only arithmetic; the rates are the latest on or
 * before today (B08), crossed through the book currency.
 */
class PiPricing
{
    public function __construct(private Ledger $ledger) {}

    /**
     * @return array{rate: string, cost: string, margin: string, extra: string, price: string}
     *                                                                                         rate: PI currency units per factory currency unit; every amount per unit, in the PI's currency
     */
    public function price(string $factoryPrice, string $factoryCurrency, string $piCurrency, string $marginPercent, string $extraPerUnit): array
    {
        $rate = $this->crossRate($factoryCurrency, $piCurrency);
        $cost = Decimal::mul($factoryPrice, $rate, 6);
        $margin = Decimal::mul($cost, bcdiv(Decimal::normalize($marginPercent, 4), '100', 8), 6);
        $price = Decimal::round(Decimal::add(Decimal::add($cost, $margin, 6), $extraPerUnit, 6), 4);

        return [
            'rate' => $rate,
            'cost' => Decimal::round($cost, 4),
            'margin' => Decimal::round($margin, 4),
            'extra' => Decimal::round($extraPerUnit, 4),
            'price' => $price,
        ];
    }

    /** How many units of $to one unit of $from buys today. */
    public function crossRate(string $from, string $to): string
    {
        if ($from === $to) {
            return '1.000000';
        }
        $today = now()->toDateString();
        try {
            $fromBook = $this->ledger->rateOn($from, $today);
            $toBook = $this->ledger->rateOn($to, $today);
        } catch (AccountingException $e) {
            throw ValidationException::withMessages(['margin_percent' => $e->getMessage()]);
        }

        return bcdiv($fromBook, $toBook, 6);
    }
}
