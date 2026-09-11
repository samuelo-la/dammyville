\# Dammyville School Fee Payment System



\## 1. Project Overview



The Dammyville School Fee Payment System is a web-based school fee collection and payment tracking platform.



The initial deployment is for Dammyville Private School, but the application should be architected so that it can support multiple schools in the future.



The system allows parents/guardians to:



1\. Identify a student using a Student ID.

2\. View the student's outstanding school fees.

3\. Select the fee items they want to pay.

4\. Make full or partial payments.

5\. Pay securely through Paystack Checkout.

6\. Receive an automatically generated PDF receipt by email.



School staff can:



1\. Manage students.

2\. Manage classes.

3\. Manage academic sessions and terms.

4\. Manage fee structures.

5\. Manage invoices.

6\. View and manage payments.

7\. Handle manual payment verification.

8\. View and generate receipts.

9\. View reports.

10\. Export payment/report data.

11\. Manage staff users and permissions.

12\. Review audit logs.



\---



\# 2. Initial School



\## School



Name:



Dammyville Private School



Short name/code:



DMY



Website:



http://dammyville.com/



Public payment URL:



https://pay.dammyville.com



Brand colours:



\- Yellow

\- Red

\- Gold



The school logo and final branding assets will be provided later.



The school should be able to update its basic information from the administrative interface.



\---



\# 3. Future Multi-School Support



Although the first deployment is for one school, the database and application architecture must support multiple schools.



Important school-related records should therefore be associated with a school.



Examples:



\- Students

\- Classes

\- Academic sessions

\- Fee structures

\- Invoices

\- Staff users

\- School settings



Do not build a full SaaS/multi-tenant management interface yet.



The current application should simply operate with Dammyville as the first school.



\---



\# 4. Academic Structure



The system must support academic sessions such as:



2026/2027



The system must support the following terms:



\- First Term

\- Second Term

\- Third Term

\- Summer Lesson



The school administrator can create and manage classes.



A student can move between classes across academic sessions.



Historical enrollment information must not be destroyed when a student's current class changes.



Example:



2025/2026 → JSS 1  

2026/2027 → JSS 2  

2027/2028 → JSS 3



\---



\# 5. Student Information



The system should store:



\- First name

\- Last name

\- Student ID

\- Admission number

\- Gender

\- Date of birth

\- Student enrollment/class history



A student must have a unique Student ID.



The Student ID will be used by parents to identify a student on the public payment page.



Parents must NOT search for students by name.



The public system must not provide a general student search facility.



\---



\# 6. Parent Information



The system will NOT create parent accounts.



There will be:



\- No parent login

\- No parent password

\- No parent dashboard

\- No parent account



Parent contact information will be collected during payment:



\- Email

\- Phone number



These contact details should be associated with the payment/transaction rather than requiring a permanent parent account.



\---



\# 7. Public Payment Flow



The public payment process must be:



1\. Parent visits the school's payment URL.

2\. Parent enters the Student ID.

3\. System validates the Student ID.

4\. System displays limited student identification information.

5\. System displays outstanding fees for the relevant invoice.

6\. Parent selects the fee items they want to pay.

7\. Parent can make a full or partial payment.

8\. Parent provides email and phone number.

9\. System creates a pending payment.

10\. Parent is redirected to Paystack Checkout.

11\. Paystack processes the payment.

12\. Laravel verifies the transaction server-side.

13\. If successful, the payment is recorded.

14\. The invoice is updated.

15\. A receipt is generated.

16\. The receipt is emailed to the parent.

17\. The school receives a payment notification.



The public interface must be mobile-first.



\---



\# 8. Student Information Exposure



The public payment page must expose only the minimum information necessary to identify the student.



Do NOT expose:



\- Parent information

\- Full payment history

\- Other students

\- Sensitive student information

\- Unnecessary database identifiers



The system must not allow a user to enter another student's name simply to discover that student's fees or payment information.



Student ID lookup must be rate-limited.



\---



\# 9. Fee Types



The system should support:



\- Tuition

\- PTA Levy

\- ICT Fee

\- Exam Fee

\- Transport

\- Uniform

\- Books

\- Other



School administrators should be able to create custom fee types.



Fees can vary by:



\- School

\- Academic session

\- Term

\- Class



Fee structures should not be represented as one flat total. Individual fee items must be stored separately.



\---



\# 10. Invoices



An invoice represents the fees owed by a student for a particular academic period.



Invoices must contain individual invoice items.



Example:



Tuition — ₦150,000  

