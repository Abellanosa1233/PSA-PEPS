<?php
declare(strict_types=1);

/* "How this page works": short, plain-language steps for each page, for people new to the system.
   The Help button in the header opens the current page's guide; Help & resources lists them all.
   Each page has steps for the HR workspace ('hr') and for an employee's own workspace ('self').
   A step marked 'full' is hidden from the Secretary and Temporary roles, who only prepare documents;
   'roles' shows only to those who manage roles, 'no-roles' only to those who don't. */

function page_guides(): array
{
    return [
        'overview' => ['title' => 'Overview', 'hr' => [
            ['What needs you today', 'The tiles at the top count what is waiting: leave to decide, requests, who is out. Click one to go straight to it.'],
            ['Pending requests', 'The list shows requests waiting for HR. Click a row to open it and decide.', 'full'],
            ['Who is out', '“Out on official business” lists people on a signed Special Order or Travel Order today.'],
            ['Calendar', 'Events, holidays and approved leave for the month. To add an event, go to <strong>Work calendar</strong>.'],
        ], 'self' => [
            ['Clock in and out', 'Use <strong>Clock in</strong> when you start and <strong>Clock out</strong> when you leave, in the morning and again after lunch. Arriving after 8:00 or 1:00 shows in red as late.'],
            ['Your leave balances', 'How many vacation, sick and other leave days you have left. Choose <strong>Request leave</strong> to ask for time off.'],
            ['Announcements and schedule', 'News from HR and what is coming up this week.'],
        ]],
        'pds' => ['title' => 'Personal Data Sheet', 'hr' => [
            ['Find someone', 'Type a name in the search box, or use the filters: the list updates as you type. Click anyone’s row to open their Personal Data Sheet.'],
            ['Add an employee', 'Choose <strong>Add employee</strong> and fill in their name and position. Email and start date can be added later.', 'full'],
            ['Give someone a login', 'Open them → <strong>Employment &amp; access</strong> → <strong>Employment &amp; sign-in</strong>, and set their username and sign-in email. Their role is chosen in <strong>Settings › Roles &amp; access</strong>.', 'full'],
            ['Salary grade', 'Set it in <strong>Employment &amp; access</strong> → <strong>Employment &amp; sign-in</strong>. Everyone at SG ' . COE_FOCAL_MIN_GRADE . ' and above is a COE focal person and verifies COE requests.', 'full'],
            ['When someone leaves', 'Open them → <strong>Employment &amp; access</strong> and offboard them with their last day. They can no longer sign in; their records stay.', 'full'],
            ['Many people at once', '<strong>Export Excel</strong> downloads the list; fill in new rows and bring it back with <strong>Import Excel</strong>. People already on record are skipped.', 'full'],
            ['Changes employees sent', 'Edits an employee makes to their own details wait for you in the <strong>Changes</strong> tab. Check with them in person, then confirm or decline.', 'full'],
        ], 'self' => [
            ['Your Personal Data Sheet', 'Your details as HR has them. Fill in or correct anything that is missing.'],
            ['Changes go to HR first', 'When you change something, HR checks it with you before it is saved. You can withdraw it while it waits.'],
            ['When HR changes your details', 'You get a notification with a before-and-after preview. Choose <strong>Mark as reviewed</strong>, or <strong>Report a mistake</strong> if something is wrong.'],
        ]],
        'record-change' => ['title' => 'Changes to details', 'hr' => [
            ['Check before confirming', 'Each field shows before and after. Ask the employee in person whether they made the change and whether it is correct.'],
            ['Confirm or decline', '<strong>Confirm</strong> saves it. <strong>Decline</strong> asks for a reason, which the employee sees.'],
        ], 'self' => [
            ['Waiting for HR', 'HR checks your change with you before saving it. You can withdraw it while it waits.'],
        ]],
        'attendance' => ['title' => 'Attendance', 'hr' => [
            ['Who is in today', 'The first table shows everyone’s status right now: present, timed out, on leave, on an order or absent. Choose a status or search a name. It follows the scanner’s log, so import the latest one for an up-to-date list. Open an earlier day, here or from <strong>Calendar view</strong>, to see who was present and absent then.'],
            ['Export to Excel', '<strong>Export Excel</strong> gives the month of the day you have open on sheet 1, and its week on sheet 2.'],
            ['Pick a day', 'Choose a date to see everyone’s times that day. Late arrivals and early time-outs show in red.'],
            ['Bring in the biometric log', 'Export the log from the biometric device, then choose <strong>Import biometrics</strong> and upload the file. Punches already imported are skipped, so importing twice is safe.', 'full'],
            ['Fix someone’s times', 'Edit a day’s times from the register, with a reason. The employee is notified, and the old times are kept under <strong>Recent time changes</strong>.', 'full'],
            ['See a whole month', '<strong>Calendar view</strong> shows the month for everyone or one person.'],
            ['Print', '<strong>Print DTRs</strong> prints everyone’s Daily Time Record, two per page.'],
            ['Correction requests', 'When an employee asks to correct their times, it arrives in <strong>HR requests</strong>, where you approve or decline it.', 'full'],
        ]],
        'my-attendance' => ['title' => 'My attendance', 'self' => [
            ['Clock in and out', 'Use <strong>Clock in</strong> and <strong>Clock out</strong> in the morning and again after lunch. Office hours are 8:00–12:00 and 1:00–5:00.'],
            ['What red means', 'Red times are late (after 8:00 or 1:00) or early time-outs (before 12:00 or 5:00).'],
            ['Wrong or missing time?', 'Choose <strong>Request correction</strong>, pick the times to fix and explain what happened. HR answers in <strong>Contact HR</strong>.'],
            ['Your month and DTR', '<strong>Calendar view</strong> shows your month at a glance. From there, <strong>My DTR</strong> opens your Daily Time Record to print.'],
        ]],
        'dtr' => ['title' => 'Daily Time Record', 'hr' => [
            ['Choose the period', 'Days 1–15, 16 to the end of the month, or the whole month.'],
            ['Fix a day', 'Edit a day’s times with a reason, or remove the edit to bring back the recorded times. You can’t edit your own.', 'full'],
            ['Print', 'Prints on CS Form No. 48, two per A4 page. Red marks show only on screen.'],
        ], 'self' => [
            ['Choose the period', 'Days 1–15, 16 to the end of the month, or the whole month, then print it.'],
            ['Something wrong?', 'Ask HR to correct it from <strong>My attendance</strong> → <strong>Request correction</strong>.'],
        ]],
        'attendance-calendar' => ['title' => 'Attendance calendar', 'hr' => [
            ['Read the colours', 'Present, late, left early, incomplete, absent, on leave, on an order, holidays and no-work days each have their own colour.'],
            ['One person or everyone', 'Pick an employee to see only their month.'],
        ], 'self' => [
            ['Read the colours', 'Each day’s colour shows whether you were present, late, left early, on leave or on an order.'],
        ]],
        'time-off' => ['title' => 'Time off', 'hr' => [
            ['Decide a request', '<strong>Leave requests</strong> tab: open a request to approve or decline it. Declining asks for a reason, which the employee sees.', 'full'],
            ['Someone’s balances', '<strong>Leave balances</strong> tab: click a person to see their balances and requests, set their credits or add COC hours.', 'full'],
            ['The leave workbook', '<strong>Export Excel</strong> downloads the office’s leave workbook. Edit it in Excel and bring it back with <strong>Import Excel</strong>; you see a check of what will change before anything is saved.', 'full'],
            ['Who is out', '<strong>Team &amp; policy</strong> tab: who is out today, this week and coming up.'],
            ['Print a leave form', 'Open a request and choose <strong>Leave form</strong> for CS Form No. 6.'],
        ]],
        'my-time-off' => ['title' => 'My time off', 'self' => [
            ['Ask for leave', 'Choose <strong>Request leave</strong>, tick the leave type and the dates, then send it. HR decides it.'],
            ['Your balances', 'How many days you have left of each leave type. Pending requests aren’t deducted until approved.'],
            ['Follow your requests', 'Each request shows whether it is pending, approved, declined or cancelled. Declined requests show HR’s reason.'],
            ['Print the form', 'Open a request and choose <strong>Print leave form</strong>.'],
        ]],
        'request-leave' => ['title' => 'Request leave', 'self' => [
            ['Fill in the form', 'It is the Application for Leave (CS Form No. 6): tick the type, the details (6.B), the dates, full or half day, and commutation (6.D). Anything you miss is listed when you submit.'],
            ['Check before sending', '6.C counts the working days by itself when you change the dates. <strong>Check days &amp; balance</strong> shows what you would have left. Weekends and holidays aren’t charged.'],
            ['Attach a document', 'For sick leave or other leave that needs proof, attach a PDF or photo (up to 5 MB).'],
        ]],
        'coe-requests' => ['title' => 'Certificate of Employment', 'hr' => [
            ['Wait for the focal person', 'A focal person (salary grade ' . COE_FOCAL_MIN_GRADE . ' and above) checks each request first. Until then it shows <strong>To verify</strong> and can’t be printed or sent. The salary grade comes from each employee’s position; correct it in their <strong>Employment &amp; access</strong> → <strong>Employment &amp; sign-in</strong>.'],
            ['Verify it yourself', 'You’re a focal person: open a request, check the details, then choose <strong>Verify details</strong>. Someone else verifies your own.', 'focal'],
            ['Open a request', 'Click a request to see the certificate. Correct the name, designation, project, activity or date issued if needed.', 'doc-edit'],
            ['Open a request', 'Click a request to see its details and the certificate. Your role can view it but not edit it: ask the Secretary for corrections.', 'doc-view'],
            ['Print and sign', 'Once it shows <strong>Verified</strong>, print it for signature.'],
            ['Send the signed copy', 'Attach the signed copy with <strong>Choose PDF</strong>, or <strong>Scan with phone</strong> (scan the QR code and take a photo), then <strong>Send to employee</strong>. They get it by email too.', 'doc-edit'],
            ['The Secretary sends it', 'Give the signed certificate to the Secretary, who scans and sends the signed copy. You can open it in the <strong>Archive</strong>.', 'doc-view'],
            ['Wrong file sent?', 'Open the request in the <strong>Archive</strong>, choose <strong>Reopen</strong> and say what was wrong. The employee is told, and the correct signed copy can be sent.', 'reopen'],
        ], 'self' => [
            ['Ask for a COE', 'Choose <strong>Request Certificate of Employment</strong> and fill in your position, project, assignment and the period to certify.'],
            ['When it is ready', 'HR prepares and signs it. You get an email, and can open the signed copy here.'],
        ]],
        'my-coe' => ['title' => 'Certificate of Employment', 'self' => [
            ['Ask for a COE', 'Choose <strong>Request Certificate of Employment</strong> and fill in your position, project, assignment and the period to certify.'],
            ['Checked first', 'A focal person (salary grade ' . COE_FOCAL_MIN_GRADE . ' and above) checks the details. Then it shows <strong>Verified</strong> and HR prints it for signature.'],
            ['When it is signed', 'The Secretary scans and sends the signed copy. You get it by email, and can open it here.'],
            ['Changed your mind?', 'Cancel a request before its signed copy is sent.'],
            ['Verify others’ requests', 'You’re a focal person: under <strong>Requests to verify</strong>, choose <strong>Check and verify</strong>, compare the details with the employee’s records, fix anything wrong, then <strong>Verify details</strong>.', 'focal'],
        ]],
        'special-orders' => ['title' => 'Special Orders', 'hr' => [
            ['Review the SO', 'Employees fill in their own SO. Under <strong>For review</strong>, open one, check it with <strong>Preview SO</strong> and correct small things with <strong>Edit SO</strong>. Then choose <strong>Approve for printing</strong>.', 'doc-edit'],
            ['Something wrong?', 'Choose <strong>Return to employee</strong> and say what to fix. They fix it and send it again.', 'doc-edit'],
            ['View the SO', 'Open a request to see its details, and <strong>Preview SO</strong> to see it on paper. Your role can view it but not edit it: the employee fills it in and the Secretary reviews it.', 'doc-view'],
            ['Vehicle and expenses', 'With an official vehicle, add the plate number and driver. Under <strong>Others</strong>, say what the expense is.', 'doc-edit'],
            ['Print, sign and send', 'Once approved, print it for the CSS to sign on paper. Then choose <strong>Send signed copy</strong>: upload a file, or use <strong>Scan with phone</strong> to photograph the pages. Everyone on the SO gets it by email.', 'doc-edit'],
            ['The Secretary sends it', 'Once the CSS has signed it, give it to the Secretary, who scans and sends the signed copy. Everyone on the SO gets it by email.', 'doc-view'],
            ['On the calendar', 'Once signed, it shows on the work calendar and counts for attendance.'],
            ['Wrong file sent?', 'Open the SO in the <strong>Archive</strong>, choose <strong>Reopen</strong> and say what was wrong. It comes off the calendar until the correct signed copy is sent.', 'reopen'],
        ], 'self' => [
            ['Ask for a Special Order', 'Choose <strong>Request Special Order</strong>. Add everyone travelling with <strong>Add another person</strong>, then the purpose, dates and place.'],
            ['Fill in the SO', 'Next, check the three pages, the participants and the vehicle and expense options, then choose <strong>Send to the Secretary</strong>.'],
            ['The Secretary reviews it', 'Until it’s approved for printing you can still change it with <strong>Edit request</strong> or <strong>Edit SO</strong>. If it’s returned, read the note, fix it and send it again.'],
            ['When it is signed', 'The Secretary scans and sends the signed copy. Everyone on the SO gets it by email, and the trip shows on the work calendar.'],
        ]],
        'special-order-request' => ['title' => 'Request for Special Order', 'self' => [
            ['Fill in the form', 'It looks like the paper form. Add each person travelling with <strong>Add another person</strong>.'],
            ['Next, the SO', 'Choose <strong>Next: fill in the SO</strong> to complete the Special Order itself and send it to the Secretary.'],
            ['Print it', '<strong>Request form</strong> prints it like the paper.'],
        ], 'hr' => [
            ['The employee’s request', 'The employee fills in the SO from it. If they can’t, choose <strong>Prepare SO</strong> to do it for them.'],
        ]],
        'special-order-edit' => ['title' => 'Prepare the Special Order', 'hr' => [
            ['Three pages', 'The Special Order, the Request for Travel Authority and the list of official participants. Required parts are checked before saving.'],
            ['Still editable', 'You can change it until it is signed.', 'doc-edit'],
            ['View only', 'Your role can view it but not edit it. The Secretary makes changes.', 'doc-view'],
        ], 'self' => [
            ['Three pages', 'The Special Order, the Request for Travel Authority and the list of official participants. Click any text to change it. Parts marked in red are required.'],
            ['Vehicle and expenses', 'With an official vehicle, add the plate number and driver. Under <strong>Others</strong>, say what the expense is.'],
            ['Send it', 'Choose <strong>Send to the Secretary</strong>. The SO number is given automatically.'],
        ]],
        'recruitment' => ['title' => 'Recruitment', 'hr' => [
            ['Not ready yet', 'Recruitment is still being planned with HR. The page lists what it is expected to cover.'],
        ]],
        'reports' => ['title' => 'Reports', 'hr' => [
            ['What you see', 'Headcount by employment type, turnover, attendance rate and leave by type.'],
            ['Change the period', 'Use the filters at the top to look at another month or year.'],
        ]],
        'work-calendar' => ['title' => 'Work calendar', 'hr' => [
            ['Read the month', 'Signed Special Orders, Travel Orders, approved leave, released COEs, events and holidays. Click a day or an entry for details.'],
            ['Add an event', 'Choose <strong>Add event</strong>, or click a day.'],
            ['Finished events', 'Click an event and choose <strong>Mark as done</strong>. It stays on the calendar, crossed out. You can undo it the same way.'],
            ['A day without work', 'When adding an event, set <strong>Work on this day</strong> to no work for the whole day, the morning or the afternoon. Nobody is marked absent or late for it.'],
        ], 'self' => [
            ['Read the month', 'Holidays, office events, and your approved leave and trips. Click a day or an entry for details.'],
            ['No-work days', 'Days HR marked as no work don’t count against your attendance.'],
        ]],
        'hr-requests' => ['title' => 'HR requests', 'hr' => [
            ['Take a request', 'Open it and choose <strong>Accept request</strong>. From then on only you can work on it.'],
            ['Reply', 'Write your reply; the employee sees it and gets an email. They always just see “HR”, not your name.'],
            ['Hand it to someone else', '<strong>Pass on</strong> gives it to another HR member, with a reason.'],
            ['Attendance corrections', 'They arrive here. Approve or decline them inside the request.'],
            ['Done', '<strong>Mark as resolved</strong> when it is settled.'],
        ]],
        'contact-hr' => ['title' => 'Contact HR', 'self' => [
            ['Ask HR', 'Choose a topic, write your question and attach a file if needed. Anyone in HR can take it.'],
            ['Follow the replies', 'Replies show here and in your email.'],
            ['Done', '<strong>Mark as resolved</strong> when your question is answered.'],
        ]],
        'system-log' => ['title' => 'System log', 'hr' => [
            ['What it is', 'Every change made in the system: who, with which role, to whom and when. Entries can’t be edited or deleted.'],
            ['Find something', 'Filter by area, employee, result and dates.'],
            ['Keep a copy', '<strong>Download CSV</strong> saves what the filters show.'],
        ]],
        'my-profile' => ['title' => 'My profile', 'self' => [
            ['Profile sections', 'Switch between Overview, Personal Data Sheet, Documents &amp; contacts, and Account &amp; privacy. Changes to personal details go to HR to confirm first.'],
            ['Photo and sign-in', 'Change your profile photo under Overview. Under Account &amp; privacy, change your username, work email or password.'],
        ]],
        'preferences' => ['title' => 'Settings', 'hr' => [
            ['Office', 'Office name, office hours, leave allowances and the names printed on the leave form.', 'full'],
            ['Roles & access', 'Who can use the HR screens. Choose <strong>Manage</strong> on a person; the <strong>How do I…?</strong> guide there explains each task.', 'roles'],
            ['Your role', 'What your role lets you do. If you are leaving the role, use <strong>Step down</strong> there.', 'no-roles'],
            ['Employees by position', 'Group employees by position, organization/department or employment type. Search by name and filter the list.', 'full'],
            ['Admin tools', 'Special Order vehicles and numbering, the positions list, announcements, office documents and the leave workbook import.', 'full'],
        ]],
        'messages' => ['title' => 'Mail', 'hr' => [
            ['Mail or Chat?', 'Mail is for formal messages with a subject and attachments. For quick questions, use <strong>Chat</strong>.'],
            ['Write', 'Choose <strong>New message</strong>. You can also send the recipient an email alert.'],
        ], 'self' => [
            ['Mail or Chat?', 'Mail is for formal messages with a subject and attachments. For quick questions, use <strong>Chat</strong>.'],
            ['Write', 'Choose <strong>New message</strong>. You can reply to mail from your email too.'],
        ]],
        'messenger' => ['title' => 'Chat', 'hr' => [
            ['Start a chat', 'Choose <strong>New chat</strong> for one person or a group.'],
            ['Send more than text', 'Pictures, files, emoji and reactions. Chats stay inside the system.'],
        ], 'self' => [
            ['Start a chat', 'Choose <strong>New chat</strong> for one person or a group.'],
            ['Send more than text', 'Pictures, files, emoji and reactions. Chats stay inside the system.'],
        ]],
        'supervisor' => ['title' => 'My team', 'self' => [
            ['Your team today', 'Who is in, late or out.'],
            ['Approve trips', 'Approve or decline your team’s Special and Travel Order requests.'],
        ]],
    ];
}

