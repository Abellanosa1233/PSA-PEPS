# PSA HRMS (Human Resource Management System)

**Live system: <https://psa-hrms.ct.ws/>** (ask the HR administrator for a login).

A web-based HRMS for the **Philippine Statistics Authority – Provincial Statistical Office, Misamis Oriental**. It replaces the office's paper-based processes for Certificates of Employment, Special Orders, leave, the employee database (PDS) and attendance (biometrics and DTR).

Plain PHP (7.2 or newer, with PDO MySQL, mbstring and cURL) and MySQL/MariaDB. Pages are rendered on the server; JavaScript only adds enhancements. Philippine defaults: pesos (₱), Asia/Manila time, phone numbers saved as `+63 917 123 4567`, and the nationwide holidays (regular and special non-working days) on the calendar.

## Requirement status

Where the system stands against the client's requirements (the five modules and the user roles), as of December 2026.
**Done** means it's built and in use on the live site; **Partial** means part of it is; **Not yet** means it still needs to be built.

| Module | Requirement | Status | Notes |
| --- | --- | --- | --- |
| COE | Employee requests a COE through a form | Done | **Certificate of Employment** in their workspace: position, project, area of assignment, period, and any other activity covered (training, listing, enumeration…). They can cancel it until HR sends it. |
| COE | Review, then edit the certificate: name, designation, assigned location, project, trainings, date issued | Done | A **focal person** verifies the details first: every employee at salary grade 11 and above, with no role to assign. HR (or the Secretary) then edits and sends it. |
| COE | Generate, sign, then the Secretary scans or uploads the signed copy | Done | **Choose PDF** or **Scan with phone**; the employee gets it by email and in the system. |
| SO | Request form for Special Orders and Travel Orders | Done | Laid out like the paper form, with a printable copy. |
| SO | The employee fills in the SO (with the RTA and participants list) and the Secretary reviews it | Done | The three-page document is filled in on screen (SO, RTA, participants list). Required parts are checked before saving. |
| SO | Stays editable, and every revision is recorded | Done | Editable until signed; revision history and the System log. |
| SO | SO number and reference number; numbering restarts at No. 1 in 2027 | Done | Given automatically and in order per year (2026-0001 → 26PSO43-TO-0001). |
| SO | Up to 3 personnel named per SO | Done | With 4 or more, "All concerned PSA Misamis Oriental officials and personnel". |
| Leave | Employment types: Regular, Job Order, Contract of Service Worker, Co-Term | Done | Set on each employee's record; the Excel import takes it from the position when left blank. |
| Leave | Filing (by the employee) and approval; credits and balance; calendar of filed and approved leave | Done | Employees file on CS Form No. 6 in **Request leave**; HR approves or declines (with a reason) in **Time off**. Approved leave updates the balance and shows on the work calendar. |
| Leave | Leave credits as the office keeps them | Done | Vacation and sick leave are earned credits (1.25 days each a month, carried over); the other types have yearly allowances in **Settings**. Follows the office's leave monitoring workbook. |
| Leave | Credits by employment type: Wellness Leave by type, contract-based credits for COSW and JO | Not yet | Allowances are the same for everyone for now. |
| Leave | CTO (compensatory time-off) earned through overtime | Partial | COC batches (valid a year) are recorded by HR or imported from the workbook, and CTO is paid from them. They aren't computed from the DTR's overtime yet. |
| Leave | Printing leave forms | Done | CS Form No. 6 (Revised 2020) and the USE CDO form, filled in from the request. |
| Leave | Monitoring of leave balances | Done | **Time off → Leave balances**, grouped like the workbook, with Excel export and import of the whole workbook. |
| PDS | PDS profiles (CS Form 212), including COSW and JO employees | Done | Printable, laid out like the form. |
| PDS | Authorized users view and update; the admin adds employees; all records centralized | Done | Employees edit their own PDS too; HR confirms each edit before it's saved. Excel import and export (with dropdowns; people already on record are skipped). |
| Attendance | Biometric records brought in and converted to the DTR | Done | Import the device's attendance log. |
| Attendance | DTR generated and monitored per employee | Done | CS Form No. 48, printed two to a page with a cut line. |
| Attendance | DTR editable by authorized users | Done | From the DTR or the **Attendance** daily register; the employee is notified, and every version of an edited day is kept. |
| Attendance | Attendance monitoring with a calendar view | Done | **Calendar view**, for HR (everyone or one employee) and for each employee. |
| Attendance | Office breaks and holidays aren't counted as absences | Done | HR marks a **no-work day** (whole, morning or afternoon) on the Work calendar; national holidays are built in. |
| Attendance | Details to agree with the client | Partial | One general shift for everyone: 8:00–12:00 and 1:00–5:00, late from 8:01 and 1:01. To come: shifts per employment type. |
| Users | Employee, HR admin, Secretary, plus Office Head, HR Head, Temporary access and Developer | Done | See **Roles and access**. Focal persons aren't a role: everyone at salary grade 11 and above (see COE). |

