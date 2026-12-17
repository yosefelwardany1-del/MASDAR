# CLAUDE.md

Guidance for Claude Code (claude.ai/code) working in this repository.

## What this is

**MASDAR's ERP + CRM** for MASDAR FOR TRADING CO., LIMITED, a Hong Kong company sourcing
goods from Chinese factories for its clients from an office in Yiwu. It started as a copy of the
starter ERP (`yosefelwardany1-del/Empty-ERP` at `88da6fd`) — the platform layer (sign-in, roles
and screen permissions, audit log, settings, attachments, notifications, AI and WhatsApp
clients, import/export, backups) — and phase 1 adds the business: clients, suppliers and
shipping companies with a CRM log, products, Proforma Invoices, the supplier-order follow-up,
the container follow-up, payments and the ledger.

**The authority for this build is MASDAR's spec, `docs/spec/PROJECT.md`** (draft 0.1, not yet
signed off). Where anything here, in a plan, or in the code disagrees with the
spec, the spec wins. Items it marks `OPEN` are built configurable and fail loudly — never
guessed, never silently defaulted.

**When anything stops you, go back to the spec first**: settle the question from it and record
the reading; ask the user only when the spec is silent or contradicts itself on a choice that
is theirs.

Designs and build plans live in `docs/superpowers/specs/` and `docs/superpowers/plans/`.

## Starting a client

Where MASDAR stands on each step is marked; every `OPEN` step waits on MASDAR's spec.

1. Put the client's build spec in `docs/spec/PROJECT.md` (keep the template's headings).
   **Drafted** (0.1, 2026-11-17) from MASDAR's PI template, order follow-up sheet and phase-1
   note; not signed off. Its §11 lists the open questions.
2. Name it: `APP_NAME` (env), the company name, Arabic name and logo (Settings screen), the
   brand colours. **Done:** `APP_NAME=MASDAR`; the legal name and MASDAR's logo (read from
   their PI, `public/images/masdar-logo.png` and `masdar-mark.png`) are the defaults until one is
   uploaded on the Settings screen; navy and gold in `resources/css/theme.css`. **OPEN:** the
   Arabic name (the brand "MASDAR TRADING" stands in).
3. Regional defaults. **Done:** `APP_TIMEZONE=Asia/Shanghai` (the scheduler runs in China
   time); each user picks Arabic, English or Chinese. **OPEN:** `WHATSAPP_DEFAULT_COUNTRY_CODE`
   (still `20`; clients are abroad — spec Q-B3).
4. Roles. **Done:** spec §6's proposed roles, editable in the role editor (below).
5. Sub-projects. **Decided by the client (2026-11-17):** phase 1 is built at once, with every
   OPEN item configurable so it can be changed later — the plan is
   `docs/superpowers/plans/2026-11-17-phase-1-build.md`.

Starter fixes are pulled in from the `Empty-ERP` repository (add it as a remote named
`starter` and merge its `main`); MASDAR's own work never goes back to it.

## Commands

```bash
composer install && npm install && npm run build
cp .env.example .env && php artisan key:generate
php artisan migrate --seed
php artisan db:seed --class=DemoUsersSeeder   # local only: {role}@example.test / password
php artisan db:seed --class=MasdarDemoSeeder  # local only, after DemoUsersSeeder: example clients, PIs, orders, a container at sea, posted books
php artisan masdar:daily-alerts                # the morning summary (scheduled 08:10 China time)
php artisan serve                              # http://localhost:8000
php artisan queue:work                         # large imports run here
php artisan test            # PostgreSQL only (see phpunit.xml) — never SQLite
php artisan test --filter=RoleMatrixTest
./vendor/bin/pint           # before every commit
php artisan user:create someone@example.com "Name" --role=manager --generate
```

PHP needs the `bcmath` extension (money is computed with it; Docker and CI have it). Tests need a
local PostgreSQL 16 with role `erp` / password `erp` and a database `erp_test`
(CI runs the same in `.github/workflows/ci.yml`). The backup test runs a real `pg_dump`, so the
client must be 16 or newer.

## House rules (every client, unless its spec says otherwise)

Business data is built as **append-only tables and computed-never-stored balances**. Eloquent's
idioms push the other way, so:

