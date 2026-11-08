# Payment Flow

## Phase 3A development foundation

Phase 3A uses the internal `PaymentGateway` contract and a deterministic
`FakePaymentGateway`. The fake provider never makes network requests and
requires no credentials. It is available only when
`PAYMENT_GATEWAY_DRIVER=fake` is explicitly configured in the `local` or
`testing` environment. Non-testing environments fail closed unless a future
real gateway is explicitly bound. Real Paystack integration is intentionally
deferred to a later phase.

Initialization creates a durable local `PENDING` payment before calling the
provider. The provider call is outside the database transaction because an
external provider operation cannot be rolled back by a local database
rollback. The provider-neutral result distinguishes a successful
initialization, a definitive rejection that confirms no transaction was
created, and an indeterminate outcome where transaction creation cannot be
ruled out. Only a definitive rejection changes the payment to `FAILED`.
Provider exceptions and indeterminate results leave the payment pending with
`INDETERMINATE` metadata for reconciliation; an optional unconfirmed
provider reference is retained only as reconciliation metadata and is not
treated as verified. The service refuses to invoke provider initialization
again for an indeterminate attempt. A provider-neutral reconciliation operation
may inspect that existing attempt using its local payment reference and an
optional provider reference; it never creates a new provider transaction.
Successful reconciliation still requires a validated provider result before
the existing invoice allocation path is used. Definitive provider failure may
mark the pending attempt failed, while unavailable, malformed, or indeterminate
results remain pending with reconciliation metadata. A definitive failure must include a non-empty provider reference and an
evidence object created only by the trusted gateway adapter after it validates
authoritative provider response data bound to that reference; copying the local
payment reference, arbitrary strings, or returning a null provider reference is
not sufficient. The application enforces the evidence object and correlation
boundary but cannot independently prove provider authenticity. A future
provider adapter must establish that evidence from its provider lookup before
returning a definitive failure, and must return `INDETERMINATE` when it cannot.
A future provider adapter may use the
stable local payment reference and idempotency key only where the provider
documents matching idempotency semantics. No scheduled reconciliation job,
webhook, or real provider adapter exists yet; reconciliation is an explicit
provider-neutral service operation and must not be used as a blind retry.

After successful verification or reconciliation finalizes the payment and its
allocations, the same database transaction creates one immutable receipt
record. The receipt number and historical snapshot are generated from
persisted school, student, enrollment, invoice, allocation, and payment data;
the unique payment constraint makes repeated generation idempotent. Receipt
records do not change payment or invoice financial state. Normal Eloquent
updates and deletes are rejected to protect the record; direct query-builder
or SQL operations can bypass model events and are not database-level
immutability. PDF rendering, email delivery, retryable email records, and
staff receipt access remain separate future work.
Successful finalization also creates pending parent and school email-delivery
outbox records for valid persisted recipient addresses. These records are
written in the same transaction as the payment, allocations, invoice updates,
and receipt. They are not dispatched or sent during finalization; a future
after-commit recovery process will queue them. Missing or invalid recipients
produce no delivery record, while delivery processing states are PENDING,
PROCESSING, SENT, and FAILED. Each record has a deterministic unique delivery
key based on receipt, type, and normalized recipient; the migration uses a
filtered unique index for SQL Server and a normal nullable unique index for
the other configured drivers so legacy rows remain migratable.
Receipt snapshots also preserve school contact and colour data needed for
historical rendering. A mutable school logo path is not copied into the
snapshot as a renderable reference; until an asset archival mechanism exists,
PDF generation must leave `logo_reference` null because resolving the current
path could silently use a later school-logo replacement. Historical logo asset
archival and resolution are not implemented yet.
Receipt-record creation remains separate from PDF generation. Receipt creation
sets `generated_at` and leaves the PDF lifecycle at `PENDING`. PDF processing
uses separate `PENDING`, `PROCESSING`, `GENERATED`, and `FAILED` states,
retry metadata, and the existing private `file_path`; PDF generation and its
failures must occur after payment commit and must never alter payment or
invoice balances. `email_status` and `emailed_at` retain their existing
receipt-email meanings and are not PDF status fields.
The current local `.env` selects MySQL, while the automated payment suite
overrides the connection to SQLite in `phpunit.xml`. MySQL, MariaDB,
PostgreSQL, and SQL Server connections are defined in configuration. The PDF
lifecycle migration and model behavior have been exercised only with the
SQLite test database; MySQL is configured locally but was not used for this
validation, and MariaDB, PostgreSQL, and SQL Server were not integration-tested.
PostgreSQL savepoint retry behavior is implementation-level support rather than
an integration-tested guarantee. The SQLite receipt-number
retry test creates a competing row after the pre-insert existence check to
exercise the actual database constraint and savepoint rollback; it does not
prove multi-worker or cross-database concurrency behavior.

