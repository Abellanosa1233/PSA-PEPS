# PSA HRMS (Human Resource Management System)

**Live system: <https://psa-hrms.ct.ws/>** (ask the HR administrator for a login).

A web-based HRMS for the **Philippine Statistics Authority – Provincial Statistical Office, Misamis Oriental**. It replaces the office's paper-based processes for Certificates of Employment, Special Orders, leave, the employee database (PDS) and attendance (biometrics and DTR).

Plain PHP (7.2 or newer, with PDO MySQL, mbstring and cURL) and MySQL/MariaDB. Pages are rendered on the server; JavaScript only adds enhancements. Philippine defaults: pesos (₱), Asia/Manila time, phone numbers saved as `+63 917 123 4567`, and the nationwide holidays (regular and special non-working days) on the calendar.

## Requirement status

Where the system stands against the client's requirements (the five modules and the user roles), as of December 2026.
**Done** means it's built and in use on the live site; **Partial** means part of it is; **Not yet** means it still needs to be built.

| Module | Requirement | Status | Notes |
| --- | --- | --- | --- |
| COE | Employee requests a COE through a form | Done | |
| COE | Review, then edit the certificate: name, designation, assigned location, project, trainings, date issued | Done | Reviewed by HR; there's no separate **Focal Person** role yet (the Secretary role prepares and sends). |
| COE | Generate, sign, scan or upload the signed copy, send to the employee | Done | **Choose PDF** or **Scan with phone**; the employee gets it by email and in the system. |
| SO | Request form for Special Orders and Travel Orders | Done | Laid out like the paper form, with a printable copy. |
| SO | The Secretary generates the SO (with the RTA and participants list) | Done | |
| SO | Stays editable, and every revision is recorded | Done | Editable until signed; revision history and the System log. |
| SO | SO number and reference number; numbering restarts at No. 1 in 2027 | Done | |
| SO | Up to 3 personnel named per SO | Done | With 4 or more, "All concerned PSA Misamis Oriental officials and personnel". |
| Leave | Employment types: Regular, Job Order, Contract of Service Worker, Co-Term | Done | |
| Leave | Filing (by the employee) and approval; credits and balance; calendar of filed and approved leave | Done | |
| Leave | Credits by employment type: Wellness Leave by type, contract-based credits for COSW and JO, 5 credits for Regular | Not yet | Allowances are set per leave type in **Settings**, the same for everyone. Still to clarify: whether Regular's 5 credits are per month, per year or per leave type. |
| Leave | CTO (compensatory time-off) earned through overtime | Not yet | The DTR already records overtime. |
| Leave | Printing leave forms | Done | CS Form No. 6 (Revised 2020), filled in from the request. |
| Leave | Monitoring of leave balances | Done | **Time off → Leave balances**, with CSV export. |
| PDS | PDS profiles (CS Form 212), including COSW and JO employees | Done | Printable, laid out like the form. |
| PDS | Authorized users view and update; the admin adds employees; all records centralized | Done | Employees edit their own PDS too; HR confirms each edit before it's saved. CSV import and Excel export. |
| Attendance | Biometric records brought in and converted to the DTR | Done | Import the device's attendance log. |
| Attendance | DTR generated and monitored per employee | Done | CS Form No. 48, printed two to a page with a cut line. |
| Attendance | DTR editable by authorized users | Done | From the DTR or the **Attendance** daily register; the employee is notified, and every version of an edited day is kept. |
| Attendance | Attendance monitoring with a calendar view | Done | **Calendar view**, for HR (everyone or one employee) and for each employee. |
| Attendance | Office breaks and holidays aren't counted as absences | Done | HR marks a **no-work day** (whole, morning or afternoon) on the Work calendar; national holidays are built in. |
| Attendance | Details to agree with the client | Partial | Undertime follows the fixed office hours in **Settings** (8:00–5:00). To confirm: whether the office uses flexible time. |
| Users | Employee, HR admin, Secretary, plus Office Head, HR Head and Temporary access | Done | See **Roles and access**. The Focal Person role isn't separate (see COE). |

## The five modules

### 1. Certificate of Employment (COE)

1. The employee requests a COE (**Certificate of Employment** in their workspace) with their position, name of project, area of assignment, training dates and the period to certify.
2. HR reviews it in **Certificate of Employment** and edits the certificate itself: name, designation, assigned location, project, trainings and date issued.
3. HR prints it for signature, then attaches the signed copy with **Choose PDF** or **Scan with phone** (below) and chooses **Send to employee**. The employee gets it by email and can open the signed copy in the system.

