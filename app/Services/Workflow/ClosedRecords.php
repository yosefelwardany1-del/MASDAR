<?php

namespace App\Services\Workflow;

use App\Models\Container;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * S7 section 6: closed records change only with a permission and a reason. A container is closed
 * once it is on board (container_is_shipped in PostgreSQL). The writer checks the permission here
 * for a plain message, then runs the change with the reason set for the transaction
 * (masdar.change_reason), which the triggers of migration 2026_12_17_100013 ask for.
 */
class ClosedRecords
{
    public const FIELD = 'change_reason';

    public function containerShipped(Container $container): bool
    {
        return (bool) DB::selectOne('SELECT container_is_shipped(?) AS shipped', [$container->id])->shipped;
    }

    /**
     * Refuses unless $by may change a shipped container and gives a reason; returns the reason.
     */
    public function assertMayChangeContainer(User $by, ?string $reason): string
    {
        if (! $by->can('containers.approve')) {
            throw ValidationException::withMessages([self::FIELD => __('This container is on board. Only someone who approves containers can change it.')]);
        }

        return $this->assertReason($reason, __('Give the reason for changing a container that is on board.'));
    }

    public function assertReason(?string $reason, string $message, string $field = self::FIELD): string
    {
        $reason = trim((string) $reason);
        if ($reason === '') {
            throw ValidationException::withMessages([$field => $message]);
        }

        return mb_substr($reason, 0, 2000);
    }

    /**
     * Runs $change inside a transaction with the reason PostgreSQL asks for, and clears it after,
     * so the reason never carries over to another change in the same transaction.
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     */
    public function withReason(?string $reason, callable $change): mixed
    {
        if ($reason === null) {
            return DB::transaction($change);
        }

        // On a refusal the transaction (or its savepoint) rolls back, and the setting with it.
        return DB::transaction(function () use ($reason, $change) {
            DB::select("SELECT set_config('masdar.change_reason', ?, true)", [$reason]);
            $result = $change();
            DB::select("SELECT set_config('masdar.change_reason', '', true)");

            return $result;
        });
    }
}