PTA Levy — ₦10,000  

ICT Fee — ₦5,000



Total — ₦165,000



The invoice must track:



\- Total amount

\- Amount paid

\- Outstanding balance

\- Status



Invoice statuses:



\- UNPAID

\- PARTIALLY\_PAID

\- PAID

\- CANCELLED



The same invoice remains in place as its payment status changes.



Example:



UNPAID → PARTIALLY\_PAID → PAID



The invoice number does not change when the status changes.



\---



\# 11. Invoice Number



Invoice numbers must be human-readable and unique.



The initial school abbreviation is:



DMY



Example:



DMY-20768902



The invoice number must be unique within the database.



The internal database primary key should remain separate from the human-readable invoice number.



Do not use the invoice number as the database primary key.



\---



\# 12. Partial Payments



Partial payments are supported.



Example:



Invoice total: ₦165,000



Payment 1: ₦50,000  

Payment 2: ₦75,000  

Payment 3: ₦40,000



Total paid: ₦165,000



Balance: ₦0



Status: PAID



A payment must never be allowed to exceed the outstanding invoice balance.



Partial payment validation must happen server-side.



\---



\# 13. Payment Methods



Paystack will handle online payments.



Supported Paystack payment methods depend on the methods enabled for the school's Paystack account.



The application should not assume that only card payments are available.



Manual payments may also be recorded by authorized staff:



\- Cash

\- Bank Transfer

\- POS

\- Other



Manual payments must be clearly distinguished from Paystack payments.



\---



\# 14. Payment Status



Payments should support statuses such as:



\- PENDING

\- SUCCESSFUL

\- FAILED

\- ABANDONED

\- REFUNDED



The exact status mapping should be implemented carefully based on Paystack's transaction status.



A failed or abandoned payment must NOT mark an invoice as paid.



\---



\# 15. Payment Records



Each payment should contain:



\- Internal payment ID

\- Invoice

\- Student

\- Amount

\- Payment method

\- Payment source

\- Paystack reference where applicable

\- Parent email

\- Parent phone

\- Status

\- Payment date/time

\- Created date/time



Payment source should distinguish:



\- PAYSTACK

\- MANUAL



Paystack references must be unique.



Duplicate payment processing must be prevented.



\---



\# 16. Receipts



Every successfully verified payment should generate a receipt.



Receipts should have a unique receipt number.



Example:



RCT-2026-000001



The PDF receipt should contain:



\- School name

\- School logo

\- Student name

\- Student ID

\- Class

\- Academic session

\- Term

\- Invoice number

\- Receipt number

\- Fee items paid

\- Amount paid

\- Payment method

\- Paystack reference where applicable

\- Payment date/time

\- Remaining invoice balance



The receipt should be generated only after successful payment verification.



The parent should receive the receipt by email.



Authorized school staff should be able to download and print receipts.



\---



\# 17. Staff System



The application will have a protected staff/admin area.



Initial staff roles:



\## School Admin



Can manage:



\- Students

\- Classes

\- Academic sessions

\- Terms

\- Fee structures

\- Invoices

\- Payments

\- Receipts

\- Reports

\- Staff users

\- Settings

\- Audit logs



\## Accountant



Primarily manages:



\- Payments

\- Invoices

\- Receipts

\- Payment verification

\- Manual payments

\- Reports



Permissions must be enforced server-side using authorization policies/middleware.



Hiding a button in the UI is NOT considered sufficient authorization.



\---



\# 18. Dashboard



The staff dashboard should provide useful financial information.



Potential statistics include:



\- Total students

\- Total invoiced

\- Total collected

\- Total outstanding

\- Today's payments

\- Monthly collection

\- Term collection



The dashboard should not become overly complex in the initial MVP.



\---



\# 19. Payment Search and Filtering



Authorized staff should be able to search/filter payments by:



\- Student

\- Student ID

\- Invoice number

\- Receipt number

\- Paystack reference

\- Date

\- Class

\- Term

\- Academic session

\- Payment status

\- Payment method



\---



\# 20. Reports



The initial reporting system should support:



\- Monthly collection

\- Term collection

\- Outstanding fees

\- Student payment history

\- Class payment summary

\- Fee-item collection



Reports should support CSV/Excel export where appropriate.



\---



\# 21. Email Notifications



The system should support email notifications for:



\- Successful payment

\- Payment receipt

\- Failed payment

\- Pending payment

\- School payment notification

\- Manual verification notification



The school may have multiple notification email addresses.



