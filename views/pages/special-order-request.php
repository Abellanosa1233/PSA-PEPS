<?php
/* Employee request: the office's paper form "Request for Special Order for Authority to Travel"
   (date of file, the persons travelling, purpose, date and place of travel, requested by and the
   approving officer). Next the employee fills in the SO/RTA made from it (special-order-edit); a printable
   copy of the request is at special-order-print?id=…&form=request. Any number of persons can travel on one SO.
   ?id=… opens the employee's own submitted request to edit it (specialorder.update). Before the SO is filled in
   everything can change; after, until the Secretary approves it for printing, the details can be corrected and more people added. */
$me = (int) $user['employeeId'];
$self = null;
foreach ($state['employees'] as $e) if ($e['id'] === $me) $self = $e;
$draft = $_SESSION['so_draft'] ?? [];
if (!(int) ($_GET['id'] ?? 0) && $self && !special_order_type_allowed($self)): ?>
    <div class="page-head"><div><h1>Request Special Order</h1></div></div>
    <p class="card web-message">Only <?= h(special_order_types_text()) ?> employees can request a Special Order. Contact your HR administrator if you need to travel on one.
        <a href="<?= h(page_url('special-orders')) ?>">Back to Special Orders</a></p>
    <?php return;
endif;
$editId = (int) ($_GET['id'] ?? 0);
$editing = null;
if ($editId) {
    foreach ($state['employeeRequests'] as $r) {
        if ($r['id'] === $editId && $r['type'] === 'special_order' && $r['empId'] === $me && $r['groupId'] === null) $editing = $r;
    }
    $editStage = $editing ? special_order_stage($editing) : '';
    if (!$editing || !in_array($editStage, ['requested', 'for_review', 'returned'], true)): ?>
        <div class="page-head"><div><h1>Edit Special Order request</h1></div></div>
        <p class="card web-message"><?= !$editing ? 'This request was not found.'
            : ($editStage === 'declined' ? 'This request was declined, so it can no longer be edited.'
            : ($editStage === 'for_signature' ? h(SO_REVIEWED_REASON) : 'This Special Order is already signed, so it can no longer be edited. Contact your HR administrator for changes.')) ?>
            <a href="<?= h(page_url('special-orders')) ?>">Back to Special Orders</a></p>
        <?php return;
    endif;
    if (!$draft) {
        // What was submitted, unless a failed save left what the employee typed.
        $draft = ['purpose' => $editing['purpose'], 'destination' => (string) $editing['destination'], 'start' => $editing['start'],
            'end' => (string) ($editing['end'] ?? ''), 'details' => (string) $editing['details'],
            'p' => $editStage === 'requested' ? array_map('strval', (array) ($editing['soMeta']['proposedParticipants'] ?? [])) : []];
    }
}
// On a prepared SO the people already on it are fixed (they're taken off in Edit SO); more can be added.
// Read from the database: an employee's own state only holds their team (scope_state_to_employee),
// but anyone in the office can travel with them. Only names and positions are used here.
$onSo = [];
$filled = $editing && $editStage !== 'requested';
if ($filled) {
    $onSo = array_map('intval', q("SELECT emp_id FROM employee_requests WHERE so_group_id = ? AND request_type = 'special_order' AND emp_id <> ?", [$editing['id'], $me])->fetchAll(PDO::FETCH_COLUMN));
}
$defaults = special_order_defaults();
$byId = [];
foreach (q("SELECT id, first_name, last_name, title, status, emp_type FROM employees ORDER BY last_name, first_name")->fetchAll() as $row) {
    $byId[(int) $row['id']] = ['id' => (int) $row['id'], 'firstName' => $row['first_name'], 'lastName' => $row['last_name'], 'title' => (string) $row['title'], 'status' => $row['status'], 'type' => $row['emp_type']];
}
$picked = array_values(array_filter(array_map('intval', (array) ($draft['p'] ?? [])), function ($id) use ($me) { return $id > 0 && $id !== $me; }));
// Who can travel with them: active Regular, Co-Term and COSW employees (special_order_type_allowed), and anyone already proposed.
$others = array_values(array_filter($byId, function ($e) use ($me, $onSo, $picked) {
    return $e['id'] !== $me && $e['status'] === 'Active' && !in_array($e['id'], $onSo, true) && (special_order_type_allowed($e) || in_array($e['id'], $picked, true));
}));
$selfName = $self ? employee_name($self) : (string) $user['name'];
$value = function (string $key, string $fallback = '') use ($draft): string { return (string) ($draft[$key] ?? $fallback); };
?>
<div class="employee-dashboard so-request-paper-page">
    <div class="page-head">
        <div>
            <h1><?= $editing ? 'Edit Special Order request' : 'Request Special Order' ?></h1>
            <p><?= $editing
                ? ($filled
                    ? 'Until the Secretary approves the SO for printing you can still correct the details and add people who will travel with you; they are added to the SO. To take someone off, use Edit SO.'
                    : 'Change anything on your request. It stays the same request: there is no need to submit a new one. Next, you fill in the SO.')
                : 'Step 1: fill in the Request for Special Order for Authority to Travel. Next, you check and complete the SO itself, then the Secretary reviews it.' ?></p>
        </div>
        <div class="actions"><a class="btn" href="<?= h(page_url('special-orders', ['clear' => 1])) ?>">Cancel</a></div>
    </div>

    <section class="card so-request-paper">
        <header class="so-request-paper-head">
            <img src="assets/psa-logo.svg" width="52" height="52" alt="">
            <div>
                <small>Republic of the Philippines</small>
                <strong>Philippine Statistics Authority</strong>
                <span><?= h(special_order_plain_text((string) $defaults['office']) ?: 'Misamis Oriental') ?></span>
            </div>
        </header>
        <h2>Request for Special Order for Authority to Travel</h2>

        <form method="post" class="so-request-paper-form">
            <?php hidden_inputs($editing
                ? ['_action' => 'specialorder.update', '_token' => $_SESSION['web_csrf'], 'id' => $editing['id'], 'persons' => 1]
                : ['_action' => 'employee.request.create', '_token' => $_SESSION['web_csrf'], 'empId' => $me, 'type' => 'special_order']); ?>
            <div class="so-paper-row">
                <span class="so-paper-label">Date of file</span>
                <span class="so-paper-value"><?= h(($editing ? new DateTimeImmutable($editing['createdAt']) : new DateTimeImmutable())->format('F j, Y')) ?></span>
            </div>
            <div class="so-paper-row">
                <span class="so-paper-label">Name/s of person/s</span>
                <div class="so-paper-value so-paper-names">
                    <span class="so-paper-name-self"><?= h(mb_strtoupper($selfName, 'UTF-8')) ?> <small>(you)</small></span>
                    <?php foreach ($onSo as $id): if (!isset($byId[$id])) continue; ?>
                        <span class="so-paper-name-self"><?= h(mb_strtoupper(employee_name($byId[$id]), 'UTF-8')) ?> <small>(on the SO)</small></span>
                    <?php endforeach; ?>
                    <?php foreach (array_merge($picked, $picked ? [] : [0]) as $chosenId): ?>
                        <select class="input" name="p[]" aria-label="Another person travelling (optional)" data-so-person>
                            <option value="">Add another person (optional)</option>
                            <?php foreach ($others as $e): ?>
                                <option value="<?= (int) $e['id'] ?>"<?= $chosenId === $e['id'] ? ' selected' : '' ?>><?= h(employee_name($e) . ($e['title'] ? ' — ' . $e['title'] : '')) ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php endforeach; ?>
                    <button class="btn sm so-paper-add" type="button" data-so-add-person><?= icon('plus', 14) ?> Add another person</button>
                    <small class="hint" data-so-people-hint>Up to <?= SO_NAMED_PEOPLE ?> names are written on the request. With <?= SO_NAMED_PEOPLE + 1 ?> or more persons, the printed request and the SO read “<?= h(mb_convert_case(special_order_all_concerned(), MB_CASE_LOWER, "UTF-8")) ?>” instead; HR still sees everyone you listed.</small>
                </div>
            </div>
            <label class="so-paper-row">
                <span class="so-paper-label">Purpose of travel *</span>
                <textarea class="input so-paper-value" name="purpose" rows="3" maxlength="160" required placeholder="e.g. Attend the 2027 Census of Population orientation"><?= h($value('purpose')) ?></textarea>
            </label>
            <div class="so-paper-row">
                <span class="so-paper-label">Date of travel *</span>
                <div class="so-paper-value so-paper-dates">
                    <label><span>From</span><input class="input" type="date" name="start" required value="<?= h($value('start', today())) ?>"></label>
                    <label><span>To <small>(if more than a day)</small></span><input class="input" type="date" name="end" value="<?= h($value('end')) ?>"></label>
                </div>
            </div>
            <label class="so-paper-row">
                <span class="so-paper-label">Place/places *</span>
                <input class="input so-paper-value" name="destination" maxlength="160" required value="<?= h($value('destination')) ?>" placeholder="e.g. Cagayan de Oro City; Gingoog City">
            </label>
            <label class="so-paper-row">
                <span class="so-paper-label">Notes for HR</span>
                <input class="input so-paper-value" name="details" maxlength="1000" value="<?= h($value('details')) ?>" placeholder="Optional: organizer, invitation or memo reference">
            </label>

            <div class="so-paper-sign">
                <div>
                    <span class="so-paper-label">Requested by</span>
                    <strong><?= h(mb_strtoupper($selfName, 'UTF-8')) ?></strong>
                    <small><?= h((string) ($self['title'] ?? '')) ?></small>
                </div>
                <div>
                    <span class="so-paper-label">Approved/Authorized by</span>
                    <strong><?= h(mb_strtoupper(special_order_plain_text((string) $defaults['signatoryName']), 'UTF-8')) ?></strong>
                    <small><?= h(special_order_plain_text((string) $defaults['signatoryTitle'])) ?></small>
                    <small><?= h(special_order_plain_text((string) $defaults['signatoryDesignation'])) ?></small>
                </div>
            </div>

            <div class="so-paper-actions">
                <a class="btn" href="<?= h(page_url('special-orders', ['clear' => 1])) ?>">Cancel</a>
                <button class="btn primary" type="submit"><?= $filled ? 'Save changes' : 'Next: fill in the SO' ?></button>
            </div>
        </form>
    </section>
</div>
<script>
    // "Add another person" adds one more name picker; a person already chosen is hidden from the other pickers.
    (function () {
        var form = document.querySelector('.so-request-paper-form');
        var add = form.querySelector('[data-so-add-person]');
        function pickers() { return Array.prototype.slice.call(form.querySelectorAll('[data-so-person]')); }
        function sync() {
            var chosen = pickers().map(function (s) { return s.value; }).filter(Boolean);
            pickers().forEach(function (s) {
                Array.prototype.forEach.call(s.options, function (o) { if (o.value) o.hidden = o.disabled = o.value !== s.value && chosen.indexOf(o.value) !== -1; });
            });
        }
        add.addEventListener('click', function () {
            var last = pickers().pop();
            var next = last.cloneNode(true);
            next.value = '';
            last.after(next);
            sync();
            next.focus();
        });
        form.addEventListener('change', function (event) { if (event.target.matches('[data-so-person]')) sync(); });
        sync();
    }());
</script>