**Scan with phone.** Open a COE request and choose **Scan with phone**. The QR code expires after 10 minutes and works for one upload. On the phone, sign in with the same staff account as on the desktop and take a JPG photo of the signed page. It becomes a one-page PDF. On the desktop, preview it and choose **Send to employee**. For a certificate with several pages, or an existing PDF, use **Choose PDF**.

Use the HTTPS address for office use. For local XAMPP testing, connect both devices to the same trusted Wi-Fi. In a localhost-only `api/config.php`, set `COE_SCAN_LAN_ORIGIN` to the computer's current Wi-Fi IPv4 address and Apache port (for example `http://192.168.1.10:8080`). To allow just the phone upload page on that subnet, use `if (empty($localRequest) && (!function_exists('coe_scan_lan_request') || !coe_scan_lan_request(COE_SCAN_LAN_ORIGIN)))` for the existing localhost-only config guard. Use test documents and credentials over HTTP.

### 2. Special Order (SO)

The flow follows the office's four steps:

1. **Request.** The employee fills in the **Request for Special Order for Authority to Travel**, laid out like the paper form: date of file, name/s of person/s (**Add another person** for each one travelling), purpose, date and place of travel, requested by, and the approving officer. **Request form** prints it like the paper. The request and the SO name up to 3 persons; with 4 or more they read "All concerned PSA Misamis Oriental officials and personnel". Until the SO is prepared, the employee can change their request with **Edit request** instead of filing a new one.
2. **Generate SO/RTA.** The secretary opens the request (**Prepare SO**) and completes the three-page document on screen: the Special Order, the Request for Travel Authority and the list of official participants. The SO number and reference number are given automatically and run in order per year (2026-0001 → 26PSO43-TO-0001; numbering restarts at 2027-0001). Required parts are checked before saving: with **With official vehicle**, the plate number and driver/s; with **Others**, what the expense is. **Without official vehicle** clears the plate and driver. The SO stays editable until it's signed, and it shows who prepared it.
3. **Signed and emailed.** The SO is printed for the Chief Statistical Specialist (CSS) to sign. The secretary uploads the scanned signed copy with **Send signed copy**. It is stored and emailed to everyone on the SO.
4. **On the calendar.** Once signed, the activity and names go on the work calendar. Only a signed SO counts: on the calendar, in the DTR's automatic attendance, in the attendance register and in "out on official business" on the Overview.

Every change is recorded in the **System log**.

### 3. Leave management

* **Employment types:** Regular, Job Order, Contract of Service Worker and Co-Term.
* **Leave types:** Annual, Personal, Sick, Parental and Unpaid leave. Allowances per year are set in **Settings**.
* Employees file their own leave (**Request leave**): full or half day, a reason, and an optional supporting document (PDF/JPG/PNG, up to 5 MB). **Check days & balance** recounts working days and the remaining balance.
* Weekends, national holidays and no-work days aren't charged to leave. If HR adds, changes or removes a no-work day, requests covering it are counted again.
* HR approves or declines in **Time off**, which checks the balance and overlapping requests. Approved leave updates the balance and shows on the work calendar. Pending requests aren't deducted until approved.
* **Printable leave form.** Open a request and choose **Leave form** (HR) or **Print leave form** (the employee) for the Application for Leave, CS Form No. 6 (Revised 2020), on one A4 page. The request's details, the credits, the HR Head's and the CSS's names, and HR's decision are filled in. Annual leave is ticked as Vacation Leave and Personal leave as Special Privilege Leave. Boxes and lines can be changed before printing, for that printout only. When filing, the place (within the Philippines or abroad) or the illness (in hospital or out patient) can be added for the form.
* **Leave balances.** **Time off → Leave balances** lists every active employee's days left per leave type for a year, and marks who is running low (a fifth of the allowance or less) or has used everything up. Filter by name, employment type and year; click a row for that person's balances and requests; **Export CSV** downloads the list.
* **Leave is HR-only.** Supervisors don't see their team's leave, so nobody learns of a colleague's time off before HR does.

### 4. Employee database (PDS)

