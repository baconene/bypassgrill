# Internal tender transfers
In Financials → Record entry, admins can record an existing movement from one active tender to another. Cash includes cash held in the lockbox. This does not send funds or correct a cash shortage.

Send `POST /api/v1/financial-transactions` with `type=internal_transfer`, a positive amount (up to two decimals), `description`, `transacted_at` in business-local `YYYY-MM-DDTHH:mm`, source `payment_tender_id`, `destination_tender_id`, and a fresh UUID `client_id`. Optional: `notes`. A committed transfer returns 201 with `transfer_id` and two entries. Retry an identical request with the same UUID for 200 and no extra entries. Reusing an ID with other details returns 409. Two legs share one time and are committed atomically. The web ledger filter is `type=internal_transfer`; older Android ledgers do not display legs.

Transfer legs are not income, expenses or adjustments in any cash-flow totals. The source balance falls and the destination balance rises. Posted entries are immutable; correct errors by recording and documenting a reverse transfer. Do not reclassify legacy entries or edit already-closed deposit snapshots.
