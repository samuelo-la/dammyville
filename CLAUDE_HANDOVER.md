# Dammyville School Fee Payment System --- Claude Code Handover

**Handover date:** 28 November 2026\
**Repository:** GitHub repository (the user will open/clone it in Claude
Code)\
**Current branch:** `main`\
**Last confirmed commit:** `a364701` ---
`feat: add receipt PDF lifecycle tracking`\
**Last reported working-tree status:** clean (`git status --short`
returned no output)

> This document is the project handover source of truth based on the
> development history available at handover time. Claude Code must
> inspect the checked-out repository before changing anything. Do not
> assume files or package versions are exactly as described without
> verifying them.

------------------------------------------------------------------------

## 1. Instructions for Claude Code

You are taking over an existing Laravel application. Continue the
implementation incrementally; do not redesign or rewrite completed work.

### Mandatory working rules

1.  Start by inspecting the repository, current branch, latest commit,
    and working-tree status.
2.  Read `AGENTS.md`, `COPILOT_INSTRUCTIONS.md`, the project
    requirements/design/payment/security documents, and relevant
    installed project skills before implementation.
3.  Read the relevant Laravel best-practices and testing-best-practices
    skill/rule files if they exist in the repository. Do not claim to
    have read a skill unless you actually opened it.
4.  Work in small, explicitly scoped steps. Before editing, state the
    intended files and scope.
5.  Do not stage or commit unless the user explicitly asks you to do so.
6.  Do not modify unrelated files or perform broad refactors.
7.  Preserve the existing HTML/CSS/JS prototype and established UI
    unless a specific UI change is requested.
8.  After implementation, report changed files, design decisions, tests
    and exact command results, limitations, and current Git status.
9.  The user reviews implementation reports before approving the next
    step. Be candid and critical; passing tests do not automatically
    mean the implementation is correct.
10. Never claim direct access to the user's machine, environment, GitHub
    account, or external services unless a tool actually provides it.

### Critical safety and payment rules

-   Payment success must be established by server-side provider
    verification, never by a browser redirect or client-supplied status.
-   Never trust client-supplied amounts, invoice balances, student
    identity, payment status, or provider references without server-side
    validation.
-   Protect payment initialization, verification, reconciliation,
    finalization, and webhook handling against retries, duplicate
    events, races, and concurrent workers.
-   Never blindly retry a payment initialization whose provider outcome
    is indeterminate.
-   Do not perform external network calls, PDF rendering, or email
    transport inside a database transaction.
-   A PDF or email failure must never reverse a successful payment or
    change invoice balances.
-   Never log secrets, API keys, authorization headers, passwords,
    access tokens, card/payment credentials, or sensitive
    personal/payment data.
-   Error logs should use controlled/sanitized messages and
    correlation/request identifiers.
-   Treat email delivery as at-least-once, not exactly-once. A worker
    can crash after the transport accepts a message but before the
    database records success.
-   Use explicit after-commit dispatch or a durable recovery/outbox
    mechanism. The current queue configuration has `after_commit=false`;
    do not assume jobs automatically wait for transaction commit.
-   Receipt snapshots are immutable historical records. Do not
    regenerate them from current student, school, invoice, or fee data.
-   Generated receipt PDFs must be private and immutable. Do not
    overwrite historical PDF files on retries.
-   Use NGN for school fees and format currency consistently.
-   Application timezone has previously been observed as UTC while
    project documentation describes `Africa/Lagos`. Inspect current
    configuration and explicitly format local dates/times; do not assume
    the timezone has been corrected.
-   Fake payment gateway usage is for local/testing only until the real
    Paystack integration is explicitly implemented and configured.

------------------------------------------------------------------------

## 2. Project overview

**Project:** Dammyville Private School fee payment system\
**Planned public payment URL:** `pay.dammyville.com`\
**Primary stack:** Laravel 13, PHP `^8.3`, MySQL, Paystack (planned),
transactional email.

The application is intended to let parents/guardians pay school fees
without creating an account.

### Parent payment journey

1.  Parent enters a student ID.
2.  Server looks up the student and displays only limited identity/class
    information.
3.  Parent views outstanding invoice details.
4.  Parent selects fee items and a full or partial payment amount,
    subject to server-side rules.