Initialization rejects caller-owned database transactions before creating a
payment or calling a provider. The payment test harness rolls back
`RefreshDatabase`'s baseline isolation transaction before each test so this
strict production guard needs no PHPUnit-specific exemption. Verification
reads the current attempt before calling the gateway without holding database
locks. Its transaction paths acquire the invoice lock before the payment lock,
then lock invoice items before applying a successful result. If persisted
identity or status changed while the provider call was in flight, the stale
result is rejected or treated as already terminal; invoice balances are not
changed. Multi-worker deadlock and concurrency behavior still require testing
with real concurrent database connections.

The server generates a stable opaque `idempotency_key` for each new payment
attempt and persists it. Retries use an internal, server-issued
`PaymentRetryHandle`; client-supplied `idempotency_key` values are ignored and
cannot select an existing attempt. The handle is checked against a fresh,
school-scoped payment row, its invoice, amount, recorded user, and permitted
status. The key is not a financial value and remains stable when a request
times out. The
`payments.invoice_id` and `payments.idempotency_key` pair is protected by a
database unique constraint, so retries reuse the same payment attempt instead
of creating unlimited attempts. The current Phase 3A service exposes no HTTP
controller; a future controller must keep the payment retry handle behind an
authenticated, authorized server boundary.

`payments.provider_reference` is the canonical provider-neutral reference for
the Phase 3A `PaymentGateway` abstraction. It remains separate from the legacy
`paystack_reference` column, which is not overwritten or repurposed. A future
Paystack adapter will store its provider transaction reference in
`provider_reference` while preserving the legacy field's existing meaning.

## Public Payment Flow

The public payment system does not use parent accounts.

Flow:

Student ID
    ↓
Validate student
    ↓
Determine current applicable invoice
    ↓
Display limited student information
    ↓
Display outstanding invoice items
    ↓
Parent selects fee items
    ↓
Parent enters amount
    ↓
Validate payment amount
    ↓
Enter email + phone
    ↓
Create pending payment
    ↓
Initialize Paystack transaction
    ↓
Redirect to Paystack Checkout
    ↓
Parent completes payment
    ↓
Paystack returns transaction reference
    ↓
Laravel verifies transaction server-side
    ↓
Confirm amount and invoice
    ↓
Record successful payment
    ↓
Update invoice
    ↓
Generate receipt
    ↓
Send receipt email
    ↓
Notify school

---

# Student Identification

The parent must enter a Student ID.

Do not allow public name-based student search.

The Student ID lookup must:

- Be rate-limited
- Return limited information
- Never expose parent details
- Never expose complete payment history
- Never expose unnecessary database fields

---

# Payment Amount Validation

Before creating a Paystack transaction:

1. Confirm the invoice exists.
2. Confirm the invoice belongs to the requested student.
3. Confirm the invoice is not cancelled.
4. Calculate the current outstanding balance server-side.
5. Confirm the requested amount is greater than zero.
6. Confirm the requested amount does not exceed the outstanding balance.
7. Validate selected invoice items.
8. Do not trust totals calculated by JavaScript.