* **Employees:** search and filter, add, edit, offboard, delete. Import from CSV (with a downloadable template) and export to Excel.
* Each employee has a profile with their information, employment details, leave balance and history, attendance, documents and their sign-in access.
* Employees edit their own details in **My profile** (name, work and personal email, phone, home address and emergency contact) and in their **Personal Data Sheet**. Personal and emergency details are visible only to the employee and HR.
* **HR confirms employees' edits.** An employee's edit is sent to HR and isn't saved yet. HR sees every field before and after, asks the employee in person whether they made the change and whether it's correct, then confirms it or declines it with a reason. The employee can withdraw it while it waits.
* **Employees proofread HR's edits.** When HR changes an employee's details, the change is saved and the employee is notified, with a before-and-after preview. They mark it as reviewed or report a mistake.
* **Changes to details**, the card below the PDS and below HR's PDS list, shows these edits; click a row to open one.
* HR shares documents with one employee from their profile, or with everyone under **Settings → Company documents**, and sees who has acknowledged them.

### 5. Attendance and the Daily Time Record (DTR)

Time in and out comes from the office biometric device:

1. On each employee's record, set **Biometric ID** to their user number on the device.
2. Export the attendance log from the device or its software (the `attlog` .dat/.txt file, or a CSV/text export). Each line needs the user number and the date and time of the punch. `YYYY-MM-DD HH:MM[:SS]` and `MM/DD/YYYY h:mm AM/PM` are both read.
3. **Attendance → Import biometrics** and upload the file. Punches already imported are skipped, so overlapping exports are safe. Unknown user numbers are listed so HR can add them to the right employee and import again.

The **DTR** (`/dtr`) uses **CS Form No. 48**: Morning IN/OUT, Afternoon IN/OUT, Overtime IN/OUT and the daily total, for days 1–15, 16–end, or the whole month, with the certification line and signatures. Days on a signed SO or a Travel Order show the order number instead of times, leave days show the leave type, and holidays and no-work days show their name. Punches are placed in order: the first morning punch is Morning IN, the lunch punches are Morning OUT and Afternoon IN, the next is Afternoon OUT, and any later ones are Overtime. Scans within 2 minutes count once. An in/out-only day has the lunch hour deducted.

Undertime (CS Form 48) counts only time inside office hours (from **Settings**, 8:00–12:00 and 1:00–5:00): arriving early doesn't make up for arriving late, leaving early or a missing half day. A half day on approved leave or without work isn't undertime; only the other half is required.

* **Early time-outs show in red.** Timing out during duty hours (before 12:00 noon, or before the end of office hours in the afternoon) is red on the DTR, in the **Attendance** register and in **My attendance**, with how early it was. The printed DTR stays black. Weekends, holidays, no-work days, approved leave and days on an order don't count.
* **No-work days.** For a sudden break or an office event without duty, such as a Christmas party, HR adds an event on the **Work calendar** and sets **Work on this day** to no work for the whole day, the morning or the afternoon. Past dates work too. Nobody is counted absent, late or undertime for the time off, and times people did record are kept. With half a day off, only the other half is required. National holidays work the same way as whole days.
* **The DTR stays editable.** Authorized HR users edit a day's four times (with a reason) from the DTR or from the **Attendance** daily register, and can remove the edit to bring back the recorded times. HR can't edit their own attendance. The employee is notified when HR changes their attendance.
* **Recent time changes**, the card below the register, lists the days HR edited in the last 60 days. Click a row to see every version of that day: the times before and after, who changed them, when and why.
* **Attendance corrections.** From **My attendance**, an employee asks to correct any of the four times (morning in/out, afternoon in/out) and explains what happened, with an optional supporting file. It opens a request in **Contact HR**, where HR can ask questions and approves or declines it. Approving changes only the times asked for, so the morning and the afternoon can be corrected separately.
* **Calendar view.** **Attendance → Calendar view** shows a month at a glance for everyone or one employee (present, late, left early, incomplete, absent, on leave, on an order, holidays, no-work days), in the work calendar's colours. Employees have the same for themselves.
* Employees print their own DTR from **My attendance**. HR prints one from an employee's profile, or everyone's with **Attendance → Print DTRs**. Two DTRs fit on one A4 page, with a cut line between them.
* Web clock-ins also count as punches. During approved leave they're blocked, except for the half that is worked on half-day leave. **Attendance** shows each day's status (office, remote, away, on SO/TO, on leave) with CSV import and export.

## More in the system