5.  Parent provides email and phone details.
6.  Server initializes payment with the provider.
7.  Parent completes payment on the provider's hosted checkout.
8.  Server verifies the payment directly with the provider.
9.  Payment and invoice allocations are finalized safely and
    idempotently.
10. An immutable receipt record is created.
11. A PDF receipt is generated and stored privately.
12. Receipt emails are delivered to the parent and school through the
    email outbox.

No parent account, password, or login is planned.

### Staff roles

-   School Admin
-   Accountant

### Business and product expectations

-   School fee payments in NGN.
-   Parents should be comfortable paying through Paystack's hosted
    payment experience.
-   Staff need to manage students, academic structure, fee structures,
    invoices, payments, receipts, and related records.
-   Keep the user experience straightforward and preserve the existing
    prototype where possible.

------------------------------------------------------------------------

## 3. Repository documentation and project guidance

The repository has been reported to contain these important
files/directories. Confirm their current contents before relying on
them:

-   `PROJECT_REQUIREMENTS.md`
-   `DATABASE_DESIGN.md`
-   `PAYMENT_FLOW.md`
-   `SECURITY.md`
-   `COPILOT_INSTRUCTIONS.md`
-   `AGENTS.md`
-   `.github/skills/laravel-best-practices/rules/*`
-   `.github/skills/testing-best-practices/rules/*`

Read these first. If any are missing or have changed, report that fact
and use the repository's actual current documentation.

------------------------------------------------------------------------

## 4. Architecture and database context

The project uses a single-school context at present. The database design
includes these core tables:

-   `schools`
-   `users`
-   `classes`
-   `academic_sessions`
-   `terms`
-   `students`
-   `student_enrollments`
-   `fee_types`
-   `fee_structures`
-   `invoices`
-   `invoice_items`
-   `payments`
-   `payment_allocations`
-   `receipts`
-   `webhook_events`
-   `email_deliveries`
-   `refunds`
-   `audit_logs`

Important design decisions:

-   NGN is the payment currency.
-   Invoice, receipt, and payment references are globally unique.
-   Payments can be allocated across invoice items.
-   Receipt records hold an immutable snapshot of the relevant school,
    student, enrollment, invoice, payment, and allocation data.
-   The payment gateway is provider-neutral, with a fake provider
    implemented first.
-   Paystack is the intended real provider, but real Paystack
    integration is not yet complete.
-   No PDF generation package, renderer, PDF job, or real receipt email
    sender had been implemented as of the last confirmed project step.

Inspect actual migrations/models/services for exact field names and
current implementation. This document is not a substitute for source
inspection.

------------------------------------------------------------------------

## 5. Completed implementation history

The following history is recorded from the development handover. Verify
the actual Git log for exact commit hashes/messages.

### Earlier completed phases

1.  Phase 1 --- database schema, models, and project documentation.
2.  Phase 2A --- academic and student services.
3.  Phase 2B --- fee structures and invoice services.
4.  Single-school secure logging refactor.
5.  Phase 3A --- payment architecture, provider-neutral gateway, fake
    provider, payment initialization/verification, allocations,
    idempotency and concurrency protections.
6.  Phase 3B Step 1 --- hardened payment initialization outcomes:
    -   `SUCCESSFUL`
    -   `DEFINITIVE_FAILURE`
    -   `INDETERMINATE`
    -   uncertain provider outcomes are not blindly retried;
    -   unresolved attempts block unsafe re-initialization.
7.  Phase 3B Step 2 --- verification/finalization hardening:
    -   transaction-boundary guard;
    -   locked payment/invoice identity validation;
    -   safe finalization.
8.  Phase 3B Step 3 --- provider-neutral reconciliation and recovery:
    -   request/result/evidence DTOs;
    -   provider reconciliation;
    -   provider calls outside DB transactions;
    -   successful finalization reuse;
    -   rollback coverage.
9.  Phase 3B Step 4 --- immutable receipt record generation:
    -   receipt snapshot generated after successful payment
        finalization;
    -   integrated with verification/reconciliation finalization;
    -   one receipt per payment;
    -   Eloquent update/delete protections;
    -   receipt number collision handling with nested savepoint.

### Recent committed work

**Phase 3B Step 5.1 --- transactional receipt email outbox**

