# GitHub Copilot Instructions

## Project

This repository contains the Dammyville Private School Fee Payment System.

The application is being built with Laravel and MySQL.

The initial school is Dammyville Private School, but the architecture must support multiple schools in the future.

---

# General Development Rules

1. Do not build the entire application in one response.
2. Work on one feature at a time.
3. Before making significant architectural changes, explain the proposed change.
4. Do not make business decisions that are not documented.
5. Follow PROJECT_REQUIREMENTS.md.
6. Follow DATABASE_DESIGN.md.
7. Follow PAYMENT_FLOW.md.
8. Follow SECURITY.md.
9. Do not introduce unnecessary packages.
10. Do not rewrite working code unnecessarily.
11. Preserve the existing prototype UI where practical.
12. Prefer simple Laravel-native solutions.
13. Keep controllers reasonably small.
14. Move complex business logic into service classes.
15. Use Form Requests for complex validation.
16. Use Policies/Middleware for authorization.
17. Use database transactions for financial operations.
18. Write maintainable and readable code.
19. Avoid premature optimization.
20. Do not add features outside the current task unless requested.

---

# Laravel Architecture

Prefer the following structure:

app/
├── Models/
├── Http/
│   ├── Controllers/
│   ├── Requests/
│   └── Middleware/
├── Services/
├── Policies/
└── Mail/

Use:

- Eloquent models
- Form Requests
- Policies
- Middleware
- Service classes
- Jobs where appropriate
- Notifications/Mailables
- Events/listeners where appropriate

Do not put all business logic inside controllers.

---

# Database Rules

Use migrations for all database changes.

Use foreign keys.

Use indexes where appropriate.

Use unique constraints for public references.

Use DECIMAL for money.

Never use floating point for monetary values.

Keep internal database IDs separate from:

- Student ID
- Invoice number
- Payment reference
- Receipt number
- Paystack reference

Never destroy historical financial records through cascading deletes.

---

# Student IDs

Student IDs are used by parents to access the payment flow.

Do not implement public name-based student search.

Student IDs must be unique.

Avoid predictable sequential student IDs where possible.

Public lookup must return only the information required for the payment flow.

---

# Invoice Numbers

Invoice numbers must be human-readable.

Initial school code:

DMY

Example:

DMY-20768902

Invoice numbers must be unique.

Do not use invoice_number as the database primary key.

The invoice number must remain unchanged when invoice status changes.

---

# Payments

Never trust payment amount, invoice totals, or payment status from the browser.

Always calculate/validate authoritative payment information on the server.

Use database transactions when recording successful payments.

Prevent duplicate payment processing.

---

# Paystack

Never expose the Paystack secret key.

Never hardcode Paystack credentials.

Use environment variables.

Never mark a payment successful based solely on the browser redirect.

Always verify transactions server-side.

Implement webhook signature verification.

Webhook processing must be idempotent.

---

# Security

Always consider:

- Authentication
- Authorization
- CSRF
- XSS
- SQL injection
- Mass assignment
- Rate limiting
- Session security
- Sensitive data exposure
- Payment manipulation
- Enumeration attacks
- Webhook spoofing

Use Laravel's built-in security mechanisms whenever possible.

---

# Staff Roles

Initial roles:

SCHOOL_ADMIN
ACCOUNTANT

Do not implement authorization only through frontend visibility.

Server-side authorization is mandatory.

---

# Parent Accounts

Do not create parent authentication.

There are no parent accounts, passwords, or parent dashboards.

Parents provide their email and phone during payment.

---

# Email

Use Laravel's mail system.

Do not use PHP's native mail().

Email credentials must be stored in environment variables.

Payment receipts should be generated only after successful server-side payment verification.

---

# Existing Frontend

The repository may contain an existing HTML/CSS/JavaScript prototype.

Preserve the existing visual design and user experience unless a change is necessary.

Do not replace the frontend with a completely different design without approval.

---

# Code Generation Process

Before implementing a significant feature:

1. Inspect existing code.
2. Identify relevant models/routes/controllers/views.
3. Explain what will be changed.
4. Implement the smallest complete change.
5. Run relevant tests.
6. Report any issues.
7. Do not move to unrelated features.

---

# Testing

When implementing financial functionality, tests are required.

Prioritize tests for:

- Student lookup
- Invoice calculation
- Partial payment
- Payment validation
- Paystack verification
- Duplicate webhook handling
- Receipt generation
- Authorization
- Rate limiting
- Invoice status changes

Do not consider a payment feature complete without testing its failure cases.

---

# Secrets

Never ask the developer to paste secrets into source code.

Never generate fake production credentials and treat them as real.

Use .env variables.

Never commit .env.

---

# When Unsure

If a requirement is ambiguous:

1. Check the project documentation.
2. Check existing code.
3. If still ambiguous, explain the ambiguity and propose a sensible solution.
4. Do not silently invent a major business rule.

---

# Current Development Priority

Implement features in this order:

1. Database migrations
2. Eloquent models and relationships
3. Academic sessions, terms and classes
4. Student management
5. Fee types and fee structures
6. Invoice generation
7. Public Student ID lookup
8. Fee selection/payment preparation
9. Paystack test integration
10. Server-side payment verification
11. Payment records/invoice updates
12. Receipt generation
13. Email delivery
14. Staff authentication
15. Staff dashboard
16. Payment management
17. Reports
18. Audit logs
19. 2FA
20. Security hardening
21. Production deployment

Do not implement all stages at once.

---

# Confirmed Architectural Decisions

- Student IDs and admission numbers are unique per school.
- Invoice numbers, receipt numbers, payment references, and Paystack transaction references are globally unique.
- A payment may cover multiple invoice items. Implement and persist payment allocations for every successful payment.
- Terms belong to a specific academic session.
- Staff users belong to one school for the MVP. Do not build platform-admin or shared-staff functionality yet, but keep the architecture extensible.
- Public lookup remains Student ID only; parent accounts are not required.
- The MVP currency is NGN and the application timezone is Africa/Lagos.
- Paystack must never mark a payment successful based only on a browser redirect or client-side success response.
- Paystack webhook handling and server-side verification must be idempotent, using persistent webhook/idempotency records.
- Financial updates must use database transactions and appropriate row locking to prevent duplicate processing and overpayment.
- Receipt records must preserve immutable snapshots of the financial and student information used when issued.
- Refund execution remains Paystack-managed; the application records refund information associated with the original payment.
- Persist email-delivery records so failed receipt emails can be retried or resent later.
- Two-factor authentication is required for staff authentication; the exact implementation is deferred to authentication work.
- Use practical database constraints, plus service-layer validation and authorization policies for cross-school integrity. Do not make the schema unnecessarily dependent on large numbers of composite foreign keys.
- Preserve historical financial records. Students should normally be marked inactive rather than deleted.
- Fee structure changes must never alter existing invoice amounts.