| Page | What it does |
| --- | --- |
| Overview | KPIs, weekly attendance chart, calendar with events, pending requests and who is out on official business today. Employees get their own: leave balances, today's attendance and clock in/out, schedule and company updates. |
| Work calendar | Signed SOs, approved Travel Orders and leave, released COEs, company events and Philippine holidays, by month. HR can mark an event as a no-work day, which attendance and the DTR follow. |
| Contact HR / HR requests | Employees send HR a request (topic, subject, message, attachment) and follow the replies. Attendance corrections arrive here too, and HR decides them inside the request. In **HR requests**, one HR member accepts a request; from then on only they can open and work on it, and they can pass it on to another HR member with a reason. The HR Head, Office Head and Super Admin can reassign any request or take it over. The employee always just sees "HR", and internal notes stay hidden from them. |
| Mail | Internal mail between HR and employees with subjects, attachments, replies and an optional email alert. |
| Chat | Instant messenger: one-to-one and group chats, pictures and files, emoji, GIFs, reactions, replies, edit/delete, "typing…" and "Seen". Chat stays inside the system; formal messages go through Mail. |
| Recruitment | Roles, candidate pipeline (Applied → Hired), convert a hire into an employee. |
| Reports | Headcount, turnover, attendance rate, leave by type and other summaries by employment type. |
| Supervisor workspace | For anyone someone reports to: their team's attendance today, and the team's Special/Travel Order requests to approve or decline. Teammates also see who is out (on leave, on an SO or TO) without the details. |
| System log | Every change: who made it, with which role, to whom and when. Filter by area, employee, result and dates; download as CSV. Entries can't be edited or deleted. Message contents are never logged. |
| Notifications | The bell lists what needs attention (requests to decide, decisions on your requests, HR replies, changes to personal details, attendance changes, new calendar events) and updates by itself. Opening one marks it read; **Mark all as read** clears them; the number counts only unread ones. Someone with a role sees the notifications of both workspaces in either one. The grid menu (Mail, Chat, HR requests / Contact HR) shows live counts, each in its own colour, as does the sidebar. |
| Settings | Company details, office hours, leave allowances, company updates and documents, profile photo, password and theme (light/dark). |
| Help & resources | How-tos for each workspace. Employees reach HR from **Contact HR**. |

## Roles and access

Everyone signs in with their own account. Someone who holds a role switches between **HR** (the HR screens, limited to their role) and **Personal** (their own records, like any employee).

