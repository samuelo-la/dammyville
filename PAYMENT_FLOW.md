# Payment Flow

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