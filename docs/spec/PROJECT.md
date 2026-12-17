# MASDAR — ERP build specification

> **Draft 0.1 — not signed off.** Drafted from MASDAR's own documents and public records (§0).
> Everything MASDAR has not decided is marked `OPEN`; where we suggest an answer it reads
> "OPEN — proposed: …" and stays open until MASDAR confirms. The code builds every `OPEN` item
> configurable and fails loudly rather than guessing. Once signed off, this file is the
> authority for the build (`CLAUDE.md`): where anything else disagrees with it, it wins.

## 0. Status

| Item | Value |
|---|---|
| Client | MASDAR FOR TRADING CO., LIMITED ("MASDAR TRADING") — Hong Kong company no. 2959665, business registration no. 72045911 |
| Version / date | Draft 0.1, 2026-11-17 |
| Signed off by | OPEN |

Sources this draft is built from:

| # | Source | What it gave |
|---|---|---|
| S1 | MASDAR's Proforma Invoice template (PDF) | The PI: header, columns, payment terms, the Yiwu address |
| S2 | MASDAR's "Orders management, observation, and evaluation sheet (订单管理，观察，评估表)" (PDF) | The supplier order and its follow-up steps |
| S3 | MASDAR's phase-1 note (quoted in §2) | Scope: ERP and CRM in one; clients, suppliers, shipping companies; order and container follow-up; a chart of accounts that fits China |
| S4 | Public Hong Kong company records (aggregator sites, not the official registry) | Legal form, incorporation date, registered office |
| S5 | MASDAR's "AI ERP System Structure Suggestion" (PDF, received 2026-11-29) | The system's sections and their order: Dashboard; Operations; customers, suppliers and shipping agents; Accounting; Marketing & Development (§5.9) |
| S6 | The meeting with MASDAR on 2026-11-23 (machine transcript, mostly unclear after the first minutes) | PI types (EXW, FOB, CIF); the order contract is the factory's; a PI is the factory quote plus MASDAR's margin and costs; finance waits for MASDAR's finance department. S5 came after it and wins where they differ (§5.9) |
| S7 | MASDAR's "ERP requirements — SABER" (Word, version 3, received 2026-12-17): one process from the client's request to the container's arrival, with SABER certificates (PC, SC) inside it, gates before each step, notifications, controls and five workflow charts | The order-to-container process, its gates and exception paths, the certificates, the dashboards and the client and supplier notices (§5.10). It is MASDAR's latest and most detailed document: it settles the process; S5 still sets the menu |

## 1. Invariants

Each is held by PostgreSQL (a CHECK, a generated column or a trigger) and proven by a test
before the module that needs it is built. The house rules in `CLAUDE.md` (append-only business
tables, balances computed and never stored, `numeric(18,4)` money and quantities,
`numeric(18,6)` FX rates) apply throughout and are not repeated here.

| # | Invariant | Held by |
|---|---|---|
| I1 | Every journal entry balances: its debits equal its credits in the book currency. | deferred constraint trigger on journal lines |
| I2 | Journal lines, payments, order-step events, container events, goods receipts and container loads are never updated or deleted; a correction is a new row that reverses or supersedes one. | `BEFORE UPDATE OR DELETE` triggers |
| I3 | Nothing is posted with a date inside a closed accounting period. | trigger on journal lines |
| I4 | An issued PI never changes. A change is a new revision under the same PI number, and exactly one revision of a PI is current. | trigger + partial unique index |
| I5 | On every PI line, total quantity = cartons × quantity per carton, and amount = total quantity × unit price. | generated columns |
| I6 | The cartons of an order line loaded into containers never exceed the cartons received for it. | trigger on container loads |
| I7 | An FX rate is greater than zero, and every amount in a currency other than the book currency carries the rate used. | CHECK |
| I8 | A container's status moves only along its allowed path (§5.5); going back is a correction event naming the event it corrects. | trigger on container events |
| I9 | OPEN — proposed: a client's goods are not loaded until the client has paid the PI in full (S1: "70% final payment before shipping"), unless a manager has recorded an exception for that PI. Built with payments (sub-project 5). | trigger on container loads, if confirmed |

## 2. The business

**Who they are.** MASDAR FOR TRADING CO., LIMITED, trading as "MASDAR TRADING", is a private
Hong Kong company limited by shares, incorporated on 10 July 2020 (S4). Its registered office
is a company-secretary address in Wan Chai, Hong Kong. It works from an office in Yiwu,
Zhejiang, China: Room 1608, Block B, Liandu Building, Futian Subdistrict (S1). Yiwu has the
world's largest wholesale market for small commodities.

**What they do (INFERRED from S1–S3).** MASDAR buys goods from Chinese factories and suppliers
for its clients. It follows each order through samples, artwork, packaging and inspection, then
ships the goods in containers through shipping companies. The client gets a Proforma Invoice
(PI) in US dollars with item photos, carton counts, volume and weight. The terms are 30%
deposit and 70% before shipping (S1).

OPEN: does MASDAR earn a commission on each order (an agent), or the margin between the
client's price and the factory's price (a trader)? The answer decides the income accounts,
whether goods are ever on MASDAR's books, and what the PI's price means (§5.6, Q-A2).

**Their words (S3), verbatim:**

> FIRST PHASE: 1. CUSTOMIZED ERP SYSTEM 2. CUSTOMIZED CRM SYSTEM — TWO in ONE
>
> Our three main interaction points are: 1. Clients 2. Suppliers 3. Shipping Companies
>
> Our TWO essential need for follow up are: 1. Orders Status follow up 2. Container Status
> follow up
>
> شجرة المحاسبة لابد تكون مضبوطة بما يتناسب مع خصوصية وضع الصين
>
> ("The chart of accounts must be set up to fit the particulars of the situation in China.")

**Where and when.** The office is in Yiwu, so the time zone is `Asia/Shanghai` (INFERRED from
S1; it replaces the starter's `Africa/Cairo` in sub-project 1). Clients are abroad. OPEN: which
countries; the WhatsApp default country code and the client currencies depend on it.

**Currencies.** PIs are in USD (S1). OPEN: whether factories are paid in RMB (CNY) as is usual
in Yiwu, which other currencies clients pay in, and the book currency (USD is likely; Hong Kong
tax returns are in HKD — MASDAR's accountant decides).

**Languages.** The PI is in English (S1). The follow-up sheet is in English and Chinese (S2).
The starter's screens are Arabic. OPEN: which screen languages the staff need (Arabic,
English, Chinese) and which languages each printed document needs. Adding a screen language
after the modules exist means revisiting every screen, so this is answered before
sub-project 1.

**Team.** OPEN: how many staff, their jobs (§6) and the languages each reads.

**"The situation in China" — how we read it (INFERRED; to confirm with MASDAR and its
accountant).** The company is in Hong Kong, while the work and the factories are in mainland
China. So:

- The books are a Hong Kong company's. A Hong Kong limited company has its accounts audited
  every year and pays Hong Kong profits tax. Hong Kong has no VAT, so the PI carries no tax
  lines.
- Money moves through several kinds of account and between them, often with a currency
  exchange on the way: the Hong Kong company's bank accounts (USD, maybe HKD), and in the
  mainland RMB bank accounts, Alipay or WeChat Pay, cash, or payment agents.
- Client deposits received before shipping are held against their orders until the goods
  ship.

OPEN: is there also a mainland company (for example a Yiwu company or representative office)
with its own books? The starter is single-company (a guard test fails on a `company_id`
column), so a second set of books must be decided before the ledger is built (Q-A1).

## 3. Shared registries

Every registry has exactly one writer (`CLAUDE.md`). "Never changes" lists what a correction
must do by a new row instead of an edit.

### 3.1 Parties

Clients, suppliers (factories and market shops) and shipping companies (OPEN: which of
forwarders, shipping lines, trucking, customs brokers) live in one registry. S3 names them as
the three interaction points of one system, a party can be more than one kind, and the CRM log
(§3.7) is the same for all three. They appear as three screens so each can be granted
separately (§6).

- Columns: code, name (English), name in Chinese and/or Arabic, kinds (client / supplier /
  shipping company — one or more), country, city, address, default currency, notes, active.
- Clients also: default destination ("Shipped to" on the PI), default payment terms (30/70,
  S1), the account manager, how they came to MASDAR (OPEN).
- Suppliers also: market booth or factory address, what they make, bank or payment details
  (who may see them: §6).
- Contacts per party: name, role, phone in international format, WhatsApp, WeChat ID, email.
- Writer: `PartyService`. Never changes: the code. Once any document refers to a party it is
  deactivated, never deleted.

### 3.2 Products

OPEN: does MASDAR keep a reusable catalog (repeat orders), or is every PI line new sourcing?
Proposed: a catalog, and a PI line may create a product on the spot.

- Columns: code, name and description (English; Chinese OPEN), photos, unit (pcs, sets, dozen
  … — a list), carton spec (quantity per carton, carton size giving CBM per carton, gross KG
  per carton), usual supplier, HS code (OPEN — needed only if MASDAR prepares customs
  documents).
- Writer: `ProductService`.

### 3.3 Documents

- **Proforma Invoice (PI)** — §5.2: header, lines, revisions.
- **Supplier order** — §5.3: one factory or supplier; one row of S2.
- **Booking and container** — §5.5.
- **Payment** — §3.5.

### 3.4 Reference lists

Units; container types with their usable CBM and maximum KG (20GP, 40GP, 40HQ … — the figures
are data, not code); ports (loading: OPEN, e.g. Ningbo, Shanghai; discharge: per client);
shipping modes (sea FCL, sea LCL, air, rail, express — OPEN which MASDAR uses); order steps
(§5.3); currencies.

### 3.5 Money accounts and payments

- Money accounts: each bank account, e-wallet, cash box or payment agent, with its currency
  and where it is (Hong Kong / mainland). OPEN: the real list (Q-A5).
- Payments: one row per movement of money — a client receipt, a payment to a supplier or a
  shipping company, a transfer or exchange between MASDAR's own accounts, an expense. Each has
  date, account, currency, amount, rate to the book currency, counterparty, reference, the
  evidence (bank slip or screenshot) and what it is for (a PI, a supplier order, a container,
  an expense). Append-only (I2).
- Writer: `PaymentService`.
- Balances of clients, suppliers and accounts are `SUM()` over payments and documents, never
  stored.

### 3.6 Chart of accounts and ledger

- Journal entries and lines, append-only and balanced (I1), in periods that close (I3). A line
  carries the account, the amount in the book currency, the original currency and amount, the
  rate, and the party and document it relates to.
- Writer: `PostingService` only, from documents and payments by posting rules. No hand-made
  journal except an adjustment entry approved by a manager.
- The chart: §5.6. The posting rules are editable on the Accounting screen, starting from the
  trader reading of Q-A2 (reading 2026-11-17); a rule or money account left empty makes the
  posting fail with a message naming exactly what to set.

### 3.7 CRM log

Interactions (call, WhatsApp, WeChat, email, meeting, factory visit) and follow-up tasks
against any party: who, when, a summary, the next step and its due date. Writer: `CrmService`.

## 4. Shared engines

| Engine | What it does | Rules |
|---|---|---|
| Numbering | Numbers PIs, supplier orders, containers and payments. | Gapless per series and year; never reused. OPEN: MASDAR's current formats (Q-P1). |
| Order steps | Records each step of a supplier order as an event — done, not applicable, or reopened — with date, user, note and attachments. The follow-up board reads the latest event per step. | Append-only (I2). The step list is data (§5.3). |
| Container events | Records each status change of a container with date, place and evidence. | Append-only; allowed path only (I8). |
| FX | Holds a rate per currency per day and converts to the book currency. | OPEN: the rate source (Q-A3). A payment between currencies records the rate actually obtained. |
| Posting | Turns documents and payments into journal entries by rule. | The ledger's only writer. Refuses until the accounting questions are answered. |
| Approvals | A manager's approval on the documents §6 names. | An approval is a row (who, when); approved means immutable. |
| Notifications | In-app alerts (starter). WhatsApp to clients is OPEN (§8). | §7 lists them. |
| Attachments | Files on parties, products, PIs, supplier orders, steps, containers and payments (starter). | They replace S2's "designated folder" (§5.3). |
| Printed documents | PDFs: the PI exactly in MASDAR's layout (S1). OPEN: a supplier order contract, the packing list, the commercial invoice. | English (S1); other languages OPEN (Q-B2). |

## 5. Modules

### 5.1 CRM — clients, suppliers, shipping companies

S3: "TWO in ONE" — one system, one party registry and one sign-in for the ERP and the CRM.

- Screens: clients, suppliers, shipping companies; a party's page (contacts, interactions,
  tasks, and its PIs, supplier orders, containers and balance); my follow-up tasks. The CRM
  menu adds (2026-11-18): an overview (new clients, contacts this week, overdue follow-ups,
  clients gone quiet, orders confirmed, where the clients are by stage, how clients find MASDAR
  and how many confirm, contacts per person), the pipeline (clients by stage, moved between
  the stages a person sets) and the activity of every contact with every party.
