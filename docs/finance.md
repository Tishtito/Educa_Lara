# Finance: school fees

An **optional add-on** (`docs/billing.md`, "Add-ons"). Schools without it get 403
`{module_required: "finance"}` from every `/finance` route, superadmins included.
With it, the routes also lock with the subscription (402). Removing the module
deletes nothing. New build: legacy had no fees.

Code: `app/Domain/Finance`. Tables: `2026_12_28_000200_create_finance_tables`.

## Rules

1. **Issued documents never change.** Correct with a debit or credit note;
   reverse a payment, never edit it.
2. **No balance is stored.** Owed on a charge = amount − credit notes against it −
   awards − allocations. `Ledger\LineBalances` answers it for now,
   `Repositories\ArrearsRepository` for reports and past dates; a test holds
   them equal.
3. **`LedgerAllocator::settle($studentId)` after anything that changes an
   account** (invoice, note, award, payment, reversal, refund). It frees money from
   over-covered charges, then pays the oldest due date first, then fee type
   order. The rest is the pupil's prepayment.
4. **Money is integer cents** in PHP (`Ledger\Money`), `DECIMAL(12,2)` in MySQL.
5. **Undone rows stay.** Allocations, splits and award applications get
   `reversed_on`, and count for days `from <= day < reversed_on`.
6. **Prepayments, unidentified money and deposits are liabilities**, never
   revenue. A fee type of kind `refundable_deposit` is excluded from every
   revenue figure and from awards.
7. **Sponsor-funded awards move debt**: the family stops owing it and the
   sponsor starts (`fee_award_applications.fee_sponsor_id`).
8. **Numbers** come from `NumberSequence` inside the saving transaction, so they
   have no gaps.
9. **Approval is two recorded steps** (`ApprovalService`), and one person may do
   both. Structures, awards, notes, refunds and reversals need it.
10. **Jobs** hold ids, run as the record's school, stop if the module is off, and
    use the long connection's `reports` queue.
