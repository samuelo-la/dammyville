# Database Design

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