- **One writer per table.** A table is written by exactly one service method. Nothing else
  calls `create()`, `update()` or `save()` on it.
- **No model events.** `withEvents(discover: false)` stays on; listeners are registered by
  hand in `AppServiceProvider`, where their order and reason are written down. No observers
  or `booted()` hooks that write data.
- **No soft deletes on ledger or stock tables.** Corrections are new rows.
- **No `save()` on an approved document.** Approved means immutable; a correction is a new
  document or a new row.
- **Invariants live in PostgreSQL** — triggers and CHECK constraints — **never only in PHP.**
  PHP checks are for good error messages; the database is the gate.
- Balances are never stored: every balance is `SUM()` over rows. Money and quantities are
  `numeric(18,4)` (FX `numeric(18,6)`), never float.

## Architecture

Laravel 12, PHP 8.3+ (8.4 in Docker), PostgreSQL 16 (Render Postgres in production; `render.yaml`
is the whole deployment: service, database and a disk for uploads, in Singapore), Blade + Bootstrap 5.3
bundled by Vite (no CDN). IBM Plex Sans Arabic; brand tokens `--app-primary` / `--app-accent`
in `resources/css/theme.css`, classes prefixed `app-`. Two CSS entries: `app.css` (Bootstrap
RTL) and `app-ltr.css` (Bootstrap LTR), the same `theme.css` on top; the layouts pick one by
language. Every UI string goes through `__()` with English keys, translated in `lang/ar.json`
and `lang/zh_CN.json`; each user picks their language (`users.locale`, `SetUserLocale`
middleware, the switcher in the user menu). Logical CSS properties only (`ms-`/`me-`,
`inline-size`). Printed documents (the PI, the packing list) are always English, as MASDAR's
own are.
Single company: there is no multi-company layer (a guard test fails on a `company_id` column).

### Screens, roles and permissions

- `config/screens.php` is the ONE screen registry. Each screen has a key, an English label
  (shown through `__()`), route, sidebar group, icon and its levels. It drives the sidebar AND
  the permissions. Its order and groups follow the structure MASDAR sent (spec §5.9, S5): Dashboard,
  Operations, Customers/suppliers/shipping agents (`parties`), Accounting, Marketing &
  development, then HR and Administration; `MenuStructureTest` holds it. A new screen goes under
  the S5 section that holds it. Screens use S5's names: Proforma invoices (PI), Order contracts
  (OC, the table `supplier_orders`), Goods received (GRN), Containers, Shipping agents (the parties
  of kind `shipping_company`); routes and tables keep their names.
- Permissions are `{screen}.{level}`, levels cumulative: `view` ⊂ `edit` ⊂ `approve`
  (`App\Security\Screens::grantsFor`). Screens marked `signed_in` need sign-in only.
- MASDAR's roles (`App\Security\Roles`, spec §6): `manager` (every screen), `sales`,
  `merchandiser` (order follow-up), `warehouse_qc`, `logistics`, `accountant`, `hr` (HR &
  administration), `staff` (nothing until granted) and `system_admin`. `Roles::defaultGrants` gives each its screens when the role
  is created. A user may hold several: the union applies. **There is no `Gate::before` and no bypass role.** `system_admin` is the
  vendor's support staff: users, roles, settings, audit log — never business data or approvals.
- `RolesAndPermissionsSeeder` runs on every deploy: it creates what is missing and grants a
  role its defaults only when it creates the role. It never revokes an editor change.
- `RoleManagementGuard` holds the assignment rules: nobody edits their own roles or a role
  they hold; only a manager grants manager, only a system_admin grants system_admin; an actor
  must hold every permission a role carries; the last active manager and the last active
  user who can edit users cannot be removed.
- **Decide per client:** because an actor must hold every permission a role carries,
  `system_admin` (which holds no business screen) cannot assign a business role, or edit,
  deactivate or reset the password of anyone who holds one. That keeps the vendor's support
  account from minting an account with business-data access; a client who wants support to
  manage business staff decides so in its spec.
- Routes: `$pres($uri, $controller, $screen)` in `routes/web.php` expands to the resource
  routes with `can:{screen}.view|edit`. Each sub-project adds its own screens.

### Platform services

