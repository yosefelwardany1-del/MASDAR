<?php

namespace App\Services\Shipping;

use App\Models\Container;
use App\Models\ContainerPlanLine;
use App\Models\User;
use App\Support\Audit\AuditTrail;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The container loading plan (S5 1.6), the only writer of container_plan_lines. Saving replaces the
 * plan: lines left empty or at zero leave it. A line comes from an order contract booked on the
 * container's shipment and never plans more cartons than its order has.
 */
class ContainerPlanService
{
    public function __construct(private ContainerPlanQueries $queries) {}

    /** @param array<int|string, mixed> $cartons supplier order line id => cartons planned */
    public function save(Container $container, array $cartons, User $by): void
    {
        if (! $by->can('containers.edit')) {
            throw new AuthorizationException(__('You may not do this.'));
        }
        $lines = $this->queries->lines($container, null)->keyBy('supplier_order_line_id');
        $plan = [];
        $errors = [];
        foreach ($cartons as $lineId => $value) {
            $value = trim((string) $value);
            if ($value === '' || (preg_match('/^\d{1,10}(\.\d{1,4})?$/', $value) && bccomp($value, '0', 4) === 0)) {
                continue;
            }
            $line = $lines->get((int) $lineId);
            $field = "plan.{$lineId}";
            if (! $line) {
                $errors[$field] = __('This line is not on an order contract booked on this shipment.');
            } elseif (! preg_match('/^\d{1,10}(\.\d{1,4})?$/', $value)) {
                $errors[$field] = __('Enter a number of cartons.');
            } elseif (bccomp($value, (string) $line->ordered, 4) > 0) {
                $errors[$field] = __('At most :cartons cartons: that is all the order contract has.', ['cartons' => Num::show($line->ordered)]);
            } else {
                $plan[(int) $lineId] = $value;
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        DB::transaction(function () use ($container, $plan, $by) {
            $old = ContainerPlanLine::query()->where('container_id', $container->id)->pluck('cartons', 'supplier_order_line_id')->map(fn ($c) => (string) $c)->all();
            ContainerPlanLine::query()->where('container_id', $container->id)->whereNotIn('supplier_order_line_id', array_keys($plan) ?: [0])->delete();
            foreach ($plan as $lineId => $value) {
                ContainerPlanLine::query()->updateOrCreate(['container_id' => $container->id, 'supplier_order_line_id' => $lineId], ['cartons' => $value, 'planned_by' => $by->id]);
            }
            AuditTrail::record('planned', $container, ['plan' => $old], ['plan' => $plan]);
        });
    }
}