/* The steps of $page for this user, or [] when the page has none. */
function page_guide_steps(string $page, array $user): array
{
    $guide = page_guides()[$page] ?? null;
    if (!$guide) return [];
    $side = is_admin($user) ? 'hr' : 'self';
    $steps = $guide[$side] ?? [];
    $manages = can_manage_roles($user);
    $document = is_document_role($user);
    return array_values(array_filter($steps, function ($s) use ($side, $manages, $document, $user) {
        $only = $s[2] ?? '';
        if ($only === 'full') return !($side === 'hr' && $document);
        if ($only === 'roles') return $manages;
        if ($only === 'no-roles') return !$manages;
        if ($only === 'doc-edit') return document_view_only($user) === '';
        if ($only === 'reopen') return can_reopen_signed_copy($user);
        if ($only === 'doc-view') return document_view_only($user) !== '';
        if ($only === 'focal') return is_coe_focal($user); // COE focal person: salary grade 11 and above
        return true;
    }));
}

function page_guide_list(array $steps): string
{
    $out = '<ol class="page-guide-steps">';
    foreach ($steps as $step) $out .= '<li><strong class="guide-title">' . h($step[0]) . '</strong><span>' . $step[1] . '</span></li>';
    return $out . '</ol>';
}

/* Help & resources: every main page's guide this user can open, folded. */
function page_guides_overview(array $user): void
{
    $hr = is_admin($user);
    $keys = $hr
        ? ['overview', 'pds', 'attendance', 'time-off', 'coe-requests', 'special-orders', 'recruitment', 'reports', 'work-calendar', 'hr-requests', 'system-log', 'messages', 'messenger', 'preferences']
        : ['overview', 'my-time-off', 'my-attendance', 'my-coe', 'special-orders', 'my-profile', 'pds', 'work-calendar', 'contact-hr', 'messages', 'messenger', 'supervisor'];
    echo '<div class="help-guides">';
    foreach ($keys as $key) {
        if ($hr && is_document_role($user) && !staff_page_allowed($user, $key)) continue;
        if ($key === 'system-log' && !can_view_system_log($user)) continue;
        if ($key === 'hr-requests' && !has_full_hr_access($user)) continue;
        if ($key === 'supervisor' && empty($user['hasTeam'])) continue;
        $steps = page_guide_steps($key, $user);
        if (!$steps) continue;
        echo '<details class="help-guide"><summary>' . h(page_guides()[$key]['title']) . icon('chevDown', 16) . '</summary>'
            . page_guide_list($steps) . '<a href="' . h(page_url($key)) . '">Go to ' . h(page_guides()[$key]['title']) . ' ' . icon('arrowRight', 14) . '</a></details>';
    }
    echo '</div>';
}