## The five modules

### 1. Certificate of Employment (COE)

1. The employee requests a COE (**Certificate of Employment** in their workspace) with their position, name of project, area of assignment, the period to certify and any **other activity covered** (training, pre-test, listing, enumeration, data processing or other, with its own dates). MR. or MS., and his or her, follow the sex at birth in the PDS.
2. A **focal person** checks the details. Every employee at **salary grade 11 and above** is one (the salary grade follows the position, from the DBM's index, for every employment type; HR can correct it in **Employment & access** → **Employment & sign-in**); there's no role to assign. They see **Requests to verify** on their **Certificate of Employment** page, fix anything wrong and choose **Verify details**. Someone else verifies their own requests. Until then the request shows **To verify** and HR can preview the certificate but can't print, scan or send it.
3. HR reviews it in **Certificate of Employment** and edits the certificate itself: name, designation, assigned location, project, activity and date issued.
4. HR prints it for signature. **The Secretary sends the signed copy** from **COE requests** (a PDF, or **Scan with phone** below). It's kept in the employee's records and emailed to them. The other roles that prepare COEs (Office Head, Temporary, Developer, Super Admin) can stand in; the HR Head, Admin / HR and the employee can't (`signed_copy_refusal` in `api/lib/roles.php`).

**Wrong file sent?** The Office Head and the Secretary (and the Super Admin and Developers) can **Reopen** a sent COE or signed Special Order from the **Archive**, with a reason the employee sees. It goes back to **Open requests** as it was before the signed copy, an SO also comes off the calendar, and the correct copy can be sent. The replaced file is kept in the `signed_copy_reopens` table, out of view.

**Scan with phone.** Open a COE request and choose **Scan with phone**. The QR code expires after 20 minutes and works for one scan. On the phone, sign in with the same account as on the desktop and photograph each signed page. The scanner finds the paper, straightens it, lines it up by its text (level and the right way up, even when the paper's edges can't be seen) and cleans it (white paper, no shadows, blue ink kept). Use **Crop** if the outline is off, add more pages, then **Attach**. They become one PDF. On the desktop, preview it and send it. Special Orders work the same: **Send signed copy** → **Scan with phone**. Everything is done on the phone by `assets/js/document-scanner.js`, with no other website, and the PDF is made to fit the database's `max_allowed_packet`.

**On the local network.** The system can run on one computer with XAMPP, with phones and other computers on the same Wi-Fi using it. On that computer open `http://localhost/PSA-PEPS/`: **Open on a phone** on the sign-in page shows the address and a QR code, and **Scan with phone** uses the same address. It is looked up each time, so nothing needs changing on another network (`lan_origin` in `api/lib/coe-scan.php`). Windows Firewall must allow Apache, and some office and guest Wi-Fi keep devices from reaching each other. Pages travel as plain HTTP, so use a trusted Wi-Fi. If the wrong address is found, set `COE_SCAN_LAN_ORIGIN` in `api/config.php` (for example `http://192.168.1.10:8080`). To allow just the phone upload page on that subnet, use `if (empty($localRequest) && (!function_exists('coe_scan_lan_request') || !coe_scan_lan_request(COE_SCAN_LAN_ORIGIN)))` for the existing localhost-only config guard. Use test documents and credentials over HTTP.

### 2. Special Order (SO)

The employee prepares the SO, the Secretary reviews and prints it, and the CSS only signs the paper:

1. **Request.** The employee fills in the **Request for Special Order for Authority to Travel**, laid out like the paper form: date of file, name/s of person/s (**Add another person** for each one travelling), purpose, date and place of travel, requested by, and the approving officer. **Request form** prints it like the paper. The request and the SO name up to 3 persons; with 4 or more they read "All concerned PSA Misamis Oriental officials and personnel". **Next: fill in the SO** opens the SO itself.
2. **Fill in the SO.** The employee completes the three-page document on screen and chooses **Send to the Secretary**: the Special Order, the Request for Travel Authority and the list of official participants. The SO number and reference number are given automatically and run in order per year (2026-0001 → 26PSO43-TO-0001; numbering restarts at 2027-0001). Required parts are checked before saving: with **With official vehicle**, the plate number and driver/s; with **Others**, what the expense is. **Without official vehicle** clears the plate and driver. It shows who filled it in. HR and supervisors don't see the request until it's sent.
3. **Secretary's review.** The Secretary is notified, checks the SO, corrects it if needed (**Edit SO**), then chooses **Approve for printing**, or **Return to employee** with a note on what to fix. Until it's approved it prints as a DRAFT and everyone on it can still edit it; after that only the Secretary can, or they return it. If someone changed it after the Secretary opened it, it has to be checked again before it's approved.
4. **Signed and emailed.** The Secretary prints the SO for the Chief Statistical Specialist (CSS) to sign on paper; the CSS does nothing in the system. The Secretary (or a role that stands in, as for COEs) sends the signed copy with **Send signed copy**; the HR Head, Admin / HR and the employee can't. It is stored and emailed to everyone on the SO.
5. **On the calendar.** Once signed, the activity and names go on the work calendar. Only a signed SO counts: on the calendar, in the DTR's automatic attendance, in the attendance register and in "out on official business" on the Overview.

Every change is recorded in the **System log**.

### 3. Leave management

* **Employment types:** Regular, Job Order, Contract of Service Worker and Co-Term.
* **Leave types:** those of CS Form No. 6 (Revised 2020): vacation, mandatory/forced, sick, maternity, paternity, special privilege, solo parent, study, 10-day VAWC, rehabilitation, special leave benefits for women, special emergency (calamity) and adoption leave, plus wellness leave, compensatory day off (CDO), compensatory time off (CTO) and leave without pay.
* **Credits, as in the office's leave monitoring workbook:**
  * **Vacation and sick leave** are earned credits that carry over: an opening balance as of a date, plus 1.25 days each at every month end after it, less the approved leave taken since January 1 of that year (Earned / Used / Balance).
  * **Mandatory/forced leave** has its own 5 days a year and doesn't come out of vacation leave. CDO is 6 days a year. The other types have yearly allowances set in **Settings → Office**.
  * **CTO** is paid with COC hours: batches of overtime credits, each valid for a year. A CTO day uses 8 hours from the batch that runs out first; what a batch has left after its last day expires.
  * HR enters an employee's credits and records COC batches from that employee's leave dialog (not their own).
* **Request leave** is the Application for Leave itself: the employee ticks the type (6.A), the details (6.B) and commutation (6.D) and types on its lines, full or half day, with an optional supporting document (PDF/JPG/PNG, up to 5 MB). **Check days & balance** recounts working days and the remaining balance. CDO is filed on the USE Application/Request for Compensatory Day Off.
* Weekends, national holidays and no-work days aren't charged to leave. If HR adds, changes or removes a no-work day, requests covering it are counted again.
* HR approves or declines in **Time off**, which checks the balance and overlapping requests. Declining asks for a reason, which the employee sees and which prints under 7.B and 7.D. Cancelling also needs a reason, and the request is kept as **Cancelled**. Approved leave updates the balance and shows on the work calendar. Pending requests aren't deducted until approved. Every request records who filed it (the employee or HR on their behalf) and who decided it.
* **Printable leave form.** Open a request and choose **Leave form** (HR) or **Print leave form** (the employee) for CS Form No. 6 (Revised 2020), laid out like the office's template (ANNEX A, PSA Misamis Oriental, page 2 instructions). The request's details, the credits (7.A), the signatories from **Settings** (7.B recommender, the HR Head and the CSS) and HR's decision are filled in. The printout is read-only: it shows only what the system holds.
* **Time off page.** Summary tiles at the top (pending requests, out today, out this week, balances running low), then three tabs:
  * **Leave requests:** filter by status, name and type; review, approve or decline.
  * **Leave balances:** every active employee's balances for a year, grouped like the workbook: **Monetized** (vacation and sick leave: earned, used, pending, balance), **Non-monetized** (forced, special privilege, CDO, wellness), **One-time** (maternity, paternity, solo parent and the rest), **COC** (CTO hours: earned, used, expired, left) and **Other** (leave without pay). Marks who is running low (a fifth of the allowance or less) or has used everything up. Click a row for that person's balances and requests. When a balance is wrong, **Adjust** on that leave type sets the days they are allowed that year (instead of the office allowance; 0 if it doesn't apply to them) and adds days already used that aren't filed in the system; it's marked "Adjusted", logged, and carried into the Excel export.
  * **Team & policy:** who is out today, this week and coming up, and the leave policy by category.
* **The leave monitoring workbook (Excel).** On **Leave balances**, **Export Excel** downloads a copy of the office's own workbook ("MONITORING OF LEAVE (REGULAR AND COTERM)"), filled in from the system. It has the same sheets in the same order, with the same colours, tables, formulas and dropdowns: the consolidated leave per employee, the summaries of non-monetized, COC, monetized and one-time leave, a log sheet per leave type, and the dropdown lists. The look comes from `api/lib/leave-workbook-template/` (the office's styles and headings, with no names in it). Edit it in Excel (add leave on the log sheets, COC batches, credits) and bring it back with **Import Excel**, so HR can work in the system or in the workbook. The office's own workbook can be imported the same way.
  * Before anything is saved, the import shows a check: the file's version (its "As of" date) beside the system's, how many people were matched to employees (pick or skip the rest), and what importing will add or change. Leave already on record isn't added twice.
  * It warns, in amber and in a pop-up, when it's the same file again, when nothing in it is new, or when it's an older version than the system has. An older file is only imported with **Import this older version anyway**, since it would put credits saved since then back to the older balances.
  * The same import is in **Settings → Admin tools**.
* **Leave is HR-only.** Supervisors don't see their team's leave, so nobody learns of a colleague's time off before HR does.

### 4. Employee database (PDS)

* **The PDS list is the employee list:** search and filter, add, offboard, delete. Each employee's PDS has a second tab, **Employment & access**: roles, employment status, DTR, documents, emergency contact, leave balance and history, and **Employment & sign-in** (type, position, start date, biometric ID, sign-in email, username and password). Name, phone and address are edited in the PDS. Every employee belongs to PSO Misamis Oriental, so there is no location or branch to pick.
* **Excel import and export.** **Export Excel** downloads the employee list, and **Import Excel** reads it back (or the blank template). Position and employment type are dropdowns, and the export adds empty rows for new people. Only first name, last name and position are required: email and start date can be added later, and a blank employment type is taken from the position. Importing adds only people not yet on record (same ID, email, or first and last name are skipped), so an export can be edited and imported again without duplicates. A row that can't be read is named. Salary isn't kept here (accounting keeps it).
* Employees edit their own details in **My profile** (name, work and personal email, phone, home address and emergency contact) and in their **Personal Data Sheet**. Personal and emergency details are visible only to the employee and HR.
* **HR confirms employees' edits.** An employee's edit is sent to HR and isn't saved yet. HR sees every field before and after, asks the employee in person whether they made the change and whether it's correct, then confirms it or declines it with a reason. The employee can withdraw it while it waits.
* **Employees proofread HR's edits.** When HR changes an employee's details, the change is saved and the employee is notified, with a before-and-after preview. They mark it as reviewed or report a mistake.
* **Changes to details**, the card below a PDS and the **Changes** tab of HR's PDS list, shows these edits; click a row to open one.
* HR shares documents with one employee from their PDS (**Employment & access**), or with everyone under **Settings → Admin tools → Office documents**, and sees who has acknowledged them.

### 5. Attendance and the Daily Time Record (DTR)

Time in and out comes from the office biometric device:

1. On each employee's record, set **Biometric ID** to their user number on the device.
2. Export the attendance log from the device or its software (the `attlog` .dat/.txt file, or a CSV/text export). Each line needs the user number and the date and time of the punch. `YYYY-MM-DD HH:MM[:SS]` and `MM/DD/YYYY h:mm AM/PM` are both read.
3. **Attendance → Import biometrics** and upload the file. Punches already imported are skipped, so overlapping exports are safe. Unknown user numbers are listed so HR can add them to the right employee and import again.

The **DTR** (`/dtr`) uses **CS Form No. 48**: Morning IN/OUT, Afternoon IN/OUT, Overtime IN/OUT and the daily total, for days 1–15, 16–end, or the whole month, with the certification line and signatures. Days on a signed SO or a Travel Order show the order number instead of times, leave days show the leave type, and holidays and no-work days show their name. Punches are placed in order: the first morning punch is Morning IN, the lunch punches are Morning OUT and Afternoon IN, the next is Afternoon OUT, and any later ones are Overtime. Scans within 2 minutes count once. An in/out-only day has the lunch hour deducted.

Office hours are one general shift: 8:00–12:00 and 1:00–5:00, with lunch from 12:00 to 1:00 (shown in **Settings**, on the printed DTR and on each employee's Today's attendance). Undertime (CS Form 48) counts only time inside office hours: arriving early doesn't make up for arriving late, leaving early or a missing half day. A half day on approved leave or without work isn't undertime; only the other half is required.

* **Late arrivals show in red.** Arriving at 8:01 or later, or returning from lunch at 1:01 or later, is red on the DTR (on screen; the printed form stays black), in the **Attendance** register and on the employee's Today's attendance. Days off, no-work halves and leave don't count.
* **Early time-outs show in red.** Timing out during duty hours (before 12:00 noon, or before the end of office hours in the afternoon) is red on the DTR, in the **Attendance** register and in **My attendance**, with how early it was. The printed DTR stays black. Weekends, holidays, no-work days, approved leave and days on an order don't count.
* **No-work days.** For a sudden break or an office event without duty, such as a Christmas party, HR adds an event on the **Work calendar** and sets **Work on this day** to no work for the whole day, the morning or the afternoon. Past dates work too. Nobody is counted absent, late or undertime for the time off, and times people did record are kept. With half a day off, only the other half is required. National holidays work the same way as whole days.
* **The DTR stays editable.** Authorized HR users edit a day's four times (with a reason) from the DTR or from the **Attendance** daily register, and can remove the edit to bring back the recorded times. HR can't edit their own attendance. The employee is notified when HR changes their attendance.
* **Recent time changes**, the card below the register, lists the days HR edited in the last 60 days. Click a row to see every version of that day: the times before and after, who changed them, when and why.
* **Attendance corrections.** From **My attendance**, an employee asks to correct any of the four times (morning in/out, afternoon in/out) and explains what happened, with an optional supporting file. It opens a request in **Contact HR**, where HR can ask questions and approves or declines it. Approving changes only the times asked for, so the morning and the afternoon can be corrected separately.
* **Calendar view.** **Attendance → Calendar view** shows a month at a glance for everyone or one employee (present, late, left early, incomplete, absent, on leave, on an order, holidays, no-work days), in the work calendar's colours. Employees have the same for themselves.
* Employees print their own DTR from **My attendance**. HR prints one from an employee's PDS (**Employment & access**), or everyone's with **Attendance → Print DTRs**. Two DTRs fit on one A4 page, with a cut line between them.
* Web clock-ins also count as punches. The afternoon clock-in opens 2 minutes after the lunch clock-out (or at 12:01 PM with no morning punch), so nobody has to wait for 1:00. During approved leave clock-ins are blocked, except for the half that is worked on half-day leave. **Attendance** shows each day's status (office, remote, away, on SO/TO, on leave), with CSV import.
* **Who is in today.** Today's **Attendance** page starts with a table of everyone's status right now (present, timed out, remote, on an order, on leave, absent), present people first, with a name search and a status filter. It refreshes every minute. Lunch counts as timed out, and absent means no time-in so far. It is only as current as the times in the system: scanner times appear once the device log is imported. An earlier day, chosen by date or from the calendar, shows who was present, absent, on leave or on an order that day, with their times.
* **Attendance Excel export.** **Export Excel** gives two sheets for the date that is open: **Monthly** (everyone, one column per day with a mark such as P, L or A, and totals) and **Weekly** (Sunday to Saturday, with each day's four times). Both follow the DTR, so corrections and HR edits show.

## More in the system

| Page | What it does |
| --- | --- |
| Overview | KPIs, weekly attendance chart, calendar with events, pending requests and who is out on official business today. Employees get their own: leave balances, today's attendance and clock in/out, schedule and announcements. |
| Work calendar | Signed SOs, approved Travel Orders and leave, released COEs, company events and Philippine holidays, by month. HR can mark an event as a no-work day, which attendance and the DTR follow, or mark an event as done: it stays, crossed out, here and in today's schedule. |
| Contact HR / HR requests | Employees send HR a request (topic, subject, message, attachment) and follow the replies. Attendance corrections arrive here too, and HR decides them inside the request. In **HR requests**, one HR member accepts a request; from then on only they can open and work on it, and they can pass it on to another HR member with a reason. The HR Head, Office Head and Super Admin can reassign any request or take it over. The employee always just sees "HR", and internal notes stay hidden from them. |
| Email notifications | Emails the employee a confirmation when they submit a request, and again when their leave, SO, travel order, COE or attendance correction is approved, declined or returned, and whoever acts next when a request comes in. **Off until HR turns it on** in **Settings › Email notifications**, which also has a test email, a testing address that receives everything instead of the real people, and the latest emails with whether they were sent. Each person can turn off their own in **My profile › Account & privacy**. Needs a sender in `api/config.php` on that server. |
| Mail | Internal mail between HR and employees with subjects, attachments, replies and an optional email alert. |
| Chat | Instant messenger: one-to-one and group chats, pictures and files, emoji, GIFs, reactions, replies, edit/delete, "typing…" and "Seen". Chat stays inside the system; formal messages go through Mail. |
| Recruitment | Being planned with HR: for now the page only describes what it will cover (openings, applications, screening and selection, hiring). |
| Reports | Headcount (with each employment type's share), turnover, attendance rate, leave by type and other summaries by employment type. |
| Supervisor workspace | For anyone someone reports to: their team's attendance today, and the team's Special/Travel Order requests to approve or decline. Teammates also see who is out (on leave, on an SO or TO) without the details. |
| System log | Every change: who made it, with which role, to whom and when. Filter by area, employee, result and dates; download as CSV. Entries can't be edited or deleted. Message contents are never logged. Open to everyone with full HR access (Office Head, HR Head, Admin / HR). |
| Notifications | The bell lists what needs attention (requests to decide, decisions on your requests, HR replies, changes to personal details, attendance changes, new calendar events) and updates by itself within a few seconds. Opening one marks it read; **Mark all as read** clears them; the number counts only unread ones. Someone with a role sees the notifications of both workspaces in either one. The grid menu (Mail, Chat, HR requests / Contact HR) shows live counts, each in its own colour, as does the sidebar. |
| Settings | Tabs by role. **Office:** agency and office name, office hours, leave allowances (everyday leave first, special leaves apart) and the leave form signatories. **Roles & access.** **Admin tools:** Special Orders (vehicles, SO numbering), the employee positions list, announcements, office documents and the leave workbook import. Profile photo and password are on **My profile** (the Super Admin account, which has no employee record, has them in Settings: **Profile** and **Account & security**); theme (light/dark) is in the header. |
| Profile photo | **My profile** → **Change profile photo** (**Change photo** in Settings › Profile for the Super Admin account) shows a round preview: drag to move the photo, zoom with the slider (or the mouse wheel), and **Reset** to fill the circle again. Zooming out fits the whole picture, for logos. What's inside the circle is saved, as a 512 × 512 image. Someone who already has a photo can re-frame it without choosing the file again. |
| Help & resources | Short step-by-step guides for every page, for people new to the system. The **Help** button at the top right of each page opens that page's steps (a blue dot until it has been opened); **Help & resources** lists them all. Steps follow the workspace and role, so nobody is told about buttons they don't have. Employees reach HR from **Contact HR**. |

## Roles and access

Everyone signs in with their own account. Someone who holds a role switches between **HR** (the HR screens, limited to their role) and **Personal** (their own records, like any employee).

| Role | Who | What they can do |
| --- | --- | --- |
| Super Admin | The system's default `admin` account (belongs to no employee) | Everything, including every role below. A fail-safe: it stays out of the lists, role histories and System log that others see. |
| Developer | Employees the Super Admin chooses (the system's developers) | The same access as the Super Admin, including every role change. Only the Super Admin gives or removes it; the Office Head and HR Head can't. They still can't decide their own requests or change their own role. |
| Office Head | Whoever holds the **Chief Statistical Specialist** position (one person) | Full HR access. Gives or removes every role below, including HR Head, and approves HR Head transfers. Hands the role to someone who already has the Admin / HR or HR Head role with **Hand over Office Head**, or gives it up with **Step down as Office Head** (moving to another position, or leaving the office when they resign or retire). The seat then stays empty, and Settings › Roles & access says so. Only the Office Head does either; while the seat is empty, the Super Admin or a Developer appoints the next one. |
| HR Head | One employee at a time | Full HR access. Views Special Orders and COEs but can't edit them, like Admin / HR. Gives or removes the Admin, Secretary and Temporary roles. Hands the role over with **Transfer** (approved by the Office Head). |
| Admin / HR | HR staff | Full HR access: employees, attendance, time off, COE, Special Orders, reports, settings and the System log. Views Special Orders and COEs but can't edit them (`DOCUMENT_VIEW_ONLY_ROLES` in `api/lib/roles.php`, to be confirmed with HR); verifying and declining stay allowed; the Secretary sends the signed copy. Can't change roles. |
| Secretary | e.g. the office secretary | Reviews the Special Orders employees fill in and prepares COEs: print, scan and send the signed copy, and reopen a sent one. No approvals of leave or requests. |
| Temporary | e.g. OJT trainees in HR | Same as Secretary, except reopening a sent COE or Special Order, until an end date; switches off by itself. |
| Employee | Everyone else | Only their own records (edits to their details wait for HR's confirmation): overview, time off, COE, Special Orders, attendance and DTR, profile, Contact HR, Mail and Chat. |

**Settings › Employees by position** lists everyone under their position, from the highest to the lowest, with their employment type and salary grade.

**Settings › Roles & access** lists everyone, from the highest position to the lowest, with their role and status (Active, or Inactive for people who left the office), with a search and filters that update the list as you type (a search also finds inactive people). **Manage** opens the same System access controls as the PDS, and **Set as inactive** (with a reason and last working day) for people whose contract ended or who left: they can no longer sign in and lose any HR role, but their records are kept. The Office Head, the HR Head and Developers must give up their role first. **Reactivate** brings them back, without a role. At the top, **Your role** shows your own role with **Step down**: the HR Head can keep Admin / HR or go back to employee access (leaving the HR Head seat empty), Admins, Secretaries and Temporary access go back to employee access, and the Office Head moves to another position or leaves the office.

Nobody can approve, decide or issue their own requests, except the **Office Head**: with nobody above them in the office, they decide their own leave, Special and Travel Orders, attendance corrections and COEs (and are notified of them), and edit their own employee record (their CSS position still changes only with **Hand over Office Head**). Nobody can change their own role, attendance or employment status, and nobody else in HR can edit their own employee record. The rules are enforced on the server (`authorize_action()` in `api/lib/dispatch.php`, `api/lib/roles.php` and `scope_state_to_employee()` in `api/lib/state.php`), not only hidden in the menus. Offboarding or deleting an employee stops their sign-in immediately.

Employee logins are created by HR in the **Add employee** / **Edit employee** form, under **Sign-in access**: a username and a temporary password, which the employee changes after signing in. Under **My profile › Account** people change their own username and password (both ask for the current password), and send a new work email to HR to confirm. Roles are given on each employee's PDS, under **Employment & access**.

## Run it locally (XAMPP)

1. Put the project in `C:\xampp\htdocs\PSA-PEPS` and start **Apache** and **MySQL** in the XAMPP Control Panel. XAMPP 8.2.12 (64-bit) matches the tested setup. PHP 7.2 also works.
2. Open phpMyAdmin (`http://localhost/phpmyadmin/`) and create an empty database named `horizon_hrms`.
3. On localhost without an `api/config.php` file, the system uses MySQL user `root` with a blank password on port `3306`. If yours differ, or to set up email, copy `api/config.example.php` to `api/config.php` and fill it in.
4. Open `http://localhost/PSA-PEPS/` and click **Install**. This creates the tables (`api/lib/schema.sql`) and the default administrator account. Add employees in **Personal Data Sheet**, one by one or with **Import Excel**.

`horizon_hrms.sql` is a database dump for restoring an existing snapshot. For a fresh installation, start with an empty database and let the system create the tables. Each machine uses its own database credentials; keep passwords out of Git (`api/config.php` is git-ignored).

### `api/config.php` settings

| Setting | Purpose |
| --- | --- |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` | Database connection. |
| `APP_TIMEZONE` | `Asia/Manila`. |
| `SETUP_KEY` | Required on a public server: a secret phrase asked for at first setup, so nobody else can create the administrator account. Leave empty only on a private computer. |
| `GMAIL_SMTP_USER`, `GMAIL_SMTP_APP_PASSWORD` | Email sender through Gmail (takes precedence over Resend). Used for signed SOs and COEs, onboarding, Mail alerts, HR replies and email notifications. |
| `RESEND_API_KEY`, `EMPLOYEE_MAIL_FROM`, `EMPLOYEE_SIGN_IN_URL` | Email sender through Resend, and the sign-in link in onboarding emails. |
| `GIPHY_API_KEY` | Optional GIF search in Chat. |
| `COE_SCAN_LAN_ORIGIN` | Optional: the computer's network address for phones, when the one found by itself is wrong (see the COE module). |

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
  views/partials/         shared forms, icons, the SO document and request form, the PDS form, the notification bell,
                          system access and roles, page-guide.php (the Help steps for every page)
  assets/css/             app.css (design tokens, light + dark), php.css, special-order.css
  assets/js/              small enhancements (SO editor, chat, dialogs, phone scan, page guides, live-search.js for
                          every search box: how to add one is explained at its top,
                          profile photo framing)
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
    leave-credits.php           earned VL/SL credits, COC batches and CTO
    leave-import.php            leave monitoring workbook import: matching, version check, warnings
    leave-workbook.php          leave monitoring workbook export (a copy of the office's workbook)
    leave-workbook-template/    that workbook's styles, theme and headings, with no data
    employee-template.php       employee Excel template and export (with dropdowns)
    employee-workbook.php, attendance-workbook.php   Excel exports
    request-actors.php          who filed and decided each request
    state.php, web.php          data for the pages, shared page helpers
    schema.sql                  database tables
  storage/                Mail and Chat attachments (git-ignored, never served directly)
```

To change a screen, edit its template in `views/pages/` and refresh the browser.

## Database

* Database `horizon_hrms`. Credentials are in `api/config.php`.
* Main tables: `users`, `employees`, `positions`, `settings`, `leave_requests`, `employee_requests` (COE, Special Order and Travel Order requests), `attendance`, `attendance_punches`, `attendance_corrections`, `dtr_edits` (the current edit of a day), `dtr_edit_log` (every version), `leave_credits` and `coc_batches` (leave credits and COC), `record_changes` (edits to employees' details), `events`, `announcements`, `employee_documents`, `document_acknowledgements`, `candidates`, `role_changes`, `role_transfer_requests`, `system_log`, `hr_requests` and `hr_request_messages`, `messages`, the `chat_*` tables, `coe_scans`, `so_branding` and `notification_reads`. Newer tables and columns are added automatically on first use.
* Back up with phpMyAdmin (**Export**).