- Client pipeline: OPEN — proposed stages: lead → inquiry → PI sent → order confirmed (deposit
  received) → in production → shipped → delivered. Every stage after "PI sent" is read from the
  documents, never typed. Built so (2026-11-18): the stages list marks those that follow the
  documents; a client's stage is the latest of the stage a person set (logged, append-only) and
  the stage its latest PI has reached (issued → PI sent, confirmed, a factory order → in
  production, its goods on board → shipped, every container delivered → delivered). A client
  nobody has contacted for N days (setting, proposed 30) in a stage still chased has gone quiet.
- OPEN: do clients, suppliers or shipping companies ever sign in (a portal)? Proposed for
  phase 1: staff only; clients get status updates through a channel (§7).

### 5.2 Proforma Invoice (PI)

The PDF follows S1 exactly: the MASDAR logo, "MASDAR FOR TRADING CO., LIMITED", the Yiwu
address and phone, the title "Proforma Invoice (PI)".

- Header: To (client), Shipped to, PO NO, PO DATE, currency (USD by default), payment terms.
- Lines: No, picture, item name & description, CTN, QTY/CTN, TOTAL QTY (= CTN × QTY/CTN), UNIT,
  PRICE, AMOUNT (= TOTAL QTY × PRICE), Total CBM (= CTN × CBM per carton), Total KG (= CTN × KG
  per carton). Totals of quantity, amount, CBM and KG.
- Footer: the PI's terms, printed as in S1 ("30% DEPOSIT 70% FINAL PAYMENT BEFORE SHIPPING").
  The deposit percentage is set per PI and defaults from the client. OPEN: who may change it.
- Workflow: draft → issued (immutable, I4) → accepted by the client → confirmed when the
  deposit arrives. A change after issue is a new revision; a cancellation carries a reason.
- Each PI line is bought from one supplier (INFERRED: a Yiwu order is usually bought from
  several suppliers). The PI shows the client's price only — never the supplier or the
  supplier's price.
- OPEN (Q-P1, Q-P3): is "PO NO" the client's purchase-order number or MASDAR's own number? Is
  there a quotation before the PI? Are freight and other charges on the PI or invoiced
  separately?
- A confirmed PI is MASDAR's sales order; the screens call it what MASDAR does, a proforma invoice (PI) (S5, S6).
- Quotations (built 2026-11-18, ahead of Q-P1's answer): a price offer before the PI —
  client, currency, incoterm, validity (setting, proposed 30 days), terms, and lines (a product
  or free text, unit, packing, MOQ, price, an optional quantity; supplier and cost seen only by
  who sees supplier prices). Draft → sent (numbered `QT-…`, never changed after; a revision is a
  copy) → accepted or declined; past its date unanswered it shows as expired. An accepted
  quotation becomes one draft PI with its lines. Printed in English in MASDAR's layout.

### 5.3 Supplier orders and the order follow-up (essential need 1)

A supplier order is MASDAR's purchase order to the factory; the menu calls them "Purchase
orders", numbered `PO-…` on a new installation (the prefix is a setting). It prints as a
**purchase contract** (采购合同) in English and Chinese for S2's first step, "order contract
confirmation & stamp": MASDAR as the buyer, the factory as the seller, the factory's prices,
delivery date, payment and MASDAR's terms (a setting; standard terms until MASDAR writes its
own), with places to sign and stamp. It never shows the client or MASDAR's selling price.

A supplier order is one factory or supplier's part of a client order — one row of S2. Its lines
are PI lines, so a PI bought from five suppliers gives five supplier orders. OPEN: can one
supplier order combine several clients' PIs? (The model allows it.)

- Header (S2): factory/supplier, order no, confirmation date, delivery date. The delivery date
  is the supplier's promise; a change is recorded as a new date, never overwritten, so
  slippage can be measured. Also the supplier's price per line (RMB by default) and the
  supplier's deposit and payment terms.
- Steps, in S2's order. Each step is marked done or not applicable, with date, user, note and
  attachments:
  1. Order contract confirmation & stamp — the stamped contract attached.
  2. Order uploaded to designated folder — OPEN: drop it (the attachment in step 1 is the
     folder) or keep it as a check.
  3. Deposit — OPEN: the deposit paid to the factory, the client's deposit to MASDAR, or both.
     Proposed: the factory deposit; the client's deposit shows on the PI.
  4. Initial sample confirmation — photos attached.
  5. Artwork confirmed — artwork files attached.
  6. Final sample confirmation.
  7. Labeling and packaging.
  8. Examine & receive goods & update in the system — the goods receipt: cartons received per
     line, the inspection result (pass / fail / pass with notes), photos, measured CBM and KG.
     OPEN: where goods are received (MASDAR's warehouse, the forwarder's, the factory).
  9. Booking shipping — links the order to a booking (§5.5).
  10. Loading the container — completed by the container loads (§5.5).
  11. Money transfer to factory — the final payment to the supplier.

  OPEN: must the steps happen in this order? (Proposed: no — shown in order, recorded as they
  happen.) Do some steps not apply to some orders (e.g. no artwork for stock goods)? What due
  date does each step get? (Proposed: set per order, defaulting from the delivery date by
  offsets MASDAR chooses.)
- Until sub-project 5 adds payments, the two money steps (3 and 11) are recorded as steps with
  the amount and evidence attached; sub-project 5 links them to payments.
- The follow-up board: S2 as a screen. One row per supplier order, one column per step, each
  cell showing done, due or late. Filters by client, supplier, follower and status; late rows
  first.