| Service | Where | Notes |
|---|---|---|
| Audit | `App\Support\Audit\AuditTrail::record()` | Called EXPLICITLY inside each writer's transaction (fail-closed). A client with a ledger may replace it with a trigger audit in PostgreSQL. |
| Settings | `App\Models\Setting::current()` | One row (`CHECK id = 1`); a read never writes. Company name, Arabic name, logo. |
| Attachments | `HasAttachments`, `AttachmentService`, `config/attachments.php` | Private disk; access = the parent's screen (`attachmentModule()`), or the parent's own rule when it has `attachmentAllows($user, $level)` (parties, PIs, supplier orders, containers, payments: the data rules below). |
| Notifications | `App\Services\Notifications\NotificationService::send()` | In-app only for now. |
| AI | `OpenRouterClient` (resolves to `AnthropicClient` when `ANTHROPIC_API_KEY` is set), `AiFeature::enabled()` | Drafts only. Features register in `config/ai.php`; none ship yet. |
| WhatsApp | `App\Services\WhatsApp\{WhatsAppClient,PhoneNumber}` | Env-only credentials; numbers without a country code take `WHATSAPP_DEFAULT_COUNTRY_CODE`, Arabic-Indic digits accepted. |
| Import/export | `App\Support\IO\*`, `config/io.php` `resources` | Two gates: `import_export.*` and the resource's own screen. The generic upsert is for tables WITHOUT a writer; a writer-owned table supplies `customImporter()`. |
| Backup | `backup:run` (02:15 daily), `config/backup.php` | Off-box only in production (S3-compatible and/or Google Drive). |
| Sign-in | `LoginController`, Google SSO behind `SSO_GOOGLE_ENABLED` (off) | Passwords always work while `SSO_PASSWORDS_RETIRED=false`. |

