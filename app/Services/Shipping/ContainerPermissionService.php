<?php

namespace App\Services\Shipping;

use App\Models\Container;
use App\Models\ContainerPermission;
use App\Models\Party;
use App\Models\User;
use App\Support\Audit\AuditTrail;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only writer of container_permissions (S7 2.10, spec §5.10). A container is for one client;
 * another client's goods go in only with management's permission (someone with
 * containers.approve) and the container's client's agreement (who agreed and when, recorded by
 * someone who loads containers). Both are kept; neither changes.
 */
class ContainerPermissionService
{
    /**
     * @param  array{contact?: ?string, given_on?: ?string, note?: ?string}  $data
     */
    public function grant(Container $container, Party $client, string $kind, array $data, User $by): ContainerPermission
    {
        if (! array_key_exists($kind, ContainerPermission::KINDS)) {
            throw ValidationException::withMessages(['kind' => __('Choose whose permission this is.')]);
        }
        if ($kind === 'management' ? ! $by->can('containers.approve') : ! $by->can('containers.edit')) {
            throw new AuthorizationException(__('Only management gives this permission.'));
        }
        if (! $container->client_id) {
            throw ValidationException::withMessages(['client_id' => __('Choose the client the container is for first.')]);
        }
        if (! $client->is_client || $client->id === (int) $container->client_id) {
            throw ValidationException::withMessages(['client_id' => __('Choose another client, whose goods are to share the container.')]);
        }
        $contact = trim((string) ($data['contact'] ?? ''));
        if ($kind === 'client' && $contact === '') {
            throw ValidationException::withMessages(['contact' => __('Say who at the client agreed, and how (WhatsApp, email, call).')]);
        }
        $on = filled($data['given_on'] ?? null) ? CarbonImmutable::parse((string) $data['given_on'])->startOfDay() : CarbonImmutable::today();
        if ($on->isFuture()) {
            throw ValidationException::withMessages(['given_on' => __('The date cannot be in the future.')]);
        }
        if (ContainerPermission::query()->where(['container_id' => $container->id, 'client_id' => $client->id, 'kind' => $kind])->exists()) {
            throw ValidationException::withMessages(['kind' => __('This permission is already recorded.')]);
        }

        return DB::transaction(function () use ($container, $client, $kind, $contact, $on, $data, $by) {
            $permission = ContainerPermission::create([
                'container_id' => $container->id, 'client_id' => $client->id, 'kind' => $kind,
                'contact' => $kind === 'client' ? mb_substr($contact, 0, 120) : null,
                'given_on' => $on->toDateString(),
                'note' => filled($data['note'] ?? null) ? mb_substr(trim((string) $data['note']), 0, 2000) : null,
                'given_by' => $by->id,
            ]);
            AuditTrail::record('permission_given', $container, [], [
                'permission_id' => $permission->id, 'kind' => $kind, 'client' => $client->name, 'contact' => $permission->contact,
                'given_on' => $permission->given_on->toDateString(),
            ]);

            return $permission;
        });
    }
}