- Supplier evaluation (S2's title: "management, observation, and evaluation"): per supplier,
  on-time delivery against the promised date, sample rounds and inspection failures (§7).
  OPEN: any score MASDAR already uses.

### 5.4 Goods between receipt and loading

INFERRED: MASDAR holds goods only between receipt (step 8) and loading (step 10). What is on
hand is received − loaded per order line, computed and never stored. OPEN: does MASDAR keep any
stock of its own for sale?

### 5.5 Shipping and the container follow-up (essential need 2)

A **commercial invoice** prints per client per container (built 2026-11-18, ahead of Q-C4): MASDAR
as the seller, the client as the buyer, the goods loaded at the PI's prices with their HS codes,
quantities, CBM and gross weight; the container, seal, vessel, B/L, ports and country of origin;
the shipment's incoterm (else the default setting) and MASDAR's bank details when set. Numbered
`CI-{shipment}-{client code}`.

- Booking: shipping company, mode (§3.4), booking no, port of loading, port of discharge, ETD,
  ETA, vessel and voyage, B/L no.
- Container: number, type, seal no, its booking; its capacity comes from its type.
- Loads: which order lines and how many cartons (no more than received, I6), giving CBM and KG
  loaded and the fill against capacity. A container may carry several clients' goods, and an
  order may go in several containers (INFERRED: consolidation is common in Yiwu; OPEN to
  confirm, Q-C3).
- Status path (events, I8): booked → empty container at the warehouse → loading → loaded &
  sealed → gated in at port → on board (departed) → in transit → arrived at port of discharge
  → released / delivered. OPEN: MASDAR's own list of statuses (Q-C2).
- The container board: every container with its status, ETD and ETA, days late, the clients
  and orders inside and its documents.
- Documents per container — B/L, packing list, commercial invoice, certificate of origin,
  loading photos — are attached in phase 1. OPEN: which the system should produce (proposed:
  the packing list, from the loads).
- Costs per container: freight, trucking from Yiwu to the port, customs declaration and so on.
  OPEN: are they recharged to clients, and how does a shared container split them? (Proposed:
  by CBM loaded.)

### 5.6 Accounting — the chart of accounts for China

Blocked until Q-A1 to Q-A4 are answered. The chart below is INFERRED and only a starting point
for MASDAR's accountant. Each account has a currency (or "any"), and each real money account
(§3.5) gets its own sub-account.

| Code | Account | Notes |
|---|---|---|
| 1 | **Assets** | |
| 11 | Cash and bank — Hong Kong | one sub-account per Hong Kong bank account and currency |
| 12 | Cash and bank — mainland China | RMB bank accounts, Alipay, WeChat Pay, RMB cash |
| 13 | Money in transit | transfers and exchanges between MASDAR's own accounts, Hong Kong ↔ mainland, until they arrive |
| 14 | Client receivables | per client and currency |
| 15 | Deposits paid to suppliers | per supplier, until the goods are received |
| 16 | Goods received, not yet shipped | only if MASDAR is a trader (Q-A2) |
| 17 | Other receivables and prepayments | rent deposit, prepaid expenses, staff advances |
| 18 | Fixed assets | office equipment, net of depreciation |
| 2 | **Liabilities** | |
| 21 | Client deposits received | advances held against PIs until the goods ship |
| 22 | Supplier payables | per supplier, usually RMB |
| 23 | Shipping company payables | per shipping company |
| 24 | Accrued expenses | audit fee, rent, salaries |
| 25 | Directors' / shareholders' current accounts | money paid in or drawn by the owners |
| 26 | Hong Kong profits tax payable | |
| 3 | **Equity** | share capital, retained earnings, current-year result |
| 4 | **Income** | sales of goods (trader) **or** commission income (agent) — Q-A2; service fees (sourcing, inspection); freight recharged; FX gains |
| 5 | **Cost of sales** | purchases from suppliers (trader only); freight and port charges; trucking to port; inspection; labels and packaging |
| 6 | **Operating expenses** | Yiwu office rent; salaries; staff visas and residence permits; Hong Kong company secretary and registered office; audit and accounting; bank and transfer charges; communications; travel; warehouse |
| 7 | **Other** | FX gains and losses (realised, unrealised); bank interest |

Reports from the ledger: trial balance, profit and loss and balance sheet, in the book currency
and per currency; client, supplier and shipping-company statements; cash position per account
and currency.

### 5.7 HR — employees, leave, attendance and payroll

Added 2026-11-18 at our proposal: S3 does not ask for it, and MASDAR has not yet said what its
HR work looks like (Q-H1). Built like phase 1: every choice MASDAR has not made is a setting
or an editable list, and the screen says so where a missing setting matters.

**Employee file.** Code (`EMP-0001`, never changes), name and local (Chinese) name, job title,
department, work location (Yiwu office, Hong Kong, warehouse …), employment type, nationality,
contact details, emergency contact, ID or passport number, salary bank details, joining date
and leaving date. An employee may be linked to one user account, which lets them request
their own leave. ID numbers and bank details are shown only to HR and payroll.

- **Salary history**, append-only: base salary and fixed monthly allowances, in a currency,
  from a date. The salary in effect on a date is the latest row on or before it; a change or a
  correction is a new row. Seen only by those who see payroll.
- **Documents**, append-only: passport, residence permit, work permit, visa, labour contract,
  health check … each with its number, issue and expiry dates and the scan. A renewal is a new
  row of the same kind; the newest is current. A current document of an employee still on the
  staff that expires within N days (setting, proposed 60) or has expired is on the home page
  and in the morning summary of HR and managers. For foreign staff in Yiwu the residence
  permit is the one that matters most.

**Leave.** Leave types are a list (annual, sick, unpaid, marriage, maternity, paternity,
bereavement to start), each with its days a year (blank: not counted) and whether it is
paid. An employee's allowance for a year can be set apart from the type's (e.g. statutory annual
leave of 5, 10 or 15 days by years worked). A request (employee, type, from, to, days — half
days allowed) is append-only; its decisions (approved, rejected, cancelled) are rows of their
own, and its status is the latest. Balance = allowance − approved days that year, computed.
A request beyond the balance is refused. Nobody decides their own request. Approvers are told
of a new request; the employee is told of the decision.

**Attendance.** A monthly sheet per employee and day. Nothing recorded on a working day means
present; HR records absences, half days, late arrivals, remote days and overtime hours.
Records are append-only; the latest for a day counts. The working week and the public
holidays (including China's make-up working days) are settings and a list — the holidays are
not guessed: the sheet warns while the year has none.

**Payroll.** A monthly run per currency (`PR-2026-0001`): draft → approved → (void). Preparing
a draft makes one line per employee on the staff that month with a salary in that currency:

| Line | From |
|---|---|
| Base salary, allowances | the salary in effect at the month end, prorated by working days for a joiner or leaver |
| Overtime pay | overtime hours × base ÷ (days a month × 8) × the overtime multiplier (setting, proposed 1.5) |
| Unpaid days | approved leave of unpaid types and recorded absences (a half day counts ½) in the month |
| Deduction for unpaid days | unpaid days × base ÷ days a month (setting, proposed 21.75, China's standard) |
| Social insurance and housing fund | employee and employer shares at the rates set, on the base salary within the bases set — OPEN (Q-H3): no rate is assumed; a run warns while they are not set |
| Individual income tax | entered per line — OPEN (Q-H4): withheld as the tax bureau's system computes it |
| Bonus, other deductions | entered per line |

Gross = base + allowances + overtime + bonus − deduction; net = gross − employee shares − tax
− other deductions. Both are computed by PostgreSQL. A draft's lines can be edited; approving
needs a manager and freezes the run. An approved run posts from the accounting queue:

| Dr | Cr |
|---|---|
| 6201 Salaries (gross) | 2402 Salaries payable (net) |
| 6203 Employer social insurance and housing fund | 2403 Social insurance and housing fund payable (both shares) |
| | 2404 Individual income tax withheld |
| | 1703 Staff advances (other deductions) |

Salaries are paid as payments of kind "salary payment" against the run (Dr 2402 / Cr the money
account); the run shows paid against net. A run is voided only with no salary payment counting
and its entry reversed; the month can then be run again. Payslips print per employee, in
English with Chinese labels.


### 5.8 Beyond phase 1 — what a full ERP adds

Added 2026-11-18 at MASDAR's request ("build all of it"), ahead of answers to §11. Built like
phase 1: what MASDAR has not decided is a setting, and a missing setting or credential is said
on the screen, never guessed.

**Profit per sales order and per container** (screen `profit`; it shows factories' prices, so it
also needs supplier prices to be visible). Computed every time from the documents, in the book
currency:

- sales: the PI's lines (current revision) at the rate of its confirmation date, less its issued
  credit notes;
- goods cost: the supplier order lines carrying its lines (any revision, not released) at the
  rate of each order's confirmation date, less the PI's share of those orders' issued debit
  notes; a line on no order yet counts at its supplier price and the figure is marked estimated;
  a line with neither is marked and not counted;
- freight: each container's costs (its posted shipping bill, and the expenses paid against it)
  split between the PIs loaded in it by CBM, weight, value or cartons — setting
  `container_cost_split`, CBM to start (Q-C3);
- other costs: expenses paid against the PI (an expense may now name a PI).

A missing FX rate is said on the row, which stays out of the totals.

**Ageing** (a financial report): receivables and payables per party and currency from posted
lines on the posting rules' accounts; payments and credits settle the oldest invoices first; what
is left is aged by its entry date into the buckets of `ageing_buckets` (30, 60, 90 to start);
more paid than invoiced is an advance.

**Claims and notes** (screen `claims`): a claim — short, defective, wrong, damaged, packing,
late — against a factory (its purchase order) and/or with a client (their PI), with photos, its
status a log (open → with the factory → agreed (with the amount) → closed; or rejected;
reopening allowed). It is settled by notes: a **credit note** to the client (`CN-`, in the PI's
currency) lowers what is due on the PI — "settled" on a PI is now paid + credited, in the PI's
balance, the unpaid-before-shipping alert and the loading check; a **debit note** on the factory
(`DN-`, in the order's currency, printed in English and Chinese) lowers what is still to pay —
the order's payment steps compare paid with total − debited. A note is a draft, then issued by a
manager (`claims.approve`, its number then), then posted from the accounting queue (credit note:
Dr 4102 / Cr 1401; debit note: Dr 2201 / Cr 5102); voiding needs that entry reversed.

**Documents by email and WhatsApp.** The PI, quotation, purchase contract, packing list,
commercial invoice and the notes are made into a PDF from their own printed page (a headless
Chromium in the server image), downloadable and sendable from the page: by email (a real mailer,
`MAIL_*`; replies go to the sender) or by WhatsApp as MASDAR's approved document template
(`WHATSAPP_DOCUMENT_TEMPLATE`, a document header and the reference and company name in its body).
Sending needs the edit level of the document's screen; a draft is never sent. Every attempt is
logged (`document_sends`), sent or failed with the reason.

**Factory quotes** (screen `sourcing`, under Sales; factories' prices, so it needs supplier prices
to be visible). A sourcing request (`RFQ-`): what the client wants, how many, a target factory
price, when. Each factory's answer is a quote — price and currency, minimum order, lead time,
packing, valid until — compared side by side in the book currency at the latest rate, against
the target, the lowest marked. Choosing one decides the request (its quotes then never change)
and puts it on a draft quotation line through the quotation's own writer: the factory, its price
and packing, and the selling price given there. A request can be closed without choosing, and
reopened until it is on a quotation.

**Bank reconciliation** (screen `bank_reconciliation`): a bank's CSV statement is imported for a
money account (the columns and date format chosen on import); its lines never change. Each line
is matched to the payment it is — same account, same signed amount (PostgreSQL) — by hand or all
at once where exactly one payment that counts, unmatched, of that amount lies within a week. A
line with no payment (a bank charge) is recorded as a payment from the line. The page shows the
bank's closing balance against the system's, and the payments of those dates on no line.

**Exchange revaluation** (Accounting → Revaluation, posted by a manager): at a date, every asset
and liability balance in another currency — per account, party and currency — is restated at
that day's rate; the difference posts to the rule `fx_revaluation` (7101). The lines say which
currency they revalue, so the next revaluation carries on from them; one can be reversed.

**Opening balances** (Accounting → Opening balances): a CSV of balances — date, account, party,
currency, amount (+ debit, − credit), rate, memo. Each date becomes one draft manual entry
(event `opening_balance`) balanced against 3901 Opening balance equity; open invoices dated as
the invoice age right. A manager posts the drafts.

**Expense claims** (screen `expense_claims`, and "My expenses" for everyone): a claim with its
receipts (date, kind from the `expense_category` list — each kind names its account — amount, the
PI or container it was for), submitted, then approved, rejected or returned by someone else
(never one's own; decisions in order — PostgreSQL). An approved claim is posted (each kind's
account / 2405 Staff expense claims payable) and paid back with a payment of kind
`claim_payment` (2405 / the money account), only once approved and in its currency.

**Budgets** (screen `budgets`): an amount per income or expense account and month; against it,
the actual from posted lines, to a month of the year.

**Fixed assets** (screen `fixed_assets`): cost, residual value, life in months, the month
depreciation starts and three accounts (1801, 1802, 6601 to start). A month is depreciated once
for all assets, straight-line, never below the residual value, in one entry (event
`depreciation`) whose lines are recorded per asset; cost, life and accounts freeze once
depreciated; a disposed asset stops.

**Samples** (screen `samples`): a sample (`SMP-`) for a client, from a factory, its steps a log —
requested, being made, received in Yiwu, sent (courier and tracking number), approved or rejected
by the client, cancelled — with photos.

**Service invoices** (screen `service_invoices`): what MASDAR charges besides goods — sourcing
commission, inspection, factory visits, samples, freight recharged (the `service_income` list,
each kind naming its income account: 4201, 4301, 4401). Draft, issued by a manager (`INV-`),
posted (1401 the client / each kind's account), voided once reversed. One on a PI counts in that
PI's profit; it ages and is paid like any receivable. Sent as PDF like the other documents.
(This is where commission is invoiced if MASDAR works as an agent, Q-A2.)

**In the warehouse** (Goods receipt → In the warehouse): per order line, the cartons received
less those loaded, with CBM, where and since when — what waits in Yiwu, computed.

**Tracking links**: a shipping company has a tracking address with `{container}`, `{bl}` or
`{booking}` in it; a container (and the client portal) links to it. Status updates still come from
people; an automatic feed from a tracking service waits for which one MASDAR uses (§8).

**AI drafts** (`config/ai.php`, on only with an AI key): a client's message read into proposed
quotation lines — reviewed, priced and ticked before the quotation's writer adds them; a
product's name and specification suggested in Chinese, to copy in. Nothing is saved by the AI.

**Client portal** (Q-R2; off until switched on in Business options): a client's account,
given from the client's page, linked to that one client and holding no role. It sees only that
client's orders with paid and due, the PI as printed, their containers (status, ETA, their goods,
the tracking link) and their statement — never a factory, a price MASDAR pays or another client.
Every staff screen sends it back to the portal.

**Analysis** (screen `analytics`): confirmed sales by month, by client, by product and by
account manager; purchases by factory and by month; quotations written, sent, answered, won and
turned into a PI — all in the book currency, each document at the rate of its date (one without
a rate is left out and said). Sales limited to their own clients see theirs; purchases need
supplier prices to be visible.

### 5.9 The system's structure (S5)

MASDAR sent the structure it wants the system arranged in (S5). The menu follows it: its five
sections, in its order, each screen under the section that holds it. What MASDAR's list does not
name sits under the nearest section until MASDAR says whether to keep it (Q-S8); HR and
administration keep their own sections.

| S5 | Item | Where it is in the system | State |
|---|---|---|---|
| 0 | Dashboard — overview, KPIs, alerts and business performance | Home: PIs confirmed this month (against the same days of last month) and this financial year, money received this month, the open-work counts and the alerts; Analysis | Built |
| 1.1 | Request for quote — images and quantities from the customer, in chat groups or as an RFQ | Factory quotes: a request with its quantities and photos; the AI draft reads a pasted message | Partly: nothing is taken from chat groups (Q-S4) |
| 1.2 | Factory quote | Factory quotes: the factories' quotes compared, one chosen, and put on a PI with MASDAR's margin and costs (S6) | Built |
| 1.3 | Proforma invoice — "PIs are of different types" | Proforma invoices (PI); a PI is the factory quote plus MASDAR's margin and costs (S6) | Built: each PI has a type from the list `pi_type` (EXW, FOB, CIF) and the place it names; it is issued with one and keeps it (trigger); the PI prints "TERMS: FOB Ningbo" |
| 1.4 | Order contract | Order contracts (OC): the order with the factory and its bilingual contract (S6) | Built |
| 1.5 | Goods received note — on the phone | Goods received (GRN); the screens work in a phone's browser | Built: the system installs on a phone's home screen as a web app (Android, iOS) and works in any computer's browser (S6); an app-store app stays open (Q-S5) |
| 1.6 | Container list planning — what to load, a list to export | Each container's loading plan: cartons per line of the order contracts booked on its shipment, how full it will be (CBM, KG), the planned list printed, and planned against loaded | Built |
| 1.7 | Warehouse — load from the factory or from preset warehouses | Each order contract says where it loads: at the factory or from a warehouse on the list `warehouse` (Lists & options, empty until Q-S6); goods received suggest those warehouses; goods in the warehouse (received, not loaded) | Built; the warehouses themselves wait for Q-S6 |
| 1.8 | Container packing list — updated on the phone, exported | Container follow-up: the packing list | Built |
| 1.9 | Container commercial invoice — percentage model and sales model | Container follow-up: the commercial invoice, sales model | Partly: the percentage model is to build (Q-S3) |
| 1.10 | Orders — every order's status for the managers | Each PI's page: its stage, order contracts and their steps, cartons ordered/on order/received/loaded per line, containers and ETA; the Order contracts board for every order | Built |
| 2.1–2.3 | Customers, suppliers, shipping agents — orders, containers, finance, chat | Clients, Suppliers, Shipping companies: documents, money and the CRM log on each page | Built; chat is OPEN (Q-S4) |
| 3.1 | Banks | Payments (money accounts, exchange rates) and Bank reconciliation | Built |
| 3.2 | Chart of accounts | Accounting | Built |
| 3.3 | Manual journals | Accounting → Journal | Built |
| 3.4–3.5 | Accounts payable, accounts receivable | Financial reports: ageing; each party's money on its page | Built as reports |
| 4.1 | CRM | CRM | Built |
| 4.2 | Products & sourcing | Products, Samples (factory quotes are under Operations, as in 1.2) | Built |
| 4.3 | Marketing | — | OPEN (Q-S7) |
| 4.4 | AI development | AI drafts: quotation lines from a client's message, translation to Chinese | Partly; the rest is OPEN (Q-S7) |

Under the nearest section until Q-S8: Quotations and Service invoices and Claims & notes
(Operations), Expense claims, Budgets, Fixed assets and Profit (Accounting). The client portal is
a switch, off.

S5's "percentage model" next to the "sales model" reads as MASDAR working both as an agent paid a
percentage and as a trader (Q-A2): it changes how a container is invoiced and posted, so it waits
for Q-S3.

### 5.10 One process from request to arrival, with SABER (S7)

S7 asks for one process in which each stage feeds the next, and for SABER certificates inside it
rather than as a separate stage: the product certificate (PC) for an item, and one shipment
certificate (SC) per container that holds an item needing a PC. Its principles: data is entered
once and inherited by the next record (item → PI → order contract → receipt → container → SC →
container invoice); a record does not move on until its stage's conditions are met, and the
person is shown a list of what is missing rather than a general error; each change of state
sends its notices and tasks; each refusal has a correction path back to the right step; the
system suggests and the person decides; everything is audited.

**How it is built.** Each S7 gate is a named check in `App\Services\Workflow` that returns the
list of what is missing, each item with a link to where it is fixed. The screen shows that list
before the button; the writer refuses with the same list; the hard rules are also PostgreSQL
triggers (house rules). A gate S7 allows to be a warning ("prevent sending, or a clear warning")
is a switch on Lists & options. Notices to clients, suppliers, agents and designers are kept in
one log in the reader's language and go out on WhatsApp or email where a channel is set; until
then they wait in a "to send" list for a person to send.

| S7 | Requirement | Where it is in the system | State |
|---|---|---|---|
| 2.1 | Requests from clients through easy channels; from a visit with the client; a link for the supplier to add items; prices asked from suppliers when none are recent | Factory quotes (requests and the factories' quotes); AI draft from a pasted message | Partly: the supplier link and sending to suppliers wait for Q-T8 |
| 2.2 | Item data: unit, packing, CBM and weight per unit, warning past the container's volume; needs a PC (number, expiry, issuer, factory and supplier); sample before or after production; design; packing photos and shipping marks from the supplier; an archive per item; notice when a PC expires | Products: "What the item needs" (PC, sample before or after production, design, packing photos and shipping marks); SABER product certificates per item and factory (number, issuer, dates, scan), never changed, a mistake voided with a reason; the item's archive (designs, certificates, documents); certificates expired or within `pc_warning_days` (30) on the home page and in the morning summary, and each client with the item on an open order told once (Notices to send) | Built; the volume warning is in the loading plan (slice 6) |
| 2.3 | Unconfirmed orders to the client in one Excel or a link; as a PI in USD or local currency, with a rate; priced by a margin or a selling price; type CIF, FOB or EXW; the client deletes, edits and adds; check boxes for certificate, sample and design; the changes shown before approval | PIs (types, margin pricing, revisions); each line's check boxes (PC, sample before or after production, design, shipping marks), taken from the item and changed in the draft, with the PC's state for the line's factory; the client portal (off) | Partly: the client's edit link waits for Q-T9 |
| 2.4 | Orders the client approves move on, those with a tax refund marked; a missing or expired PC offers a request to the certificate agent; a design offers a request to the designer; contracts sent to suppliers; deposits and pickup dates arranged | PI confirmation: the tax-refund mark (set until confirmed, then never changed); the confirmation lists a PC missing, expired or expiring and a design missing as warnings, each offering a request to the certificate agent or the designer; requests go to a supplier marked as an agent or designer (a notice in its language) or to staff (in the app), and recording the PC closes them; order contracts, the follow-up board; order contracts are not sent or stamped while an item needs a PC and has no valid one for the factory (a block, or a warning when Lists & options says so; one expiring soon warns), shown on the order and on the send page | Built; agents and designers outside or staff per Q-T1 (both work) |
| 2.5 | Samples before production (approved → the order is confirmed; rejected → the factory is told why and asked for another) and after; followed in the system | Samples of an order contract are asked for from its page, one per item needing them, with a notice to the factory in its language; the initial (final) sample step cannot be marked done until each item needing a sample before (after) production has one approved, and the last approval completes it; reopening an approval reopens it; a rejection needs the reason, and the factory is told it and asked for another | Built |
| 2.6 | Receipt in the warehouse: client told with actual CBM and weight and the total received to date; receipts suggested by container volume, weight and position (inside, middle, outside); refused without packing photos and shipping marks when needed; expenses at receipt with who paid; supply value and the supplier's expenses to the supplier's account; office-paid expenses need the payment and its proof | Goods received: an item that needs them is received only once the factory's packing photos and shipping marks are filed on the order contract (by kind), asked for from the order with a notice; the client gets one notice a day with each receipt's actual CBM and KG (measured, else the PI's per carton) and all their goods in the warehouses now ; expenses at receipt (delivery, packing, labels, labour; a list) on the receipts screen or the order contract, each saying who paid: the supplier's is owed to them and posted from the accounting queue (rule `operation_expense`: Dr receipt and loading costs, Cr the supplier's account), the office's is a payment of kind expense with its proof and reference, entered only by someone who records payments; an expense never changes and is voided with a reason, after its payment or entry is reversed | Built: the marks gate, the client notice and the expenses. The supply value on the supplier's account stays with the posted supplier invoice (slice 5c lists what is due) |
| 2.7 | Payment term set at receipt; due payments listed; several orders paid at once; supplier notices | Payment term (days after receipt) on the order contract, asked for at the first receipt and kept once goods are in ; payments due (Payments → Due to suppliers): each receipt's value at the line's price falls due the term after it, a supplier-paid expense the term after it was incurred, and what is paid or credited by debit notes settles the oldest first; ticked orders are paid at once from one account (one payment each, all or none, no order paid more than it owes with its supplier's expenses); the factory gets one notice a day of what was paid and what is left on each order, once the payments count; the home page and the morning summary count the orders with a payment due | Built |
| 2.8 | Shipping agents asked for prices (inland + sea), the best suggested, sent to the client with the pickup date; 68 CBM and 28 t watched | Containers (shipments, the loading plan) | Built (slice 6b): freight requests (`freight_requests`, `freight_quotes`, `freight_offers`; Containers → Freight requests). Filled from the client's goods still to ship (CBM, KG, the latest delivery date of orders not fully received); fewer containers than the goods need is a warning; agents asked by notice in their language; quotes compared in the book currency, the cheapest valid one marked; offers sent in rounds as options A, B … with the client's price and the day all goods are in; the client's choice recorded and the shipment opened with that agent. 40HQ is 68 CBM / 28,000 kg (was 26,500 kg) |
| 2.9 | FOB orders loaded at factories: nearby orders suggested within volume and weight | Loading plan | Built (slice 6c): factories carry a latitude and longitude (supplier form), warehouses theirs on the warehouse list; a container's page lists the open FOB orders not booked yet whose factory is within `fob_nearby_km` (Business options, 50 to start) of where the container loads, or in the same city when a place has no position, with their CBM and KG left and whether they fit what the container has left; one click books the order on the shipment and it joins the plan. Nearness is open (Q-T4) |
| 2.10 | Loading by barcode; another client's goods only with management's and the client's permission, both recorded; tax-refund orders only after a tax-inclusive invoice is opened; loading expenses with proofs; client told what was and was not loaded; packing list without prices | Containers (loads, packing list) | Built (slice 6a): a container is for a client (`containers.client_id`, fixed once goods are in); another client's goods need management's permission (`containers.approve`) and that client's agreement with who agreed and how (`container_permissions`, append-only), held by a trigger; a tax-refund order needs an attachment of kind `tax_invoice` on its order contract (trigger); loading expenses at stage `loading` (supplier-paid against its order contract, or office-paid with proof); the client is told what went in, what is still in the warehouse and what the factory has not delivered (notice `goods_loaded`, one per client and day); a scan box picks the line by the line code, item code or order number. The packing list carries no prices. Carton labels with barcodes are not printed yet |
| 2.11 | One SC per container with a PC item; invoice matched with the packing list before the request; SC number and date kept on the container | Containers | Built (slice 7a): `shipment_certificates` (one live per container, never changed, voided once with a reason, the scan attached); asking a certificate agent for it (a notice, `sc_request`) waits for the goods to match: every item priced and with its HS code, every item needing a PC with a valid one for its factory (`ShippedGates::scRequest`); the invoice and the packing list come from the same loads, so items and quantities cannot differ |
| 2.12 | Not "shipped" before the SC (when needed) and the loading expense proofs; not invoiced before the shipping cost document; inland and sea freight in USD and RMB to the shipping agent's statement as payable; the container invoiced by selling price or by commission; the account manager or accounts told | Containers, the shipping bill, the commercial invoice | "On board" built (slice 7a): refused before the SC when an item needs a PC (`ShippedGates::onBoard`, and the trigger `container_events_sc_guard` when the status first reaches it), and while an office-paid loading expense has lost its proof; no loading expense recorded is a warning. Built (slice 7b): the agent's freight bill per container (`container_freight_bills`: inland and sea freight, each in its own currency, the document attached; never changed, voided once with a reason after its entry is reversed), posted from the accounting queue to the agent's statement as payable (`PostingService::postFreightBill`, event `shipping_bill`, one pair of lines per currency) and counted in the container's costs; recording it tells the clients' account managers (or, without one, those who post to the books) that the container can be invoiced. The client's container invoice (`containers.invoice`, the commercial invoice's layout headed INVOICE) waits for the freight bill (`ShippedGates::invoice`; EXW-only containers need none; not posted yet is a warning) and is made by selling price or by a commission per container; what the commission is a percentage of is the setting `commission_base`, unset until MASDAR answers Q-T7, and a commission invoice waits until it is set |
| 2.13 | Each container followed from booking to the client; staff told to prepare release documents before arrival; PC, SC and documents kept with item, supplier and container | Container board, attachments, alerts | Built: containers arriving within the ETA warning days (or past their ETA), not yet released, without a file of kind "release documents" are on the home page and in the morning summary of those who follow containers; containers on board without the agent's freight bill likewise (not EXW-only ones). Each container's Documents section lists the PC of each item and factory, the SC, the freight bill, the bill of lading and the release documents, each linked to where it is kept; a factory's page lists its items' PCs |
| 4 | An order board with each order's stage; a container board; each person's work for today; one file per order and per container in time order; status colours, search, filters, Excel export | Home, the PI page's order status, the container board | Built (slice 8a): the order board (`orders.board`, from the PI list and the home page's open PIs): every PI issued, accepted or confirmed with the stage it has reached and since when, cartons ordered, received and loaded, the latest ETA, paid of total, and a state — done (delivered), needs action (a late order step, booked to ship and not paid in full, past its ETA) or in progress; a strip of stages, search by PI, PO or client, filters by client and account manager, and an Excel export. The order contract and container boards export to Excel under their filters. Built (slice 8b): a History section on each PI page (every revision and what came from it) and each container page, oldest first, grouped by day: the PI's drafts, issue, acceptance, confirmation and cancellation, payments, order contracts and their steps (automatic notes in the reader's language), samples, receipts, the items' PCs, loads, container statuses, SC and freight bill, permissions, expenses (for those who see suppliers), files and messages to the parties — read from the tables that hold them, only what the reader may see. Built (slice 8c): each person's day on the home page ("Your day": messages to parties waiting to be sent that they see, items waiting to be posted for those who post, requests to agents and designers assigned to them) and the same lines in the morning summary |
| 5 | One notification centre inside, WhatsApp or email outside, for the eighteen events S7 lists | In-app notifications; WhatsApp for container statuses | Built across slices 2–8: inside, the in-app notifications and the morning summary (each in its reader's language); outside, the "to send" list (`notices`): each message is written at the event in the party's language and opened in WhatsApp or email to send. Covered: purchase contracts and payments to factories, sample requests and rejections, missing packing photos and shipping marks, design and PC requests, PC expiry (client and staff), freight quote requests and offers, receipt and loading to the client, container over capacity (on screen at loading), payments due, a missing freight bill, the container invoice ready, release documents before arrival. Waiting: the client's unconfirmed orders as one Excel or a link (Q-T9) and the supplier's link and automatic price requests (Q-T8) |
| 6 | Gates before each step; checks at entry; matching ordered, received and loaded, and invoice, packing list and SC; an exceptions report; the audit log; closed records changed only with a permission and a reason | Audit log, role editor | Gates, checks and matching built with slices 1–7. Built (slice 8c): the exceptions report (`exceptions.index`, from the home page and the order board; sign-in only, each part to those whose screens cover it): order contracts with late steps; orders stuck in a stage (a PI issued or accepted and not confirmed, or confirmed with no order contract, for more than `stuck_days` of Business options); containers past their ETA; items on open orders that need a PC without a valid one for their factory; expenses the office paid whose payment has no proof attached; and, for those who see suppliers and the books, suppliers whose balance by the documents (bills of fully received order contracts and their own expenses, less debit notes and the payments that count) differs from their statement in the books (opening balances aside). Built (slice 8d): closed records — a container on board (its latest status at or past "On board") keeps its number, type, seal, client and loads unless someone with `containers.approve` gives a reason (notes, statuses, invoicing and documents stay open); an order contract completed or cancelled opens again only with a reason. PostgreSQL refuses the change without the reason whatever the path (`masdar.change_reason`, `Workflow\ClosedRecords`), and the audit log keeps it with the change |
| 7 | Chinese for the warehouse and purchasing screens in full; Arabic and English elsewhere; each user picks; messages and files to suppliers in Chinese | Every screen in all three languages; the order contract is bilingual | Built; supplier notices go in Chinese |

## 6. Roles and permissions

OPEN — proposed roles, from the jobs S2 and S3 imply. They replace the starter's `supervisor`
and `staff`; `manager` and `system_admin` stay as the starter defines them.

| Role | Job |
|---|---|
| `manager` | the owner or general manager: every screen and every approval |
| `sales` | account managers: clients, CRM, PIs |
| `merchandiser` | order followers: supplier orders, steps, samples, artwork |
| `warehouse_qc` | receiving and inspecting goods (step 8), loading |
| `logistics` | bookings, containers, shipping companies |
| `accountant` | payments, FX, ledger, statements |
| `hr` | HR and administration (§5.7): the employee file, leave, attendance, preparing payroll |
| `system_admin` | the vendor's support: users, roles, settings, audit log — no business data |

Proposed grants (`view` ⊂ `edit` ⊂ `approve`; — = none):

| Screen | manager | sales | merchandiser | warehouse_qc | logistics | accountant |
|---|---|---|---|---|---|---|
| Clients (with CRM log) | approve | edit | view | — | view | view |
| Suppliers | approve | — (OPEN) | edit | view | — | view |
| Shipping companies | approve | — | view | — | edit | view |
| Products | approve | edit | edit | view | view | view |
| Proforma invoices | approve | edit | view | — | view | view |
| Supplier orders & follow-up | approve | view | edit | view | view | view |
| Goods receipt | approve | — | view | edit | view | view |
| Containers | approve | view | view | edit | edit | view |
| Payments | approve | view | — | — | — | edit |
| Accounting | approve | — | — | — | — | edit |
| Employees (§5.7) | edit | — | — | — | — | — |
| Leave & attendance | approve | — | — | — | — | — |
| Payroll | approve | — | — | — | — | view |

The `hr` role: Employees edit, Leave & attendance edit, Payroll edit (preparing; a manager
approves). Everybody linked to an employee file requests their own leave ("My leave").

Screen grants cannot hide a column or a row. Two rules are built into the screens themselves:
hiding supplier identities and prices from a role that may see a screen showing them, and
limiting a sales user to their own clients. OPEN, each with a proposal (Q-R1):

- Who sees supplier identities and supplier prices — proposed: manager, merchandiser,
  accountant. OPEN whether sales does, since sales sets the client's price.
- Does a sales user see only their own clients? Proposed: yes.
- What needs a manager's approval? Proposed: issuing a PI, a supplier order's prices, every
  payment out, a loading exception (I9), an adjustment journal entry, closing a period.
- Supplier bank details: proposed manager and accountant only.

## 7. Reports and notifications

| Report / alert | Content | Who | When / channel |
|---|---|---|---|
| Order follow-up board | §5.3 | merchandisers, manager | screen |
| Container board | §5.5 | logistics, sales, manager | screen |
| Step overdue | a step past its due date; a delivery date passed with no receipt | the order's follower, manager | in-app, daily |
| Delivery date moved | a supplier changed the promised date | follower, the client's account manager | in-app |
| Unpaid before shipping | a PI not paid in full while its goods are booked | account manager, accountant | in-app |
| Departure and arrival | departed; arriving in N days (OPEN: N); arrived | account manager; the client (OPEN) | in-app; client channel OPEN |
| Client statement | PIs, receipts and balance per currency | accountant; the client (OPEN) | on demand, PDF |
| Supplier statement | orders, deposits, payments, balance | accountant | on demand |
| Supplier evaluation | on-time %, sample rounds, inspection failures | manager, merchandisers | monthly (OPEN) |
| Cash position | balance per account and currency | manager, accountant | screen |
| Financial statements | trial balance, profit and loss, balance sheet | manager, accountant, auditor | on demand |
| Employee documents expiring | a current residence permit, visa, passport or contract expiring within N days or expired | HR, manager | in-app, daily |
| Leave to decide | leave requests waiting for a decision | those who approve leave | in-app, on request and daily |

OPEN (Q-C4): which status changes a client is told of, through which channel (WhatsApp, email)
and in which language.

## 8. Integrations

| System | Use | Credentials | When it is down |
|---|---|---|---|
| WhatsApp (Meta Cloud API, starter) | status updates to clients — OPEN | env only (starter) | messages wait and retry; no order is blocked |
| WeChat | OPEN: needed? Many Chinese suppliers work on WeChat. No integration in phase 1; WeChat IDs are kept on contacts. | — | — |
| Container tracking (shipping line or tracking service) | OPEN, later phase: statuses updated from the B/L or container number | env only | manual updates continue |
| Email | PIs and statements to clients — OPEN | env only (starter mailer) | sending waits; the PDF can be downloaded |
| AI (starter, drafts only) | OPEN, later phase: e.g. draft a PI from a client's product list and photos | env only (starter) | the feature is hidden |
| Tax e-invoicing | None for the Hong Kong company (no VAT). OPEN: mainland fapiao only if a mainland company exists (Q-A1). | — | — |

## 9. Data migration and go-live

- Today: Excel sheets (S1 and S2 are exports of them) and a shared "designated folder" (S2).
  OPEN (Q-M1): S2 says "update in the system" — which system is used today, and does anything
  move from it?
- To bring over — OPEN, proposed: clients, suppliers and shipping companies with their
  contacts; products with photos, if there is a catalog; open PIs and supplier orders with the
  steps done so far; containers not yet delivered; opening balances at the cut-over date per
  client, supplier, shipping company and money account, per currency, agreed with MASDAR's
  accountant.
- Imports go through the starter's Excel import, into each registry through its own writer.
- Cut-over — OPEN (Q-M2), proposed: the follow-up goes live first (sub-projects 1–4) while the
  ledger is agreed; accounting goes live at the start of a period with opening balances.

## 10. Build order

Each sub-project gets its own spec → plan → build cycle, with a review by us and MASDAR before
the next starts. The two follow-ups come first: they are MASDAR's stated essential needs (S3),
and none of the accounting questions block them.

| # | Sub-project | Needs answered first |
|---|---|---|
| 1 | Foundations: name, logo, colours, time zone, languages, roles; clients, suppliers and shipping companies with contacts, the CRM log and tasks | Q-B1–Q-B3, Q-R1, Q-R2, Q-K1 |
| 2 | Products and the Proforma Invoice (MASDAR's layout, revisions, terms) | Q-P1–Q-P3 |
| 3 | Supplier orders and the follow-up board; goods receipt and inspection; supplier evaluation | Q-O1–Q-O5 |
| 4 | Bookings, containers, loads and the container board; status updates to clients | Q-C1–Q-C4 |
| 5 | Money accounts, payments and FX; then the chart of accounts, the ledger and the financial reports | Q-A1–Q-A6 |
| 6 | Migration of open orders and containers, opening balances, go-live | Q-M1, Q-M2 |
| 7 | HR: employee file and documents, leave, attendance, payroll (§5.7) | Q-H1–Q-H5 |

## 11. Open questions

Grouped by the sub-project they block (§10); the first group is needed first.

| # | Question | Who answers | Blocks |
|---|---|---|---|
| Q-B1 | Brand: the Arabic name (if any), the logo file, the brand colours | MASDAR | 1 |
| Q-B2 | Languages: on screen (Arabic / English / Chinese) and for whom; for each printed document | MASDAR | 1 |
| Q-B3 | The clients' countries; time zone `Asia/Shanghai` confirmed; the WhatsApp default country code (or always require the international code) | MASDAR | 1 |
| Q-R1 | Staff numbers and jobs; the roles and grants in §6; who sees supplier identities and prices; sales limited to own clients; what needs a manager's approval | MASDAR | 1 |
| Q-R2 | Do clients, suppliers or shipping companies ever sign in (a portal)? | MASDAR | 1 |
| Q-K1 | The client pipeline stages; how clients come to MASDAR | MASDAR | 1 |
| Q-P1 | Is "PO NO" on the PI the client's number or MASDAR's? Number formats in use today? Is there a quotation before the PI? | MASDAR | 2 |
| Q-P2 | A reusable product catalog, or new items on every PI? Chinese product names? HS codes? | MASDAR | 2 |
| Q-P3 | Freight and other charges: on the PI or separate? Who may change the 30/70 terms? | MASDAR | 2 |
| Q-O1 | Can one supplier order combine several clients' PIs? | MASDAR | 3 |
| Q-O2 | The "Deposit" step: the factory's deposit, the client's, or both? | MASDAR | 3 |
| Q-O3 | Keep "uploaded to designated folder" as a step? Must the steps go in order? Which steps can be skipped, and for which orders? | MASDAR | 3 |
| Q-O4 | Where are goods received and inspected? Can more be received than ordered? | MASDAR | 3 |
| Q-O5 | Due dates for each step; any supplier score already in use | MASDAR | 3 |
| Q-C1 | Shipping modes used; loading ports | MASDAR | 4 |
| Q-C2 | The container statuses MASDAR tracks | MASDAR | 4 |
| Q-C3 | Shared containers (several clients)? How shared costs split; are shipping costs recharged to clients? | MASDAR | 4 |
| Q-C4 | Which status changes the client is told of, how and in which language; which shipping documents the system produces | MASDAR | 4 |
| Q-A1 | Only the Hong Kong company, or also a mainland company with its own books? | MASDAR | 5 |
| Q-A2 | Agent (commission) or trader (buys and resells)? If commission: the rate and what it is charged on | MASDAR and its accountant | 5 |
| Q-A3 | The book currency; the currencies in use; where FX rates come from | MASDAR's accountant | 5 |
| Q-A4 | The real chart of accounts (§5.6 is a draft); the financial year end; the auditor's needs | MASDAR's accountant | 5 |
| Q-A5 | The money accounts (banks, Alipay / WeChat Pay, cash, payment agents) and how money moves between Hong Kong and the mainland | MASDAR | 5 |
| Q-A6 | I9: is loading blocked until the client has paid in full, with manager exceptions? | MASDAR | 5 |
| Q-M1 | The system used today ("update in the system", S2) and what moves from it and from the Excel sheets | MASDAR | 6 |
| Q-M2 | Cut-over dates; the opening-balance date | MASDAR and its accountant | 6 |
| Q-H1 | Does MASDAR want HR in the system? How many staff, where (Yiwu, Hong Kong), which nationalities; who does HR today | MASDAR | 7 |
| Q-H2 | Leave: the types and days a year; the working week (Monday–Friday or –Saturday); who approves | MASDAR | 7 |
| Q-H3 | Social insurance and housing fund: are staff enrolled (foreign staff too)? The rates and the contribution bases for Yiwu | MASDAR's accountant or payroll agent | 7 |
| Q-H4 | Individual income tax: who computes it today; any staff paid from Hong Kong (MPF)? | MASDAR's accountant | 7 |
| Q-H5 | Pay day; paid from which account; overtime rules; how payslips reach staff | MASDAR | 7 |
| Q-S1 | S5 1.3: which types of PI are there? **Answered (S6):** EXW, FOB and CIF. Still open: what each adds to the factory price, and how it shows on the PI | MASDAR | §5.9 |
| Q-S2 | S5 1.4: the order contract's counterparty. **Answered (S6):** the factory | MASDAR | §5.9 |
| Q-S3 | S5 1.9: the percentage model — a percentage of what, shown how on the commercial invoice, and chosen per client, per order or per container? (answers Q-A2) | MASDAR and its accountant | §5.9 |
| Q-S4 | S5 1.1, 2: "chat" — messages between staff inside the system, or each customer's WhatsApp/WeChat group linked to its record? | MASDAR | §5.9 |
| Q-S5 | S5 1.5, 1.8: is a screen that works on the phone enough, or an app from the app store? | MASDAR | §5.9 |
| Q-S6 | S5 1.7: the preset warehouses; who decides between loading from the factory and from a warehouse, and when | MASDAR | §5.9 |
| Q-S7 | S5 4.3, 4.4: what Marketing and AI development should do | MASDAR | §5.9 |
| Q-S8 | The screens S5 does not name (Quotations, Service invoices, Claims & notes, Expense claims, Budgets, Fixed assets, Profit, HR, the client portal): keep them, or hide them for now? | MASDAR | §5.9 |
| Q-T1 | S7 2.4: are the certificate agents and the designers outside companies or MASDAR's own staff? | MASDAR | §5.10 |
| Q-T2 | S7 2.10: the "tax-inclusive invoice" that must be opened before a tax-refund order loads: the factory's VAT invoice (fapiao)? What is recorded from it? | MASDAR and its accountant | §5.10 |
| Q-T3 | S7 2.7: the payment term set at receipt: days from receipt, or a date? Is there a usual term per supplier? | MASDAR | §5.10 |
| Q-T4 | S7 2.9, 8: how close is "near" for FOB loading: the same city or district, or a distance in km? Built as a distance in km as the crow flies (setting `fob_nearby_km`, 50 to start), with the same city when a place has no map position | MASDAR | §5.10 |
| Q-T5 | S7 8: is there access to the SABER platform, or are certificates entered by hand? | MASDAR | §5.10 |
| Q-T6 | S7 2.10: barcodes: does MASDAR label the cartons, or scan the factory's labels? Which scanners? | MASDAR | §5.10 |
| Q-T7 | S7 2.12: the commission on a container invoice: a percentage of the goods' cost or of their value, per client or per container? (Q-S3) | MASDAR and its accountant | §5.10 |
| Q-T8 | S7 2.1: the link for a supplier to add items, and asking suppliers for prices automatically: by WeChat, WhatsApp or a page of the system? | MASDAR | §5.10 |
| Q-T9 | S7 2.3: the client's Excel or link to edit unconfirmed orders: through the client portal (built, off), or an Excel file sent and read back? | MASDAR | §5.10 |

## 12. Readings

Decisions settled during the build from this spec (marked `INFERRED`) or with the client
(marked `DECIDED`), dated, one per row.

| Date | Mark | Reading |
|---|---|---|
| 2026-11-17 | DECIDED | The client is MASDAR: `APP_NAME=MASDAR` in `.env.example` and `render.yaml`, Render service `masdar`. |
| 2026-11-17 | INFERRED | The legal entity is MASDAR FOR TRADING CO., LIMITED, a Hong Kong company (S1, S4). The books are a Hong Kong company's until Q-A1 says otherwise. |
| 2026-11-17 | INFERRED | Time zone `Asia/Shanghai`: the office is in Yiwu (S1). Applied in sub-project 1. |
| 2026-11-17 | INFERRED | PIs are in USD and English, with 30% deposit / 70% before shipping by default (S1). |
| 2026-11-17 | INFERRED | A supplier order is one factory or supplier — one row of S2 — and its steps are S2's columns in S2's order. |
| 2026-11-17 | INFERRED | One registry holds clients, suppliers and shipping companies (S3: three interaction points, ERP and CRM in one). |
| 2026-11-17 | INFERRED | Orders and containers are many-to-many (consolidation is common in Yiwu); built that way even if MASDAR only ships one order per container. |
| 2026-11-17 | INFERRED | The PI never shows a supplier or a supplier's price (S1 has no such column). |
| 2026-11-17 | INFERRED | The two follow-ups are built before accounting (S3 names them as the essential needs; the accounting questions do not block them). |
| 2026-11-17 | DECIDED | Build all of phase 1 now rather than in six steps. Every OPEN item becomes something MASDAR can change later without code: a business option or an editable list on the Lists & options screen, a step on the follow-up board, or a grant in the role editor. The answers to §11 then become settings, not rebuilds. |
| 2026-11-17 | INFERRED | §6's proposed roles and grants are the defaults; the role editor changes them. Proposed approvals (issuing a PI, every payment out) are switches, on by default. |
| 2026-11-17 | INFERRED | Q-B2 is answered by building all three: each user picks Arabic, English or Chinese. Printed documents stay English, like S1. |
| 2026-11-17 | INFERRED | MASDAR's logo and colours (navy, gold) come from S1's letterhead. The Arabic name stays OPEN; "MASDAR TRADING" stands in. |
| 2026-11-17 | INFERRED | Supplier identities and prices are visible to whoever may view the Suppliers screen. A switch extends this to sales (Q-R1). Another switch limits sales to the clients they manage, on by default. |
| 2026-11-17 | INFERRED | I9 (no loading before full payment) is a switch, off by default. When it is on, a manager can still override, and the override is audited. |
| 2026-11-17 | INFERRED | The posting rules assume a trader (Q-A2). For an agent, point the client_invoice rule's credit at 4201 Commission income on the Accounting screen. |
| 2026-11-18 | INFERRED | Q-O2: a supplier payment moves the order's payment steps. The first ("Deposit") is done once some of the order is paid; all of them ("Money transfer to factory") once all of it is. Only payments that count do so, and only a reversal takes a step back. Giving those steps another kind on Lists & options turns it off. |
| 2026-11-18 | INFERRED | Undoing what completed a step reopens it: unbooking an order from its last shipment reopens "Booking shipping", and unloading reopens "Loading the container". A step marked not applicable stays so. |
| 2026-11-18 | INFERRED | A cancelled supplier order (only possible with nothing received) releases its PI lines, so they can be ordered from another factory. Reopening takes them back unless one was ordered elsewhere meanwhile. |
| 2026-11-18 | INFERRED | Q-C4 is built as an option, off by default. When on, clients with goods in a container get MASDAR's approved WhatsApp template when it reaches one of the chosen statuses (on board and arrived to start). There is no update on a correction. Every attempt is logged. |
| 2026-11-18 | INFERRED | §7 "Unpaid before shipping" goes in the morning summary to the account manager (their clients), the accountant and managers: a current PI booked on a shipment while its counted receipts fall short of its total. |
| 2026-11-18 | INFERRED | Q-R2, revisited at MASDAR's request for everything: a client portal is built, off until switched on; a portal account holds no role and sees only its own client's documents. |
| 2026-11-18 | INFERRED | Q-R2 (earlier): phase 1 stays staff-only, as §5.1 proposes. Clients hear about their containers over WhatsApp (above) instead of signing in. Container tracking from shipping lines and AI drafting stay later phases (§8). |
| 2026-11-18 | INFERRED | §5.7 HR is added at our proposal, before MASDAR has answered Q-H1–Q-H5. Every rate and allowance is a setting; social-insurance rates and public holidays start empty and the screens warn; income tax is entered per line, never computed. |
| 2026-11-18 | INFERRED | Q-H2: the working week starts as Monday–Friday and the days a month as 21.75 (China's standard for a daily wage); leave types start with China's common statutory days (annual 5, marriage 3, maternity 158 and paternity 15 as in Zhejiang, bereavement 3). All editable. |
| 2026-11-18 | INFERRED | A new `hr` role prepares; a manager approves leave and payroll; the accountant sees payroll to post and pay it. Salaries are visible only to those who see payroll. |
| 2026-11-18 | INFERRED | §5.1's "read from the documents, never typed": the stages from "PI sent" on are refused when typed and are read from the client's latest live PI; a person sets lead, inquiry, dormant and any stage MASDAR adds. When both say something, the more recent signal wins, so a new inquiry from a client whose last order is at sea shows as an inquiry. |
| 2026-11-18 | DECIDED | MASDAR asked for everything a full ERP adds (§5.8): profit, ageing, claims and notes, sending documents, factory quotes, analytics, bank reconciliation, FX revaluation, opening balances, expense claims, budgets, fixed assets, samples, service invoices, warehouse stock, tracking links, AI drafts and a client portal. Multi-company and fapiao stay out: the spec is one Hong Kong company until Q-A1 says otherwise. |
| 2026-11-18 | INFERRED | Q-C3: a shared container's costs split by CBM loaded to start; weight, value or cartons is a setting. Its costs are its posted shipping bill plus the expenses paid against it; a payment to the forwarder settles the bill and is not counted again. |
| 2026-11-18 | INFERRED | Credit notes count with receipts wherever a PI's settlement is checked; debit notes lower what a supplier order still needs paid. Issuing either needs a manager. |
| 2026-11-18 | INFERRED | PHP writes times in `APP_TIMEZONE`; the PostgreSQL session now uses the same zone (`DB_TIMEZONE`). Times written before this fix read 8 hours late. |
| 2026-11-18 | INFERRED | A confirmed PI is the sales order and a supplier order is the purchase order; the menu says so. New installations number purchase orders PO (an installation with orders keeps its prefix). Quotations, the bilingual purchase contract and the commercial invoice are built ahead of Q-P1 and Q-C4, every choice in them a setting. |
| 2026-11-19 | INFERRED | B01 (bug brief): purchase orders are made from a confirmed PI, the sales order. A switch on Lists & options (off) allows ordering from an issued PI, before the deposit. |
| 2026-11-19 | INFERRED | B02: a PI is not cancelled while a client invoice of it is posted, receipts on it stand, or it has purchase orders; the message says what to undo first. Cancelling a confirmed PI needs the approve level. |
| 2026-11-19 | INFERRED | B03: a PI is confirmed once the client's receipts reach its deposit. A manager may confirm without it, giving a reason kept on the PI and in the audit log. |
| 2026-11-19 | INFERRED | B04: credit notes on a PI are capped at its total (not its unpaid balance, so a paid PI can still be credited); debit notes at the order's total; a claim's notes at its agreed amount. |
| 2026-11-19 | INFERRED | B05: a payment never pays more than is left on its document. Money beyond a PI's balance is recorded on the client without a PI: an advance, by choice. |
| 2026-11-19 | INFERRED | B06: money out never takes an account below zero; money waiting for approval counts as gone. A per-account switch (off) lets an account such as a payment agent go below zero. |
| 2026-11-19 | INFERRED | B09: money is to the cent, prices to 4 decimals. Existing generated line amounts were recomputed to the cent; posted entries and payments were not rewritten. |
| 2026-11-19 | INFERRED | B15: a container status from "Loaded & sealed" on needs goods loaded; statuses go forward, never ahead of today, unless a correction names the event it corrects. |
| 2026-11-19 | INFERRED | B16: nobody approves their own payment. A switch on Lists & options (on) lets a company with a single manager turn it off. |
| 2026-11-19 | INFERRED | B17: reversing a payment out before it is approved is a withdrawal: neither row counts, posts or waits for approval. |
| 2026-11-19 | INFERRED | B21: a bank statement already imported is refused; one whose lines overlap another of the account's is refused unless the person ticks "Import anyway". |
| 2026-11-19 | INFERRED | B23: a name already used by a record of the same kind is said with a link before saving, and "Save anyway" saves it; money account names are unique per currency (existing duplicates are left for MASDAR to rename). |
| 2026-11-19 | INFERRED | B27: PI and quotation lines are in whole cartons; part cartons are a switch on Lists & options (off). |
| 2026-11-19 | INFERRED | B28: a second salary from the same date is refused: a salary history has one row per date. |
| 2026-11-19 | INFERRED | B29: the account a payment is for fits its kind: expense accounts for an expense; income, liability or equity for other money in; asset, liability or equity for other money out (Lists & options). A money account's own ledger account is never offered. A manual entry with every line on one account is refused, unless its lines are on two parties of that account. |
| 2026-11-19 | INFERRED | B31: notifications are kept as text keys and shown in each reader's language. Laravel's own messages in Arabic and Chinese leave out the field's English name, as each is shown next to its field. |
| 2026-11-19 | INFERRED | B32: the financial year starts on the 1st of a month set on Lists & options, January until MASDAR's accountant says (Q-A4). The balance sheet and "year to date" reports follow it. Server setup details are shown to the system administrator only. |
| 2026-11-29 | DECIDED | The menu follows S5: Dashboard; Operations; Customers, suppliers & shipping agents; Accounting; Marketing & development — then HR and Administration. Screens S5 does not name sit under the nearest section until Q-S8. Screen names stay as they are ("Clients", "Shipping companies") until MASDAR asks for S5's words. |
| 2026-11-29 | DECIDED | S5 is what MASDAR last agreed: where the 2026-11-23 meeting (S6) differs — it put clients, suppliers and shipping agents before operations — S5 wins. S6 is used only where S5 is silent. |
| 2026-11-29 | DECIDED | The screens use S5's names: Proforma invoices (PI), not sales orders (S6 asked the same); Order contracts (OC) for the orders with factories and their printed contract ("ORDER CONTRACT 订货合同"); Goods received (GRN); Containers; Shipping agents. "Clients" stays until MASDAR asks for S5's "Customers". |
| 2026-11-29 | DECIDED | A PI has a type: EXW, FOB or CIF (S6). Finance (S5 section 3) is not extended until MASDAR's finance department has spoken (S6). |
| 2026-11-29 | DECIDED | A chosen factory quote goes straight onto a PI line (S6: the PI is the FQ with MASDAR's margin and costs): price = the factory's price in the PI's currency at the latest rate × (1 + margin %) + other costs per unit. The margin is typed, or proposed from a business default that stays empty until MASDAR gives one; the factory and its price stay on the line, never printed. The quotation step stays until Q-S8. |
| 2026-12-17 | DECIDED | MASDAR asked to restructure the system on S7. S7 settles the process (stages, gates, certificates, notices); S5 still sets the menu. Where S7 differs from S5 or S6, S7 wins. S7 also says how receipts, freight and the container invoice reach the books, so those parts of finance are built now, through posting rules the accountant can change. |
| 2026-12-17 | INFERRED | S7 2.11–2.12: two invoices. The commercial invoice (customs; matched with the packing list before the SC is asked for) is not gated; the client's container invoice, after the SC in S7's chain, waits for the freight bill. The books still invoice each PI at confirmation; the container invoice is a document until the finance department says how a commission is booked (Q-T7). The freight bill posts from the accounting queue, like a supplier-paid expense, rather than by itself. |
| 2026-12-17 | INFERRED | A gate lists what is missing with links, on the screen before the button and in the refusal. Where S7 allows a warning instead of a block (sending an order contract without a valid PC), a switch on Lists & options chooses; it blocks by default. |
| 2026-12-17 | INFERRED | S7's usual container is 68 CBM and 28 tonnes: the 40' high cube's weight limit becomes 28,000 kg where it was still the seeded 26,500. |
| 2026-12-17 | INFERRED | Notices to clients, suppliers, agents and designers are written by the system at each event, kept in a log in the reader's language (suppliers in Chinese, S7 7), and sent on WhatsApp or email where a channel is set; otherwise they wait for a person to send them. |
| 2026-12-17 | INFERRED | S7 2.5 "approved → the order is confirmed with the factory": S2's step order puts "Order contract confirmation & stamp" first, so the sample's approval completes the initial sample step (the factory's go-ahead for production), and the stamp step checks the PCs, as sending the contract does, in case the contract is printed rather than sent. |
| 2026-12-17 | INFERRED | S7 2.6 "the total received for the client to date" is what they have in the warehouses now (received less loaded), at the PI lines' CBM and KG per carton; the receipt itself uses what was measured when it was. One notice per client and day: a later receipt replaces the one not yet sent. |
| 2026-12-17 | INFERRED | S7 2.8 "send the agents' offers to the client": the client gets options A, B … with a price typed for each (the agent's total by default), without the agents' names; whether MASDAR adds a margin on freight is the person's choice per offer, not assumed. "Messaging the agents automatically" is a notice per agent written at once, sent by a person like every other notice. |
| 2026-12-17 | INFERRED | S7 section 6 "orders stuck in a stage" names no time: an order is stuck after 14 days without moving from "PI sent" (not confirmed) or "Order confirmed" (no order contract), a setting on Business options (`stuck_days`). Later stages have their own alerts (late steps, ETAs). "Expenses without notices" is read as office-paid expenses whose payment has no proof attached (S7 2.6, إشعار الدفع). |
| 2026-12-17 | INFERRED | S7 section 6 "closed data (such as a container that has shipped) changes only with a permission and a reason": a container is closed once on board; its number, type, seal, client and loads then need `containers.approve` (managers to start) and a reason. Its statuses, ETA, documents, freight bill and invoicing go on after it sails and stay open. A completed or cancelled order contract is closed too: reopening it needs a reason; the order contract screen has no approve level, and adding one would leave it ungranted on the live roles, so the permission stays `supplier_orders.edit` until MASDAR names another. |