-   Commit: `fb789d9`
-   Message: `feat: add transactional receipt email outbox`
-   Adds unique `delivery_key` to `email_deliveries`.
-   Email delivery statuses: `PENDING`, `PROCESSING`, `SENT`, `FAILED`.
-   Email types: parent receipt and school receipt.
-   Recipient addresses normalized.
-   Deterministic SHA-256 delivery key based on canonical receipt ID,
    email type, and normalized recipient.
-   Outbox rows created inside payment finalization transaction.
-   Unique-conflict handling uses nested transaction/savepoint and
    driver-specific error classification.
-   No PDF generation or email sending was included in this step.

**Step 5.2.2 --- receipt PDF lifecycle tracking**

-   Commit: `a364701`
-   Message: `feat: add receipt PDF lifecycle tracking`
-   Branch: `main`
-   Last reported working tree: clean.

Includes: - School address, phone, email, website, primary colour, and
secondary colour captured in the receipt snapshot. - `logo_reference` is
explicitly `null`; no immutable logo archival/resolver exists yet. - PDF
lifecycle migration adds: - `pdf_status` (default `PENDING`) -
`pdf_attempts` - `pdf_processing_started_at` - `pdf_generated_at` -
`pdf_failure_reason` - recovery index on PDF status and processing
timestamp. - Existing `receipts.file_path` is intended for the private
generated PDF path. - Existing `generated_at` continues to mean
receipt-record creation time. - Existing `email_status` and `emailed_at`
retain their legacy email meanings; they are not PDF lifecycle fields. -
Receipt identity/snapshot fields remain protected from Eloquent
updates. - Receipt Eloquent deletion remains blocked. - Generated PDF
lifecycle metadata/path are protected from Eloquent changes after
`GENERATED`. - PDF lifecycle transitions manage attempt count and
lifecycle timestamps/failure metadata.

PDF lifecycle statuses:

-   `PENDING`
-   `PROCESSING`
-   `GENERATED`
-   `FAILED`

Expected transition behavior:

-   `PENDING → PROCESSING`: increment attempts, set processing
    timestamp, clear old failure and generated timestamp.
-   `FAILED → PROCESSING`: increment attempts, reset processing
    timestamp, clear old failure and generated timestamp.
-   `PROCESSING → FAILED`: require a reason, sanitize/truncate it, clear
    processing timestamp.
-   `PROCESSING → GENERATED`: require a valid file path, set generated
    timestamp, clear processing timestamp and failure reason.
-   `GENERATED` is terminal; do not replace the path or generated
    timestamp.

The model transition method updates in-memory attributes; the caller
must persist them. A future generation job must lock/reload the receipt
row and save transitions inside short DB transactions to prevent
concurrent workers racing. Do not treat the Eloquent guard as protection
against direct SQL/query-builder updates.

Testing reported at this step: - Full suite: 170 passed, 695
assertions. - Focused final cleanup: 2 passed, 62 assertions. - Pint
passed. - PHP syntax checks passed. - `git diff --check` passed. - No
commit was made by the assistant; the user confirmed commit `a364701`.

------------------------------------------------------------------------

## 6. Receipt snapshot and PDF requirements

The receipt snapshot must be the only authoritative source for
historical PDF content. Do not query current mutable
school/student/invoice data to reconstruct historical receipt details.

Snapshot data previously observed includes:

### School

-   school ID
-   school name and code
-   address
-   phone
-   email
-   website
-   primary and secondary colours
-   `logo_reference` (currently always null)

### Student

-   student database ID
-   student ID
-   first and last name

### Enrollment

-   class
-   academic session
-   term

### Invoice

-   invoice ID
-   invoice number
-   currency
-   remaining balance

### Payment

-   payment ID
-   payment reference
-   provider reference
-   amount
-   currency
-   payment source
-   payment method
-   paid-at timestamp

### Allocated invoice items

-   invoice item ID
-   description
-   fee type
-   allocated amount

Verify actual snapshot keys in `ReceiptService` before building the
Blade template.

### Expected PDF content

