<?php

namespace App\Http\Controllers\Orders;

use App\Http\Controllers\Controller;
use App\Models\Party;
use App\Models\User;
use App\Services\Orders\OrderBoard;
use App\Support\Access\Visibility;
use App\Support\IO\ExcelDownload;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * S7 section 4: the order board — every client order and the stage it has reached, coloured done,
 * in progress or needs action, with search, quick filters and an Excel export. Read-only; the PI
 * screen's view permission, and a salesperson limited to own clients sees only theirs.
 */
class OrderBoardController extends Controller
{
    public function __construct(private OrderBoard $board) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $filters = [
            'search' => trim((string) $request->query('search', '')),
            'client' => $request->integer('client') ?: null,
            'manager' => Visibility::ownClientsOnly($user) ? null : ($request->integer('manager') ?: null),
            'stage' => in_array($request->query('stage'), OrderBoard::STAGES, true) ? $request->query('stage') : null,
            'tone' => in_array($request->query('tone'), [OrderBoard::DONE, OrderBoard::ACTION, OrderBoard::PROGRESS], true) ? $request->query('tone') : null,
        ];

        if ($request->query('export') === 'xlsx') {
            return $this->export($user, $filters);
        }

        // The strip counts every stage under the other filters; the list is then cut to the stage.
        $all = $this->board->rows($user, ['stage' => null] + $filters);
        $rows = $all->when($filters['stage'], fn ($r) => $r->where('stage', $filters['stage']))->values();
        $page = LengthAwarePaginator::resolveCurrentPage();
        $paginator = new LengthAwarePaginator($rows->forPage($page, 25)->values(), $rows->count(), 25, $page, [
            'path' => $request->url(), 'query' => $request->query(),
        ]);

        return view('orders.board', [
            'rows' => $paginator,
            'filters' => $filters,
            'stageCounts' => $this->board->stageCounts($all),
            'actionCount' => $all->where('tone', OrderBoard::ACTION)->count(),
            'clients' => Visibility::scopeClients(Party::query()->clients(), $user)->orderBy('name')->get(['id', 'name']),
            'managers' => Visibility::ownClientsOnly($user) ? collect()
                : User::query()->whereIn('id', Party::query()->clients()->whereNotNull('account_manager_id')->select('account_manager_id'))->orderBy('name')->get(['id', 'name']),
        ]);
    }

    private function export(User $user, array $filters)
    {
        $tones = [OrderBoard::DONE => __('Done'), OrderBoard::ACTION => __('Needs action'), OrderBoard::PROGRESS => __('In progress')];

        return ExcelDownload::response('orders', [
            __('PI number'), __('Client'), __('Account manager'), __('Stage'), __('Since'), __('State'), __('What holds it'),
            __('Cartons ordered'), __('Cartons received'), __('Cartons loaded'), __('ETA'), __('Currency'), __('Total'), __('Paid'),
        ], $this->board->rows($user, $filters)->map(fn ($r) => [
            $r->reference, $r->client?->name, $r->client?->accountManager?->name, $this->board->stageLabel($r->stage), $r->since?->toDateString(),
            $tones[$r->tone], implode('; ', $r->holds), $r->ordered, $r->received, $r->loaded, $r->eta, $r->currency,
            (float) $r->total, (float) $r->paid,
        ]));
    }
}
