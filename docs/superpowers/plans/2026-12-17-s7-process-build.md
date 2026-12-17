# S7 build: one process from request to arrival, with SABER

Source: MASDAR's "ERP requirements — SABER" (S7, spec §5.10). Each slice lands as its own
commit with its tests, pushed before the next starts.

## Shared pieces

- **Gates** (`App\Services\Workflow`): a gate is a method that returns a `GateResult`, a list of
  `GateItem`s (a `Support\Text` message, a link to where it is fixed, and whether it blocks or
  warns). Screens show it with `<x-gate>` before the button; the writer calls `->assert()`, which
  refuses with the same list under the `gate` key. Hard rules are also PostgreSQL triggers.
- **Notices** (`party_notices`, `Notices\NoticeService`): what the system tells a client, supplier,
  shipping agent, certificate agent or designer. Written at the event as `Support\Text` in the
  party's language (suppliers Chinese by default), kept, and sent: WhatsApp click-to-chat or email
  by a person from the "Notices to send" list; a `dedupe_key` keeps one notice per event.
- **Operation expenses** (`operation_expenses`): money spent at receipt or loading (delivery,
  packing, labels, labour, other), who paid (supplier or office), and for office-paid the payment
  that carries its proof.

## Slices

1. Gate engine and `<x-gate>`.
2. Products: compliance flags (needs PC, sample before/after production, design, packing photos
   and shipping marks), `product_certificates` (PC: number, issuer, dates, factory; append-only,
   scan attached), the product archive (attachments), PC expiry alerts and client notices.
3. PI: line flags copied from the product, `tax_refund` on the PI, the confirm gate (PC warning),
   requests to a certificate agent or a designer (`service_requests`) with their notices.
4. Order contracts: sending the contract needs a valid PC for item and factory (switch: block or
   warn); "confirmation & stamp" needs the pre-production samples approved; a rejected sample
   tells the factory why and asks for another; production samples asked for from the OC.
5. Goods received: the gate (packing photos and shipping marks, payment term, expenses with payer,
   proof for office-paid); client notice with actual CBM/KG and totals to date; supplier
   payments due and paid together.
6. Shipping: agent freight quotes (inland + sea), best price, client confirmation; FOB orders near
   the factory suggested within volume and weight; loading gates (another client's goods need
   both permissions, tax-refund orders need the tax invoice), loading expenses, scanning, client
   notice of what was and was not loaded.
7. SC per container with a PC item (invoice matched with the packing list first); "On board"
   needs the SC and the loading expenses' proofs; the container invoice needs the freight
   document and the freight posted to the agent; selling-price or commission basis; release
   documents alert before arrival.
8. Order stage board, each person's day, one timeline per PI and per container, the exceptions
   report, Excel export, closed records changed only with a permission and a reason.