If an email fails, the system should record the failure and allow an authorized administrator to resend it.



\---



\# 22. Refunds



Refund processing will primarily be handled through Paystack.



The application should record relevant refund information when required.



A full custom refund management system is not required for the initial MVP.



\---



\# 23. Audit Logging



Important administrative actions should be logged.



Examples:



\- Staff login

\- Student created

\- Student updated

\- Fee structure created/changed

\- Invoice created/cancelled

\- Payment manually recorded

\- Payment manually verified

\- Receipt regenerated

\- Staff account changes

\- Permission changes



Audit logs should include the staff user, action, affected record where applicable, timestamp, and useful metadata.



\---



\# 24. Data Retention



Students should normally be marked inactive rather than deleted.



Historical financial records should not be casually deleted.



The intended student data retention period is approximately one year after graduation, subject to the school's final retention policy.



Deletion of old student records will be a controlled administrative process.



\---



\# 25. MVP Features



The initial MVP must include:



\- Student management

\- Class management

\- Academic session/term management

\- Fee structures

\- Automatic invoices

\- Student ID lookup

\- Partial payments

\- Paystack integration

\- Automatic receipts

\- Email receipts

\- Staff login

\- Payment dashboard

\- Payment search/filter

\- Reports

\- CSV/Excel export

\- 2FA

\- Audit logs



Features already removed from scope should not be reintroduced without approval.



\---



\# 26. UI Requirements



The public payment interface should be:



\- Mobile-first

\- Simple

\- Modern

\- Professional

\- School-appropriate

\- Easy to understand

\- Fast to use



The design should use the school's branding:



\- Yellow

\- Red

\- Gold



The public payment interface and staff dashboard may use different layouts while maintaining consistent branding.



The existing HTML/CSS/JavaScript prototype should be preserved and integrated into Laravel rather than unnecessarily redesigned.



\---



\# 27. Technology Stack



Backend:



Laravel / PHP



Database:



MySQL



Payments:



Paystack



Email:



SMTP email provider such as Mailgun, SendGrid, Amazon SES, or another suitable transactional email provider.



Frontend:



Laravel Blade + HTML/CSS/JavaScript unless there is a clear reason to introduce another frontend framework.



Hosting:



GO54 shared hosting initially.



The architecture should allow migration to a VPS when the number of schools/users grows.



\---



\# 28. Development Principles



The application should be built incrementally.



Do not attempt to build the entire application in one step.



Recommended development order:



1\. Database design

2\. Models and relationships

3\. Student/class/session management

4\. Fee structures

5\. Invoice generation

6\. Public Student ID lookup

7\. Payment selection

8\. Paystack test integration

9\. Server-side payment verification

10\. Receipts

11\. Email

12\. Staff dashboard

13\. Reports

14\. Security hardening

15\. Production deployment



Every major feature should be tested before moving to the next feature.

---

# Confirmed Architectural Decisions Before Migration

- Student IDs are unique per school.
- Admission numbers are unique per school.
- Invoice numbers, receipt numbers, payment references, and Paystack transaction references are globally unique.
- A student may technically have multiple invoices for the same academic session and term, but automatic invoice generation must avoid duplicate active invoices unless explicitly intended.
- A payment may cover multiple invoice items. Successful payments must be represented through a `payment_allocations` table.
- Terms belong to a specific academic session.
- Staff users belong to one school for the MVP. Platform-admin and shared-staff functionality is deferred, while the architecture remains extensible.
- Public student lookup remains Student ID only and parent accounts are not required.
- The MVP currency is NGN and the application timezone is Africa/Lagos.
- Paystack must never mark a payment successful based only on a browser redirect or success response.
- Paystack webhook processing and server-side verification must be idempotent, with persistent webhook/idempotency records.
- Financial updates must use database transactions and appropriate row locking to prevent duplicate processing and overpayment.
- Receipt records must preserve an immutable snapshot of the financial and student information used when issued.
- Refund execution remains Paystack-managed; the application only records refund information associated with the original payment.
- Persistent email-delivery records are required so failed receipt emails can be retried or resent later.
- Two-factor authentication is required for staff authentication; the exact implementation will be decided during authentication implementation.
- Database constraints should be used where practical, while cross-school relationships are also enforced through application/service-layer validation and authorization policies. Avoid making the schema unnecessarily dependent on large numbers of composite foreign keys.
- Historical financial records must be preserved. Students should normally be marked inactive rather than deleted.
- Fee structure changes must never alter existing invoice amounts.
