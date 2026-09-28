# Database Design

## Single-school configuration

The application runs as a single-school deployment. The authoritative school is
identified by the `SCHOOL_ID` environment/configuration value and resolved by
`SchoolContext`; runtime code must never select an active school by record order
or by calling `School::first()`. The `schools` table and `school_id` integrity
constraints remain in place to preserve historical data and relationship
validation.

## Overview

The application should be designed to support multiple schools in the future.

All school-specific records should be associated with a school.

Do not over-normalize the database unnecessarily, but preserve historical financial information.

---

# Core Tables

## schools

Stores school information.

Suggested fields:

- id
- name
- code
- logo_path
- website
- email
- phone
- address
- primary_color
- secondary_color
- status
- created_at
- updated_at

The school code should be unique.

Initial school:

name: Dammyville Private School
code: DMY

---

## users

Stores staff/admin accounts.

Suggested fields:

- id
- school_id
- name
- email
- password
- role
- two_factor_enabled
- status
- last_login_at
- created_at
- updated_at

A user belongs to a school.

Roles initially:

- SCHOOL_ADMIN
- ACCOUNTANT

Use Laravel's authentication system.

Do not create parent users.

---

## classes

Stores classes belonging to a school.

Suggested fields:

- id
- school_id
- name
- status
- created_at
- updated_at

Examples:

- Primary 1
- Primary 2
- JSS 1
- JSS 2
- SS 1

Class names must be unique within a school where appropriate.

---

## academic_sessions

Stores academic sessions.

Suggested fields:

- id
- school_id
- name
- start_date
- end_date
- is_current
- status
- created_at
- updated_at

Example:

2026/2027

---

## terms

Stores terms/academic periods.

Suggested fields:

- id
- school_id
- name
- code
- sort_order
- created_at
- updated_at

Initial terms:

- First Term
- Second Term
- Third Term
- Summer Lesson

---

## students

Stores student identity information.

Suggested fields:

- id
- school_id
- student_id
- admission_number
- first_name
- last_name
- gender
- date_of_birth
- status
- created_at
- updated_at

student_id must be unique.

admission_number should also be unique within a school.

Do not store parent accounts here.

---

## student_enrollments

Stores a student's class/session/term history.

Suggested fields:

- id
- student_id
- academic_session_id
- term_id
- class_id
- status
- created_at
- updated_at

This table preserves historical class information.

Do not simply overwrite a student's class and lose historical records.

---

# Fee Tables

## fee_types

Stores reusable fee categories.

Suggested fields:

- id
- school_id
- name
- code
- description
- is_active
- created_at
- updated_at

Examples:

- Tuition
- PTA Levy
- ICT Fee
- Exam Fee
- Transport
- Uniform
- Books
- Other

---

## fee_structures

Stores the amount charged for a fee type for a particular class/session/term.

Suggested fields:

- id
- school_id
- class_id
- academic_session_id
- term_id
- fee_type_id
- amount
- is_required
- created_at
- updated_at

A fee structure belongs to a class, academic session, term, and fee type.

---

# Invoice Tables

## invoices

Stores a student's invoice for a particular academic period.

Suggested fields:

- id
- school_id
- student_id
- student_enrollment_id
- academic_session_id
- term_id
- invoice_number
- total_amount
- amount_paid
- balance
- status
- issued_at
- due_at
- cancelled_at
- created_at
- updated_at

invoice_number must be unique.

Example:

DMY-20768902

Internal database id and invoice_number must remain separate.

Invoice status:

- UNPAID
- PARTIALLY_PAID
- PAID
- CANCELLED

---

## invoice_items

Stores the individual fee lines belonging to an invoice.

Suggested fields:

- id
- invoice_id
- fee_type_id
- description
- quantity
- unit_amount
- total_amount
- amount_paid
- balance
- created_at
- updated_at

The invoice item must preserve the fee amount at the time the invoice was created.

Changing the current fee structure must not modify existing invoice items.

---

# Payment Tables

## payments

Stores individual payment transactions.

Suggested fields:

- id
- school_id
- invoice_id
- student_id
- payment_reference
- paystack_reference
- amount
- payment_source
- payment_method
- status
- parent_email
- parent_phone
- paid_at
- verified_at
- verified_by
- metadata
- created_at
- updated_at

payment_reference must be unique.

paystack_reference should be unique when present.

payment_source:

- PAYSTACK
- MANUAL

payment_method may include:

- CARD
- BANK_TRANSFER
- USSD
- BANK
- POS
- CASH
- OTHER

---

## receipts

Stores generated receipts.

Suggested fields:

- id
- school_id
- payment_id
- invoice_id
- receipt_number
- file_path
- generated_at
- emailed_at
- email_status
- created_at
- updated_at

receipt_number must be unique.

Example:

RCT-2026-000001

---

# Audit Tables

## audit_logs

Stores important administrative actions.

Suggested fields:

- id
- school_id
- user_id
- action
- auditable_type
- auditable_id
- description
- old_values
- new_values
- ip_address
- user_agent
- created_at

Sensitive information should not be unnecessarily stored in audit logs.

---

# Relationships

School:

School
├── Users
├── Classes
├── Academic Sessions
├── Terms
├── Students
├── Fee Types
├── Fee Structures
├── Invoices
├── Payments
├── Receipts
└── Audit Logs

Student:

Student
├── Enrollments
├── Invoices
└── Payments

Invoice:

Invoice
├── Student
├── Enrollment
├── Invoice Items
└── Payments

Payment:

Payment
├── Student
├── Invoice
└── Receipt

---

# Important Database Rules

1. Use foreign keys.
2. Use appropriate indexes.
3. Use unique constraints for:
   - student_id
   - admission_number where appropriate
   - invoice_number
   - payment_reference
   - paystack_reference where applicable
   - receipt_number
4. Monetary values must use DECIMAL rather than floating point.
5. Do not use floating-point values for money calculations.
6. Use database transactions for financial operations.
7. Do not delete financial records casually.
8. Preserve historical invoice amounts.
9. Prevent duplicate Paystack transaction processing.
10. Keep internal numeric IDs separate from human-readable references.

---

# Confirmed Architectural Decisions

## Identity and tenancy

- Student IDs are unique per school.
- Admission numbers are unique per school.
- Invoice numbers, receipt numbers, payment references, and Paystack transaction references are globally unique.
- Staff users belong to one school for the MVP.
- Platform-admin and shared-staff functionality is not part of the MVP, but the architecture must remain extensible for it later.
- Public student lookup remains Student ID only. Parent accounts are not required.
- Cross-school relationships must be enforced through application/service-layer validation and authorization policies in addition to practical database constraints. The schema should not become unnecessarily dependent on large numbers of composite foreign keys.

## Academic periods and currency

- Every term belongs to one specific academic session and school.
- The MVP currency is NGN.
- The application timezone is Africa/Lagos.

## Invoices and fee history

- A student may technically have multiple invoices for the same academic session and term.
- Automatic invoice generation must avoid duplicate active invoices unless the operation explicitly intends to create another invoice.
- Fee structure changes must never alter existing invoice amounts or invoice items.
- Students should normally be marked inactive rather than deleted.
- Historical financial records must be preserved.

## Payments and allocations

- A payment may cover multiple invoice items.
- Add a `payment_allocations` table. Every successful payment must have allocations whose total equals the payment amount.
- Allocations must reference invoice items belonging to the payment's invoice and must not exceed item-level outstanding balances.
- Financial updates must use database transactions and appropriate row locking to prevent duplicate processing and overpayment.

## Webhooks, receipts, refunds, and email

- Add persistent webhook/idempotency records so Paystack webhook delivery and server-side verification are idempotent.
- Paystack must never mark a payment successful based only on a browser redirect or client-side success response.
- Receipt records must preserve an immutable snapshot of the financial and student information used when the receipt was issued.
- Refund execution remains Paystack-managed. The application only records refund information associated with the original payment.
- Add persistent email-delivery records so failed receipt emails can be retried or resent later.

## Additional persistent tables

### payment_allocations

Suggested fields: `id`, `payment_id`, `invoice_item_id`, `amount`, timestamps.

### webhook_events

Suggested fields: `id`, provider/event identifier or idempotency key, event name, Paystack reference, signature verification result, payload, processing status, processed timestamp, failure reason, timestamps.

### email_deliveries

Suggested fields: `id`, school/payment/receipt references, recipient email, email type, status, provider message ID, attempt count, last-attempted timestamp, sent timestamp, failure reason, timestamps.

### refunds

Suggested fields: `id`, `payment_id`, Paystack refund reference, amount, currency, status, refunded timestamp, metadata, timestamps.