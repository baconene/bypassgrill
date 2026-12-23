# Correct a recorded order payment tender

`PATCH /api/v1/orders/{order}/payments/{payment}/tender` (authenticated admin only)

Corrects the recorded method of an existing completed payment. It is **not** a new
payment, refund, or transfer and cannot change the payment amount or date.

Request:

```json
{"payment_tender_id": 2, "expected_payment_tender_id": 1}
```

Both fields are required; expected may be null for a legacy untagged payment.
Target must be active. The payment must belong to the specified non-cancelled,
non-voided/non-refunded order and have one matching payment ledger entry, with
no refund. A correction updates the payment and its original ledger entry in
one transaction and records the old/new tender in the existing audit log.
Original offline payment retries still match their original request. Other payments, items, totals, amounts, transaction dates and saved deposit
snapshots are not changed. Repeating a successful request is a no-op; a stale
expected tender gives 409. Invalid/inactive tender or inconsistent ledger gives
422, an unrelated payment gives 404, non-admin gives 403. Success returns
`{id, payment_tender_id, tender}`. Previously closed deposit counts are
historical snapshots; staff must review any affected reconciliation separately.