-   School name and contact details.
-   School branding colours.
-   Student name and student ID.
-   Class, academic session, and term.
-   Receipt number.
-   Payment reference and provider reference where appropriate.
-   Payment date.
-   Payment method/source.
-   Fee allocation breakdown.
-   Amount paid.
-   Outstanding invoice balance.
-   NGN formatting.
-   Clear receipt/paid indication.

Do not expose unnecessary sensitive information.

### PDF storage and lifecycle expectations

-   Private storage only; never expose receipts through public storage
    URLs.
-   Use an unpredictable or safely constructed path based on a trusted
    receipt identifier/reference.
-   Validate the path and verify the file exists and is non-empty before
    marking PDF `GENERATED`.
-   Do not overwrite an existing generated receipt PDF on retries.
-   Do not let PDF failure reverse payment or invoice finalization.
-   Do not generate a receipt from current mutable records.
-   Keep the PDF lifecycle independent from email delivery status.
-   A PDF must be ready before the parent/school receipt email is
    attempted.
-   Logo archival/resolution is not implemented. Leave the logo out of
    the PDF until a real immutable asset mechanism is built.

------------------------------------------------------------------------

## 7. Email outbox expectations

Existing transactional outbox behavior:

-   Two email delivery records are created during successful receipt
    finalization:
    -   parent receipt;
    -   school receipt.
-   Delivery records have deterministic unique keys.
-   Delivery state is separate per recipient/type.
-   Future email delivery must attach/reference the generated private
    PDF.
-   Email failures must not change payment state or invoice balance.
-   A failed email should be retryable independently of PDF generation.
-   Avoid claiming exactly-once delivery; transport acceptance followed
    by worker crash can cause duplicate sends.
-   Queue dispatch must explicitly respect transaction commit or use
    durable recovery because queue `after_commit` has previously been
    observed as false.

Do not implement email sending as part of the PDF
dependency-installation step.

------------------------------------------------------------------------

## 8. Current exact next step: Step 5.2.3.1

**Objective:** Install and configure the Laravel Dompdf integration
only.

Recommended package: `barryvdh/laravel-dompdf`, preferably a compatible
stable 3.1.x release. A prior review considered v3.1.2 a candidate, but
Claude Code must independently verify current package constraints and
Composer resolution before installation. Do not assume that candidate
remains the latest or that the lockfile permits it.

Project versions previously reported: - Laravel `v13.31.0` - PHP
requirement `^8.3`

These must be confirmed from the checked-out repository and actual CLI
runtime.

### First inspect

Run and report:

``` bash
git status --short
git branch --show-current
git log -1 --oneline
php -v
php artisan --version
composer validate
composer show --direct
```

Inspect: - `composer.json` - relevant `composer.lock` entries - PHP
extensions `dom` and `mbstring` - whether another PDF library is already
installed - any existing Dompdf configuration.

### Dependency resolution before install

Check the package's actual Composer requirements and run a dry-run
dependency resolution, for example:

``` bash
composer require barryvdh/laravel-dompdf:^3.1 --dry-run
```

If Composer reports conflicts, stop and explain them. Do not work around
conflicts by using `--ignore-platform-reqs`, force-installing
incompatible versions, or changing Laravel/PHP constraints without
approval.

If resolution succeeds, install the compatible stable package:

``` bash
composer require barryvdh/laravel-dompdf:^3.1
```

If the dry-run shows that `^3.1` resolves to a compatible stable
version, use it. Report the exact installed package version.

### Configuration and security

-   Prefer Laravel package auto-discovery.
-   Do not publish config unless there is a concrete project-specific
    need.
-   If publishing configuration is necessary, inspect every relevant
    option and retain secure settings:
    -   remote resource access disabled;
    -   PHP execution disabled;
    -   JavaScript execution disabled;
    -   restrictive local resource access.
-   Never enable remote URLs to load logos, fonts, or other assets.
-   Future PDF templates should use local, controlled assets and
    conservative Blade/CSS features.
-   Dompdf is not a browser engine; avoid relying on modern browser
    CSS/layout behavior.

### Strict exclusions for Step 5.2.3.1

Do not: - Create PDF Blade templates. - Implement receipt rendering. -
Create PDF services or jobs. - Modify receipt lifecycle logic. - Modify
payment processing or Paystack integration. - Modify email
delivery/outbox behavior. - Change database migrations. - Redesign the
UI. - Stage or commit changes.