/* The header's Help button and the dialog with this page's guide. Nothing on pages without one. */
function page_guide_button(string $page, array $user): void
{
    $steps = page_guide_steps($page, $user);
    if (!$steps) return;
    $title = page_guides()[$page]['title'];
    echo '<button class="btn page-guide-btn" type="button" data-page-guide="' . h($page . (is_admin($user) ? ':hr' : ':self')) . '" aria-haspopup="dialog" aria-controls="page-guide-dialog" title="How this page works" aria-label="How this page works">'
        . icon('help', 17) . '<span class="page-guide-label">Help</span><i class="page-guide-dot" hidden></i></button>';
    echo '<dialog class="modal sign-out-dialog page-guide-dialog" id="page-guide-dialog" aria-labelledby="page-guide-title"><div class="modal-head"><div>'
        . '<span class="settings-access-kicker">HOW THIS PAGE WORKS</span><h2 id="page-guide-title">' . h($title) . '</h2></div>'
        . '<form method="dialog"><button class="sq" type="submit" aria-label="Close">' . icon('x', 14) . '</button></form></div><div class="modal-body">'
        . page_guide_list($steps)
        . '<p class="page-guide-more">More guides in <a href="' . h(page_url('help')) . '">Help &amp; resources</a>' . (is_admin($user) ? '' : ', or ask HR in <a href="' . h(page_url('contact-hr')) . '">Contact HR</a>') . '.</p>'
        . '</div></dialog>';
}
