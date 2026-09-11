# Security Requirements

Security is a core requirement of this application because it processes student information and financial transactions.

---

# Public Student Lookup

The public payment system must use Student ID rather than student name.

Do not expose a general student search endpoint.

Student lookup must be:

- Rate limited
- Validated
- Limited in response data
- Protected against enumeration as much as reasonably possible

Do not return:

- Parent details
- Payment history
- Full student records
- Database internals
- Sensitive information

---

# Payment Security

Never trust payment information supplied by the browser.

The server must calculate and validate:

- Invoice balance
- Selected fee items
- Payment amount
- Student ownership
- Invoice ownership

Never use JavaScript-calculated totals as the authoritative payment amount.

---

# Paystack Security

Paystack secret keys must only exist on the server.

Never:

- Put secret keys in JavaScript
- Commit secret keys to Git
- Display secret keys
- Send secret keys to the client

Use environment variables.

Example:

PAYSTACK_PUBLIC_KEY=
PAYSTACK_SECRET_KEY=

The `.env` file must not be committed to Git.

---

# Payment Verification

Always verify transactions server-side through Paystack.

Do not mark an invoice as paid merely because:

- The parent returned from Paystack
- The browser reports success
- JavaScript reports success

The application must verify the transaction.

---

# Webhook Security

Paystack webhooks must be signature-verified.

Invalid webhook requests must be rejected.

Webhook events should be logged.

Webhook processing must be idempotent.

The same transaction must never be recorded twice.

---

# Database Security

Use:

- Foreign keys
- Unique constraints
- Proper indexes
- Database transactions
- Validation
- Eloquent relationships

Use DECIMAL for money.

Never use floating-point calculations for financial amounts.

---

# Authentication

Staff access requires authentication.

Parent accounts are not required.

Staff passwords must use Laravel's secure password hashing.

---

# Authorization

Use role-based authorization.

At minimum:

SCHOOL_ADMIN
ACCOUNTANT

Authorization must be enforced server-side.

Do not rely solely on hidden UI buttons.

---

# Two-Factor Authentication

Staff accounts should support 2FA.

2FA should be required for administrative users according to the final authentication policy.

---

# Session Security

Use secure session configuration.

Sessions should expire after a suitable period of inactivity.

Logout must invalidate the session.

---

# CSRF

All state-changing browser requests must use Laravel CSRF protection.

Do not disable CSRF protection unnecessarily.

---

# Input Validation

All user input must be validated.

This includes:

- Student ID
- Email
- Phone
- Payment amount
- Fee selection
- Staff forms
- Search/filter parameters
- Manual payment information

Never trust client-side validation alone.

---

# Mass Assignment

Laravel models must use appropriate `$fillable` or `$guarded` configuration.

Do not allow users to mass assign sensitive fields such as:

- payment status
- invoice balance
- amount paid
- verification status
- school_id
- staff role

unless explicitly authorized.

---

# Audit Logging

Log important administrative actions.

Include:

- User
- Action
- Record
- Timestamp
- IP address where appropriate
- Relevant changes

Avoid logging passwords, secret keys, payment card details, or unnecessary sensitive information.

---

# Secrets

Never commit:

- `.env`
- Paystack secret keys
- SMTP passwords
- API keys
- Database passwords

Use environment variables.

---

# Production

Production environment must:

- Disable debug mode
- Use HTTPS
- Use secure cookies
- Use appropriate CORS configuration
- Use secure headers where appropriate
- Restrict access to administrative routes
- Use proper database credentials
- Keep dependencies updated
- Configure backups

---

# Rate Limiting

Rate limit at minimum:

- Student ID lookup
- Authentication
- Password reset
- Payment initialization
- Other sensitive public endpoints

---

# Error Handling

Do not expose:

- SQL errors
- Stack traces
- Environment variables
- Internal file paths
- API credentials
- Sensitive database information

Use user-friendly error messages while logging technical details server-side.

---

# Financial Integrity

Never directly modify financial totals without a controlled operation.

Payment and invoice updates should use database transactions.

The system must maintain consistent relationships between:

Invoice total
Amount paid
Balance
Payment records

For successful payment:

balance = total amount - total successful payments

Do not rely solely on a value supplied by the browser.

---

# Confirmed Security and Integrity Decisions

- Student IDs and admission numbers are unique per school.
- Invoice numbers, receipt numbers, payment references, and Paystack transaction references are globally unique.
- The MVP currency is NGN and the application timezone is Africa/Lagos.
- Paystack must never mark a payment successful based only on a browser redirect or client-side success response.
- Webhook deliveries and server-side verification must be idempotent, with persistent webhook/idempotency records.
- Successful payment finalization must allocate the payment across invoice items and must run in a database transaction with appropriate row locking.
- Cross-school relationships must be checked through service-layer validation and authorization policies in addition to practical database constraints.
- Receipt records must preserve immutable snapshots of the financial and student information presented when issued.
- Failed receipt emails must be persisted and retryable/resendable by authorized staff.
- Staff users belong to one school for the MVP. Platform-admin and shared-staff functionality is deferred, but the architecture must remain extensible.
- Two-factor authentication is required for staff authentication. The exact mechanism, secret/recovery-code storage, and enrollment flow will be decided during authentication implementation.
- Students should normally be marked inactive rather than deleted, and fee-structure changes must never alter existing invoice amounts.