| Role | Who | What they can do |
| --- | --- | --- |
| Super Admin | The system's default `admin` account (belongs to no employee) | Everything, including every role below. A fail-safe: it stays out of the lists, role histories and System log that others see. |
| Office Head | Whoever holds the **Chief Statistical Specialist** position (one person) | Full HR access. Gives or removes every role below, including HR Head, and approves HR Head transfers. Hands the role to a successor with **Hand over Office Head**. |
| HR Head | One employee at a time | Full HR access. Gives or removes the Admin, Secretary and Temporary roles. Hands the role over with **Transfer** (approved by the Office Head). |
| Admin / HR | HR staff | Full HR access: employees, attendance, time off, COE, Special Orders, reports and settings. Can't change roles. |
| Secretary | e.g. the office secretary | Prepares COEs and Special Orders: generate, print, upload the signed copy and send. No approvals. |
| Temporary | e.g. OJT trainees in HR | Same as Secretary, until an end date; switches off by itself. |
| Employee | Everyone else | Only their own records (edits to their details wait for HR's confirmation): overview, time off, COE, Special Orders, attendance and DTR, profile, Contact HR, Mail and Chat. |

Nobody can approve, decide or issue their own requests, except the **Office Head**: with nobody above them in the office, they decide their own leave, Special and Travel Orders, attendance corrections and COEs (and are notified of them), and edit their own employee record (their CSS position still changes only with **Hand over Office Head**). Nobody can change their own role, attendance or employment status, and nobody else in HR can edit their own employee record. The rules are enforced on the server (`authorize_action()` in `api/lib/dispatch.php`, `api/lib/roles.php` and `scope_state_to_employee()` in `api/lib/state.php`), not only hidden in the menus. Offboarding or deleting an employee stops their sign-in immediately.

Employee logins are created by HR in the **Add employee** / **Edit employee** form, under **Sign-in access**: a username and a temporary password, which the employee changes after signing in. Roles are given on the **Employees** page.

## Run it locally (XAMPP)

1. Put the project in `C:\xampp\htdocs\PSA-PEPS` and start **Apache** and **MySQL** in the XAMPP Control Panel. XAMPP 8.2.12 (64-bit) matches the tested setup. PHP 7.2 also works.
2. Open phpMyAdmin (`http://localhost/phpmyadmin/`) and create an empty database named `horizon_hrms`.
3. On localhost without an `api/config.php` file, the system uses MySQL user `root` with a blank password on port `3306`. If yours differ, or to set up email, copy `api/config.example.php` to `api/config.php` and fill it in.
4. Open `http://localhost/PSA-PEPS/` and click **Install**. This creates the tables (`api/lib/schema.sql`) and the default administrator account. Add employees in **Employees**, one by one or with **Import CSV**.

`horizon_hrms.sql` is a database dump for restoring an existing snapshot. For a fresh installation, start with an empty database and let the system create the tables. Each machine uses its own database credentials; keep passwords out of Git (`api/config.php` is git-ignored).

### `api/config.php` settings

| Setting | Purpose |
| --- | --- |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` | Database connection. |
| `APP_TIMEZONE` | `Asia/Manila`. |
| `SETUP_KEY` | Required on a public server: a secret phrase asked for at first setup, so nobody else can create the administrator account. Leave empty only on a private computer. |
| `GMAIL_SMTP_USER`, `GMAIL_SMTP_APP_PASSWORD` | Email sender through Gmail (takes precedence over Resend). Used for signed SOs and COEs, onboarding, Mail alerts and HR replies. |
| `RESEND_API_KEY`, `EMPLOYEE_MAIL_FROM`, `EMPLOYEE_SIGN_IN_URL` | Email sender through Resend, and the sign-in link in onboarding emails. |
| `GIPHY_API_KEY` | Optional GIF search in Chat. |
| `COE_SCAN_LAN_ORIGIN` | Optional, local testing of **Scan with phone** over Wi-Fi (see the COE module). |

Without an email sender, everything still works; the system says that email isn't set up when it would have sent one.

### Default administrator account

When the system has no accounts at all (a fresh install, or an empty database was imported), it creates the Super Admin:

* Username: `admin`
* Password: `admin123`

This password is temporary: you're asked to choose your own after signing in. Do this straight away, especially on the live site, since the default is public in this repository. The account is only created when there are no accounts, so it never replaces or resets an existing login.

## Hosting

The live site runs on InfinityFree and deploys from the `main` branch. InfinityFree blocks web addresses containing "chat", which is why Chat lives at `/messenger`. On a public server, set `SETUP_KEY` before the first visit.

## Structure

```
PSA-PEPS/
  index.php               server-rendered app: routes, form handling, redirects and notices
  .htaccess               clean page addresses (each page route is listed here)
  views/pages/            one PHP template per screen
  views/layouts/site.php  sidebar, header, notifications and sign-in markup
  views/partials/         shared forms, icons, the SO document and request form, the PDS form, the notification bell
  assets/css/             app.css (design tokens, light + dark), php.css, special-order.css
  assets/js/              small enhancements (SO editor, chat, dialogs, live search, phone scan)
  api/index.php           profile photos and a JSON API
  api/config.php          settings and database connection (git-ignored; copy from config.example.php)
  api/lib/                actions and rules (not web-accessible):
    actions.php, dispatch.php   form actions and who may run them
    roles.php                   system roles
    special-orders.php          Special Orders
    profile.php, coe-scan.php   My profile, COE release and phone scan
    dtr.php                     biometrics, DTR, HR edits, corrections and automatic attendance
    record-changes.php          changes to employees' details: HR's confirmation, previews to proofread
    philippine-holidays.php     national holidays by year
    hr-requests.php             Contact HR / HR requests
    messages.php, chat.php      Mail and Chat
    system-log.php              System log
    state.php, web.php          data for the pages, shared page helpers
    schema.sql                  database tables
  storage/                Mail and Chat attachments (git-ignored, never served directly)
```

To change a screen, edit its template in `views/pages/` and refresh the browser.

## Database

* Database `horizon_hrms`. Credentials are in `api/config.php`.
* Main tables: `users`, `employees`, `positions`, `settings`, `leave_requests`, `employee_requests` (COE, Special Order and Travel Order requests), `attendance`, `attendance_punches`, `attendance_corrections`, `dtr_edits` (the current edit of a day), `dtr_edit_log` (every version), `record_changes` (edits to employees' details), `events`, `announcements`, `employee_documents`, `document_acknowledgements`, `candidates`, `role_changes`, `role_transfer_requests`, `system_log`, `hr_requests` and `hr_request_messages`, `messages`, the `chat_*` tables, `coe_scans`, `so_branding` and `notification_reads`. Newer tables and columns are added automatically on first use.
* Back up with phpMyAdmin (**Export**).
