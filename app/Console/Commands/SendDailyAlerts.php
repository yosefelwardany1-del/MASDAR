<?php

namespace App\Console\Commands;

use App\Models\Party;
use App\Models\ProductCertificate;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Security\Roles;
use App\Services\Accounting\PostingQueue;
use App\Services\Compliance\CertificateQueries;
use App\Services\Dashboard\AttentionQueries;
use App\Services\Notices\NoticeQueries;
use App\Services\Notices\NoticeService;
use App\Services\Notifications\NotificationService;
use App\Services\SupplierOrders\SupplierDues;
use App\Support\Access\Visibility;
use App\Support\Text;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Route;

/**
 * Each morning (China time), one in-app summary per person (spec §7): the order steps late or
 * due on the orders they follow, the containers late or arriving for the clients they manage,
 * their own tasks due, and their day (S7 section 6): messages to send, items to post and requests
 * assigned to them. One message per person per day, never one per row.
 */
class SendDailyAlerts extends Command
{
    protected $signature = 'masdar:daily-alerts';

    protected $description = 'Send each user a summary of late order steps, arriving containers, tasks due, employee documents to renew, product certificates expiring and leave to decide';

    public function handle(AttentionQueries $attention, NotificationService $notifications, CertificateQueries $certificates, NoticeService $notices): int
    {
        $sent = 0;
        // S7 (spec §5.10, 2.2): a SABER certificate expired or expiring tells the staff, and each
        // client with the item on an open order is told a new certificate is needed (once each).
        $expiringPcs = $certificates->expiring(1000);
        foreach ($expiringPcs as $row) {
            $certificate = ProductCertificate::query()->find($row->id);
            foreach (Party::query()->whereIn('id', $row->client_ids)->get() as $client) {
                $notices->notify($client, 'pc_expiring', Text::of('The SABER certificate (PC) of :item expires on :date. A new certificate is needed before the item ships.', [
                    'item' => Text::plain($row->name), 'date' => $row->expires_on,
                ]), $certificate, 'pc_expiring:'.$row->id.':'.$client->id);
            }
        }
        $managers = User::role(Roles::MANAGER)->where('status', 'active')->get();

        $documents = $attention->expiringDocuments(1000);
        $pendingLeave = $attention->pendingLeave(1000);

        foreach (User::where('status', 'active')->get() as $user) {
            // B31: each line is kept as a text key, shown in the reader's language when read.
            $lines = [];

            if ($user->can('supplier_orders.view')) {
                $mine = $user->hasRole(Roles::MERCHANDISER) && ! $managers->contains($user) ? $user->id : null;
                $steps = $mine || $managers->contains($user) ? $attention->steps($mine, 1000) : collect();
                if ($late = $steps->where('late', true)->count()) {
                    $lines[] = Text::choice('{1} One order step is late.|[2,*] :count order steps are late.', $late, ['count' => $late]);
                }
                if ($due = $steps->where('late', false)->count()) {
                    $lines[] = Text::choice('{1} One order step is due soon.|[2,*] :count order steps are due soon.', $due, ['count' => $due]);
                }
            }

            if ($user->can('containers.view') && ($user->hasRole([Roles::SALES, Roles::LOGISTICS]) || $managers->contains($user))) {
                $own = $user->hasRole(Roles::SALES) && ! $user->hasRole([Roles::LOGISTICS, Roles::MANAGER]) ? $user->id : null;
                $containers = $attention->containers($own, 1000);
                if ($late = $containers->where('late', true)->count()) {
                    $lines[] = Text::choice('{1} One container is past its ETA.|[2,*] :count containers are past their ETA.', $late, ['count' => $late]);
                }
                if ($soon = $containers->where('late', false)->count()) {
                    $lines[] = Text::choice('{1} One container arrives soon.|[2,*] :count containers arrive soon.', $soon, ['count' => $soon]);
                }
            }

            // S7 2.12, 2.13: whoever follows containers prepares the release documents before arrival
            // and records the shipping agent's freight bill.
            if ($user->can('containers.edit') && ($user->hasRole([Roles::SALES, Roles::LOGISTICS]) || $managers->contains($user))) {
                $own = $user->hasRole(Roles::SALES) && ! $user->hasRole([Roles::LOGISTICS, Roles::MANAGER]) ? $user->id : null;
                if ($release = $attention->releaseDocuments($own, 1000)->count()) {
                    $lines[] = Text::choice('{1} One container arrives soon without its release documents.|[2,*] :count containers arrive soon without their release documents.', $release, ['count' => $release]);
                }
                if ($own === null && ($bills = $attention->freightBillsMissing(1000)->count())) {
                    $lines[] = Text::choice('{1} One container on board has no freight bill yet.|[2,*] :count containers on board have no freight bill yet.', $bills, ['count' => $bills]);
                }
            }

            // Unpaid before shipping (spec §7): account managers for their clients; the
            // accountant and managers for everyone.
            $everyone = $managers->contains($user) || $user->hasRole(Roles::ACCOUNTANT);
            if ($user->can('proforma_invoices.view') && ($everyone || $user->hasRole(Roles::SALES))) {
                $unpaid = $attention->unpaidBooked($everyone ? null : $user->id, 1000)->count();
                if ($unpaid) {
                    $lines[] = Text::choice('{1} One PI is booked to ship but not paid in full.|[2,*] :count PIs are booked to ship but not paid in full.', $unpaid, ['count' => $unpaid]);
                }
            }

            // S7 (spec §5.10 row 2.7): supplier payments due, for whoever pays suppliers.
            if ($user->can('payments.edit') && Visibility::canSeeSupplierPrices($user) && ($dues ??= app(SupplierDues::class)->dueCount())) {
                $lines[] = Text::choice('{1} One order contract has a supplier payment due.|[2,*] :count order contracts have supplier payments due.', $dues, ['count' => $dues]);
            }

            // HR (spec §5.7): documents to renew for those who keep the employee file; leave to decide.
            if ($user->can('employees.edit') && $documents->isNotEmpty()) {
                if ($expired = $documents->where('days_left', '<', 0)->count()) {
                    $lines[] = Text::choice('{1} One employee document has expired.|[2,*] :count employee documents have expired.', $expired, ['count' => $expired]);
                }
                if ($soon = $documents->where('days_left', '>=', 0)->count()) {
                    $lines[] = Text::choice('{1} One employee document expires soon.|[2,*] :count employee documents expire soon.', $soon, ['count' => $soon]);
                }
            }
            if ($user->can('products.view') && $expiringPcs->isNotEmpty()) {
                if ($expired = $expiringPcs->where('days_left', '<', 0)->count()) {
                    $lines[] = Text::choice('{1} One product certificate (PC) has expired.|[2,*] :count product certificates (PC) have expired.', $expired, ['count' => $expired]);
                }
                if ($soon = $expiringPcs->where('days_left', '>=', 0)->count()) {
                    $lines[] = Text::choice('{1} One product certificate (PC) expires soon.|[2,*] :count product certificates (PC) expire soon.', $soon, ['count' => $soon]);
                }
            }
            if ($user->can('leave.approve') && ($leave = $pendingLeave->reject(fn ($r) => $r->employee?->user_id === $user->id)->count())) {
                $lines[] = Text::choice('{1} One leave request waits for a decision.|[2,*] :count leave requests wait for a decision.', $leave, ['count' => $leave]);
            }

            if ($user->can('crm.view') && ($tasks = $attention->tasks($user->id, 1000)->count())) {
                $lines[] = Text::choice('{1} One task is due.|[2,*] :count tasks are due.', $tasks, ['count' => $tasks]);
            }

            // S7 section 6: each person's day — messages to send, entries to post, requests assigned to them.
            if ($user->can('notices.view') && ($open = app(NoticeQueries::class)->openCount($user))) {
                $lines[] = Text::choice('{1} One message to a client or supplier waits to be sent.|[2,*] :count messages to clients and suppliers wait to be sent.', $open, ['count' => $open]);
            }
            if ($user->can('accounting.edit') && ($waiting ??= app(PostingQueue::class)->waitingCount())) {
                $lines[] = Text::choice('{1} One item waits to be posted.|[2,*] :count items wait to be posted.', $waiting, ['count' => $waiting]);
            }
            if ($assigned = ServiceRequest::query()->where('assigned_to', $user->id)->whereNull('closed_at')->count()) {
                $lines[] = Text::choice('{1} One request is assigned to you.|[2,*] :count requests are assigned to you.', $assigned, ['count' => $assigned]);
            }

            if ($lines !== []) {
                $notifications->send($user, Text::of('Today at MASDAR'), Text::join($lines), [
                    'category' => 'masdar.daily', 'icon' => 'calendar-check', 'url' => Route::has('dashboard') ? route('dashboard') : null,
                ]);
                $sent++;
            }
        }

        $this->info("Daily alerts sent to {$sent} users.");

        return self::SUCCESS;
    }
}