### Verification after installation

Run: - Composer validation. - `composer show barryvdh/laravel-dompdf`. -
PHP syntax checks for any changed PHP files. - Laravel application boot
check. - Focused receipt tests. - Full test suite. - `git diff --check`.

Report: 1. Actual PHP and Laravel versions. 2. Exact installed package
version. 3. Dependency requirements and extension checks. 4. Composer
files changed. 5. Any published configuration and its security settings.
6. Exact test and validation results. 7. Remaining limitations. 8.
`git status --short`.

Stop after this step and wait for user review.

------------------------------------------------------------------------

## 9. Planned work after dependency installation

Do not perform these steps until the user reviews and approves each one.

### Step 5.2.3.2 --- Receipt PDF Blade template

-   Build a conservative Blade template using only immutable snapshot
    data.
-   Use school branding colours and contact details from the snapshot.
-   Leave logo blank because no archival mechanism exists.
-   Support A4 output and readable fee breakdown.
-   Format NGN and timestamps consistently.
-   Keep template free of database queries and external resource
    loading.

### Step 5.2.3.3 --- PDF rendering/storage service

-   Render from the receipt snapshot.
-   Store privately.
-   Check generated bytes/file integrity.
-   Avoid overwriting an existing generated PDF.
-   Keep rendering outside payment DB transactions.
-   Use controlled errors and safe logs.

### Step 5.2.3.4 --- PDF generation job and recovery

-   Claim/lock receipt row in a short transaction.
-   Reload current state under lock.
-   Skip if already generated and valid.
-   Persist PROCESSING transition and attempt count.
-   Render/store outside DB transaction.
-   Verify file, then persist GENERATED transition.
-   On failure, persist FAILED with a controlled reason.
-   Handle worker crashes/stale PROCESSING rows with a recovery
    mechanism.
-   Ensure concurrent workers cannot both create/replace the same
    receipt PDF.
-   Use explicit after-commit dispatch or durable recovery.

### Step 5.2.3.5 --- Connect PDF readiness to email outbox

-   Do not send receipt emails until PDF is ready.
-   Keep PDF and email lifecycles separate.
-   Attach the private PDF through a safe mail workflow.
-   Preserve retryability and at-least-once delivery semantics.
-   Email failure must never affect payment finalization.

### Later phases

-   Real Paystack integration and webhook hardening.
-   Parent-facing payment UI.
-   Staff/admin/accountant interfaces.
-   Refund workflow.
-   Operational reconciliation and monitoring.
-   Deployment and production hardening.

Confirm the current repository's phase plan before assuming the order or
scope of later work.

------------------------------------------------------------------------

## 10. Git and handover checklist

At the beginning of Claude Code work:

``` bash
git status --short
git branch --show-current
git log -5 --oneline
```

Expected baseline at handover: - branch `main`; - latest commit
`a364701`; - clean working tree.

If the GitHub repository has newer commits, treat the checked-out
repository as authoritative and reconcile this document with the actual
code/history. Do not reset, rebase, force-push, or discard user changes
without explicit permission.

After each scoped task: - run focused tests; - run the full suite when
appropriate; - run Pint and syntax checks for changed PHP files; - run
`git diff --check`; - inspect the diff; - report status; - wait for user
approval before the next phase.

------------------------------------------------------------------------

## 11. Initial message to Claude Code

Paste this after opening the repository in Claude Code:

> You are taking over the Dammyville School Fee Payment System. Read
> `CLAUDE_HANDOVER.md`, `AGENTS.md`, `COPILOT_INSTRUCTIONS.md`, and the
> project requirements, database, payment-flow, and security documents.
> Inspect the actual repository and verify the current branch, latest
> commit, and working-tree status. Do not edit anything yet.
>
> Confirm whether the repository matches the handover: expected branch
> `main`, last confirmed commit `a364701`, and clean working tree.
> Summarize the architecture, completed phases, key payment/receipt
> invariants, known limitations, and exact next task (Step 5.2.3.1:
> verify and install a compatible `barryvdh/laravel-dompdf` 3.1.x
> release).
>
> Then propose the precise commands and files you intend to
> inspect/change. Do not install dependencies or modify files until I
> approve that first inspection report. Do not stage or commit unless I
> explicitly ask.