Guard tests in `tests/Feature/Guards/` fail on a `company_id` column, a float column, a stored
`balance`, a reference to removed code, a former client's name, a screen whose route does
not exist, or a UI string without its Arabic and Chinese translation (`TranslationsTest`, which
also fails when a translation drops a `:placeholder`; Chinese takes full-width punctuation).
`tests/Unit/NoProcessLevelMemoTest` fails on a function-level `static` in `app/`. Text the
system stores in English for a person to read later (a step's automatic note) is translated
where it is shown (`SupplierOrderStepEvent::displayNote`).

## MASDAR phase 1

Built 2026-11-17 to `docs/superpowers/plans/2026-11-17-phase-1-build.md`. Each module owns its
tables through one service; the others only read them or call that service.

| Module | Screens (route names) | Writers (`app/Services/…`) |
|---|---|---|
| Clients, suppliers, shipping companies, CRM | `clients.*`, `suppliers.*`, `shipping-companies.*`, `crm.*` (overview, `.pipeline`, `.activity`, `.tasks`) | `Parties\PartyService` (also client_stage_changes), `Crm\CrmService`; `Crm\CrmQueries` (read-only) |
| Products | `products.*`, `products.photo` | `Products\ProductService` |
| Quotations | `quotations.*` (incl. `.print`, `.convert` into a draft PI) | `Quotations\QuotationService` |
| Proforma invoices (PI) | `proforma-invoices.*` (incl. `.print`, MASDAR's own layout, English); menu "Proforma invoices (PI)" | `ProformaInvoices\ProformaInvoiceService` |
| Order follow-up — the order contracts (OC) | `supplier-orders.*` (the board, `.evaluation`, `.contract` the bilingual order contract), `goods-receipts.*`; menu "Order contracts" | `SupplierOrders\{SupplierOrderService,OrderStepService,GoodsReceiptService}` |
| Containers | `containers.*` (the board, `.packing-list`, `.commercial-invoice` per client, `.plan.*` the loading plan), `shipments.*` | `Shipping\{ShipmentService,ContainerTrackingService,ContainerPlanService}`; `ContainerPlanQueries` (read-only) |
| Money | `payments.*`, `money-accounts.*`, `fx-rates.*` | `Finance\{PaymentService,MoneyAccountService,FxRateService}` |
| Accounting | `accounting.*` (chart, rules, periods, journal, the posting queue), `finance-reports.*` | `Accounting\{PostingService,ChartOfAccountsService,PeriodService}` |
| Lists & options, home, alerts | `configuration.*`, `dashboard`, `masdar:daily-alerts` | `Configuration\*`, `Dashboard\AttentionQueries` (read-only) |

**Every OPEN item is a setting, not code.** `BusinessSetting::current()` (Lists & options →
Business options) holds currencies, the default deposit and PI terms, the approval switches, who
sees what, warning days and number prefixes. `Lookup::options($list)` holds every editable list
(units, currencies, container types with capacity, container statuses — whose order is the
forward path — ports, modes, countries …). `OrderStepDefinition` holds the follow-up board's
steps (S2's eleven to start). Posting rules and the chart are edited on the Accounting screen. The
starting values come from `MasdarReferenceSeeder`, which runs on every deploy and only adds
what is missing.

**Invariants held by PostgreSQL** (proven in `tests/Feature/Invariants`): an issued PI and its
lines never change (a revision supersedes it) and one revision is current; line totals are
generated columns; party and product codes never change; received cartons never go below zero or
below what is loaded; a load never exceeds what was received; a container's status only moves
forward along the list unless a correction names the event it corrects; logs (CRM, steps, date
changes, receipts, events, loads, payments, approvals) are append-only; a payment is in its
account's currency and a reversal repeats it; a journal entry posts only when balanced, to
postable accounts, outside a closed period, and never changes after.

**Rules shared across modules — use these, don't re-derive them:**
- Who sees what: `Support\Access\Visibility` (supplier identities and prices; sales limited to
  their own clients).
- When a payment counts: `Finance\PaymentQueries::whereEffective` / `isEffective`. Money in counts
  at once, money out once approved (while the switch is on), and a transfer counts as a whole.
  PI paid figures: `PaymentQueries::paidForPiNumber` (client receipts in the PI currency, all
  revisions).
- Steps completed from other modules: `OrderStepService::recordAutomatic`, and
  `reopenAutomatic` when that is undone. It only reopens a step that is done; a step a person
  marked not applicable stays so. Who completes what:
  - goods receipt: `receive_goods`;
  - shipping: `booking` and `loading` (unbooking from the last shipment and unloading reopen them);
  - supplier payments that count: every step of kind `payment`. Some paid completes the first
    of them, all paid completes them all, and only a reversal reopens them.
- Numbers: `Numbering\NumberingService::next($series)`, inside the writer's transaction.
- Cancelling a supplier order releases its PI lines (`supplier_order_lines.released_at`), so they
  can be ordered from another factory. "One live order per PI line" counts unreleased lines only.
- Client WhatsApp updates: `Shipping\ClientContainerUpdates` sends through the queued job
  `SendContainerUpdates`, after commit, and logs to `whatsapp_messages`, append-only. It is
  switched by `BusinessSetting::whatsapp_container_updates` and its statuses.
  `WhatsAppClient::sendTemplate` sends approved templates only.
- A client's stage: `Crm\CrmQueries::stagesFor` — the latest of the typed stage (logged in
  `client_stage_changes` by `PartyService`) and the stage its latest PI reached in the
  documents. Stages marked `from_documents` on the client_stage list are never typed
  (`PartyService` refuses them); `closed` ones are not chased. Use this, not `parties.stage`.
- An order's whole path (S5 1.10, on the PI page): `Orders\OrderStatus::for($pi, $viewer)` — the stage
  (`CrmQueries::stagesOfPis`), order contracts and their steps, cartons per line, containers.
- Attention (home page and `masdar:daily-alerts`): `Dashboard\AttentionQueries` covers late and
  due steps, containers late or arriving soon, PIs booked to ship but not paid in full, and tasks.

## Beyond phase 1 (spec §5.8)

Added 2026-11-18. Read side: `Reports\ProfitQueries` (profit per PI and per container; the
container split is `container_cost_split`), `Reports\AgeingQueries` (FIFO over posted lines of the
posting rules' accounts), `Claims\NoteQueries` (credited per PI number, debited per order — use
these wherever a PI's or an order's settlement is checked). Writers: `Claims\ClaimService`
(claims, claim_events), `Claims\TradeNoteService` (trade_notes, trade_note_lines; issuing and
voiding need `claims.approve`; a debit note re-runs `PaymentService::syncOrderPaymentSteps`),
`Documents\DocumentSender` (document_sends). `PostingService::postTradeNote` posts notes (rules
`credit_note`, `debit_note`). `Documents\DocumentRegistry` lists the sendable documents; each
renders through its own print action, so the print page's checks decide who sees it, and
`Documents\PdfRenderer` makes the PDF with Chromium (images inlined, network off). Printed pages
must stay self-contained (inline CSS) for that.

Factory quotes: `Sourcing\SourcingService` (sourcing_requests, supplier_quotes; a chosen quote goes
onto a quotation through `QuotationService::addLine`, or onto a PI through `toPi` →
`ProformaInvoiceService::addLine`, priced by `Sourcing\PiPricing`: factory price × rate × (1 + margin) +
other costs; `sourcing_requests.pi_line_id`, one destination only). Analysis: `Reports\AnalyticsQueries`
(read-only), charts in `resources/views/analytics/_bars` and `_columns`, styles in
`resources/css/screens/analytics.css`.

Books (batch C): `Finance\BankReconciliationService` (bank_statements, bank_statement_lines,
bank_matches), `Finance\ExpenseClaimService` (expense_claims, lines, decisions; paid with
`claim_payment`), `Accounting\BudgetService` (budgets, budget_lines) with `BudgetQueries`,
`Accounting\FixedAssetService` (fixed_assets, depreciation_lines; posts through
`PostingService::postDepreciation`), `Accounting\OpeningBalanceService` (drafts through
`PostingService::createDraft`, event `opening_balance`), `Accounting\Revaluation` (read-only
preview) and `PostingService::postRevaluation` (lines carry `revalues_currency`; they may be in
the book currency on an account that takes another).

Batch D: `Samples\SampleService` (samples, sample_events), `ServiceInvoices\ServiceInvoiceService`
(service_invoices, lines; posted by `PostingService::postServiceInvoice`, counted in
`ProfitQueries` as fees), `Shipping\WarehouseStock` (read-only), `Portal\ClientPortalService`
(portal accounts: `users.party_id`, no role). `EnsureStaffUser` (web middleware) sends a portal
account to `/portal` from every staff route; `EnsurePortalUser` (`portal`) guards the portal and
its switch `client_portal_enabled`. Portal queries are always bound to the account's own party.
AI drafts: `Ai\Drafts\TradeDrafts` (features `quotation_from_message`, `translate_to_chinese` in
`config/ai.php`); a person saves what they keep through the normal writers.

The PostgreSQL session's time zone is `APP_TIMEZONE` (`config/database.php`): PHP writes local
times without an offset.

## HR (spec §5.7)

Added 2026-11-18. Screens `employees.*`, `leave.*` (with `attendance.*`) and `payroll.*`, plus
`my-leave.*` (sign-in only: the caller's own employee file). Writers (`app/Services/Hr/…`):
`EmployeeService` (employees, employee_salaries, employee_documents), `LeaveService`
(leave_requests, leave_decisions, leave_allowances), `AttendanceService` (attendance_records,
public_holidays), `PayrollService` (payroll_runs, payroll_lines). Read side: `LeaveQueries`,
`AttendanceQueries`, `PayrollQueries`, `HrCalendar` (working days: the working week setting,
holidays and make-up working days).

- **Append-only:** salaries, documents, allowances, leave requests and their decisions,
  attendance. A salary on a date is the latest row on or before it; the newest document of a kind
  is current; a request's status is its latest decision; the latest attendance record of a day
  counts. PostgreSQL refuses a decision out of order and anyone deciding their own request.
- **Payroll:** draft (numbered `DRAFT-…`) → approved (gets its `PR-` number then, gapless) →
  void. Lines change only in a draft; gross and net are generated columns. A run posts from the
  accounting queue (`PostingService::postPayroll`, rules `payroll`, `payroll_contributions`,
  `payroll_tax`, `payroll_deductions`) and is paid with payments of kind `salary_payment`
  (rule `salary_payment`). Voiding needs its payments reversed and its entry reversed
  (trigger). Nothing about social insurance or tax is assumed: rates are settings, tax is typed.
- **Who sees what:** salaries and salary payments only with `payroll.view`; ID numbers, birth
  dates, addresses and bank details with `employees.edit` or `payroll.view`; document scans
  (attachments of the employee) with `employees.edit`. The audit log stores those private fields
  as a fingerprint, never the value.
- **Alerts:** `AttentionQueries::expiringDocuments` (current documents of staff still employed,
  within `hr_document_warning_days`) and `pendingLeave`, on the home page and in the morning
  summary. Notifications are written in their reader's language.

UI: the design system is `resources/css/theme.css`, built with the UI/UX Pro Max skill
(Swiss/minimal, dense, in MASDAR's navy and gold). Its shared page components are in
`resources/views/components/`: `x-page-header`, `x-status`, `x-stepper`, `x-progress`,
`x-detail-list`, `x-kpi`, `x-section` and `x-empty`. Each area's own styles are in
`resources/css/screens/*.css` (`hr.css` for HR). Build new screens from these; keep colours as tokens, use logical
properties, and keep text contrast at 4.5:1.

`tests/Feature/Integration/` holds the cross-module tests. `OrderToCashTest` runs one order
through every module. Keep it green.

## Bug-fix brief (2026-11-19)

B01–B33 of MASDAR's test report, one commit each with its test; the decisions are in the spec's
§12 Readings (dated 2026-11-19). Rules they added that new work follows:

- **Messages:** every refusal is said next to its field, never only at the top. A page with several
  forms for the same fields names each with a hidden `_form` (quotation lines); a collapsible box
  holding a form opens when it was refused. Database refusals go through
  `Support\Database\Refusal` (plain words, details in the log); server setup problems through
  `Support\SetupNotice` (details for `system_admin` only). No spec question numbers on screens.
- **Stored text:** what the system stores for a person to read later is a `Support\Text` (key +
  parameters), rendered in the reader's language: `NotificationService::send` takes Text. Lookup
  entries go in as `Text::lookup`, a person's own words as `Text::plain`.
- **Translations:** `lang/ar` and `lang/zh_CN` hold Laravel's own validation, sign-in and password
  messages (without `:attribute`). `TranslationsTest` also scans `Text::of`/`Text::choice` and fails
  on a key joined from a prefix and a code (`__('import.'.$status)`): give each value its own key.
  The pagination views are published (`resources/views/vendor/pagination`).
- **Dates and periods:** payments, FX rates, receipts, birth dates and payroll months are never ahead
  of today by the app's clock; `Accounting\OpenPeriods::assert` refuses a date in a closed period at
  entry. The financial year starts at `BusinessSetting::financialYearStart($date)`.
- **Money:** to the cent, prices to 4 decimals (B09); a payment never overpays its document (B05) nor
  overdraws its account unless `money_accounts.allow_negative` (B06); nobody approves their own
  payment while `payments_approved_by_another` is on (B16); a counter account comes from
  `PaymentQueries::counterAccounts($kind)` (B29).
- **New settings** (Business options): `orders_from_issued_pi`, `payments_approved_by_another`,
  `part_cartons_allowed`, `counter_types_expense|other_in|other_out`, `financial_year_start_month`.
- **New PostgreSQL gates** (migrations `2026_11_19_*`): PI cancel and confirm, note limits, money
  accounts never negative, FX rates never ahead or deleted once used, cents checks, claim agreed
  within claimed, container events in order, own-payment approval, closed periods at entry, bank
  statements once, money account names per currency, sample events in order, whole cartons, one-
  account manual entries, counter accounts that fit.

## S7: one process from request to arrival, with SABER (spec §5.10)

Added 2026-12-17 to `docs/superpowers/plans/2026-12-17-s7-process-build.md`, slice by slice.

- **Gates** (`App\Services\Workflow\{GateResult,GateItem}`): before a record moves on, a gate lists
  what is missing, each item a `Support\Text`, a link to where it is put right, and a block or a
  warning. Screens show `<x-gate :result>` next to the button; the writer calls `->assert()` (warnings
  pass once the form's "go on anyway" box, `warnings_seen`, is ticked). Hard rules are triggers too.
- **Certificates:** `Compliance\CertificateService` (product_certificates: append-only, voided once
  with a reason) and `CertificateQueries` (`current`, `stateFor` valid/expiring/expired/missing,
  `expiring` with the clients on open orders). A PC is for an item from a factory; one recorded
  without a factory stands for any. Products carry `Product::REQUIREMENTS` (needs_pc,
  sample_before, sample_after, needs_design, needs_marks); their archive is their attachments.
- **Attachments have a kind** when the parent names its kinds (`attachmentKinds()`): a gate asks for
  a document of a kind (a design, shipping marks, a proof of payment).
- **Notices** (`Notices\NoticeService`, party_notices; screen `notices`): what MASDAR tells a party is
  written at the event as a `Text` in the party's language (`parties.language`, else clients
  Arabic, suppliers and shipping agents Chinese), one per `dedupe_key`; a person opens it in
  WhatsApp or email, sends it and marks it sent, or cancels it. Supplier notices only to those who
  see suppliers; sales limited to their clients see theirs.
- **PI confirmation** (`ProformaInvoices\PiGates::confirm`, read-only): PI lines carry the item's
  needs (`ProformaInvoiceService::REQUIREMENTS`, copied in `addLine`, changed in a draft); the gate
  warns of a PC missing/expired/expiring for the line's factory and a design missing from the
  item's archive. `proforma_invoices.tax_refund` changes until confirmed (trigger).
- **Requests to agents and designers** (`Compliance\ServiceRequestService`, service_requests): to a
  supplier marked `is_certificate_agent` / `is_designer` (a notice) or to staff (a notification);
  one open per kind, item and factory; done or cancelled, then frozen. `CertificateService::record`
  closes the certificate requests it answers.
- **Order contract gates** (`SupplierOrders\OrderGates`, read-only): sending the contract
  (`DocumentRegistry::gate`) and the `contract_stamped` step need a valid PC for the factory per
  item that needs one (a warning instead when `oc_pc_blocks` is off); `initial_sample` /
  `final_sample` need each item's sample before / after production approved (`samples.stage`,
  `samples.supplier_order_id`). `SampleService::requestForOrder` asks the factory (a notice);
  `SampleService::record` completes the step on the last approval, reopens it when an approval is
  reopened, and tells the factory why a sample was rejected (the reason is required).
- **Receipt gates** (`SupplierOrders\ReceiptGates`): a line whose PI line `needs_marks` is received
  only once the order has attachments of kinds `packing_photos` and `shipping_marks`
  (`SupplierOrderService::askForMarks` asks the factory). The order's `payment_days` is set at the
  first receipt at the latest (`setPaymentDays`) and stays once goods are in. `GoodsReceiptService`
  tells the client (one notice per client and day, `WarehouseStock::totalsForClient`).
- **Expenses at receipt** (`Operations\OperationExpenseService`, operation_expenses; stages receipt and
  loading, kinds from the `operation_expense` list): paid by the supplier (owed to them, posted from the
  accounting queue by `PostingService::postOperationExpense`, rule `operation_expense`, account 5203) or by
  the office (a payment of kind `expense` through `PaymentService::record`, with its proof; needs
  `payments.edit`). Never changed; voided with a reason once its payment or entry is reversed (trigger).
- **Loading gates** (`Shipping\LoadingGates`, read-only; `ContainerPermissionService`): a container is for a client
  (`containers.client_id`, fixed once goods are in). Another client's goods go in only with management's permission
  (`containers.approve`) and that client's agreement (`container_permissions`, append-only); a PI with `tax_refund` loads only
  once its order contract has an attachment of kind `tax_invoice`. Both are triggers on `container_loads` too.
  `Shipping\ClientLoadNotices` tells the client what was loaded and what was not (one notice per client and day). Loading
  expenses are `operation_expenses` at stage `loading` with a `container_id`.
- **Freight requests** (`Shipping\FreightService`, writer of freight_requests, freight_quotes, freight_offers;
  `FreightQueries` read-only; screen `containers`): agents are asked by notice (`freight_request`), quotes are never
  changed (withdrawn with a reason), offers go to the client in rounds (`freight_offers` notice, options without the
  agents' names), the client chooses from the latest round, and `book` opens the shipment through `ShipmentService`.
  `FreightQueries::clientGoods` is what of a client's ordered goods is still to ship and when it is all in;
  `containersNeeded` counts by the container_type list's `cbm` and `max_kg`.
- **FOB orders nearby** (`Shipping\NearbyOrders`, read-only): a container's anchors are the factories of the FOB orders
  (`load_from = factory`) booked on its shipment and the warehouses of the others; open FOB orders not booked on any
  shipment, of factories within `fob_nearby_km` (parties.latitude/longitude, warehouse list meta) or in the same city,
  are suggested with whether they fit what is left (capacity less the larger of the plan and what is loaded).
- **Shipment certificate** (`Shipping\ShipmentCertificateService`, writer of shipment_certificates; `ShippedGates` read-only): a
  container holding a PI line marked `needs_pc` (SQL `container_needs_sc`) takes one SC; asking an agent for it (notice `sc_request`)
  waits for every item to be priced, with its HS code and a valid PC for its factory; "On board" waits for the SC (trigger
  `container_events_sc_guard`, checked when the status first reaches it) and the proofs of office-paid loading expenses. A caller of
  `ContainerTrackingService::recordStatus` without a screen passes its warnings; the screen sends `warnings_seen`.
- **Freight bill and container invoice** (`Shipping\FreightBillService`, writer of container_freight_bills; the invoice basis
  through `ShipmentService::setInvoiceBasis`): the agent's bill per container (inland and sea, each its currency, document
  attached), posted from the accounting queue by `PostingService::postFreightBill` (source `container_freight_bill`, counted in
  `ProfitQueries::containerCosts`); voided only once its entry is reversed (trigger). `ShippedGates::invoice` holds the client's
  container invoice (`containers.invoice`) until the bill is in; commission invoices need `commission_base` (Q-T7).
- **Release documents and the container's papers** (S7 2.13, read-only): `AttentionQueries::releaseDocuments` (arriving within
  `eta_warning_days` or late, not released, no attachment of kind `release_documents`; `Container::attachmentKinds`) and
  `freightBillsMissing` (on board, no live bill, not EXW-only) feed the home page and `masdar:daily-alerts`.
  `ShippedGates::certificates` gives the PC per item and factory for the container's Documents section (`containers/_documents`).
- **Order board and Excel exports** (S7 section 4, read-only): `Orders\OrderBoard::rows` (current PIs issued/accepted/confirmed:
  stage from `CrmQueries::stagesOfPis`, cartons, ETA, paid, holds, tone done/action/progress) behind `orders.board`
  (`proforma_invoices.view`). `Support\IO\ExcelDownload::response` writes a board's filtered rows as .xlsx (`?export=xlsx` on
  the order board, the order contract board and the container board), only what the screen already shows that user.
- **Timelines** (S7 section 4, read-only): `Timeline\Timeline::forPi($pi, $viewer)` (every revision of the PI number and what came
  from it) and `forContainer($container, $viewer)` read entries from the tables that hold them, oldest first; shown by
  `partials/timeline` (#history). Factories, costs and expenses only for `Visibility::canSeeSupplierPrices`; a salesperson
  limited to own clients sees only their clients' loads and messages. A new kind of event adds its entry there.
- **Exceptions and each person's day** (S7 section 6, read-only): `Reports\ExceptionsReport::for($user)` (route `exceptions.index`,
  sign-in only; a part is null for whoever's screens don't cover it): late order contracts, orders stuck longer than
  `BusinessSetting::stuck_days`, containers past their ETA, PCs expired or missing on open orders, office expenses whose payment has
  no proof, and supplier balances where the documents and the books differ. The home page's "Your day" and the morning summary
  count `NoticeQueries::openCount`, `PostingQueue::waitingCount` and open `service_requests` assigned to the reader.
- **Closed records** (S7 section 6, `Workflow\ClosedRecords`): a container on board (`container_is_shipped`) changes its
  number, type, seal, client or loads only for `containers.approve` with a reason; reopening a completed or cancelled order
  contract needs a reason. The writer checks the permission, then `withReason()` sets `masdar.change_reason` for the
  transaction; triggers refuse the change without it, and the reason goes in the audit. A new closed record follows the same path.
- **Supplier payments due** (`SupplierOrders\SupplierDues`, read-only): an order owes its lines less
  debit notes plus its supplier's expenses (`owedFor`, also the overpayment limit and the payment
  steps' "paid in full"); each receipt's value falls due `payment_days` after it, paid amounts settle the
  oldest first (`schedule`, `rows`). `PaymentService::payOrders` pays several orders in one transaction;
  `Finance\SupplierPaymentNotices` tells the factory once the payments count (one notice per supplier and day).

