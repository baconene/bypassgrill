# Schedule approval

All newly submitted work shifts, leave and time-out entries are pending, regardless
of who submits them. Existing entries become pending on migration because they
have no recorded decision; no implicit historical approval is fabricated.

- POST /api/v1/schedule/entries returns 201 with `approval_status: "pending"`.
- PUT /api/v1/schedule/entries/{entry} resubmits the entry as pending and
  increments `approval_version`, clearing the previous decision. Clients cannot
  set approval fields on either request.
- PATCH /api/v1/schedule/entries/{entry}/decision (admin only):
  `{"approval_status":"approved","approval_version":1}` or use `"rejected"`.
  The version must match the submitted entry. Only pending entries may be
  decided; stale or already reviewed entries return 409. A successful response
  has the new status, reviewer ID and decision date.
- GET /api/v1/schedule returns those fields on each entry and an admin-only
  `pending_approvals` array across all dates. Only approved entries contribute
  to confirmed staffing or leave counts, dashboard roster and My Pay shift
  countdown/hours; pending/rejected entries remain visible as requests.
- Owner edits, withdrawals of pending/rejected entries and admin edits follow
  existing ownership rules. Only an admin can directly delete an approved entry.

All changes are schedule-only; payroll records are untouched.