11. **"Today" is `Ledger\SchoolDate::today()`**, never `now()->toDateString()`.
12. **What a pupil is charged:** the class's own structure, else its grade's. An
    item for the pupil's category **replaces** the "every pupil" items of the same
    fee type and term (a staff child pays the staff child's tuition only).
    Optional items are charged to pupils who take them. Day/boarding and
    category carry over from the latest earlier year until set for this one.
13. **A guardian's email is the same on the pupil and in Finance**
    (`Setup\GuardianEmails`). The latest edit wins wherever it was made, clearing
    included, and reaches all of that guardian's pupils; so anyone who can edit or
    admit a pupil can change where notices go. Without an edit (sync, new
    link) only blanks are filled. It is shared only when the guardian is the
    person described on the pupil: same name, read from the pupil, or same phone.
14. **Invoices are emailed only when somebody asks** (`Invoicing\InvoiceEmails`):
    ticked when issuing, from the finished run, or on one invoice. One email a
    family, to the primary guardian, with the family invoice as a PDF made when
    it is sent. `fee_invoice_emails` holds who was emailed for which run, so
    asking again reaches only those who failed or were missed. Emails go 3 seconds
    apart, because one worker sends all the mail. They do not count as balance
    notices or postpone reminders.

## Who may do what

| Permission | |
|---|---|
| `view_finance` | Every GET below |
| `manage_fee_setup` | Fee types, pupil categories, profiles, optional items, guardians, settings |
| `manage_fee_structures` | Prepare and submit structures |
| `issue_fee_invoices` | Invoice runs, notes, opening balances, notices |
| `manage_fee_awards` | Schemes, sponsors, awards |
| `record_fee_payments` | Payments, import, allocation; request reversals and refunds |
| `approve_finance` | Approve and reject (refused without `view_finance`) |

School administrators hold all of them. A bursar gets a role the school makes.
Give `view_finance` with any of the others: the screens need it.

## API

Under `/api/finance`. Amounts are JSON numbers in KES, dates `YYYY-MM-DD`.
Responses are `{success, data}`; paged lists add
`meta {current_page, last_page, per_page, total}` and take `page`, `per_page`
(50, max 200). Bad input 422, a refused action 409. `student` in any response is
`{id, full_name, assessment_no, class_name}`; `user` fields are names.

### Set-up (`routes/finance/setup.php`)

| Route | |
|---|---|
| `GET fee-categories` | `[{id, name, description, kind, sort_order, is_active, in_use}]` |
| `POST fee-categories`, `PATCH fee-categories/{id}` | `{name, description?, kind, sort_order?, is_active?}`. `kind` is frozen once billed (409) |
| `DELETE fee-categories/{id}` | 409 when used: deactivate instead |
| `POST fee-categories/starter` | Adds the suggested types whose names the school does not have. `{added: 12}` |
| `GET`/`POST student-categories`, `PATCH`/`DELETE student-categories/{id}` | `{id, name, description, is_active, in_use}` |
| `GET profiles?academic_year_id=&class_id=&include_left=1` | `[{student, residence, fee_student_category_id, is_set, inherited_from, has_left}]`. `inherited_from`: the earlier year the values come from |
| `PUT profiles` | `{academic_year_id, rows: [{student_id, residence, fee_student_category_id}]}` |
| `GET optional-items?academic_year_id=&class_id=` | `{items: [{item_key, category_name, description, term_id, term_name, amount}], students: [{student, item_keys: []}]}` from the approved structure of that class |
| `PUT optional-items/{item_key}` | `{class_id, academic_year_id, student_ids}`: exactly these pupils of the class take it |
| `GET guardians?q=&needs_review=1` | paged `[{id, name, phone, email, needs_review, students: [{id, full_name, assessment_no, class_name, relationship, is_primary}]}]` |
| `POST guardians`, `GET`/`PATCH guardians/{id}` | `{name, phone?, email?}` |
| `POST guardians/{id}/students` | `{student_id, relationship?, is_primary?}` |
| `DELETE guardians/{id}/students/{student}` | |
| `POST guardians/{id}/merge` | `{into_id}` |
| `POST guardians/{id}/keep` | Not a duplicate: clears `needs_review` |
| `POST guardians/sync` | Reads pupils' guardian name, phone and email again. `{created, linked, review}` |
| `GET structures?academic_year_id=&status=` | `[{id, name, version, status, academic_year_id, academic_year, targets: [{grade_id, class_id, name}], total, items_count, created_by, approved_by, approved_at, updated_at}]` |
| `GET structures/{id}` | The same plus `notes`, `previous_id`, `pending_approval_id`, `items: [{id, item_key, fee_category_id, category_name, kind, term_id, term_name, description, amount, due_on, residence, fee_student_category_id, student_category_name, is_optional}]` |
| `POST structures`, `PUT structures/{id}` | `{academic_year_id, name, notes?, targets: [{grade_id} or {class_id}], items: [{item_key?, fee_category_id, term_id, description?, amount, due_on, residence?, fee_student_category_id?, is_optional?}]}`. PUT only while draft |
| `DELETE structures/{id}` | Draft only |
| `POST structures/{id}/submit` | Creates the approval |
| `POST structures/{id}/new-version` | A draft copy with the same `item_key`s |
| `POST structures/{id}/copy` | `{academic_year_id, name}`: a new draft in another year, terms matched by number, due dates moved by the year difference, new `item_key`s, and the same pupils taking the optional items |
| `GET approvals?status=pending&type=` | paged `[{id, type, subject_id, title, amount, reason, status, student, requested_by, requested_at, decided_by, decided_at, decision_note}]` |
| `POST approvals/{id}/approve`, `.../reject` | `{note?}`; rejecting needs a note |

### Billing (`routes/finance/billing.php`)

| Route | |
|---|---|
| `GET`/`POST schemes`, `PATCH`/`DELETE schemes/{id}`, `POST schemes/starter` | `{id, name, description, funding, is_active, in_use}` |
| `GET`/`POST sponsors`, `GET`/`PATCH`/`DELETE sponsors/{id}` | `{id, name, contact_name, phone, email, is_active, in_use, owed, paid, balance, held}` (`held`: paid ahead); show adds `refunds_waiting` and `applications: [{id, student, scheme, document_number, description, amount, paid, applied_on}]` |
| `GET awards?student_id=&scheme_id=&status=&academic_year_id=` | paged `[{id, student, scheme: {id, name, funding}, sponsor: {id, name}, academic_year_id, term_id, term_name, value_type, value, categories: [{id, name}], status, reason, applied_total, created_by, approved_by}]` |
| `POST awards` | `{student_id, fee_scheme_id, fee_sponsor_id?, academic_year_id, term_id?, value_type, value, category_ids?, reason}`; pending until approved. Approval also applies it to invoices already issued in its period |
| `POST awards/{id}/end` | `{reason}`: no longer applied to new invoices |
| `POST invoice-runs/preview` | `{academic_year_id, term_id, grade_ids?, class_ids?}` → `{to_invoice, total, already_invoiced, problems: [{student, reason}], rows: [{student, total, aid, lines: [...]}] (first 100), differences: [{student, document_id, number, invoiced, now, changes: [{description, from, to}]}], families, families_with_email}` |
| `POST invoice-runs` | The same plus `issued_on?` and `email_guardians?` (default false) → 202 `{id, status, ...}` |
| `GET invoice-runs`, `GET invoice-runs/{id}` | `{id, status, term_name, scope, issued_on, invoices_count, skipped_count, total, problems, error, requested_by, created_at, finished_at}`; one run adds `emails: {asked, families, sent, queued, failed, no_email, to_send, without_guardian}` |
| `GET invoice-runs/{id}/families` | `{families: [{guardian_id, name, phone, email, status, error, students}], without_guardian: [student]}`; status `sent`, `queued`, `failed`, `no_email` or `none` |
| `POST invoice-runs/{id}/email` | Emails the families not emailed for this run yet → 202 `{queued, no_email}`; 409 while the run is working |
| `POST invoice-runs/adjust` | `{term_id, student_ids, reason}`: debit and credit notes, pending, for the differences (at most 500 pupils). `{notes: [{id, type, student_id, total, status}]}`; 409 when there are none. Hand-written credits are not differences |
| `GET documents?type=&status=&student_id=&guardian_id=&term_id=&class_id=&q=` | paged `[{id, type, status, number, student, guardian_name, term_name, total, outstanding, issued_on, reason}]` |
| `GET documents/{id}` | plus `lines: [{id, category_name, description, amount, due_on, against_line_id, credited, aid, sponsored, paid, outstanding}]`, `related_document`, `created_by`, `email_to: {name, email}`, `last_emailed: {status, recipient, error, at}` |
| `POST documents/{id}/email` | The family's invoice for its term → 202 `{sent_to}`; 409 without a guardian, a usable address or a term, or while one is on its way |
| `GET documents/{id}/pdf` | |
| `POST notes` | `{type: debit_note|credit_note, student_id, term_id?, reason, lines: [{fee_category_id, description, amount, due_on}]` (debit) or `[{against_line_id, amount}]}` (credit)`}`; pending |
| `POST opening-balances/import` | `{academic_year_id, as_of, dry_run, rows: [{assessment_no, amount}]}`; negative = credit. All or nothing, `{total, valid, errors: [{row, field, message}], preview, created, committed}` |
| `GET guardians/{id}/invoice/pdf?term_id=` | One invoice for all the guardian's pupils |
| `POST print-batches`, `GET print-batches/{id}`, `GET print-batches/{id}/download` | `{kind: invoices|family_invoices|statements|notices, params}` → `{id, kind, status, documents_count, error}`. At most 200 pages a file: print a big school by class. `family_invoices` takes `{run_id}`: the families of a run without a usable email |

### Payments (`routes/finance/payments.php`)

| Route | |
|---|---|
| `GET payments?from=&to=&method=&status=&q=&student_id=&fee_sponsor_id=&unidentified=1` | paged `[{id, number, payer_type, payer_name, payer_phone, method, reference, amount, received_on, status, unidentified, students: [names], recorded_by, reversal_pending}]`, and `totals {received, unidentified}` in `meta` |
| `POST payments` | `{payer_type, guardian_id?, fee_sponsor_id?, payer_name?, payer_phone?, method, reference?, amount, received_on, notes?, splits?: [{student_id, amount, allocations?: [{line_id, amount}]}], sponsor_allocations?: [{application_id, amount}], client_key?}`. `client_key` is a UUID the form makes once: sent again, it answers 200 with the payment already recorded (409 if anything at all in the form changed). `reference` is required for mpesa, bank and cheque, and mpesa and bank share references |
| `GET payments/{id}` | plus `notes, reversed_on, reversal_reason, splits: [{id, student, sponsor, amount, prepaid, allocations: [{id, line_id, application_id, refund_id, document_number, description, amount, allocated_on}]}]` |
| `GET payments/{id}/pdf` | The receipt |
| `POST payments/{id}/splits` | `{splits: [...]}` as above: identifies unidentified money |
| `PUT splits/{id}/allocations` | `{allocations: [{line_id, amount}]}`: replaces how the split is used; the rest is settled automatically. A sponsor's split takes `{application_id, amount}`: an empty list pays the oldest awards, otherwise the rest stays held |
| `POST payments/{id}/reversal` | `{reason}`; needs approval |
| `POST payments/import` | `{dry_run, method, rows: [{received_on, amount, reference, payer_name?, payer_phone?, assessment_no?}]}`; an unknown pupil leaves the payment unidentified, a reference already recorded is an error. Every row needs a reference; at most 500 rows a request. Answers like the opening-balance import plus `unidentified` |
| `GET students/{id}/account` | `{student, guardian, summary: {billed, credited, aid, sponsored, paid, outstanding, overdue, prepaid, balance, deposits_held}, open_lines: [{line_id, document_number, category_name, description, due_on, amount, outstanding}], deposits: [{fee_category_id, name, held}], pending_refunds: [{id, source, fee_category_id, amount}]}` |
| `GET refunds?status=&student_id=` | paged `[{id, number, source, destination, student, sponsor, category_name, payment_number, amount, method, reference, paid_to, reason, status, refunded_on, created_by, approved_by}]` |
| `POST refunds` | `{source, destination, student_id?, fee_sponsor_id?, fee_payment_id?, fee_category_id?, amount, method?, reference?, paid_to?, reason}`; needs approval |

### Reports (`routes/finance/reports.php`)

| Route | |
|---|---|
| `GET overview?academic_year_id=&term_id=` | `{billed, aid, collected, outstanding, overdue, prepaid, unidentified, deposits_held, sponsors_owe, collection_rate, pending_approvals, ageing: {...}, by_category: [{name, billed, collected}], recent_payments: [5]}` |
| | *Overview follows the bills of the chosen year or term as they stand today, not cash received in those dates (that is `revenue`). It adds `credited` and `settled_otherwise` (deposits and credits brought forward put on these bills), so billed − credited − aid = collected + settled_otherwise + still owed by families and sponsors; deposits are outside billed and collected but inside outstanding.* |
| `GET arrears?group_by=student|guardian|class|grade|stream|year|term|category|age&as_of=&academic_year_id=&term_id=&class_id=&fee_category_id=` | `{as_of, group_by, rows: [{key, label, detail, students, not_due, d0_30, d31_60, d61_90, d91_180, d180_plus, overdue, outstanding}], totals: {...}}`. `student` and `guardian` rows also carry `phone`, `prepaid` |
| `GET revenue?from=&to=` | `{billed_by_category: [{id, name, billed, credited, aid, sponsored, net}], collected_by_method: [{method, amount}], collected_by_category, liabilities: {prepaid, unidentified, deposits_held}, refunds, deposits_used_for_fees}`. `net` = billed − credited − aid. Opening balances are not billed revenue; money collected on them is "Brought forward". `collected_by_method` is all money in, deposits and unidentified included |
| `GET students/{id}/statement?academic_year_id=&term_id=` | `{student, period, opening, entries: [{date, type, reference, description, debit, credit, balance}], closing}`; `/pdf` prints it |
| `GET guardians/{id}/statement`, `/pdf` | The same, all pupils whose primary guardian this is, with `guardian` and `students` instead of `student`. A term's statement runs until the next term starts |
| `GET notices/preview?class_id=&min_balance=&overdue_only=1` | `[{guardian_id, name, phone, email, students, balance, overdue, last_sent_on}]` |
| `POST notices` | `{guardian_ids, message?}` → `{sent, no_email}` |
| `GET`/`PUT settings` | `{payment_instructions, reminders: {enabled, days_before, every_days_after}}` |
