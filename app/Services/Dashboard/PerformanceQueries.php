<?php

namespace App\Services\Dashboard;

use App\Models\BusinessSetting;
use App\Models\User;
use App\Services\Accounting\Decimal;
use App\Services\Finance\PaymentQueries;
use App\Services\Reports\AnalyticsQueries;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * S5 section 0, "business performance": the home page's money figures, in the book currency — PIs
 * confirmed this month (against the same days of last month) and this financial year, and money
 * received from clients this month. Read-only; a salesperson limited to their clients sees theirs.
 */
class PerformanceQueries
{
    public function __construct(private AnalyticsQueries $analytics, private PaymentQueries $payments) {}

    /**
     * @return array{book: string, month: string, month_count: int, last_month: string, change: ?int, year: string, year_from: string, received: ?string}
     */
    public function for(User $user): array
    {
        $today = CarbonImmutable::today();
        $monthStart = $today->startOfMonth();
        // The same days of last month, so a month half gone is compared fairly.
        $lastStart = $monthStart->subMonthNoOverflow();
        $lastEnd = $lastStart->addDays(min($today->day, $lastStart->daysInMonth) - 1);
        $yearFrom = BusinessSetting::current()->financialYearStart($today->toDateString());

        $month = $this->analytics->sales($monthStart->toDateString(), $today->toDateString(), $user);
        $last = $this->analytics->sales($lastStart->toDateString(), $lastEnd->toDateString(), $user);
        $year = $this->analytics->sales($yearFrom, $today->toDateString(), $user);
        $monthTotal = Decimal::sum($month->pluck('book'));
        $lastTotal = Decimal::sum($last->pluck('book'));

        $received = null;
        if ($user->can('payments.view')) {
            $query = DB::table('payments')->where('payments.kind', 'client_receipt')
                ->whereBetween('payments.paid_on', [$monthStart->toDateString(), $today->toDateString()]);
            $this->payments->whereEffective($query);
            $this->payments->whereVisibleTo($query, $user);
            // A reversal repeats its receipt: it takes it back.
            $received = Decimal::normalize((string) $query->sum(DB::raw('CASE WHEN payments.reverses_payment_id IS NULL THEN payments.book_amount ELSE -payments.book_amount END')));
        }

        return [
            'book' => $this->analytics->bookCurrency(),
            'month' => $monthTotal,
            'month_count' => $month->count(),
            'last_month' => $lastTotal,
            'change' => Decimal::isPositive($lastTotal) ? (int) round(((float) $monthTotal - (float) $lastTotal) * 100 / (float) $lastTotal) : null,
            'year' => Decimal::sum($year->pluck('book')),
            'year_from' => $yearFrom,
            'received' => $received,
        ];
    }
}