The server must determine the final amount.

---

# Paystack Initialization

The application should create a pending payment before redirecting the parent to Paystack.

Store:

- Internal payment reference
- Invoice
- Student
- Amount
- Parent email
- Parent phone
- Paystack reference
- Pending status

The Paystack secret key must never be exposed to the browser.

---

# Payment Verification

A successful browser redirect is NOT sufficient to mark a payment as successful.

Laravel must verify the transaction server-side through Paystack.

Verification must confirm:

- Transaction exists
- Transaction is successful
- Currency is correct
- Amount matches the expected amount
- Reference matches the payment record
- Invoice is still valid
- Payment has not already been processed

Only after successful verification should the payment be marked successful.

---

# Webhooks

Implement Paystack webhook handling.

Webhook processing must:

1. Verify the webhook signature.
2. Log webhook events.
3. Reject invalid webhook requests.
4. Find the corresponding payment.
5. Prevent duplicate processing.
6. Update the payment/invoice appropriately.
7. Log failures for troubleshooting.

Webhook processing must be idempotent.

---

# Payment Statuses

Possible application payment statuses:

PENDING
SUCCESSFUL
FAILED
ABANDONED
REFUNDED

Do not automatically treat failed transactions as refunds.

If a transaction is debited but has an unexpected status, staff can investigate using the Paystack reference.

---

# Partial Payments

Partial payments are allowed.

Example:

Invoice:

₦165,000

Payment:

₦50,000

Remaining:

₦115,000

Invoice status:

PARTIALLY_PAID

When the balance reaches zero:

Invoice status:

PAID

---

# Invoice Status

Invoice status is independent from individual payment status.

Possible invoice statuses:

UNPAID
PARTIALLY_PAID
PAID
CANCELLED

The same invoice number remains unchanged throughout its lifecycle.

---

# Receipts

Generate a receipt only after a payment has been successfully verified.

Receipt should contain:

- Receipt number
- Invoice number
- Student
- Student ID
- Class
- Session
- Term
- Fee items
- Amount paid
- Payment method
- Paystack reference where applicable
- Date/time
- Remaining balance

Receipt should be generated as a PDF.

---

# Manual Payments

Authorized staff may record:

- Cash
- Bank Transfer
- POS
- Other

Manual payments must:

- Be clearly identified as MANUAL
- Record the staff member
- Record the payment method
- Record the date
- Record a reference/notes where applicable
- Update the invoice only after the manual payment is saved successfully

---

# Refunds

Refunds are primarily handled through Paystack.

The application should record refund information where applicable.

A complete custom refund-processing system is not required for the initial MVP.

---

# Confirmed Payment Architecture Decisions

- The MVP currency is NGN and the application timezone is Africa/Lagos.
- Paystack amounts must be converted and compared using the provider's minor-unit representation without floating-point arithmetic.
- Paystack must never be allowed to mark a payment successful based only on a browser redirect, callback, or client-side success response.
- Paystack webhook handling and server-side verification must be idempotent. Persist webhook delivery and idempotency state so duplicate deliveries and repeated verification are safe no-ops.
- Payment finalization, allocation, invoice updates, and webhook processing must use database transactions and appropriate invoice/payment row locking to prevent duplicate processing and overpayment.
- A payment may cover multiple invoice items. Every successful payment must be allocated to invoice items, with the allocation total equal to the verified payment amount and each allocation limited to the item's outstanding balance.
- Automatic invoice generation must avoid duplicate active invoices for the same student, academic session, and term unless explicitly intended.
- Receipt records must preserve an immutable snapshot of the financial and student information used when the receipt was issued. Later changes to student, enrollment, invoice, fee structure, or branding data must not alter an issued receipt.
- Refund execution remains Paystack-managed. The application only records refund information associated with the original payment.
- Receipt and notification email attempts must be persisted. Failed receipt emails must remain available for authorized retry/resend operations.