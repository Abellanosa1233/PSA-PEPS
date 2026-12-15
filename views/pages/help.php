<?php
declare(strict_types=1);

function help_view(array $user): void
{
    if (!is_admin($user)) {
        card('Need help from HR?', 'help-contact-card');
        echo '<p>Send your question or request to the HR team: about your records, leave, attendance, COE or Special Orders. '
            . 'Anyone in HR can answer, and you’ll see their reply in Contact HR.</p>'
            . '<a class="btn primary" href="' . h(page_url('contact-hr')) . '">Contact HR ' . icon('arrowRight', 15) . '</a></section>';
    }
    card('Using HRMS');
    echo '<dl><dt>Personal Data Sheet</dt><dd>The list of employees. Open one for their PDS, or its Employment &amp; access tab for employment status, roles, documents, DTR and leave.</dd>'
        . '<dt>Attendance</dt><dd>Choose a date to review or update clock records.</dd>'
        . '<dt>Time off</dt><dd>Submit requests and review pending approvals.</dd></dl></section>';
}

help_view($user);
