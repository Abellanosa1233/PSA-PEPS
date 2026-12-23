<?php
declare(strict_types=1);

/* Official vehicles HR listed in Settings: [['id', 'plate', 'name'], …] sorted by plate. */
function official_vehicles(): array
{
    $vehicles = [];
    foreach (q("SELECT k, v FROM settings WHERE k LIKE 'vehicle:%'")->fetchAll() as $row) {
        $entry = json_decode((string) $row['v'], true);
        if (!empty($entry['plate'])) $vehicles[] = ['id' => $row['k'], 'plate' => (string) $entry['plate'], 'name' => (string) ($entry['name'] ?? '')];
    }
    usort($vehicles, function ($a, $b) { return strnatcasecmp($a['plate'], $b['plate']); });
    return $vehicles;
}

/* Active employees whose position is a driver's (Job Order "Administrative Aide IV - Driver"), for the SO's Driver/s picker ("First Last"). */
function official_drivers(): array
{
    return q("SELECT CONCAT(first_name, ' ', last_name) FROM employees WHERE status = 'Active' AND title LIKE '%Driver%' ORDER BY first_name, last_name")
        ->fetchAll(PDO::FETCH_COLUMN);
}

/* Font sizes the SO editor offers (and the only ones kept when the document is saved). */
const SO_FONT_SIZES = [8, 9, 10, 11, 12, 14, 16, 18, 20, 24];

/* The SO's TO line names up to 3 persons; with 4 or more it reads "ALL CONCERNED PSA MISAMIS ORIENTAL OFFICIALS
   AND PERSONNEL" (listing more names would crowd the paper). There is no limit on how many persons an SO lists. */
const SO_NAMED_PEOPLE = 3;

const SO_UNSENT_REASON = 'The employee hasn’t sent this Special Order yet.';
const SO_REVIEWED_REASON = 'The Secretary already checked this Special Order for printing, so it can no longer be edited. If something is wrong, ask the Secretary to return it to you.';

/* Special Orders (SO / RTA), from request to the employee's inbox:
     1. The employee requests an SO (My workspace → Special Orders).
     2. The employee fills in the SO/RTA document itself (special-order-edit) and sends it to the Secretary.
     3. The Secretary reviews it: approves it for printing, or returns it with what to fix (act_special_order_review,
        act_special_order_return). The approved SO is printed and signed by the CSS on paper.
     4. The Secretary scans or uploads the signed copy: it is stored and emailed to everyone on it.
     5. The activity and the employee's name are put on the calendar (Overview) for each day.
   Until the employee sends it, a request is only theirs: HR and supervisors don't see it (special_order_unsent).
   The work happens on employee_requests rows with request_type = 'special_order'. */

/* Adds the SO columns to employee_requests (older databases, and fresh installs before the
   schema had them). Every change is checked first, because DDL commits open transactions. */
