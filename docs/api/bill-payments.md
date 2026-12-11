# Recording bill payments
`POST /api/v1/bills/{bill}/pay` and `POST /api/v1/bills/{bill}/installments/{installment}/pay` require the admin/auditor authentication already used by Bills.

1. Fetch active payment methods with `GET /api/v1/payment-tenders`. Ask the user which tender was actually used; do not select a default.
2. Send JSON, e.g. `{"payment_tender_id": 1}` (use a real active ID, not the example). Both endpoints accept optional `notes`; normal bill payments also accept optional `amount`.
3. A successful request returns the updated bill in `data` and stores the tender on the linked ledger expense. Missing, invalid, or inactive tender IDs return 422 with `errors.payment_tender_id` and do not record a payment or advance the schedule.

Run `php artisan test --filter=BillsForecastTest` for the regular and installment API regressions.
