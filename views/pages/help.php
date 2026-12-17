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
    card('How each page works');
    echo '<p>Open a page below for short steps. On any page, the <strong>Help</strong> button at the top right shows the steps for that page. A blue dot on it means you haven’t opened that page’s steps yet.</p>';
    page_guides_overview($user);
    echo '</section>';
}

help_view($user);