function ensure_special_orders(): void
{
    static $checked = false;
    if ($checked) return;
    ensure_employee_requests_table();
    $cols = array_flip(q("SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = ? AND table_name = 'employee_requests'", [DB_NAME])->fetchAll(PDO::FETCH_COLUMN));
    $add = [];
    foreach ([
        'so_number' => 'VARCHAR(40) NULL',
        'so_title' => 'VARCHAR(80) NULL',
        'so_office' => 'VARCHAR(160) NULL',
        'so_body' => 'TEXT NULL',
        'so_meta' => 'TEXT NULL', // JSON: reference no., TO/SUBJECT, RTA checkboxes, participants columns …
        'signatory_name' => 'VARCHAR(120) NULL',
        'signatory_title' => 'VARCHAR(120) NULL',
        'generated_at' => 'DATETIME NULL',
        'generated_by' => 'INT NULL',
        'signed_file' => 'MEDIUMBLOB NULL',
        'signed_file_name' => 'VARCHAR(160) NULL',
        'signed_file_type' => 'VARCHAR(60) NULL',
        'signed_at' => 'DATETIME NULL',
        'signed_by' => 'INT NULL',
        'emailed_at' => 'DATETIME NULL',
        'email_error' => 'VARCHAR(255) NULL',
        'calendar_added' => 'TINYINT(1) NOT NULL DEFAULT 0',
        // Group SOs: participants' rows point to the SO's row (the first requester's) and share its document.
        'so_group_id' => 'INT NULL',
        'so_accommodation' => 'VARCHAR(10) NULL',  // LIVE-OUT / LIVE-IN, per participant
        'so_travel_time' => 'VARCHAR(10) NULL',    // INCLUSIVE / EXCLUSIVE, per participant
        'so_added_by_hr' => 'TINYINT(1) NOT NULL DEFAULT 0', // listed by the secretary, not requested by the employee
        // The Secretary's review of the SO the employee filled in (on the SO's own row).
        'so_submitted_at' => 'DATETIME NULL',      // last sent to the Secretary
        'so_reviewed_at' => 'DATETIME NULL',       // approved for printing; the employee can't edit it from then on
        'so_reviewed_name' => 'VARCHAR(120) NULL',
        'so_returned_at' => 'DATETIME NULL',       // sent back and not fixed yet
        'so_return_note' => 'VARCHAR(500) NULL',   // what to fix, kept after it's sent again
    ] as $name => $definition) {
        if (!isset($cols[$name])) $add[] = "ADD COLUMN $name $definition";
    }
    if (!isset($cols['so_group_id'])) $add[] = 'ADD INDEX idx_employee_request_so_group (so_group_id)';
    if ($add) q('ALTER TABLE employee_requests ' . implode(', ', $add));
    // SOs prepared before there was a review were prepared by the Secretary: nothing left to review.
    if (!isset($cols['so_reviewed_at'])) q("UPDATE employee_requests SET so_reviewed_at = generated_at WHERE request_type = 'special_order' AND generated_at IS NOT NULL");
    // Requests no longer hold an SO number (it's given when HR generates the SO): clear the ones older
    // requests were stamped with, which could repeat and block HR from saving.
    q("UPDATE employee_requests SET so_number = NULL WHERE request_type = 'special_order' AND generated_at IS NULL AND so_number IS NOT NULL");
    // Check first: in MySQL any CREATE TABLE, even "IF NOT EXISTS" on an existing table, silently commits an open
    // transaction (the DTR reads Special Orders while HR saves a DTR edit).
    if (!q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = 'so_branding'", [DB_NAME])->fetchColumn()) q("CREATE TABLE so_branding (
        id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
        header_logo MEDIUMBLOB NULL,
        header_logo_type VARCHAR(30) NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    ensure_so_revisions(); // here, before any SO save opens its transaction (DDL would commit it)
    $checked = true;
}

/* The administration logo is shared by all SOs and can be replaced from the editor. */
function special_order_header_logo_source(): string
{
    static $source = null;
    if ($source !== null) return $source;
    ensure_special_orders();
    $row = q('SELECT header_logo, header_logo_type FROM so_branding WHERE id = 1')->fetch();
    if ($row && $row['header_logo'] !== null && $row['header_logo_type']) {
        return $source = 'data:' . $row['header_logo_type'] . ';base64,' . base64_encode($row['header_logo']);
    }
    return $source = 'assets/coe-bagong-pilipinas.png';
}

/* Participants of a group SO share the SO row's document: copy it onto their rows (for the state),
   and add "docId" (the SO row every link and action uses). A row whose SO row is gone stands alone. */
function special_order_share_documents(array $requests): array
{
    $byId = array_column($requests, null, 'id');
    $shared = ['soNumber', 'soTitle', 'soOffice', 'soBody', 'soMeta', 'signatoryName', 'signatoryTitle', 'preparedBy', 'generatedAt', 'signedAt', 'hasSignedFile', 'calendarAdded',
        'submittedAt', 'reviewedAt', 'reviewedBy', 'returnedAt', 'returnNote'];
    foreach ($requests as &$r) {
        $lead = $r['groupId'] !== null ? ($byId[$r['groupId']] ?? null) : null;
        if ($lead) {
            foreach ($shared as $key) $r[$key] = $lead[$key];
        } else {
            $r['groupId'] = null;
        }
        $r['docId'] = $lead ? $lead['id'] : $r['id'];
    }
    unset($r);
    return $requests;
}

/* Keep only simple inline formatting from the editor. All attributes and other elements are removed. */
function special_order_sanitize_rich_html(string $html): string
{
    $tags = ['b' => true, 'strong' => true, 'i' => true, 'em' => true, 'u' => true, 'br' => true, 'p' => true, 'div' => true, 'span' => true,
        'ul' => true, 'ol' => true, 'li' => true, 'a' => true, 'img' => true, 'font' => true, 'blockquote' => true];
    $html = strip_tags(str_replace("\0", '', $html), '<b><strong><i><em><u><br><p><div><span><ul><ol><li><a><img><font><blockquote>');
    return preg_replace_callback('/<\/?([a-z][a-z0-9]*)\b([^>]*)>/i', function ($match) use ($tags) {
        $tag = strtolower($match[1]);
        if (!isset($tags[$tag])) return '';
        $closing = strncmp($match[0], '</', 2) === 0;
        if ($tag === 'br') return '<br>';
        if ($tag === 'img') {
            if ($closing || !preg_match('/\bsrc\s*=\s*(["\'])(data:image\/(?:png|jpeg|webp);base64,[a-z0-9+\/=]+)\1/i', $match[2], $src)) return '';
            $encoded = substr($src[2], strpos($src[2], ',') + 1);
            $bytes = base64_decode($encoded, true);
            $image = $bytes !== false && strlen($bytes) <= 16384 ? @getimagesizefromstring($bytes) : false;
            if (!$image || !in_array($image['mime'] ?? '', ['image/png', 'image/jpeg', 'image/webp'], true)) return '';
            return '<img src="' . h($src[2]) . '" alt="">';
        }
        if ($closing) return '</' . $tag . '>';
        $attrs = '';
        if ($tag === 'a' && preg_match('/\bhref\s*=\s*(["\'])(.*?)\1/i', $match[2], $href)) {
            $url = trim(html_entity_decode($href[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (preg_match('/^(?:https?:\/\/|mailto:)[^\s]+$/i', $url)) $attrs .= ' href="' . h($url) . '" rel="noopener noreferrer" target="_blank"';
        }
        $styles = [];
        if (in_array($tag, ['p', 'div'], true) && preg_match('/\balign\s*=\s*(["\']?)(left|center|right|justify)\1/i', $match[2], $align)) $styles['text-align'] = strtolower($align[2]);
        if (preg_match('/\bstyle\s*=\s*(["\'])(.*?)\1/i', $match[2], $styleMatch)) {
            foreach (explode(';', strtolower($styleMatch[2])) as $declaration) {
                $parts = explode(':', $declaration, 2);
                if (count($parts) !== 2) continue;
                [$property, $value] = array_map('trim', $parts);
                if (in_array($property, ['color', 'background-color'], true)
                    && (preg_match('/^#[0-9a-f]{6}$/', $value) || preg_match('/^rgb\(\s*(?:25[0-5]|2[0-4][0-9]|1?[0-9]?[0-9])\s*,\s*(?:25[0-5]|2[0-4][0-9]|1?[0-9]?[0-9])\s*,\s*(?:25[0-5]|2[0-4][0-9]|1?[0-9]?[0-9])\s*\)$/', $value))) $styles[$property] = $value;
                if ($property === 'text-align' && in_array($value, ['left', 'center', 'right', 'justify'], true)) $styles[$property] = $value;
                if ($property === 'line-height' && in_array($value, ['1', '1.15', '1.5', '2'], true)) $styles[$property] = $value;
                if ($property === 'font-size' && preg_match('/^(\d{1,2})pt$/', $value, $pt) && in_array((int) $pt[1], SO_FONT_SIZES, true)) $styles[$property] = $value;
            }
        }
        if ($tag === 'font' && preg_match('/\bcolor\s*=\s*(["\']?)(#[0-9a-f]{6})\1/i', $match[2], $color)) $attrs .= ' color="' . h($color[2]) . '"';
        if ($styles) $attrs .= ' style="' . h(implode(';', array_map(function ($key, $value) { return $key . ':' . $value; }, array_keys($styles), $styles))) . '"';
        return '<' . $tag . $attrs . '>';
    }, $html) ?? '';
}

function special_order_rich_html(string $value): string
{
    if (preg_match('/<\/?(?:b|strong|i|em|u|br|p|div|span|ul|ol|li|a|img|font|blockquote)\b/i', $value)) return special_order_sanitize_rich_html($value);
    return nl2br(h($value));
}

function special_order_rich_input(array $in, string $key, int $max, bool $required = false, string $label = ''): string
{
    $raw = trim((string) ($in[$key] ?? ''));
    $plain = trim(html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if (strlen($raw) > ($max * 12 + 4096)) fail(($label ?: ucfirst($key)) . ' is too long.', 422, $key);
    if ($required && $plain === '') fail(($label ?: ucfirst($key)) . ' is required.', 422, $key);
    if (!$required && $plain === '') return '';
    if (mb_strlen($plain) > $max) fail(($label ?: ucfirst($key)) . " must be $max characters or fewer.", 422, $key);
    return special_order_sanitize_rich_html($raw);
}

function special_order_plain_text(string $value): string
{
    return trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

function special_order_fixed_footer(): string
{
    return "3rd Floor, Limketkai Module-2 BPO & Cyberpark Bldg., Rosario Crescent\nLimketkai Center, Brgy. 31, Cagayan de Oro City\nContact Number: 09565766106\nEmail: misamisoriental@psa.gov.ph";
}

/* Everything the SO document (print, HR editor) shows, from the SO's row and its participants.
   A row not generated yet starts from the office's remembered values and a default order text. */
function special_order_document(array $state, array $order): array
{
    $people = array_column($state['employees'], null, 'id');
    $generated = !empty($order['generatedAt']);
    $defaults = special_order_defaults();
    $m = $generated ? $order['soMeta'] : array_merge($defaults, $order['soMeta']);
    $rows = [];
    foreach ($state['employeeRequests'] as $r) {
        if ($r['type'] === 'special_order' && $r['docId'] === $order['id'] && isset($people[$r['empId']])) $rows[$r['empId']] = $r;
    }
    foreach ((array) ($order['soMeta']['proposedParticipants'] ?? []) as $proposedId) {
        $proposedId = (int) $proposedId;
        if (!isset($people[$proposedId]) || isset($rows[$proposedId])) continue;
        $rows[$proposedId] = [
            'empId' => $proposedId,
            'accommodation' => $order['soMeta']['proposedAccommodation'][$proposedId] ?? 'LIVE-OUT',
            'travelTime' => $order['soMeta']['proposedTravelTime'][$proposedId] ?? 'INCLUSIVE',
        ];
    }
    $participants = [];
    foreach ($rows as $empId => $r) {
        $e = $people[$empId];
        $participants[] = ['empId' => $empId, 'name' => $e['lastName'] . ', ' . $e['firstName'], 'firstName' => $e['firstName'], 'lastName' => $e['lastName'], 'office' => special_order_employee_office($e),
            'title' => $e['title'], 'type' => $e['type'], 'accommodation' => $r['accommodation'], 'travelTime' => $r['travelTime'],
            'requester' => $empId === $order['empId']];
    }
    foreach ((array) ($m['guests'] ?? []) as $g) if (!empty($g['key']) && !empty($g['name'])) $participants[] = special_order_guest_participant($g);
    usort($participants, function ($a, $b) { return strcasecmp($a['name'], $b['name']); }); // the list on page 3: alphabetical
    // TO and the RTA's request paragraph speak for the requester: they come first, then the others A–Z.
    $named = $participants;
    usort($named, function ($a, $b) { return [!$a['requester'], $a['name']] <=> [!$b['requester'], $b['name']]; });
    $employees = array_map(function ($p) { return ['type' => $p['type']]; }, $participants);
    return [
        'id' => $order['id'], 'generated' => $generated, 'signed' => !empty($order['signedAt']),
        'company' => $state['settings']['company'] ?? 'Philippine Statistics Authority',
        // The letterhead's office line is this system's office (Misamis Oriental); a signed SO keeps the one it was signed with.
        'office' => !empty($order['signedAt']) && !empty($order['soOffice']) ? (string) $order['soOffice'] : $defaults['office'],
        'number' => $order['soNumber'] ?: ($generated ? '' : special_order_next_number()),
        'issued' => $generated ? new DateTimeImmutable($order['generatedAt']) : new DateTimeImmutable(),
        'body' => !$order['soBody'] || (empty($order['signedAt']) && special_order_body_is_auto((string) $order['soBody'], $order))
            ? special_order_default_body($employees ?: [['type' => '']], $order, special_order_requester_travel_time($participants)) : $order['soBody'],
        // Locked to the CSS; a signed SO keeps the signatory it was signed with.
        'signatoryName' => empty($order['signedAt']) || !$order['signatoryName'] ? $defaults['signatoryName'] : $order['signatoryName'],
        'signatoryTitle' => empty($order['signedAt']) || !$order['signatoryTitle'] ? $defaults['signatoryTitle'] : $order['signatoryTitle'],
        'meta' => array_merge($m, [
            'signatoryDesignation' => empty($order['signedAt']) || ($m['signatoryDesignation'] ?? '') === '' ? $defaults['signatoryDesignation'] : $m['signatoryDesignation'],
            'refNo' => $generated ? ($m['refNo'] ?: special_order_reference_number((string) $order['soNumber'])) : special_order_matching_reference((string) $m['refNo'], special_order_next_number()),
            // TO is not typed: it lists the participants (up to 3, else "ALL CONCERNED …"), so removing or
            // adding someone is done on the list. A signed SO keeps the TO it was signed with.
            'to' => !empty($order['signedAt']) && !empty($m['toManual']) && $m['to'] !== '' ? $m['to'] : special_order_recipient_line($named),
            'subject' => !$m['subject'] || $m['subject'] === 'Authority to Attend the ' . $order['purpose'] ? special_order_subject($order) : $m['subject'],
            'issueDate' => $m['issueDate'] ?: ($generated ? (new DateTimeImmutable($order['generatedAt']))->format('F j, Y') : date('F j, Y')),
            'memoBody' => !$m['memoBody'] || (empty($order['signedAt']) && $participants && special_order_memo_is_auto((string) $m['memoBody'], $order, $named))
                ? special_order_memo_body($order, $named) : $m['memoBody'],
        ]),
        'autoTo' => empty($order['signedAt']) || empty($m['toManual']),
        'days' => special_order_document_days((array) ($m['days'] ?? []), $participants),
        'purpose' => $order['purpose'], 'destination' => $order['destination'], 'start' => $order['start'], 'end' => $order['end'],
        'participants' => $participants,
    ];
}

/* What can differ from one day group to the next for a person: accommodation and travel time. */
const SO_DAY_CHOICES = ['acc' => ['LIVE-OUT', 'LIVE-IN'], 'tt' => ['INCLUSIVE', 'EXCLUSIVE']];

/* The requester's travel time (their row: the first day they travel, with day groups), which the SO's
   effect line follows (special_order_default_body). */
function special_order_requester_travel_time(array $participants): string
{
    foreach ($participants as $p) if (!empty($p['requester'])) return (string) ($p['travelTime'] ?? 'INCLUSIVE');
    return 'INCLUSIVE';
}

/* The stored day groups for the people now on the SO: someone added since (e.g. on the request form)
   is on every day until HR says otherwise; a group nobody is left on is dropped. */
function special_order_document_days(array $stored, array $participants): array
{
    $ids = array_map('strval', array_column($participants, 'empId'));
    $placed = [];
    $days = [];
    foreach ($stored as $g) {
        $people = array_values(array_intersect(array_map('strval', (array) ($g['people'] ?? [])), $ids));
        foreach ($people as $id) $placed[$id] = true;
        // acc / tt: accommodation and travel time on this day, per person (e.g. LIVE-IN, EXCLUSIVE on day 2).
        $choices = [];
        foreach (SO_DAY_CHOICES as $kind => $values) {
            $choices[$kind] = [];
            foreach ((array) ($g[$kind] ?? []) as $id => $value) {
                if (in_array((string) $id, $people, true) && in_array($value, $values, true)) $choices[$kind][(string) $id] = $value;
            }
        }
        if (!empty($g['start'])) $days[] = ['start' => (string) $g['start'], 'end' => $g['end'] ?? null, 'people' => $people] + $choices;
    }
    $unplaced = array_values(array_filter($ids, function ($id) use ($placed) { return !isset($placed[$id]); }));
    foreach ($days as &$g) $g['people'] = array_values(array_unique(array_merge($g['people'], $unplaced)));
    unset($g);
    $days = array_values(array_filter($days, function ($g) { return $g['people']; }));
    return count($days) > 1 ? $days : [];
}

/* Validate the employee's proposed editable SO/RTA content. HR reviews it before generating. */
function special_order_request_draft(array $in, string $purpose, string $destination, string $start, ?string $end, array $employee): array
{
    $defaults = special_order_defaults();
    $number = special_order_rich_input($in, 'soNumber', 40, false, 'SO number') ?: special_order_next_number();
    $meta = [
        'refNo' => special_order_rich_input($in, 'refNo', 60, false, 'Reference No.') ?: special_order_reference_number($number),
        'to' => '', 'toManual' => false, // TO follows the participants (special_order_document)
        'subject' => special_order_rich_input($in, 'subject', 255, false, 'Subject') ?: special_order_subject(['destination' => $destination, 'purpose' => $purpose]),
        'issueDate' => special_order_rich_input($in, 'issueDate', 80, false, 'Date') ?: date('F j, Y'),
        'memoBody' => special_order_rich_input($in, 'memoBody', 2000, false, 'Travel authority request'),
        'forLine' => special_order_rich_input($in, 'forLine', 80, false, 'Signing line'),
        'signatoryDesignation' => special_order_rich_input($in, 'signatoryDesignation', 120, false, 'Designation'),
        'initials' => special_order_rich_input($in, 'initials', 40, false, 'Initials'),
        'footer' => special_order_fixed_footer(),
        'vehicle' => one_of((string) ($in['vehicle'] ?? 'none'), ['none', 'official'], 'Vehicle'),
        'plate' => special_order_rich_input($in, 'plate', 40, false, 'Plate number'), 'driver' => special_order_rich_input($in, 'driver', 120, false, 'Driver'),
        'transport' => special_order_rich_input($in, 'transport', 120, false, 'Mode of transportation'),
        'personalPlate' => special_order_rich_input($in, 'personalPlate', 40, false, 'Plate number (personal vehicle)'),
        'personalDriver' => special_order_rich_input($in, 'personalDriver', 120, false, 'Driver (personal vehicle)'),
        'allowances' => !empty($in['allowances']), 'meals' => !empty($in['meals']), 'incidental' => !empty($in['incidental']), 'lodging' => !empty($in['lodging']),
        'expenses' => !empty($in['expenses']), 'otherExpenses' => !empty($in['otherExpenses']), 'terminal' => !empty($in['terminal']), 'fuel' => !empty($in['fuel']),
        'othersOn' => !empty($in['othersOn']),
        'others' => special_order_rich_input($in, 'others', 120, false, 'Other expenses'),
        'preparedName' => special_order_rich_input($in, 'preparedName', 120, false, 'Prepared by'),
        'preparedTitle' => special_order_rich_input($in, 'preparedTitle', 120, false, 'Position of the preparer'),
        'routing' => special_order_rich_input($in, 'routing', 300, false, 'Routing slip'),
        'proposedParticipants' => [], 'proposedAccommodation' => [], 'proposedTravelTime' => [],
    ];
    $proposed = array_values(array_unique(array_map('intval', array_filter((array) ($in['p'] ?? []), 'is_numeric'))));
    if (!in_array((int) $employee['id'], $proposed, true)) array_unshift($proposed, (int) $employee['id']);
    if (count($proposed) > 300) fail('A Special Order can list up to 300 participants.');
    $acc = (array) ($in['acc'] ?? []);
    $travel = (array) ($in['tt'] ?? []);
    foreach ($proposed as $empId) {
        $person = employee_exists($empId);
        if ($person['status'] !== 'Active') fail('Only active employees can be proposed as participants.');
        special_order_check_type($person);
        $meta['proposedParticipants'][] = $empId;
        $meta['proposedAccommodation'][$empId] = one_of((string) ($acc[$empId] ?? 'LIVE-OUT'), ['LIVE-OUT', 'LIVE-IN'], 'Accommodation');
        $meta['proposedTravelTime'][$empId] = one_of((string) ($travel[$empId] ?? 'INCLUSIVE'), ['INCLUSIVE', 'EXCLUSIVE'], 'Travel time');
    }
    if (!$meta['toManual'] || $meta['to'] === '') $meta['toManual'] = false;
    if ($meta['vehicle'] !== 'official') $meta['plate'] = $meta['driver'] = '';
    else $meta['transport'] = $meta['personalPlate'] = $meta['personalDriver'] = '';
    if ($meta['memoBody'] === '') $meta['memoBody'] = special_order_memo_body([
        'destination' => $destination, 'purpose' => $purpose, 'start' => $start, 'end' => $end,
    ], [[ 'firstName' => $employee['first_name'], 'lastName' => $employee['last_name'] ]]);
    $office = $defaults['office']; // the letterhead follows the system's office (special_order_defaults)
    $signatoryName = $defaults['signatoryName']; // locked to the CSS (special_order_locked_signatory)
    $signatoryTitle = $defaults['signatoryTitle'];
    $meta['signatoryDesignation'] = $defaults['signatoryDesignation'];
    $body = special_order_rich_input($in, 'soBody', 4000, false, 'Order text');
    if ($body === '') $body = special_order_default_body([['type' => $employee['emp_type'] ?? '']], ['purpose' => $purpose, 'destination' => $destination, 'start' => $start, 'end' => $end],
        $meta['proposedTravelTime'][(int) $employee['id']] ?? 'INCLUSIVE');
    return ['number' => $number, 'office' => $office, 'body' => $body, 'signatoryName' => $signatoryName, 'signatoryTitle' => $signatoryTitle, 'meta' => $meta];
}

/* Where an SO is: requested (the employee fills in the SO next) → for_review (the Secretary checks it) → for_signature →
   signed, or returned to the employee, or declined. */
function special_order_stage(array $request): string
{
    if ($request['status'] === 'rejected') return 'declined';
    if (!empty($request['signedAt'])) return 'signed';
    if (empty($request['generatedAt'])) return 'requested';
    if (!empty($request['reviewedAt'])) return 'for_signature';
    return !empty($request['returnedAt']) ? 'returned' : 'for_review';
}

/* A Special Order the employee requested but hasn't filled in and sent yet: only the employee sees it. */
function special_order_unsent(array $request): bool
{
    return $request['type'] === 'special_order' && special_order_stage($request) === 'requested';
}

function special_order_stage_badge(string $stage): void
{
    [$label, $style] = [
        'requested' => ['SO to fill in', 'warn'],
        'for_review' => ['For Secretary’s review', 'warn'],
        'returned' => ['Returned to fix', 'bad'],
        'for_signature' => ['For CSS signature', ''],
        'signed' => ['Signed', 'ok'],
        'declined' => ['Declined', 'bad'],
    ][$stage] ?? ['SO to fill in', 'warn'];
    echo '<span class="badge ' . h($style) . '">' . h($label) . '</span>';
}

function special_order_dates(string $start, ?string $end): string
{
    $a = new DateTimeImmutable($start);
    if (!$end || $end === $start) return $a->format('F j, Y');
    $b = new DateTimeImmutable($end);
    if ($a->format('Y-m') === $b->format('Y-m')) return $a->format('F j') . '–' . $b->format('j, Y');
    if ($a->format('Y') === $b->format('Y')) return $a->format('F j') . ' – ' . $b->format('F j, Y');
    return $a->format('F j, Y') . ' – ' . $b->format('F j, Y');
}

/* SO numbers run in order within each year, as in the office's SOs: 2026-0001, 2026-0002 …, then
   2027-0001 in January. A number is given only when HR generates the SO (requests don't hold one, so two
   requests can never get the same number). The next number is one more than the highest number already
   used this year, so a deleted or renumbered SO never causes a repeat. */
function special_order_used_numbers(int $exceptLeadId = 0): array
{
    ensure_special_orders();
    $numbers = q("SELECT so_number FROM employee_requests WHERE request_type = 'special_order' AND generated_at IS NOT NULL
                  AND so_group_id IS NULL AND so_number IS NOT NULL AND id <> ?", [$exceptLeadId])->fetchAll(PDO::FETCH_COLUMN);
    return array_map(function ($n) { return special_order_plain_text((string) $n); }, $numbers); // the editor stores formatted text
}

function special_order_next_number(int $exceptLeadId = 0, ?string $year = null): string
{
    $year = $year ?? date('Y');
    $highest = special_order_highest_used($year, $exceptLeadId);
    // SOs the office already numbered outside the system (on paper) that year: HR sets where to continue from.
    $start = (int) ((settings()['soNumberStart'] ?? [])[$year] ?? 1);
    return $year . '-' . str_pad((string) max($highest + 1, $start), 4, '0', STR_PAD_LEFT);
}

/* The highest SO number the system has given in a year (0 when none). */
function special_order_highest_used(string $year, int $exceptLeadId = 0): int
{
    $highest = 0;
    foreach (special_order_used_numbers($exceptLeadId) as $n) {
        if (preg_match('/^' . preg_quote($year, '/') . '-(\d+)$/', $n, $m)) $highest = max($highest, (int) $m[1]);
    }
    return $highest;
}

/* HR or the Secretary sets the first SO number the system gives in a year, to continue after SOs already
   issued outside the system (e.g. 15 when 2027-0001 to 2027-0014 were made on paper). It can't go below a
   number the system already gave, so numbers never repeat. Blank (or 1) goes back to starting at 0001. */
function act_special_order_numbering(array $in, array $user): array
{
    $year = (string) int_in($in, 'year');
    $thisYear = (int) date('Y');
    if ((int) $year < $thisYear || (int) $year > $thisYear + 1) fail('Choose this year or next year.', 422, 'year');
    $raw = trim((string) ($in['start'] ?? ''));
    $start = $raw === '' ? 1 : (ctype_digit($raw) ? (int) $raw : 0);
    if ($start < 1 || $start > 9999) fail('Enter a number from 1 to 9999.', 422, 'start');
    $highest = special_order_highest_used($year);
    if ($start > 1 && $start <= $highest) { // blank / 1 only clears the setting: the system then continues after its own numbers
        fail('The system already gave ' . $year . '-' . str_pad((string) $highest, 4, '0', STR_PAD_LEFT) . ', so the next SO can’t be numbered lower. The next number is ' . special_order_next_number(0, $year) . '.', 422, 'start');
    }
    $all = settings()['soNumberStart'] ?? [];
    $was = (int) ($all[$year] ?? 1);
    if ($start === 1) unset($all[$year]); else $all[$year] = $start;
    foreach (array_keys($all) as $y) if ((int) $y < $thisYear) unset($all[$y]); // past years no longer matter
    set_setting('soNumberStart', (object) $all);
    return ['year' => $year, 'start' => $start, 'was' => $was, 'next' => special_order_next_number(0, $year)];
}

/* Reference No. that goes with an SO number: 2027-0001 → 27PSO43-TO-0001. */
function special_order_reference_number(string $number): string
{
    $number = special_order_plain_text($number);
    if (preg_match('/^(\d{4})-(\d{4,})$/', $number, $m)) return substr($m[1], -2) . 'PSO43-TO-' . $m[2];
    return '';
}

/* Keep a Reference No. in step with the SO number, unless someone typed one in their own style. */
function special_order_matching_reference(string $refNo, string $number): string
{
    $plain = special_order_plain_text($refNo);
    $auto = special_order_reference_number($number);
    if ($auto !== '' && ($plain === '' || preg_match('/^\d{2}PSO43-TO-\d{4,}$/', $plain))) return $auto;
    return $refNo;
}

/* TO with more than 3 people: this office's personnel, or, when anyone is from another office (a joint
   activity, e.g. a typed-in participant from Camiguin), the whole region's, as on the regional SO. */
const SO_ALL_CONCERNED_REGION = 'ALL CONCERNED PSA RSSO 10 OFFICIALS AND EMPLOYEES';
/* "ALL CONCERNED PSA MISAMIS ORIENTAL OFFICIALS AND PERSONNEL" (system_office_area). */
function special_order_all_concerned(): string
{
    return 'ALL CONCERNED PSA ' . mb_strtoupper(system_office_area(), 'UTF-8') . ' OFFICIALS AND PERSONNEL';
}
function special_order_recipient_line(array $participants): string
{
    if (count($participants) > SO_NAMED_PEOPLE || !$participants) {
        $home = system_office();
        foreach ($participants as $p) {
            if (isset($p['office']) && strcasecmp(trim((string) $p['office']), $home) !== 0) return SO_ALL_CONCERNED_REGION;
        }
        return special_order_all_concerned();
    }
    return implode("\n\n", array_map(function ($participant) {
        return mb_strtoupper(trim($participant['firstName'] . ' ' . $participant['lastName'])) . "\n" . $participant['title'];
    }, $participants));
}

function special_order_subject(array $order): string
{
    $subject = 'Authority to travel';
    if ($order['destination'] !== '') $subject .= ' to ' . $order['destination'];
    if ($order['purpose'] !== '') $subject .= ' to Conduct ' . $order['purpose'];
    return $subject . '.';
}

/* "Respectfully requesting … of MARITES N. GOMEZ, LYN S. SANTOS and GRACE G. MANGCO to …" (names bold). */
function special_order_memo_body(array $order, array $participants): string
{
    $name = function ($p) { return '<b>' . htmlspecialchars(mb_strtoupper(trim($p['firstName'] . ' ' . $p['lastName']), 'UTF-8')) . '</b>'; };
    if (count($participants) > 3) {
        $names = 'the PSA Officials and Personnel in the attached list';
    } else {
        $last = array_pop($participants);
        $names = ($participants ? implode(', ', array_map($name, $participants)) . ' and ' : '') . ($last ? $name($last) : '');
    }
    $where = $order['destination'] !== '' ? ' to ' . htmlspecialchars($order['destination']) : '';
    $purpose = $order['purpose'] !== '' ? ' to Conduct ' . htmlspecialchars($order['purpose']) : '';
    return 'Respectfully requesting for the authority to travel of ' . $names . $where . $purpose . ' from '
        . htmlspecialchars(special_order_dates_text($order['start'], $order['end'])) . '.';
}

/* The request paragraph before names were capitalised and bold; recognises untouched drafts. */
function special_order_previous_memo_body(array $order, array $participants): string
{
    $names = count($participants) > 3
        ? 'the PSA Officials and Personnel listed in the attached list'
        : implode(', ', array_map(function ($p) { return trim($p['firstName'] . ' ' . $p['lastName']); }, $participants));
    if (count($participants) > 1 && count($participants) <= 3) {
        $last = array_pop($participants);
        $names = implode(', ', array_map(function ($p) { return trim($p['firstName'] . ' ' . $p['lastName']); }, $participants)) . ' and ' . trim($last['firstName'] . ' ' . $last['lastName']);
    }
    $where = $order['destination'] !== '' ? ' to ' . $order['destination'] : '';
    $purpose = $order['purpose'] !== '' ? ' to Conduct ' . $order['purpose'] : '';
    return 'Respectfully requesting for the authority to travel of ' . $names . $where . $purpose . ' from '
        . special_order_dates_text($order['start'], $order['end']) . '.';
}

/* "December 1-3, 2026" — the way the SO writes dates. */
function special_order_dates_text(string $start, ?string $end): string
{
    $a = new DateTimeImmutable($start);
    if (!$end || $end === $start) return $a->format('F j, Y');
    $b = new DateTimeImmutable($end);
    if ($a->format('Y-m') === $b->format('Y-m')) return $a->format('F j') . '-' . $b->format('j, Y');
    if ($a->format('Y') === $b->format('Y')) return $a->format('F j') . ' - ' . $b->format('F j, Y');
    return $a->format('F j, Y') . ' - ' . $b->format('F j, Y');
}

/* OFFICE/PSO on the list of participants for an employee: this system's office (employee_branch). */
function special_order_employee_office(array $employee): string
{
    return employee_branch($employee);
}

/* People from other offices (a joint activity with another province), typed in on the list of
   participants: name as it should read on the list ("Galagar, Francisco Jr. C."), office (PSA_BRANCHES) and
   position, with their own accommodation and travel time. They have no account, so they are kept
   on the SO itself (so_meta "guests"), keyed x1, x2 …; nothing is emailed to them. */
function special_order_guest_inputs(array $in): array
{
    $guests = [];
    foreach ((array) ($in['guest'] ?? []) as $key => $g) {
        $key = (string) $key;
        if (!preg_match('/^x\d{1,6}$/', $key) || !is_array($g)) continue;
        $name = trim(preg_replace('/\s+/u', ' ', (string) ($g['name'] ?? '')));
        if ($name === '') fail('Type the name of every participant from another office, or remove the row.', 422, 'guest');
        $label = 'the participant “' . $name . '”';
        if (mb_strlen($name) > 120) fail("The name of $label must be 120 characters or fewer.", 422, 'guest');
        $office = trim((string) ($g['office'] ?? ''));
        $title = trim((string) ($g['title'] ?? ''));
        // A PSA office of the region, or ("Other") an office or agency outside PSA, typed in.
        if ($office === '') fail("Choose or type the office/PSO of $label (✎ on their row).", 422, 'guest');
        if (mb_strlen($office) > 120) fail("The office of $label must be 120 characters or fewer.", 422, 'guest');
        if ($title === '') fail("Choose or type the position of $label (✎ on their row).", 422, 'guest');
        if (mb_strlen($title) > 120) fail("The position of $label must be 120 characters or fewer.", 422, 'guest');
        $type = ''; // not asked: their employment type isn't known here, so they don't change the expense paragraphs
        $guests[$key] = [
            'key' => $key, 'name' => $name, 'office' => $office, 'title' => $title, 'type' => $type,
            'accommodation' => one_of((string) ($in['acc'][$key] ?? 'LIVE-OUT'), ['LIVE-OUT', 'LIVE-IN'], 'Accommodation'),
            'travelTime' => one_of((string) ($in['tt'][$key] ?? 'INCLUSIVE'), ['INCLUSIVE', 'EXCLUSIVE'], 'Travel time'),
        ];
    }
    return array_values($guests);
}

/* A typed-in participant as a row of the list: "Last, First" splits into the parts the TO line and the
   RTA use ("FIRST LAST"); a name without a comma is used as typed. */
function special_order_guest_participant(array $g): array
{
    $parts = array_map('trim', explode(',', (string) $g['name'], 2));
    [$last, $first] = count($parts) === 2 ? $parts : ['', $parts[0]];
    return ['empId' => (string) $g['key'], 'guest' => true, 'name' => (string) $g['name'], 'firstName' => $first, 'lastName' => $last,
        'office' => (string) $g['office'], 'title' => (string) $g['title'], 'type' => (string) ($g['type'] ?? ''),
        'accommodation' => (string) ($g['accommodation'] ?? 'LIVE-OUT'), 'travelTime' => (string) ($g['travelTime'] ?? 'INCLUSIVE'), 'requester' => false];
}

/* "DAY 1 – DECEMBER 1, 2026" / "DAYS 2–3 – DECEMBER 2–3, 2026": a day group's heading on the list of
   participants, numbered from the SO's first day (as on the regional SO No. 2026-530). */
function special_order_day_label(string $soStart, string $start, ?string $end): string
{
    $first = new DateTimeImmutable($soStart);
    $a = (int) $first->diff(new DateTimeImmutable($start))->format('%r%a') + 1;
    $b = $end ? (int) $first->diff(new DateTimeImmutable($end))->format('%r%a') + 1 : $a;
    $days = $a === $b ? 'DAY ' . $a : 'DAYS ' . $a . '–' . $b;
    return $days . ' – ' . mb_strtoupper(str_replace('-', '–', special_order_dates_text($start, $end)), 'UTF-8');
}

/* The day groups HR set on the list of participants (Edit SO): dayStart[] / dayEnd[] per group, and
   days[empId][] = the groups each person attends. One group (or none) means everyone travels for the
   whole SO and the list prints as one table: nothing is stored. With two or more, every participant
   must be on at least one day, and every group must fall within the SO's dates. */
function special_order_day_groups(array $in, array $names, string $soStart, ?string $soEnd): array
{
    // $names: participant key (employee id or guest key) => name, for the messages.
    $chosen = array_map('strval', array_keys($names));
    $starts = array_values((array) ($in['dayStart'] ?? []));
    $ends = array_values((array) ($in['dayEnd'] ?? []));
    $picks = (array) ($in['days'] ?? []);
    $last = $soEnd ?: $soStart;
    if (count($starts) < 2) return []; // one group: everyone travels on all the SO's dates
    $groups = [];
    foreach ($starts as $i => $start) {
        $start = trim((string) $start);
        $end = trim((string) ($ends[$i] ?? ''));
        $n = $i + 1;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) fail("Choose the first date of day group $n.", 422, 'dayStart');
        if ($end !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) fail("Choose a valid last date for day group $n.", 422, 'dayEnd');
        if ($end === '' || $end === $start) $end = null;
        if ($start < $soStart || $start > $last || ($end !== null && ($end < $start || $end > $last))) {
            fail("Day group $n must fall within the dates of the SO (" . special_order_dates_text($soStart, $soEnd) . ').', 422, 'dayStart');
        }
        $people = [];
        foreach ($chosen as $id) {
            if (in_array((string) $i, array_map('strval', (array) ($picks[$id] ?? [])), true)) $people[] = $id;
        }
        // accDay[empId][group] / ttDay[empId][group]: that person's accommodation and travel time on this day group.
        $choices = [];
        foreach (SO_DAY_CHOICES as $kind => $values) {
            $choices[$kind] = [];
            foreach ($people as $id) {
                $value = trim((string) (((array) ($in[$kind . 'Day'] ?? []))[$id][$i] ?? ''));
                if ($value !== '') $choices[$kind][$id] = one_of($value, $values, $kind === 'acc' ? 'Accommodation' : 'Travel time');
            }
        }
        if ($people) $groups[] = ['start' => $start, 'end' => $end, 'people' => $people] + $choices;
    }
    if (count($groups) < 2) return [];
    usort($groups, function ($a, $b) { return [$a['start'], $a['end'] ?? $a['start']] <=> [$b['start'], $b['end'] ?? $b['start']]; });
    foreach ($chosen as $id) {
        $on = false;
        foreach ($groups as $g) if (in_array($id, $g['people'], true)) $on = true;
        if (!$on) fail($names[$id] . ' is not on any day. Tick at least one day for them, or remove them from the SO.', 422, 'days');
    }
    return $groups;
}

/* Default SO text from the Misamis Oriental sample (SO No. 2026-279A), with expense wording matched to
   employment type: the EO No. 298 paragraph for Regular and Co-Term, the OM 2025-175 one for JO/COS.
   One participant is addressed directly ("You are hereby authorized …"). The effect line is INCLUSIVE or
   EXCLUSIVE of travel time as the requester chose for themself (their first day, with day groups); how a
   list with both should read is still to be settled with HR. */
function special_order_default_body(array $participants, array $request, string $travelTime = 'INCLUSIVE'): string
{
    if (!in_array($travelTime, ['INCLUSIVE', 'EXCLUSIVE'], true)) $travelTime = 'INCLUSIVE';
    $where = $request['destination'] !== '' ? ' to ' . $request['destination'] : '';
    $event = $request['purpose'] !== '' ? ' to Conduct ' . $request['purpose'] : '';
    $who = count($participants) === 1 ? 'You are' : 'The PSA Officials and Personnel in the attached list are';
    $paragraphs = [$who . ' hereby authorized to travel' . $where . $event
        . ' from ' . special_order_dates_text($request['start'], $request['end']) . '.'];
    $eligibleForEo298 = array_filter($participants, function ($employee) { return in_array($employee['type'] ?? '', ['Regular', 'Co-Term'], true); });
    if ($eligibleForEo298) {
        $paragraphs[] = 'Payment/reimbursement of allowable traveling expenses based on EO No. 298 series of 2004 and resulting differential pursuant to EO No. 77 series of 2019 is chargeable to general fund, subject to the usual accounting and auditing rules and regulations.';
    }
    $jobOrder = array_filter($participants, function ($e) { return in_array($e['type'] ?? '', ['Job Order', 'Contract of Service Worker'], true); });
    if ($jobOrder) {
        $paragraphs[] = 'Job Order/Contract of Service Worker shall be entitled to payment of travelling expenses following Office Memorandum 2025-175 subject to the usual accounting and auditing rules and regulations.';
    }
    $paragraphs[] = 'THIS SPECIAL ORDER IS TO TAKE EFFECT ON ' . mb_strtoupper((new DateTimeImmutable($request['start']))->format('j F Y'), 'UTF-8')
        . ' ' . $travelTime . ' OF TRAVEL TIME AND IS TO REMAIN IN FORCE UNTIL SOONER REVOKED OR MODIFIED.';
    return implode("\n\n", $paragraphs);
}

/* The default text before the 2026-279A sample (always "The PSA Officials …", the date range in the
   effect line). Kept only to recognise untouched drafts, which then take the current default. */
function special_order_previous_default_body(array $participants, array $request): string
{
    $where = $request['destination'] !== '' ? ' to ' . $request['destination'] : '';
    $event = $request['purpose'] !== '' ? ' to Conduct ' . $request['purpose'] : '';
    $paragraphs = ['The PSA Officials and Personnel in the attached list are hereby authorized to travel' . $where . $event
        . ' from ' . special_order_dates_text($request['start'], $request['end']) . '.'];
    $eligibleForEo298 = array_filter($participants, function ($employee) { return in_array($employee['type'] ?? '', ['Regular', 'Co-Term'], true); });
    if ($eligibleForEo298) {
        $paragraphs[] = 'Payment/reimbursement of allowable traveling expenses based on EO No. 298 series of 2004 and resulting differential pursuant to EO No. 77 series of 2019 is chargeable to the general fund, subject to the usual accounting and auditing rules and regulations.';
    }
    $jobOrder = array_filter($participants, function ($e) { return in_array($e['type'] ?? '', ['Job Order', 'Contract of Service Worker'], true); });
    if ($jobOrder) {
        $paragraphs[] = 'Job Order/Contract of Service Worker shall be entitled to payment of travelling expenses following Office Memorandum 2025-175 subject to the usual accounting and auditing rules and regulations.';
    }
    $paragraphs[] = 'THIS SPECIAL ORDER IS TO TAKE EFFECT ON ' . special_order_dates_text($request['start'], $request['end']) . ' INCLUSIVE OF TRAVEL TIME AND IS TO REMAIN IN FORCE UNTIL SOONER REVOKED OR MODIFIED.';
    return implode("\n\n", $paragraphs);
}

/* Text compared the way it reads: tags, entities and spacing (the editor sends HTML) don't matter. */
function special_order_same_text(string $a, string $b): bool
{
    $norm = function (string $v) { return preg_replace('/\s+/u', ' ', str_replace("\xC2\xA0", ' ', special_order_plain_text(preg_replace('/<(?:br|\/p|\/div)\b[^>]*>/i', ' ', $v)))); };
    return $norm($a) === $norm($b);
}

/* True when the SO text is still one the system wrote (current, previous or legacy default, for any
   mix of employment types and for one or several participants), so nobody edited it. Such text is
   rewritten from the current participants, e.g. after HR adds people to an employee's request. */
function special_order_body_is_auto(string $body, array $request): bool
{
    // The effect line may say EXCLUSIVE (the requester's travel time): compared as INCLUSIVE.
    $body = str_replace('EXCLUSIVE OF TRAVEL TIME', 'INCLUSIVE OF TRAVEL TIME', $body);
    foreach ([[''], ['Regular'], ['Co-Term'], ['Job Order'], ['Contract of Service Worker'], ['Regular', 'Job Order'], ['Regular', 'Contract of Service Worker'], ['Co-Term', 'Job Order']] as $types) {
        $people = array_map(function ($t) { return ['type' => $t]; }, $types);
        foreach ([$people, array_merge($people, [['type' => '']])] as $set) {
            foreach (['special_order_default_body', 'special_order_previous_default_body', 'special_order_legacy_default_body'] as $template) {
                if (special_order_same_text($body, $template($set, $request))) return true;
            }
        }
    }
    return false;
}

/* Text as one line: tags, entities, non-breaking and repeated spaces don't matter. */
function special_order_flat_text(string $v): string
{
    return preg_replace('/\s+/u', ' ', str_replace("\xC2\xA0", ' ', trim(special_order_plain_text(preg_replace('/<(?:br|\/p|\/div)\b[^>]*>/i', ' ', $v)))));
}

/* The RTA's request sentence around the names: ["Respectfully requesting … of ", " to CDO … 2026."]. The
   editor (so-editor.js) rewrites the names between them as people are added or removed. */
function special_order_memo_parts(array $order): array
{
    return explode("\x01", special_order_flat_text(special_order_memo_body($order, [['firstName' => '', 'lastName' => "\x01"]])), 2) + ['', ''];
}

/* Same for the RTA's request paragraph: the sentence the system writes, whatever names it lists (so a
   paragraph written for an earlier list of participants follows the current one). */
function special_order_memo_is_auto(string $memo, array $order, array $participants): bool
{
    // Any names, as the list changes: "Respectfully requesting … of <names> to <place> to Conduct <activity> from <dates>."
    [$before, $after] = special_order_memo_parts($order);
    $text = special_order_flat_text($memo);
    return strncmp($text, $before, strlen($before)) === 0 && strlen($text) > strlen($before) + strlen($after)
        && substr($text, -strlen($after)) === $after;
}

/* Exact prior auto-generated copy only. This lets an unsigned old draft adopt the new template
   while leaving text that HR deliberately edited untouched. */
function special_order_legacy_default_body(array $participants, array $request): string
{
    $where = $request['destination'] !== '' ? ', at ' . $request['destination'] : '';
    $many = count($participants) > 1;
    $paragraphs = [
        'The official participant' . ($many ? 's' : '') . ' listed in the attached document' . ($many ? ' are' : ' is') . ' hereby authorized to attend the ' . $request['purpose']
            . ' on ' . special_order_dates_text($request['start'], $request['end']) . $where . '.',
        'Payment/reimbursement of allowable traveling expenses based on EO No. 77 series of 2019 is chargeable to the general fund, subject to the usual accounting and auditing rules and regulations.',
    ];
    if (array_filter($participants, function ($e) { return in_array($e['type'] ?? '', ['Job Order', 'Contract of Service Worker'], true); })) {
        $paragraphs[] = 'Job Order/Contract of Service Worker shall be entitled to payment of travelling expenses following Office Memorandum 2025-175 subject to the usual accounting and auditing rules and regulations.';
    }
    $paragraphs[] = 'THIS SPECIAL ORDER SHALL TAKE EFFECT ON DATE SPECIFIED, INCLUSIVE OF TRAVEL TIME, AND REMAIN IN FORCE UNTIL SOONER REVOKED OR MODIFIED.';
    return implode("\n\n", $paragraphs);
}

/* The SO signatory block is locked to the role: whoever holds the CSS position signs, as
   "Chief Statistical Specialist" of the Provincial Statistical Office. Nobody types it on an SO.
   $saved: the remembered defaults, whose spelling of the name (e.g. with a middle initial) is
   kept while it is still the same person. */
function special_order_locked_signatory(array $saved = []): array
{
    $name = 'MARIA LIZA M. BIGORNIA';
    $head = function_exists('office_head_employee') ? office_head_employee() : null;
    if ($head) {
        $savedName = special_order_plain_text((string) ($saved['signatoryName'] ?? ''));
        $last = trim((string) $head['last_name']);
        $name = $savedName !== '' && $last !== '' && mb_stripos($savedName, $last, 0, 'UTF-8') !== false
            ? $savedName : trim($head['first_name'] . ' ' . $last);
    }
    return [
        'signatoryName' => mb_strtoupper($name, 'UTF-8'),
        'signatoryTitle' => defined('OFFICE_HEAD_POSITION') ? OFFICE_HEAD_POSITION : 'Chief Statistical Specialist',
        // "Provincial Statistical Office - Misamis Oriental", from this system's office.
        'signatoryDesignation' => 'Provincial Statistical Office - ' . system_office_area(),
    ];
}

/* The fields that are the same on every SO of the office (letterhead line, signatory, the RTA's
   "prepared by", footer …). Remembered from the last SO so the secretary types them once. */
function special_order_defaults(): array
{
    $saved = q("SELECT v FROM settings WHERE k = 'soDefaults'")->fetchColumn();
    $saved = $saved ? (array) json_decode((string) $saved, true) : [];
    // Move only values that match the old sample defaults; keep office-specific values people typed.
    if (($saved['office'] ?? '') === 'REGION X - NORTHERN MINDANAO') $saved['office'] = 'Misamis Oriental';
    if (($saved['to'] ?? '') === 'ALL CONCERNED PSA RSSO 10 OFFICIALS AND EMPLOYEES') $saved['to'] = '';
    if (($saved['forLine'] ?? '') === 'FOR THE REGIONAL DIRECTOR') $saved['forLine'] = '';
    if (($saved['signatoryTitle'] ?? '') === 'Senior Statistical Specialist') $saved['signatoryTitle'] = 'Chief Statistical Specialist';
    if (($saved['signatoryDesignation'] ?? '') === 'In-Charge of Office, RSSO 10') $saved['signatoryDesignation'] = 'Provincial Statistical Office - Misamis Oriental';
    if (isset($saved['footer']) && strpos($saved['footer'], 'rsso10.psa.gov.ph') !== false) {
        $saved['footer'] = "3rd Floor, Limketkai Module-2 BPO & Cyberpark Bldg., Rosario Crescent\nLimketkai Center, Brgy. 31, Cagayan de Oro City\nContact Number: 09565766106\nEmail: misamisoriental@psa.gov.ph";
    }
    // First-time values follow the marked Misamis Oriental PSO sample.
    $saved['footer'] = special_order_fixed_footer();
    $saved = array_merge($saved, special_order_locked_signatory($saved));
    $saved['office'] = system_office_letterhead(); // this system's office, not typed on the SO
    return array_merge([
        'office' => 'Misamis Oriental', 'to' => '', 'forLine' => '',
        'signatoryName' => 'MARIA LIZA M. BIGORNIA', 'signatoryTitle' => 'Chief Statistical Specialist', 'signatoryDesignation' => 'Provincial Statistical Office - Misamis Oriental',
        'initials' => '', 'preparedName' => '', 'preparedTitle' => '', 'routing' => '',
        'footer' => special_order_fixed_footer(),
    ], array_map('strval', $saved));
}

/* Everything on the SO, RTA and participants list that has no column of its own. */
function special_order_meta(?string $json): array
{
    $meta = $json ? (array) json_decode($json, true) : [];
    if (!array_key_exists('toManual', $meta)) {
        $oldTo = trim((string) ($meta['to'] ?? ''));
        $meta['toManual'] = $oldTo !== '' && !in_array($oldTo, ['ALL CONCERNED', 'ALL CONCERNED PSA RSSO 10 OFFICIALS AND EMPLOYEES'], true);
    }
    if (($meta['to'] ?? '') === 'ALL CONCERNED PSA RSSO 10 OFFICIALS AND EMPLOYEES' || ($meta['to'] ?? '') === 'ALL CONCERNED') $meta['toManual'] = false;
    if (($meta['forLine'] ?? '') === 'FOR THE REGIONAL DIRECTOR') $meta['forLine'] = '';
    if (($meta['signatoryDesignation'] ?? '') === 'In-Charge of Office, RSSO 10') $meta['signatoryDesignation'] = 'Provincial Statistical Office - Misamis Oriental';
    if (isset($meta['footer']) && strpos($meta['footer'], 'rsso10.psa.gov.ph') !== false) {
        $meta['footer'] = "3rd Floor, Limketkai Module-2 BPO & Cyberpark Bldg., Rosario Crescent\nLimketkai Center, Brgy. 31, Cagayan de Oro City\nContact Number: 09565766106\nEmail: misamisoriental@psa.gov.ph";
    }
    return array_merge([
        'refNo' => '', 'to' => '', 'toManual' => false, 'subject' => '', 'issueDate' => '', 'memoBody' => '', 'forLine' => '',
        'signatoryDesignation' => '', 'initials' => '', 'footer' => '', 'routing' => '',
        'vehicle' => 'none', 'plate' => '', 'driver' => '', 'transport' => '', 'personalPlate' => '', 'personalDriver' => '',
        'allowances' => true, 'meals' => true, 'incidental' => true, 'lodging' => false,
        'expenses' => false, 'otherExpenses' => false, 'terminal' => false, 'fuel' => false, 'others' => '',
        'preparedName' => '', 'preparedTitle' => '',
        'accommodation' => 'LIVE-OUT', 'travelTime' => 'INCLUSIVE',
    ], $meta);
}

/* The request an SO is managed from: the first requester's row (the "lead"). Other
   participants' rows point to it with so_group_id and share its document and signed copy. */
function special_order_row(int $id): array
{
    ensure_special_orders();
    $row = q("SELECT id, emp_id, status, start_date, end_date, purpose, destination, details, generated_at, signed_at, calendar_added, so_number, so_group_id,
                     so_reviewed_at, so_returned_at
              FROM employee_requests WHERE id = ? AND request_type = 'special_order'", [$id])->fetch();
    if (!$row) fail('That Special Order request no longer exists.', 404);
    if ($row['so_group_id'] !== null && !q('SELECT COUNT(*) FROM employee_requests WHERE id = ?', [$row['so_group_id']])->fetchColumn()) {
        // Its SO row was deleted (with that employee): this request stands on its own again.
        q('UPDATE employee_requests SET so_group_id = NULL WHERE id = ?', [$row['id']]);
        $row['so_group_id'] = null;
    }
    if ($row['so_group_id'] !== null) fail('This person is a participant of another Special Order. Open that Special Order instead.', 409);
    return $row;
}

/* The persons on a request, in order: the requester first, then the others they listed on the request
   form (or, once the secretary has generated the SO, everyone on it). Each is an employee from $state. */
function special_order_request_people(array $order, array $state): array
{
    $people = array_column($state['employees'], null, 'id');
    $ids = [(int) $order['empId']];
    foreach ((array) ($order['soMeta']['proposedParticipants'] ?? []) as $id) $ids[] = (int) $id;
    foreach ($state['employeeRequests'] as $r) {
        if ($r['type'] === 'special_order' && $r['groupId'] === $order['id']) $ids[] = (int) $r['empId'];
    }
    $out = [];
    foreach (array_unique($ids) as $id) if (isset($people[$id])) $out[] = $people[$id];
    return $out;
}

/* The lead and every participant row of one SO, with the employee's name and email. */
function special_order_participants(int $leadId): array
{
    return q("SELECT r.id, r.emp_id, r.emailed_at, e.first_name, e.last_name, e.email
              FROM employee_requests r JOIN employees e ON e.id = r.emp_id
              WHERE r.id = ? OR r.so_group_id = ? ORDER BY e.last_name, e.first_name", [$leadId, $leadId])->fetchAll();
}

/* Step 2: the employee fills in the SO/RTA and picks its participants, which sends it to the Secretary for review; saving again
   edits it until it's approved (authorize_action). Once it's sent, the Secretary can edit it until it is signed. */
function act_special_order_generate(array $in, array $user, ?array $logoUpload = null): array
{
    $row = special_order_row(int_in($in, 'id'));
    if ($row['status'] === 'rejected') fail('This request was declined, so no Special Order can be generated.');
    if ($row['signed_at']) fail('This Special Order is already signed. Upload a new signed copy instead of editing it.');
    $number = special_order_rich_input($in, 'soNumber', 40, false, 'SO number'); // left blank: the next number (or, once generated, the current one)
    $office = special_order_defaults()['office']; // the letterhead follows the system's office, not typed
    $body = special_order_rich_input($in, 'soBody', 4000, true, 'Order text');
    $locked = special_order_defaults(); // the signatory block is locked to the CSS, not typed
    $signatory = $locked['signatoryName'];
    $signatoryTitle = $locked['signatoryTitle'];
    $meta = [
        'refNo' => special_order_rich_input($in, 'refNo', 60, false, 'Reference No.'),
        'to' => '', 'toManual' => false, // TO follows the participants (special_order_document)
        'subject' => special_order_rich_input($in, 'subject', 255, true, 'Subject'),
        'issueDate' => special_order_rich_input($in, 'issueDate', 80, true, 'Date'),
        'memoBody' => special_order_rich_input($in, 'memoBody', 2000, true, 'Travel authority request'),
        'forLine' => special_order_rich_input($in, 'forLine', 80, false, 'Signing line'),
        'signatoryDesignation' => $locked['signatoryDesignation'],
        'initials' => special_order_rich_input($in, 'initials', 40, false, 'Initials'),
        'footer' => special_order_fixed_footer(),
        'vehicle' => one_of((string) ($in['vehicle'] ?? 'none'), ['none', 'official'], 'Vehicle'),
        'plate' => special_order_rich_input($in, 'plate', 40, false, 'Plate number'),
        'driver' => special_order_rich_input($in, 'driver', 120, false, 'Driver'),
        'transport' => special_order_rich_input($in, 'transport', 120, false, 'Mode of transportation'),
        'personalPlate' => special_order_rich_input($in, 'personalPlate', 40, false, 'Plate number (personal vehicle)'),
        'personalDriver' => special_order_rich_input($in, 'personalDriver', 120, false, 'Driver (personal vehicle)'),
        'allowances' => !empty($in['allowances']), 'meals' => !empty($in['meals']), 'incidental' => !empty($in['incidental']), 'lodging' => !empty($in['lodging']),
        'expenses' => !empty($in['expenses']), 'otherExpenses' => !empty($in['otherExpenses']), 'terminal' => !empty($in['terminal']), 'fuel' => !empty($in['fuel']),
        'othersOn' => !empty($in['othersOn']),
        'others' => special_order_rich_input($in, 'others', 120, false, 'Other expenses'),
        'preparedName' => special_order_rich_input($in, 'preparedName', 120, false, 'Prepared by'),
        'preparedTitle' => special_order_rich_input($in, 'preparedTitle', 120, false, 'Position of the preparer'),
        'routing' => special_order_rich_input($in, 'routing', 300, false, 'Routing slip'),
    ];
    // Participants: the requester always, plus everyone ticked. Each has their own accommodation and travel time.
    $chosen = array_values(array_unique(array_map('intval', array_filter((array) ($in['p'] ?? []), 'is_numeric'))));
    if (!in_array((int) $row['emp_id'], $chosen, true)) array_unshift($chosen, (int) $row['emp_id']);
    $meta['guests'] = special_order_guest_inputs($in);
    if (count($chosen) + count($meta['guests']) > 300) fail('A Special Order can list up to 300 participants.');
    $accommodation = (array) ($in['acc'] ?? []);
    $travelTime = (array) ($in['tt'] ?? []);
    $columns = function (int $empId) use ($accommodation, $travelTime): array {
        return [
            one_of((string) ($accommodation[$empId] ?? 'LIVE-OUT'), ['LIVE-OUT', 'LIVE-IN'], 'Accommodation'),
            one_of((string) ($travelTime[$empId] ?? 'INCLUSIVE'), ['INCLUSIVE', 'EXCLUSIVE'], 'Travel time'),
        ];
    };
    $names = [];
    // Already on this SO or proposed by the requester: kept whatever their type (special_order_check_type).
    $listed = array_map('intval', q('SELECT emp_id FROM employee_requests WHERE id = ? OR so_group_id = ?', [$row['id'], $row['id']])->fetchAll(PDO::FETCH_COLUMN));
    $listed = array_merge($listed, array_map('intval', (array) (special_order_meta((string) q('SELECT so_meta FROM employee_requests WHERE id = ?', [$row['id']])->fetchColumn())['proposedParticipants'] ?? [])));
    foreach ($chosen as $empId) {
        $employee = employee_exists($empId);
        if ($employee['status'] !== 'Active') fail(employee_display_name($employee) . ' is no longer active and cannot be a participant.');
        if (!in_array((int) $empId, $listed, true)) special_order_check_type($employee);
        $names[(string) $empId] = employee_display_name($employee);
    }
    foreach ($meta['guests'] as $g) $names[$g['key']] = $g['name'];
    // The travel dates can be set here too (e.g. the SO is made after the trip, when the employee forgot to
    // request it in time): past dates are allowed. Every participant's row takes them (below).
    $oldDetails = ['purpose' => $row['purpose'], 'destination' => (string) $row['destination'], 'start' => $row['start_date'], 'end' => $row['end_date'] ?: null];
    if (array_key_exists('start', $in)) {
        $row['start_date'] = date_in($in, 'start', true, 'Start date');
        $row['end_date'] = date_in($in, 'end', false, 'End date');
        if ($row['end_date'] !== null && $row['end_date'] < $row['start_date']) fail('End date must be on or after the start date.', 422, 'end');
        if ($row['end_date'] === $row['start_date']) $row['end_date'] = null;
    }
    $meta['days'] = special_order_day_groups($in, $names, (string) $row['start_date'], $row['end_date'] ? (string) $row['end_date'] : null);
    // The SO number. Only generated SOs hold one (requests don't), so only those are compared.
    $used = special_order_used_numbers((int) $row['id']);
    $numberText = special_order_plain_text($number);
    if (!$row['generated_at']) {
        // First generation: the number shown (the next in order), or one HR typed that nobody uses. If it was
        // taken meanwhile (another SO generated first), this SO simply gets the next free number.
        if ($numberText === '' || in_array($numberText, $used, true)) $number = $numberText = special_order_next_number((int) $row['id']);
    } elseif ($numberText === '') {
        $number = (string) $row['so_number'];
        $numberText = special_order_plain_text($number);
    } elseif (in_array($numberText, $used, true)) {
        fail('Another Special Order already uses number ' . $numberText . '. The next free number is ' . special_order_next_number((int) $row['id']) . '.', 422, 'soNumber');
    }
    $meta['refNo'] = special_order_matching_reference($meta['refNo'], $numberText);
    if ($meta['vehicle'] !== 'official') $meta['plate'] = $meta['driver'] = ''; // "Without official vehicle": nothing to print there
    else $meta['transport'] = $meta['personalPlate'] = $meta['personalDriver'] = ''; // and "With official vehicle": no other transport
    special_order_check_rta($meta);

    if (!empty($in['resetSoLogo'])) {
        q('UPDATE so_branding SET header_logo=NULL, header_logo_type=NULL WHERE id=1');
    } elseif ($logoUpload !== null) {
        $image = @getimagesizefromstring($logoUpload['bytes']);
        if (!$image || !in_array($image['mime'] ?? '', ['image/png', 'image/jpeg'], true)) {
            fail('The header logo must be a valid PNG or JPG image.', 422, 'soHeaderLogo');
        }
        q("INSERT INTO so_branding (id, header_logo, header_logo_type) VALUES (1, ?, ?)
           ON DUPLICATE KEY UPDATE header_logo=VALUES(header_logo), header_logo_type=VALUES(header_logo_type)", [$logoUpload['bytes'], $image['mime']]);
    }

    $leadId = (int) $row['id'];
    $staff = is_admin($user);
    if ($staff && !$row['generated_at']) fail(SO_UNSENT_REASON, 409);
    $accepted = $staff && $row['so_reviewed_at']; // already reviewed
    $sent = !$staff && (!$row['generated_at'] || $row['so_returned_at']);     // the employee sends it (again) for review
    db()->beginTransaction();
    [$acc, $tt] = $columns((int) $row['emp_id']);
    q("UPDATE employee_requests SET so_number=?, so_title='Special Order', so_office=?, so_body=?, signatory_name=?, signatory_title=?, so_meta=?,
         so_accommodation=?, so_travel_time=?, generated_at=COALESCE(generated_at, NOW()), generated_by=COALESCE(generated_by, ?) WHERE id=?",
        [$number, $office, $body, $signatory, $signatoryTitle, json_encode($meta), $acc, $tt, $user['id'], $leadId]);
    if ($accepted) special_order_accept($leadId, $user);
    if ($sent) q('UPDATE employee_requests SET so_submitted_at=NOW(), so_returned_at=NULL WHERE id=?', [$leadId]);
    q('UPDATE employee_requests SET start_date=?, end_date=? WHERE id=? OR so_group_id=?', [$row['start_date'], $row['end_date'], $leadId, $leadId]);
    special_order_follow_details($leadId, $oldDetails, ['start' => $row['start_date'], 'end' => $row['end_date']] + $oldDetails);
    $members = [];
    foreach (q('SELECT id, emp_id, so_added_by_hr FROM employee_requests WHERE so_group_id = ?', [$leadId])->fetchAll() as $m) $members[(int) $m['emp_id']] = $m;
    // Taken off the list: rows HR added are removed; an employee's own request stands alone again.
    foreach ($members as $empId => $m) {
        if (in_array($empId, $chosen, true)) continue;
        if ((int) $m['so_added_by_hr']) q('DELETE FROM employee_requests WHERE id = ?', [$m['id']]);
        else q('UPDATE employee_requests SET so_group_id=NULL, so_accommodation=NULL, so_travel_time=NULL WHERE id = ?', [$m['id']]);
    }
    foreach ($chosen as $empId) {
        if ($empId === (int) $row['emp_id']) continue;
        [$acc, $tt] = $columns($empId);
        if (isset($members[$empId])) {
            q('UPDATE employee_requests SET so_accommodation=?, so_travel_time=? WHERE id=?', [$acc, $tt, $members[$empId]['id']]);
            continue;
        }
        // Their own request for the same activity joins this SO; otherwise HR adds them.
        $own = q("SELECT id FROM employee_requests WHERE emp_id = ? AND request_type = 'special_order' AND so_group_id IS NULL
                  AND generated_at IS NULL AND status <> 'rejected' AND id <> ? AND start_date = ? ORDER BY id LIMIT 1",
            [$empId, $leadId, $row['start_date']])->fetchColumn();
        if ($own) {
            q("UPDATE employee_requests SET so_group_id=?, so_accommodation=?, so_travel_time=?, status='approved',
                 decision_role=COALESCE(decision_role, 'hr_admin'), decided_by_user_id=COALESCE(decided_by_user_id, ?), decided_at=COALESCE(decided_at, NOW())
               WHERE id=?", [$leadId, $acc, $tt, $user['id'], $own]);
        } else {
            q("INSERT INTO employee_requests (emp_id, request_type, purpose, destination, start_date, end_date, details, status,
                 decision_role, decided_by_user_id, decided_at, so_group_id, so_accommodation, so_travel_time, so_added_by_hr)
               VALUES (?, 'special_order', ?, ?, ?, ?, ?, 'approved', 'hr_admin', ?, NOW(), ?, ?, ?, 1)",
                [$empId, $row['purpose'], $row['destination'], $row['start_date'], $row['end_date'], $row['details'], $user['id'], $leadId, $acc, $tt]);
            request_actor_stamp('employee_requests', (int) db()->lastInsertId(), $user); // added to the SO by HR
        }
    }
    if ($staff) set_setting('soDefaults', [ // what the next SO starts with: the Secretary's, not each employee's
        'office' => $office, 'to' => $meta['to'], 'forLine' => $meta['forLine'], 'signatoryName' => $signatory, 'signatoryTitle' => $signatoryTitle,
        'signatoryDesignation' => $meta['signatoryDesignation'], 'initials' => $meta['initials'],
        'preparedName' => $meta['preparedName'], 'preparedTitle' => $meta['preparedTitle'], 'footer' => $meta['footer'], 'routing' => $meta['routing'],
    ]);
    special_order_record_revision($leadId, $user, 'generate');
    db()->commit();
    return ['id' => $leadId, 'participants' => count($chosen), 'sent' => $sent];
}

/* Marks an SO as reviewed (ready to print for the CSS) and its request as accepted. */
function special_order_accept(int $leadId, array $user): void
{
    q("UPDATE employee_requests SET so_reviewed_at=COALESCE(so_reviewed_at, NOW()), so_reviewed_name=COALESCE(so_reviewed_name, ?), so_returned_at=NULL,
         decision_role=IF(status='pending', 'hr_admin', decision_role), decided_by_user_id=IF(status='pending', ?, decided_by_user_id),
         decided_at=IF(status='pending', NOW(), decided_at), status='approved' WHERE id=?",
        [mb_substr(trim((string) ($user['name'] ?? '')), 0, 120), $user['id'], $leadId]);
}

/* Step 3: the Secretary (or a role that stands in: DOCUMENT_EDIT_ACTIONS, view-only roles can't) checked the SO: it can be
   printed for the CSS. $in['revision'] is the version they looked at, so an edit made meanwhile isn't approved unseen. */
function act_special_order_review(array $in, array $user): array
{
    $row = special_order_review_row($in);
    if ($row['so_reviewed_at']) fail('This Special Order was already approved for printing.', 409);
    $leadId = (int) $row['id'];
    $latest = (int) q('SELECT COALESCE(MAX(revision), 0) FROM so_revisions WHERE lead_id = ?', [$leadId])->fetchColumn();
    if (isset($in['revision']) && (int) $in['revision'] !== $latest) fail('This Special Order was changed after you opened it. Check the new version, then approve it.', 409);
    db()->beginTransaction();
    special_order_accept($leadId, $user);
    q('UPDATE employee_requests SET decided_at=NOW() WHERE id=? OR so_group_id=?', [$leadId, $leadId]); // everyone on it is told now
    special_order_record_revision($leadId, $user, 'review');
    db()->commit();
    return ['id' => $leadId];
}

/* Step 3, when something is wrong: back to the employee, with what to fix. Also after it was approved (e.g. the CSS found a
   mistake on the printed copy), until the signed copy is sent. */
function act_special_order_return(array $in, array $user): array
{
    $row = special_order_review_row($in);
    $note = str_in($in, 'note', 500, true, 'What to fix');
    if ($row['so_returned_at'] && !$row['so_reviewed_at']) fail('This Special Order was already returned to the employee.', 409);
    $leadId = (int) $row['id'];
    ensure_coe_scan_table();
    db()->beginTransaction();
    q('UPDATE employee_requests SET so_reviewed_at=NULL, so_reviewed_name=NULL, so_returned_at=NOW(), so_return_note=? WHERE id=?', [$note, $leadId]);
    q('DELETE FROM coe_scans WHERE request_id=?', [$leadId]); // a scan of the version being replaced
    special_order_record_revision($leadId, $user, 'return');
    db()->commit();
    return ['id' => $leadId];
}

function special_order_review_row(array $in): array
{
    $row = special_order_row(int_in($in, 'id'));
    if ($row['status'] === 'rejected') fail('This request was declined.', 409);
    if ($row['signed_at']) fail('This Special Order is already signed.', 409);
    if (!$row['generated_at']) fail(SO_UNSENT_REASON, 409);
    return $row;
}

/* Parts of the RTA that depend on a choice: "With official vehicle" needs the vehicle (plate number) and
   driver/s, "Without official vehicle" needs the mode of transportation, and a ticked "Others" needs what the expense is. Without them the SO could be signed with blanks.
   The editor checks the same before saving (assets/js/so-editor.js). */
function special_order_check_rta(array $meta): void
{
    if ($meta['vehicle'] === 'official') {
        if (special_order_plain_text((string) $meta['plate']) === '') fail('“With official vehicle” is ticked: choose the vehicle (Plate Number), or tick “Without official vehicle”.', 422, 'plate');
        if (special_order_plain_text((string) $meta['driver']) === '') fail('“With official vehicle” is ticked: add the driver/s, or tick “Without official vehicle”.', 422, 'driver');
    } elseif (special_order_plain_text((string) ($meta['transport'] ?? '')) === '') {
        fail('“Without official vehicle” is ticked: fill in the mode of transportation, or tick “With official vehicle”.', 422, 'transport');
    }
    if (!empty($meta['othersOn']) && special_order_plain_text((string) $meta['others']) === '') fail('“Others” is ticked: specify the other expense, or untick it.', 422, 'others');
}

function employee_display_name(array $employee): string
{
    return $employee['first_name'] . ' ' . $employee['last_name'];
}

/* Who can request a Special Order or travel on one: Regular, Co-Term and Contract of Service Worker
   employees. Job Order workers are left out for now, until the office settles how a running contract is
   checked. People already on an SO stay on it; the rule applies to whoever is added or requests. */
const SO_EMPLOYEE_TYPES = ['Regular', 'Co-Term', 'Contract of Service Worker'];

function special_order_type_allowed(array $employee): bool
{
    // A database row (emp_type) or an employee from the state (type).
    return in_array((string) ($employee['emp_type'] ?? $employee['type'] ?? ''), SO_EMPLOYEE_TYPES, true);
}

function special_order_types_text(): string
{
    return 'Regular, Co-Term and Contract of Service Worker';
}

/* Fails when a database employee row may not travel on a Special Order. */
function special_order_check_type(array $employee): void
{
    if (special_order_type_allowed($employee)) return;
    fail(employee_display_name($employee) . ' is ' . ($employee['emp_type'] === 'Job Order' ? 'a Job Order worker' : ($employee['emp_type'] ?: 'not a regular employee'))
        . '. Only ' . special_order_types_text() . ' employees can travel on a Special Order.', 422, 'p');
}

/* HR or the employee corrects a request's activity, venue, dates or notes before the SO is signed (the
   "Edit request" button, as on COE requests). Participants added to the SO share these details, so
   their rows are updated too. From the request form (persons=1), the employee can also change who is
   travelling, until the SO is filled in; after that, people are taken off in Edit SO. */
function act_special_order_update(array $in, array $user = []): array
{
    $row = special_order_row(int_in($in, 'id'));
    if (is_admin($user) && !$row['generated_at']) fail(SO_UNSENT_REASON, 409);
    if ($row['signed_at']) fail('This Special Order is already signed, so its details can no longer be changed.');
    $purpose = str_in($in, 'purpose', 160, true, 'Activity');
    $destination = str_in($in, 'destination', 160, false, 'Venue');
    $start = date_in($in, 'start', true, 'Start date');
    $end = date_in($in, 'end', false, 'End date');
    if ($end !== null && $end < $start) fail('End date must be on or after the start date.', 422, 'end');
    if ($end === $start) $end = null;
    $meta = null;
    if (!empty($in['persons']) && $row['generated_at']) {
        // The SO is prepared but not signed yet: the requester can still add people who decided to
        // come along. They join like people HR adds (LIVE-OUT, INCLUSIVE; HR can change or remove them
        // in Edit SO). Nobody is taken off here, since HR prepared the list. Untouched SO text, TO line
        // and RTA request paragraph follow the new list (special_order_document).
        $members = array_map('intval', q('SELECT emp_id FROM employee_requests WHERE id = ? OR so_group_id = ?', [$row['id'], $row['id']])->fetchAll(PDO::FETCH_COLUMN));
        $added = [];
        foreach ((array) ($in['p'] ?? []) as $id) if (is_numeric($id) && (int) $id > 0 && !in_array((int) $id, $members, true)) $added[] = (int) $id;
        $added = array_values(array_unique($added));
        if (count($members) + count($added) > 300) fail('A Special Order can list up to 300 participants.');
        foreach ($added as $empId) {
            $person = employee_exists($empId);
            if ($person['status'] !== 'Active') fail(employee_display_name($person) . ' is no longer active and cannot travel on this Special Order.', 422, 'p');
            special_order_check_type($person);
        }
        db()->beginTransaction();
        foreach ($added as $empId) {
            // Their own request for the same activity joins this SO; otherwise a row is added for them.
            $own = q("SELECT id FROM employee_requests WHERE emp_id = ? AND request_type = 'special_order' AND so_group_id IS NULL
                      AND generated_at IS NULL AND status <> 'rejected' AND id <> ? AND start_date = ? ORDER BY id LIMIT 1",
                [$empId, $row['id'], $row['start_date']])->fetchColumn();
            if ($own) {
                q("UPDATE employee_requests SET so_group_id=?, so_accommodation='LIVE-OUT', so_travel_time='INCLUSIVE', status='approved',
                     decision_role=COALESCE(decision_role, 'hr_admin'), decided_at=COALESCE(decided_at, NOW()) WHERE id=?", [$row['id'], $own]);
            } else {
                q("INSERT INTO employee_requests (emp_id, request_type, purpose, destination, start_date, end_date, details, status,
                     decision_role, decided_at, so_group_id, so_accommodation, so_travel_time, so_added_by_hr)
                   VALUES (?, 'special_order', ?, ?, ?, ?, ?, 'approved', 'hr_admin', NOW(), ?, 'LIVE-OUT', 'INCLUSIVE', 1)",
                    [$empId, $row['purpose'], $row['destination'], $row['start_date'], $row['end_date'], $row['details'], $row['id']]);
                request_actor_stamp('employee_requests', (int) db()->lastInsertId(), $user); // whoever added them to the SO
            }
        }
        q('UPDATE employee_requests SET purpose=?, destination=?, start_date=?, end_date=?, details=? WHERE id=? OR so_group_id=?',
            [$purpose, $destination, $start, $end, str_in($in, 'details', 1000, false, 'Notes'), $row['id'], $row['id']]);
        special_order_record_revision((int) $row['id'], $user, $added ? 'add' : 'update');
        db()->commit();
        return ['id' => (int) $row['id'], 'added' => count($added)];
    }
    if (!empty($in['persons'])) {
        $proposed = [(int) $row['emp_id']];
        foreach ((array) ($in['p'] ?? []) as $id) if (is_numeric($id) && (int) $id > 0) $proposed[] = (int) $id;
        $proposed = array_values(array_unique($proposed));
        if (count($proposed) > 300) fail('A Special Order can list up to 300 participants.');
        $meta = special_order_meta((string) q('SELECT so_meta FROM employee_requests WHERE id = ?', [$row['id']])->fetchColumn());
        $wasProposed = array_map('intval', (array) ($meta['proposedParticipants'] ?? []));
        $meta['proposedParticipants'] = [];
        foreach ($proposed as $empId) {
            $person = employee_exists($empId);
            if ($person['status'] !== 'Active') fail(employee_display_name($person) . ' is no longer active and cannot travel on this Special Order.', 422, 'p');
            if (!in_array($empId, $wasProposed, true)) special_order_check_type($person);
            $meta['proposedParticipants'][] = $empId;
            $meta['proposedAccommodation'][$empId] = $meta['proposedAccommodation'][$empId] ?? 'LIVE-OUT';
            $meta['proposedTravelTime'][$empId] = $meta['proposedTravelTime'][$empId] ?? 'INCLUSIVE';
        }
        foreach (['proposedAccommodation', 'proposedTravelTime'] as $key) $meta[$key] = array_intersect_key($meta[$key], array_flip($proposed));
    }
    q('UPDATE employee_requests SET purpose=?, destination=?, start_date=?, end_date=?, details=? WHERE id=? OR so_group_id=?',
        [$purpose, $destination, $start, $end, str_in($in, 'details', 1000, false, 'Notes'), $row['id'], $row['id']]);
    if ($meta !== null) q('UPDATE employee_requests SET so_meta=? WHERE id=?', [json_encode($meta, JSON_UNESCAPED_UNICODE), $row['id']]);
    special_order_follow_details((int) $row['id'],
        ['purpose' => $row['purpose'], 'destination' => (string) $row['destination'], 'start' => $row['start_date'], 'end' => $row['end_date'] ?: null],
        ['purpose' => $purpose, 'destination' => $destination, 'start' => $start, 'end' => $end]);
    special_order_record_revision((int) $row['id'], $user, 'update');
    return ['id' => (int) $row['id']];
}

/* After the activity, venue or dates change (e.g. an SO made after the trip, when the employee forgot to
   request it in time): the SO text and the RTA request paragraph the system wrote follow the new details;
   text someone rewrote is kept. Day groups that no longer fit the dates are dropped (everyone travels on
   every day again, until the groups are set anew in Edit SO). */
function special_order_follow_details(int $leadId, array $old, array $new): void
{
    $keys = ['purpose', 'destination', 'start', 'end'];
    if (array_intersect_key($old, array_flip($keys)) == array_intersect_key($new, array_flip($keys))) return;
    $r = q('SELECT r.so_body, r.so_meta, r.signed_at, e.first_name, e.last_name FROM employee_requests r JOIN employees e ON e.id = r.emp_id WHERE r.id = ?', [$leadId])->fetch();
    if (!$r || $r['signed_at']) return;
    $body = (string) $r['so_body'];
    if ($body !== '' && special_order_body_is_auto($body, $old)) {
        $travelTime = strpos(special_order_flat_text($body), 'EXCLUSIVE OF TRAVEL TIME') !== false ? 'EXCLUSIVE' : 'INCLUSIVE';
        $body = special_order_default_body([['type' => 'Regular']], $new, $travelTime); // shown for the actual participants (special_order_document)
    }
    $meta = special_order_meta((string) $r['so_meta']);
    if (($meta['memoBody'] ?? '') !== '' && special_order_memo_is_auto((string) $meta['memoBody'], $old, [])) {
        $meta['memoBody'] = special_order_memo_body($new, [['firstName' => $r['first_name'], 'lastName' => $r['last_name']]]);
    }
    $last = $new['end'] ?: $new['start'];
    foreach ((array) ($meta['days'] ?? []) as $g) {
        if (($g['start'] ?? '') < $new['start'] || ($g['end'] ?? $g['start'] ?? '') > $last) { $meta['days'] = []; break; }
    }
    q('UPDATE employee_requests SET so_body = ?, so_meta = ? WHERE id = ?', [$body, json_encode($meta, JSON_UNESCAPED_UNICODE), $leadId]);
}

/* Step 3 and 4: the signed copy is stored on the SO, emailed to every participant and put on the calendar. */
function act_special_order_sign(array $in, array $user, ?array $file): array
{
    $row = special_order_row(int_in($in, 'id'));
    if (!$row['generated_at'] || !$row['so_reviewed_at']) fail('Check this Special Order and approve it for printing first, then send the signed copy.');
    if ($row['status'] === 'rejected') fail('This request was declined.');
    $leadId = (int) $row['id'];
    ensure_coe_scan_table();
    $revision = str_in($in, 'draftRevision', 32, false);
    if ($revision !== '') $file = coe_scan_draft($leadId, $revision); // scanned with a phone (api/lib/coe-scan.php)
    if (!$file) fail('Choose the scanned signed Special Order (PDF, JPG or PNG).', 422, 'signedFile');
    q('UPDATE employee_requests SET signed_file=?, signed_file_name=?, signed_file_type=?, signed_by=? WHERE id=?',
        [$file['bytes'], $file['name'], $file['type'], $user['id'], $leadId]);
    q("UPDATE employee_requests SET signed_at=NOW(), status='approved', decision_role=COALESCE(decision_role, 'hr_admin'),
         decided_by_user_id=COALESCE(decided_by_user_id, ?), decided_at=COALESCE(decided_at, NOW()) WHERE id=? OR so_group_id=?",
        [$user['id'], $leadId, $leadId]);
    q('DELETE FROM coe_scans WHERE request_id=?', [$leadId]);
    special_order_record_revision($leadId, $user, 'sign');
    $added = 0;
    if (!(int) $row['calendar_added']) {
        $added = special_order_add_to_calendar($leadId);
        q('UPDATE employee_requests SET calendar_added=1 WHERE id=?', [$leadId]);
    }
    return ['calendarDays' => $added] + special_order_send($leadId, false);
}

/* "Send email": to the participants who haven't received it yet, or to everyone again when all have. */
function act_special_order_email(array $in): array
{
    $row = special_order_row(int_in($in, 'id'));
    if (!$row['signed_at']) fail('Upload the signed Special Order before emailing it.');
    return special_order_send((int) $row['id'], true);
}

/* One calendar entry per day of the activity (up to 31 days), during office hours, with the
   activity and the participant's name (or how many participants, with their names in the detail).
   Everyone sees it, so the whole office knows who is out on the assignment. */
function special_order_add_to_calendar(int $leadId): int
{
    ensure_announcements(); // adds events.for_employees on older databases
    $r = q('SELECT so_number, purpose, destination, start_date, end_date FROM employee_requests WHERE id = ?', [$leadId])->fetch();
    if (!$r) return 0;
    $r['so_number'] = special_order_plain_text((string) $r['so_number']); // the editor stores it as formatted text
    $names = array_map(function ($p) { return $p['first_name'] . ' ' . $p['last_name']; }, special_order_participants($leadId));
    $settings = settings();
    $title = count($names) === 1
        ? 'SO ' . $r['so_number'] . ' · ' . $names[0] . ' — ' . $r['purpose']
        : 'SO ' . $r['so_number'] . ' · ' . $r['purpose'] . ' (' . count($names) . ' participants)';
    $detail = ($r['destination'] !== '' ? $r['destination'] . ' · ' : '') . (count($names) === 1 ? 'Special Order ' . $r['so_number'] : implode(', ', $names));
    $title = mb_substr($title, 0, 160);
    $detail = mb_strlen($detail) > 255 ? mb_substr($detail, 0, 254) . '…' : $detail;
    $day = new DateTimeImmutable($r['start_date']);
    $last = new DateTimeImmutable($r['end_date'] ?: $r['start_date']);
    $n = 0;
    while ($day <= $last && $n < 31) {
        q("INSERT INTO events (event_date, start_time, end_time, title, detail, for_employees, source) VALUES (?,?,?,?,?,1,'special_order')",
            [$day->format('Y-m-d'), $settings['workStart'] ?: '08:00', $settings['workEnd'] ?: '17:00', $title, $detail]);
        $day = $day->modify('+1 day');
        $n++;
    }
    return $n;
}

/* Takes the entries special_order_add_to_calendar added off the calendar again (act_signed_copy_reopen). They're found by
   the SO's number at the start of their title, on its own days. */
function special_order_remove_from_calendar(int $leadId): void
{
    $r = q('SELECT so_number, start_date, end_date FROM employee_requests WHERE id = ?', [$leadId])->fetch();
    if (!$r) return;
    $prefix = 'SO ' . special_order_plain_text((string) $r['so_number']) . ' · ';
    q("DELETE FROM events WHERE source = 'special_order' AND event_date BETWEEN ? AND ? AND LEFT(title, ?) = ?",
        [$r['start_date'], $r['end_date'] ?: $r['start_date'], mb_strlen($prefix), $prefix]);
}

/* Emails the signed copy to each participant. A mail problem never undoes the upload: it is
   recorded on that person's row so the secretary can fix the settings and press "Send email". */
function special_order_send(int $leadId, bool $pendingOnly): array
{
    $doc = q('SELECT so_number, purpose, start_date, end_date, signed_file, signed_file_name, signed_file_type FROM employee_requests WHERE id = ?', [$leadId])->fetch();
    $doc['so_number'] = special_order_plain_text((string) $doc['so_number']); // the editor stores it as formatted text
    $participants = special_order_participants($leadId);
    $targets = $pendingOnly ? array_values(array_filter($participants, function ($p) { return !$p['emailed_at']; })) : $participants;
    if (!$targets) $targets = $participants; // everyone already has it: send it again
    $subject = 'Special Order No. ' . $doc['so_number'] . ' — ' . $doc['purpose'];
    $sent = 0;
    $error = null;
    foreach ($targets as $p) {
        $message = 'Hello ' . $p['first_name'] . ' ' . $p['last_name'] . ",\n\nAttached is the signed Special Order No. " . $doc['so_number']
            . ' for the ' . $doc['purpose'] . ' (' . special_order_dates($doc['start_date'], $doc['end_date']) . ").\n\n"
            . "You can also view it any time in PSA HRMS under Special Orders.\n\nThank you.";
        $failed = trim((string) ($p['email'] ?? '')) === '' ? 'No work email on file.' : special_order_mail((string) $p['email'], $subject, $message, [
            'name' => $doc['signed_file_name'] ?: 'special-order.pdf', 'type' => $doc['signed_file_type'], 'bytes' => $doc['signed_file'],
        ]);
        if ($failed === null) {
            $sent++;
            q('UPDATE employee_requests SET emailed_at=NOW(), email_error=NULL WHERE id=?', [$p['id']]);
        } else {
            $error = $error ?? $failed;
            q('UPDATE employee_requests SET email_error=? WHERE id=?', [mb_substr($failed, 0, 255), $p['id']]);
            if (strpos($failed, 'not set up') !== false || strpos($failed, 'cURL') !== false) {
                // Nothing will go through until the mail settings are fixed: record it for the rest and stop.
                foreach ($targets as $rest) if (!$rest['emailed_at']) q('UPDATE employee_requests SET email_error=? WHERE id=? AND emailed_at IS NULL', [$failed, $rest['id']]);
                break;
            }
        }
    }
    return ['sent' => $sent, 'total' => count($targets), 'emailError' => $error,
            'email' => count($targets) === 1 ? $targets[0]['email'] : null];
}

/* Returns null when sent, or why it wasn't. Uses the same senders as employee onboarding
   (Gmail first, then Resend), configured in api/config.php. */
function special_order_mail(string $to, string $subject, string $text, ?array $attachment = null): ?string
{
    // Also used without an attachment, for notices such as new-message alerts (messages.php).
    if (!function_exists('curl_init')) return 'Email needs the PHP cURL extension.';
    $gmail = defined('GMAIL_SMTP_USER') && GMAIL_SMTP_USER !== '';
    $resend = defined('RESEND_API_KEY') && trim(RESEND_API_KEY) !== '' && defined('EMPLOYEE_MAIL_FROM') && trim(EMPLOYEE_MAIL_FROM) !== '';
    if (!$gmail && !$resend) return 'Email is not set up yet. Add a Gmail or Resend sender in api/config.php.';

    if ($gmail) {
        $sender = GMAIL_SMTP_USER;
        $boundary = 'so-' . bin2hex(random_bytes(12));
        $headers = ['Date: ' . date(DATE_RFC2822), "From: PSA HRMS <$sender>", "To: <$to>", 'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=', 'MIME-Version: 1.0'];
        if ($attachment === null) {
            $payload = implode("\r\n", array_merge($headers, ['Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: base64', '', chunk_split(base64_encode($text))]));
        } else {
            $file = str_replace(['"', "\r", "\n"], '', $attachment['name']);
            $payload = implode("\r\n", array_merge($headers, [
                "Content-Type: multipart/mixed; boundary=\"$boundary\"",
                '',
                "--$boundary",
                'Content-Type: text/plain; charset=UTF-8',
                'Content-Transfer-Encoding: base64',
                '',
                chunk_split(base64_encode($text)),
                "--$boundary",
                'Content-Type: ' . $attachment['type'] . "; name=\"$file\"",
                "Content-Disposition: attachment; filename=\"$file\"",
                'Content-Transfer-Encoding: base64',
                '',
                chunk_split(base64_encode($attachment['bytes'])),
                "--$boundary--",
                '',
            ]));
        }
        $offset = 0;
        $request = curl_init('smtp://smtp.gmail.com:587');
        curl_setopt_array($request, [
            CURLOPT_USE_SSL => CURLUSESSL_ALL,
            CURLOPT_USERNAME => $sender,
            CURLOPT_PASSWORD => str_replace(' ', '', (string) (defined('GMAIL_SMTP_APP_PASSWORD') ? GMAIL_SMTP_APP_PASSWORD : '')),
            CURLOPT_MAIL_FROM => "<$sender>",
            CURLOPT_MAIL_RCPT => ["<$to>"],
            CURLOPT_UPLOAD => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_READFUNCTION => function ($handle, $stream, int $length) use ($payload, &$offset): string {
                $chunk = substr($payload, $offset, $length);
                $offset += strlen($chunk);
                return $chunk;
            },
        ]);
        $sent = curl_exec($request);
        $status = (int) curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        curl_close($request);
        return $sent === false || $status < 200 || $status >= 300 ? 'Gmail did not accept the email. Check the sender settings.' : null;
    }

    $request = curl_init('https://api.resend.com/emails');
    curl_setopt_array($request, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . RESEND_API_KEY, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['from' => EMPLOYEE_MAIL_FROM, 'to' => [$to], 'subject' => $subject, 'text' => $text]
            + ($attachment === null ? [] : ['attachments' => [['filename' => $attachment['name'], 'content' => base64_encode($attachment['bytes'])]]])),
    ]);
    $body = curl_exec($request);
    $status = (int) curl_getinfo($request, CURLINFO_HTTP_CODE);
    curl_close($request);
    return $status < 200 || $status >= 300 || !is_string($body) || empty(json_decode($body, true)['id'])
        ? 'The mail service did not accept the email. Check the address or mail settings.' : null;
}

/* The signed copy: HR, or any participant of that Special Order. $id may be the SO's row or a participant's. */
function special_order_file_for(array $user, int $id): ?array
{
    ensure_special_orders();
    $leadId = q("SELECT COALESCE(so_group_id, id) FROM employee_requests WHERE id = ? AND request_type = 'special_order'", [$id])->fetchColumn();
    if (!$leadId) return null;
    $row = q('SELECT signed_file, signed_file_name, signed_file_type FROM employee_requests WHERE id = ? AND signed_file IS NOT NULL', [$leadId])->fetch();
    if (!$row) return null;
    if (!is_admin($user)) {
        $mine = q('SELECT COUNT(*) FROM employee_requests WHERE (id = ? OR so_group_id = ?) AND emp_id = ?', [$leadId, $leadId, (int) ($user['employeeId'] ?? 0)])->fetchColumn();
        if (!$mine) return null;
    }
    return $row;
}

function special_order_email_message(array $result): string
{
    if ($result['sent'] === $result['total']) {
        return $result['total'] === 1 ? 'Emailed to ' . $result['email'] . '.' : 'Emailed to all ' . $result['total'] . ' participants.';
    }
    $text = $result['sent'] ? 'Emailed to ' . $result['sent'] . ' of ' . $result['total'] . ' participants. ' : 'It was not emailed: ';
    return $text . $result['emailError'];
}

function special_order_message(array $result): string
{
    $text = 'Signed Special Order saved';
    if (!empty($result['calendarDays'])) $text .= ' and added to the calendar';
    return $text . '. ' . special_order_email_message($result);
}

/* ---------- Revision history ----------
   Every save of an SO (Edit SO, the request's details, people added, the signed copy) records a revision: a
   snapshot of the SO as saved, who saved it and what changed since the revision before. HR sees the list in the
   SO's details and can open any revision as it was (special-order-print?id=…&rev=…). */
function ensure_so_revisions(): void
{
    static $checked = false;
    if ($checked) return;
    // Check first: CREATE TABLE, even "IF NOT EXISTS", silently commits an open transaction.
    if (!q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = 'so_revisions'", [DB_NAME])->fetchColumn()) q("CREATE TABLE so_revisions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        lead_id INT NOT NULL,
        revision INT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        user_id INT NULL,
        user_name VARCHAR(120) NOT NULL DEFAULT '',
        action VARCHAR(20) NOT NULL,
        changes VARCHAR(1000) NOT NULL DEFAULT '',
        snapshot MEDIUMTEXT NOT NULL,
        UNIQUE KEY uq_so_revision (lead_id, revision)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $checked = true;
}

const SO_REVISION_ACTIONS = ['request' => 'Requested', 'generate' => 'Saved the SO', 'update' => 'Edited the request', 'add' => 'Added people', 'sign' => 'Uploaded the signed copy', 'reopen' => 'Reopened it',
    'review' => 'Approved for printing', 'return' => 'Returned to the employee'];

/* The SO as it is now in the database: its own row, and every person on it with their accommodation and travel time. */
function special_order_snapshot(int $leadId): array
{
    $r = q('SELECT emp_id, so_number, so_office, so_body, so_meta, signatory_name, signatory_title, purpose, destination, start_date, end_date,
                   details, generated_at, signed_at, so_reviewed_at, so_returned_at FROM employee_requests WHERE id = ?', [$leadId])->fetch();
    if (!$r) return [];
    $people = [];
    foreach (q("SELECT r.id, r.emp_id, r.so_accommodation, r.so_travel_time, e.first_name, e.last_name FROM employee_requests r
                JOIN employees e ON e.id = r.emp_id WHERE r.id = ? OR r.so_group_id = ? ORDER BY r.id", [$leadId, $leadId])->fetchAll() as $p) {
        $people[] = ['id' => (int) $p['id'], 'empId' => (int) $p['emp_id'], 'name' => $p['first_name'] . ' ' . $p['last_name'],
            'accommodation' => $p['so_accommodation'] ?: 'LIVE-OUT', 'travelTime' => $p['so_travel_time'] ?: 'INCLUSIVE'];
    }
    $meta = special_order_meta((string) $r['so_meta']);
    foreach ((array) ($meta['proposedParticipants'] ?? []) as $empId) { // a request not prepared yet: the people the requester listed
        $empId = (int) $empId;
        if (in_array($empId, array_column($people, 'empId'), true)) continue;
        $e = q('SELECT first_name, last_name FROM employees WHERE id = ?', [$empId])->fetch();
        if ($e) $people[] = ['id' => 0, 'empId' => $empId, 'name' => $e['first_name'] . ' ' . $e['last_name'], 'proposed' => true,
            'accommodation' => $meta['proposedAccommodation'][$empId] ?? 'LIVE-OUT', 'travelTime' => $meta['proposedTravelTime'][$empId] ?? 'INCLUSIVE'];
    }
    return [
        'empId' => (int) $r['emp_id'], 'number' => (string) $r['so_number'], 'office' => (string) $r['so_office'], 'body' => (string) $r['so_body'],
        'meta' => $meta, 'signatoryName' => (string) $r['signatory_name'], 'signatoryTitle' => (string) $r['signatory_title'],
        'purpose' => (string) $r['purpose'], 'destination' => (string) $r['destination'], 'start' => (string) $r['start_date'], 'end' => (string) $r['end_date'],
        'details' => (string) $r['details'], 'generatedAt' => $r['generated_at'], 'signedAt' => $r['signed_at'], 'reviewedAt' => $r['so_reviewed_at'], 'returnedAt' => $r['so_returned_at'], 'people' => $people,
    ];
}

/* What changed between two snapshots, in words ("SO text", "Travel dates: December 1-4, 2026 → December 7-11, 2026"). */
function special_order_revision_changes(array $old, array $new): array
{
    $text = function ($v) { return trim(preg_replace('/\s+/u', ' ', special_order_plain_text((string) $v))); };
    $changes = [];
    $short = function (string $label, $a, $b) use (&$changes, $text) {
        $a = $text($a); $b = $text($b);
        if ($a === $b) return;
        $changes[] = mb_strlen($a) <= 60 && mb_strlen($b) <= 60 ? $label . ': ' . ($a === '' ? '(blank)' : $a) . ' → ' . ($b === '' ? '(blank)' : $b) : $label;
    };
    $long = function (string $label, $a, $b) use (&$changes, $text) { if ($text($a) !== $text($b)) $changes[] = $label; };
    $om = $old['meta'] ?? []; $nm = $new['meta'] ?? [];
    $short('SO number', $old['number'] ?? '', $new['number'] ?? '');
    $short('Reference No.', $om['refNo'] ?? '', $nm['refNo'] ?? '');
    $short('Activity', $old['purpose'] ?? '', $new['purpose'] ?? '');
    $short('Venue', $old['destination'] ?? '', $new['destination'] ?? '');
    $dates = function ($s) { return ($s['start'] ?? '') === '' ? '' : special_order_dates_text($s['start'], ($s['end'] ?? '') ?: null); };
    $short('Travel dates', $dates($old), $dates($new));
    $short('Date', $om['issueDate'] ?? '', $nm['issueDate'] ?? '');
    $long('Subject', $om['subject'] ?? '', $nm['subject'] ?? '');
    $long('SO text', $old['body'] ?? '', $new['body'] ?? '');
    $long('RTA paragraph', $om['memoBody'] ?? '', $nm['memoBody'] ?? '');
    $long('Notes', $old['details'] ?? '', $new['details'] ?? '');
    $group = function (string $label, array $keys) use (&$changes, $om, $nm, $text) {
        foreach ($keys as $k) {
            if ($text(is_bool($om[$k] ?? null) ? (int) $om[$k] : ($om[$k] ?? '')) !== $text(is_bool($nm[$k] ?? null) ? (int) $nm[$k] : ($nm[$k] ?? ''))) { $changes[] = $label; return; }
        }
    };
    $group('Vehicle / transportation', ['vehicle', 'plate', 'driver', 'transport', 'personalPlate', 'personalDriver']);
    $group('Expenses', ['allowances', 'meals', 'incidental', 'lodging', 'expenses', 'otherExpenses', 'terminal', 'fuel', 'othersOn', 'others']);
    $group('Prepared by', ['preparedName', 'preparedTitle', 'initials', 'forLine']);
    $group('Routing slip', ['routing']);
    if (json_encode($om['days'] ?? []) !== json_encode($nm['days'] ?? [])) $changes[] = 'Day groups';
    // People: who joined or left, and whose accommodation or travel time changed.
    $names = function (array $s) {
        $list = [];
        foreach ($s['people'] ?? [] as $p) $list['e' . $p['empId']] = $p;
        foreach ((array) ($s['meta']['guests'] ?? []) as $g) if (!empty($g['key'])) $list['g' . $g['key']] = ['name' => $g['name'] ?? '', 'office' => $g['office'] ?? '', 'title' => $g['title'] ?? ''];
        return $list;
    };
    $was = $names($old); $now = $names($new);
    $added = array_diff_key($now, $was); $removed = array_diff_key($was, $now);
    if ($added) $changes[] = 'Added ' . implode(', ', array_column($added, 'name'));
    if ($removed) $changes[] = 'Removed ' . implode(', ', array_column($removed, 'name'));
    foreach (array_intersect_key($now, $was) as $k => $p) {
        $before = $was[$k];
        $what = [];
        foreach (['accommodation' => 'accommodation', 'travelTime' => 'travel time', 'office' => 'office', 'title' => 'position'] as $key => $label) {
            if (($p[$key] ?? '') !== ($before[$key] ?? '')) $what[] = $label . ' ' . (($before[$key] ?? '') ?: '(blank)') . ' → ' . (($p[$key] ?? '') ?: '(blank)');
        }
        if ($what) $changes[] = $p['name'] . ': ' . implode(', ', $what);
    }
    if (array_key_exists('reviewedAt', $old)) { // not in versions from before the review
        if (empty($old['reviewedAt']) && !empty($new['reviewedAt'])) $changes[] = 'Checked and approved for printing';
        if (empty($old['returnedAt']) && !empty($new['returnedAt'])) $changes[] = 'Returned to the employee to fix';
        if (!empty($old['returnedAt']) && empty($new['returnedAt']) && empty($new['reviewedAt'])) $changes[] = 'Sent to the Secretary again';
    }
    if (empty($old['signedAt']) && !empty($new['signedAt'])) $changes[] = 'Signed copy uploaded';
    if (!empty($old['signedAt']) && empty($new['signedAt'])) $changes[] = 'Reopened to replace the signed copy';
    return $changes;
}

/* Records the SO as just saved, unless nothing changed since the last revision. */
function special_order_record_revision(int $leadId, array $user, string $action): void
{
    ensure_so_revisions();
    $snapshot = special_order_snapshot($leadId);
    if (!$snapshot) return;
    $last = q('SELECT revision, snapshot FROM so_revisions WHERE lead_id = ? ORDER BY revision DESC LIMIT 1', [$leadId])->fetch();
    if ($last) {
        $changes = special_order_revision_changes((array) json_decode((string) $last['snapshot'], true), $snapshot);
        if (!$changes) return;
        $summary = implode(' · ', $changes);
    } else {
        $summary = $action === 'request' ? 'Request submitted' : 'First recorded version'; // SOs from before the history began start here
    }
    $name = trim((string) ($user['name'] ?? '')) ?: (string) (q('SELECT display_name FROM users WHERE id = ?', [(int) ($user['id'] ?? 0)])->fetchColumn() ?: '');
    q('INSERT INTO so_revisions (lead_id, revision, user_id, user_name, action, changes, snapshot) VALUES (?, ?, ?, ?, ?, ?, ?)', [
        $leadId, ($last ? (int) $last['revision'] : 0) + 1, ((int) ($user['id'] ?? 0)) ?: null, mb_substr($name, 0, 120), $action,
        mb_strlen($summary) > 1000 ? mb_substr($summary, 0, 999) . '…' : $summary, json_encode($snapshot, JSON_UNESCAPED_UNICODE),
    ]);
}

/* The revisions of these SOs, newest first, by SO (lead_id). */
function special_order_revisions(array $leadIds): array
{
    $leadIds = array_values(array_unique(array_filter(array_map('intval', $leadIds))));
    if (!$leadIds) return [];
    ensure_so_revisions();
    $list = [];
    $rows = q('SELECT lead_id, revision, created_at, user_name, action, changes FROM so_revisions WHERE lead_id IN (' . implode(',', array_fill(0, count($leadIds), '?')) . ')
               ORDER BY lead_id, revision DESC', $leadIds)->fetchAll();
    foreach ($rows as $r) $list[(int) $r['lead_id']][] = $r;
    return $list;
}

/* $state and $order as they were at a revision, for special_order_document: the SO's own fields and its people. */
function special_order_at_revision(array $state, array $order, int $revision): ?array
{
    ensure_so_revisions();
    $row = q('SELECT revision, created_at, user_name, snapshot FROM so_revisions WHERE lead_id = ? AND revision = ?', [$order['id'], $revision])->fetch();
    if (!$row) return null;
    $s = (array) json_decode((string) $row['snapshot'], true);
    $order = array_merge($order, [
        'soNumber' => $s['number'] ?? '', 'soOffice' => $s['office'] ?? '', 'soBody' => $s['body'] ?? '', 'soMeta' => special_order_meta(json_encode($s['meta'] ?? [])),
        'signatoryName' => $s['signatoryName'] ?? '', 'signatoryTitle' => $s['signatoryTitle'] ?? '',
        'purpose' => $s['purpose'] ?? '', 'destination' => $s['destination'] ?? '', 'start' => $s['start'] ?? $order['start'], 'end' => ($s['end'] ?? '') ?: null,
        'details' => $s['details'] ?? '', 'generatedAt' => $s['generatedAt'] ?? $order['generatedAt'], 'signedAt' => $s['signedAt'] ?? null,
    ]);
    $requests = array_values(array_filter($state['employeeRequests'], function ($r) use ($order) { return $r['docId'] !== $order['id']; }));
    foreach ($s['people'] ?? [] as $p) {
        if (!empty($p['proposed'])) continue; // in soMeta['proposedParticipants']
        $person = ['accommodation' => $p['accommodation'], 'travelTime' => $p['travelTime']];
        $requests[] = (int) $p['empId'] === (int) $order['empId'] ? $person + $order
            : ['id' => (int) $p['id'], 'empId' => (int) $p['empId'], 'type' => 'special_order', 'docId' => $order['id'], 'groupId' => $order['id']] + $person;
    }
    // People no longer in the employee list are still named as they were.
    $known = array_column($state['employees'], 'id');
    foreach ($s['people'] ?? [] as $p) {
        if (in_array((int) $p['empId'], $known, true)) continue;
        $parts = explode(' ', $p['name'], 2);
        $state['employees'][] = ['id' => (int) $p['empId'], 'firstName' => $parts[0], 'lastName' => $parts[1] ?? '', 'title' => '', 'type' => '', 'department' => '', 'status' => 'Inactive'];
    }
    $state['employeeRequests'] = $requests;
    return ['state' => $state, 'order' => $order, 'revision' => (int) $row['revision'], 'savedAt' => $row['created_at'], 'savedBy' => $row['user_name']];
}
