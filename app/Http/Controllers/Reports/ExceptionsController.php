<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\BusinessSetting;
use App\Services\Orders\OrderBoard;
use App\Services\Reports\ExceptionsReport;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * S7 section 6: the exceptions report. Sign-in only; each part shows only to those whose screens
 * cover it (ExceptionsReport::for), so a person sees the exceptions of their own work.
 */
class ExceptionsController extends Controller
{
    public function index(Request $request, ExceptionsReport $report): View
    {
        $parts = $report->for($request->user());

        return view('reports.exceptions', [
            'parts' => $parts,
            'stuckDays' => BusinessSetting::current()->stuck_days,
            'board' => app(OrderBoard::class),
            'nothingToSee' => collect($parts)->every(fn ($part) => $part === null),
        ]);
    }
}
