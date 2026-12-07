// Special Order editing on the document itself (HR's Generate SO/RTA, and the employee's
// Request Special Order). Text typed in place ([data-name]) is copied into hidden fields when the
// form is sent; the RTA's FOR block follows the signatory typed on page 1; participants are added
// and removed in the list of official participants.
(function () {
  function emptyBlock(element) {
    return !!element && /^(DIV|P)$/.test(element.tagName) && !element.textContent.trim() && !element.querySelector('img,table,hr');
  }
  function currentBlock(field) {
    var selection = window.getSelection();
    if (!selection || !selection.rangeCount) return null;
    var node = selection.getRangeAt(0).startContainer;
    var element = node.nodeType === 1 ? node : node.parentElement;
    while (element && element !== field) {
      if (/^(DIV|P)$/.test(element.tagName) && element.parentElement === field) return element;
      element = element.parentElement;
    }
    return null;
  }
  function hasTooManyBlankLines(field) {
    var block = currentBlock(field);
    if (block && emptyBlock(block) && emptyBlock(block.previousElementSibling)) return true;
    var html = field.innerHTML.toLowerCase();
    var breaks = html.match(/(?:<br\s*\/?\s*>\s*)+$/);
    return !!(breaks && (breaks[0].match(/<br\b/g) || []).length >= 3);
  }

  document.querySelectorAll('form[data-so-editor]').forEach(function (form) {
    var lastEditor = null;
    if (form.hasAttribute('data-so-requester')) {
      var detailsDialog = form.querySelector('#so-request-details-dialog');
      var openDetails = form.querySelector('[data-open-so-request-details]');
      var closeDetails = form.querySelectorAll('[data-close-so-request-details]');
      if (detailsDialog && openDetails) {
        openDetails.addEventListener('click', function () {
          if (!detailsDialog.open) detailsDialog.showModal();
        });
        Array.prototype.forEach.call(closeDetails, function (button) {
          button.addEventListener('click', function () { detailsDialog.close(); });
        });
        form.addEventListener('invalid', function (event) {
          if (detailsDialog.contains(event.target) && !detailsDialog.open) detailsDialog.showModal();
        }, true);
        detailsDialog.addEventListener('close', function () { openDetails.focus(); });
      }
    }
    form.addEventListener('focusin', function (event) {
      var field = event.target.closest && event.target.closest('.so-edit[data-name]');
      if (field) lastEditor = field;
    });
    // One-line fields: Enter doesn't add a line break.
    form.addEventListener('keydown', function (event) {
      var field = event.target.closest && event.target.closest('.so-edit[data-name]');
      if (!field || event.key !== 'Enter') return;
      if (!['soBody', 'memoBody', 'to'].includes(field.dataset.name) || hasTooManyBlankLines(field)) event.preventDefault();
    });

    var savedRange = null;
    document.addEventListener('selectionchange', function () {
      var selection = window.getSelection();
      if (selection && selection.rangeCount && form.contains(selection.getRangeAt(0).commonAncestorContainer)) savedRange = selection.getRangeAt(0).cloneRange();
    });
    function restoreEditorSelection() {
      if (lastEditor) lastEditor.focus();
      if (savedRange) {
        var selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(savedRange);
      }
    }
    function runCommand(command) {
      restoreEditorSelection();
      document.execCommand(command, false, null);
    }

    form.querySelectorAll('[data-so-action]').forEach(function (button) {
      button.addEventListener('mousedown', function (event) { event.preventDefault(); });
      button.addEventListener('click', function () {
        var command = button.dataset.soAction;
        if (['undo', 'redo', 'bold', 'italic', 'underline', 'insertUnorderedList', 'insertOrderedList', 'indent', 'outdent', 'removeFormat'].includes(command)) runCommand(command);
        else if (['insertLineBreak', 'insertParagraph'].includes(command) && lastEditor && ['soBody', 'memoBody', 'to'].includes(lastEditor.dataset.name)) {
          if (hasTooManyBlankLines(lastEditor)) return;
          runCommand(command);
        } else if (command === 'checklist') {
          restoreEditorSelection();
          document.execCommand('insertText', false, '☐ ');
        } else if (command === 'link') {
          var url = window.prompt('Enter a link URL (https:// or mailto:)');
          if (!url) return;
          url = url.trim();
          if (!/^(https?:\/\/|mailto:)[^\s]+$/i.test(url)) { window.alert('Enter a valid https:// or mailto: URL.'); return; }
          restoreEditorSelection();
          var selection = window.getSelection();
          if (selection && !selection.isCollapsed) document.execCommand('createLink', false, url);
          else {
            var label = window.prompt('Link text', url) || url;
            var anchor = document.createElement('a'); anchor.href = url; anchor.textContent = label;
            if (selection && selection.rangeCount) { var range = selection.getRangeAt(0); range.deleteContents(); range.insertNode(anchor); range.setStartAfter(anchor); range.collapse(true); selection.removeAllRanges(); selection.addRange(range); }
          }
        } else if (command === 'image') {
          if (!lastEditor || lastEditor.dataset.name !== 'soBody') { window.alert('Place the cursor in the Special Order text to insert an image.'); return; }
          var imageInput = form.querySelector('[data-so-image]'); if (imageInput) imageInput.click();
        }
      });
    });

    form.querySelectorAll('[data-so-color]').forEach(function (picker) {
      picker.addEventListener('input', function () { restoreEditorSelection(); document.execCommand(picker.dataset.soColor, false, picker.value); });
    });
    var alignPicker = form.querySelector('[data-so-align]');
    if (alignPicker) alignPicker.addEventListener('change', function () { runCommand(alignPicker.value); });
    var spacingPicker = form.querySelector('[data-so-line-height]');
    if (spacingPicker) spacingPicker.addEventListener('change', function () {
      if (!lastEditor || !['soBody', 'memoBody'].includes(lastEditor.dataset.name)) return;
      restoreEditorSelection();
      document.execCommand('formatBlock', false, 'p');
      var block = currentBlock(lastEditor);
      if (block) block.style.lineHeight = spacingPicker.value;
      else lastEditor.style.lineHeight = spacingPicker.value;
    });
    // Font size: the browser can only mark text with <font size="1–7">, so mark it with 7 and
    // swap each of those for a span with the chosen point size.
    var sizePicker = form.querySelector('[data-so-font-size]');
    if (sizePicker) sizePicker.addEventListener('change', function () {
      var size = sizePicker.value;
      if (!size || !lastEditor) return;
      restoreEditorSelection();
      document.execCommand('styleWithCSS', false, false);
      document.execCommand('fontSize', false, '7');
      lastEditor.querySelectorAll('font[size="7"]').forEach(function (font) {
        var span = document.createElement('span');
        span.style.fontSize = size + 'pt';
        if (font.getAttribute('color')) span.style.color = font.getAttribute('color');
        while (font.firstChild) span.appendChild(font.firstChild);
        font.replaceWith(span);
        // A smaller size picked inside a bigger one must win.
        span.querySelectorAll('[style*="font-size"]').forEach(function (inner) { inner.style.fontSize = ''; if (!inner.getAttribute('style')) inner.removeAttribute('style'); });
      });
      sizePicker.value = '';
      lastEditor.dispatchEvent(new Event('input', { bubbles: true }));
    });
    var imageInput = form.querySelector('[data-so-image]');
    if (imageInput) imageInput.addEventListener('change', function () {
      var file = imageInput.files && imageInput.files[0];
      imageInput.value = '';
      if (!file) return;
      if (!/^image\/(png|jpeg|webp)$/.test(file.type) || file.size > 16384) { window.alert('Choose a PNG, JPG or WebP image up to 16 KB.'); return; }
      var reader = new FileReader();
      reader.onload = function () { restoreEditorSelection(); document.execCommand('insertImage', false, reader.result); };
      reader.readAsDataURL(file);
    });

    form.querySelectorAll('[data-so-print]').forEach(function (button) {
      button.addEventListener('click', function () {
        var overflowing = Array.prototype.some.call(form.querySelectorAll('.so-sheet:not(.participants-sheet)'), function (sheet) {
          return sheet.scrollHeight > sheet.clientHeight + 2;
        });
        if (overflowing) {
          window.alert('Some text extends beyond the A4 page. Reduce the text or paragraph spacing before printing.');
          return;
        }
        window.print();
      });
    });

    // Vehicle and driver pickers: the vehicle replaces the plate number; each driver chosen is added
    // to Driver/s. Either one ticks "With official vehicle".
    form.querySelectorAll('[data-so-pick]').forEach(function (picker) {
      picker.addEventListener('change', function () {
        var value = picker.value;
        picker.value = '';
        var field = form.querySelector('.so-edit[data-name="' + picker.dataset.soPick + '"]');
        if (!value || !field) return;
        var current = field.textContent.trim();
        if (picker.dataset.soPick === 'driver' && current && !/see attached list/i.test(current)) {
          var names = current.split(/\s*,\s*/);
          if (names.indexOf(value) === -1) names.push(value);
          field.textContent = names.join(', ');
        } else {
          field.textContent = value;
        }
        var official = form.querySelector('input[name="vehicle"][value="official"]');
        if (official) official.checked = true;
        field.dispatchEvent(new Event('input', { bubbles: true }));
      });
    });

    // "Without official vehicle" clears the plate number and driver/s, so they don't print with it;
    // "With official vehicle" clears the mode of transportation and personal vehicle the same way.
    form.addEventListener('change', function (event) {
      if (event.target.name !== 'vehicle' || !event.target.checked) return;
      (event.target.value === 'none' ? ['plate', 'driver'] : ['transport', 'personalPlate', 'personalDriver']).forEach(function (name) {
        var field = form.querySelector('.so-edit[data-name="' + name + '"]');
        if (!field || !field.textContent.trim()) return;
        field.textContent = '';
        field.dispatchEvent(new Event('input', { bubbles: true }));
      });
    });

    // Typing a mode of transportation or a personal vehicle ticks "Without official vehicle".
    form.addEventListener('input', function (event) {
      var own = event.target.closest && event.target.closest('[data-name="transport"], [data-name="personalPlate"], [data-name="personalDriver"]');
      if (!own || !own.textContent.trim()) return;
      var none = form.querySelector('input[name="vehicle"][value="none"]');
      if (none && !none.checked) { none.checked = true; none.dispatchEvent(new Event('change', { bubbles: true })); }
    });

    // Ticking "Others" puts the cursor in "specify" so the expense can be named.
    form.addEventListener('change', function (event) {
      if (event.target.name !== 'othersOn' || !event.target.checked) return;
      var specify = form.querySelector('.so-edit[data-name="others"]');
      if (specify && !specify.textContent.trim()) specify.focus();
    });

    // The RTA's FOR block mirrors the signatory on page 1.
    form.addEventListener('input', function (event) {
      var field = event.target.closest && event.target.closest('.so-edit[data-name]');
      if (!field) return;
      form.querySelectorAll('[data-mirror="' + field.dataset.name + '"]').forEach(function (copy) { copy.textContent = field.textContent.trim(); });
      // Typing what the other expense is ticks "Others".
      if (field.dataset.name === 'others' && field.textContent.trim()) {
        var othersBox = form.querySelector('input[name="othersOn"]');
        if (othersBox) othersBox.checked = true;
      }
      if (field.dataset.name === 'to') {
        field.dataset.autoRecipient = '0';
        var manual = form.querySelector('input[name="toManual"]');
        if (manual) manual.value = '1';
      }
    });

    // Day groups on the list of participants (as on the regional SO): each has its dates; each person
    // ticks the groups they attend. Labels follow the server's special_order_day_label.
    var daysBox = form.querySelector('[data-so-days]');
    var MONTHS = ['JANUARY', 'FEBRUARY', 'MARCH', 'APRIL', 'MAY', 'JUNE', 'JULY', 'AUGUST', 'SEPTEMBER', 'OCTOBER', 'NOVEMBER', 'DECEMBER'];
    var dayCounter = 0;
    function dayItems() { return daysBox ? Array.prototype.slice.call(daysBox.querySelectorAll('[data-day-list] li[data-day-key]')) : []; }
    function shiftDay(value, days) {
      var d = parseDay(value);
      if (!d) return value;
      d.setUTCDate(d.getUTCDate() + days);
      return d.toISOString().slice(0, 10);
    }
    // A group's place in the trip: its first and last day counted from the SO's first day (0 = day 1).
    function rememberDays(item) {
      var from = item.querySelector('[data-day-start]').value, to = item.querySelector('[data-day-end]').value;
      if (!from) return;
      item.dataset.dayFrom = dayDiff(daysBox.dataset.soStart, from);
      item.dataset.dayTo = to ? dayDiff(daysBox.dataset.soStart, to) : '';
    }
    function dayDiff(from, to) {
      var a = parseDay(from), b = parseDay(to);
      return a && b ? Math.round((b - a) / 864e5) : 0;
    }
    function parseDay(value) { var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value || ''); return m ? new Date(Date.UTC(+m[1], +m[2] - 1, +m[3])) : null; }
    function dayLabel(start, end) {
      var first = parseDay(daysBox.dataset.soStart), a = parseDay(start), b = parseDay(end) || a;
      if (!first || !a) return 'Choose the dates';
      var n1 = Math.round((a - first) / 864e5) + 1, n2 = Math.round((b - first) / 864e5) + 1;
      var dates = MONTHS[a.getUTCMonth()] + ' ' + a.getUTCDate();
      if (+b === +a) dates += ', ' + a.getUTCFullYear();
      else if (a.getUTCFullYear() === b.getUTCFullYear() && a.getUTCMonth() === b.getUTCMonth()) dates += '–' + b.getUTCDate() + ', ' + b.getUTCFullYear();
      else if (a.getUTCFullYear() === b.getUTCFullYear()) dates += ' – ' + MONTHS[b.getUTCMonth()] + ' ' + b.getUTCDate() + ', ' + b.getUTCFullYear();
      else dates += ', ' + a.getUTCFullYear() + ' – ' + MONTHS[b.getUTCMonth()] + ' ' + b.getUTCDate() + ', ' + b.getUTCFullYear();
      return (n1 === n2 ? 'DAY ' + n1 : 'DAYS ' + n1 + '–' + n2) + ' – ' + dates;
    }
    function relabelDays() {
      var items = dayItems();
      items.forEach(function (item, i) {
        item.querySelector('[data-day-name]').textContent = dayLabel(item.querySelector('[data-day-start]').value, item.querySelector('[data-day-end]').value);
        item.querySelector('[data-day-remove]').hidden = items.length < 2; // at least one group
        form.querySelectorAll('.so-day-tick[data-day-key="' + item.dataset.dayKey + '"] [data-day-short]').forEach(function (short) { short.textContent = i + 1; });
      });
      // The order of the ticks follows the order of the groups.
      form.querySelectorAll('[data-days-cell]').forEach(function (cell) {
        items.forEach(function (item) { var tick = cell.querySelector('.so-day-tick[data-day-key="' + item.dataset.dayKey + '"]'); if (tick) cell.appendChild(tick); });
      });
      syncDayChoices();
    }
    // Accommodation and travel time per day: with two or more day groups, each person has one choice
    // per day they are on (e.g. LIVE-IN and EXCLUSIVE on day 2) in place of the single one.
    var DAY_CHOICES = [
      { kind: 'acc', values: ['LIVE-OUT', 'LIVE-IN'], label: 'Accommodation' },
      { kind: 'tt', values: ['INCLUSIVE', 'EXCLUSIVE'], label: 'Travel time' }
    ];
    var choicesSynced = false;
    var choicesMulti = null; // two or more day groups at the last sync
    function syncDayChoices() {
      var items = dayItems(), multi = items.length > 1, was = choicesMulti === null ? multi : choicesMulti;
      var keys = items.map(function (item) { return item.dataset.dayKey; });
      choicesMulti = multi;
      form.querySelectorAll('tr[data-emp]').forEach(function (row) {
        DAY_CHOICES.forEach(function (choice) {
          var main = row.querySelector('[data-' + choice.kind + ']');
          if (!main) return;
          var cell = main.parentNode;
          cell.querySelectorAll('.so-day-choice').forEach(function (day) {
            if (keys.indexOf(day.dataset.dayKey) < 0) day.remove();
            else if (!was) day.querySelector('select').value = main.value; // one group: the single choice counts
          });
          items.forEach(function (item, i) {
            var day = cell.querySelector('.so-day-choice[data-day-key="' + item.dataset.dayKey + '"]');
            if (!day) { // a new day group: starts as the person's choice
              day = document.createElement('label');
              day.className = 'so-day-choice'; day.dataset.dayKey = item.dataset.dayKey;
              day.innerHTML = '<span data-day-short></span>';
              day.appendChild(select(choice.kind + '-day', choice.values, main.value));
            }
            day.querySelector('[data-day-short]').textContent = i + 1;
            day.querySelector('select').setAttribute('aria-label', choice.label + ' on day group ' + (i + 1));
            var tick = row.querySelector('.so-day-tick[data-day-key="' + item.dataset.dayKey + '"] [data-day-check]');
            day.hidden = !multi || !(tick && tick.checked);
            cell.appendChild(day);
          });
          // Back to one group: its choice becomes the person's.
          if (!multi && was && items[0]) main.value = cell.querySelector('.so-day-choice select').value;
          main.hidden = multi;
        });
      });
      if (choicesSynced) syncEffect(); // a change, not opening the page (which keeps a rewritten line)
      choicesSynced = true;
    }
    function dayTick(key, on) {
      var label = document.createElement('label');
      label.className = 'so-day-tick'; label.dataset.dayKey = key;
      label.innerHTML = '<input type="checkbox" data-day-check' + (on ? ' checked' : '') + '><span data-day-short></span>';
      return label;
    }
    function daysCell() {
      var cell = document.createElement('td');
      cell.className = 'so-days-col'; cell.setAttribute('data-days-cell', '');
      dayItems().forEach(function (item, i) { // a new person: every day, until unticked
        var tick = dayTick(item.dataset.dayKey, true);
        tick.querySelector('[data-day-short]').textContent = i + 1;
        cell.appendChild(tick);
      });
      return cell;
    }
    if (daysBox) {
      daysBox.querySelector('[data-day-add]').addEventListener('click', function () {
        var items = dayItems(), last = items[items.length - 1];
        var item = last.cloneNode(true);
        item.dataset.dayKey = 'n' + (++dayCounter);
        // The next day: the last group gives up the rest of its days (DAYS 1–4 → DAY 1 + DAYS 2–4), or the
        // new group starts the day after it, within the SO's dates.
        var lastStart = last.querySelector('[data-day-start]').value, lastEnd = last.querySelector('[data-day-end]').value;
        var soLast = daysBox.dataset.soEnd || daysBox.dataset.soStart;
        var next = lastStart ? shiftDay(lastStart, 1) : '';
        if (lastEnd && lastEnd > lastStart) {
          last.querySelector('[data-day-end]').value = '';
          item.querySelector('[data-day-start]').value = next;
          item.querySelector('[data-day-end]').value = lastEnd > next ? lastEnd : '';
        } else {
          item.querySelector('[data-day-start]').value = next && next <= soLast ? next : lastStart;
          item.querySelector('[data-day-end]').value = '';
        }
        last.parentNode.appendChild(item);
        rememberDays(last); rememberDays(item);
        form.querySelectorAll('[data-days-cell]').forEach(function (cell) { cell.appendChild(dayTick(item.dataset.dayKey, true)); });
        relabelDays();
        item.querySelector('[data-day-start]').focus();
      });
      daysBox.addEventListener('click', function (event) {
        var remove = event.target.closest('[data-day-remove]');
        if (!remove || dayItems().length < 2) return;
        var item = remove.closest('li');
        form.querySelectorAll('.so-day-tick[data-day-key="' + item.dataset.dayKey + '"]').forEach(function (tick) { tick.remove(); });
        item.remove();
        relabelDays();
      });
      daysBox.addEventListener('input', relabelDays);
      // The SO's own dates (Edit SO): the day groups must fall within them; one group simply covers them all.
      form.querySelectorAll('[data-so-date]').forEach(function (input) {
        input.addEventListener('change', function () {
          var start = form.querySelector('[data-so-date="start"]').value, end = form.querySelector('[data-so-date="end"]').value;
          if (!start || (end && end < start)) return;
          var last = end && end > start ? end : start;
          daysBox.dataset.soStart = start; daysBox.dataset.soEnd = last;
          var items = dayItems();
          items.forEach(function (item) {
            item.querySelectorAll('[data-day-start], [data-day-end]').forEach(function (day) { day.min = start; day.max = last; });
          });
          if (items.length === 1) {
            items[0].querySelector('[data-day-start]').value = start;
            items[0].querySelector('[data-day-end]').value = last === start ? '' : last;
          } else {
            // Each group keeps its place in the trip (day 2 stays day 2), shown within the new dates. The
            // place is remembered (rememberDays), so shortening the dates and widening them again restores it.
            var clamp = function (value) { return value < start ? start : value > last ? last : value; };
            items.forEach(function (item) {
              var from = item.querySelector('[data-day-start]'), to = item.querySelector('[data-day-end]');
              if (item.dataset.dayFrom === undefined) return;
              from.value = clamp(shiftDay(start, +item.dataset.dayFrom));
              to.value = item.dataset.dayTo !== '' ? clamp(shiftDay(start, +item.dataset.dayTo)) : '';
              if (to.value && to.value <= from.value) to.value = '';
            });
          }
          relabelDays();
        });
      });
      form.addEventListener('change', function (event) { if (event.target.matches('[data-day-check]')) syncDayChoices(); });
      daysBox.addEventListener('change', relabelDays);
      daysBox.addEventListener('change', function (event) {
        if (event.target.matches('[data-day-start], [data-day-end]')) rememberDays(event.target.closest('li'));
      });
      dayItems().forEach(rememberDays);
      relabelDays();
    }

    // Participants: remove, and add from the list of employees.
    var table = form.querySelector('[data-participants] tbody');
    var picker = form.querySelector('[data-add-participant]');
    function syncPicker() {
      if (!picker || !table) return;
      var listed = {};
      table.querySelectorAll('tr[data-emp]').forEach(function (row) { listed[row.dataset.emp] = true; });
      Array.prototype.forEach.call(picker.options, function (option) { if (option.value) option.hidden = option.disabled = !!listed[option.value]; });
    }
    // TO lists the participants (up to 3, else "ALL CONCERNED …"), and the SO's first paragraph reads
    // "You are hereby authorized …" for one person and "The PSA Officials and Personnel in the attached
    // list are hereby authorized …" for more, as the server writes them (special_order_default_body).
    function escapeHtml(text) { var div = document.createElement('div'); div.textContent = text; return div.innerHTML; }
    var ONE = 'You are hereby authorized', MANY = 'The PSA Officials and Personnel in the attached list are hereby authorized';
    function syncIntro(count) {
      var body = form.querySelector('.so-edit[data-name="soBody"]');
      if (!body) return;
      var walker = document.createTreeWalker(body, NodeFilter.SHOW_TEXT);
      for (var node = walker.nextNode(); node; node = walker.nextNode()) {
        var from = count === 1 ? MANY : ONE, to = count === 1 ? ONE : MANY;
        if (node.nodeValue.indexOf(from) !== -1) { node.nodeValue = node.nodeValue.replace(from, to); return; }
        if (node.nodeValue.indexOf(to) !== -1) return;
      }
    }
    // The effect line ("… INCLUSIVE OF TRAVEL TIME …") follows the requester's travel time: their row, or
    // with day groups the first day they travel (special_order_requester_travel_time on the server).
    function syncEffect() {
      var body = form.querySelector('.so-edit[data-name="soBody"]');
      var requester = form.querySelector('tr[data-emp][data-requester]');
      if (!body || !requester) return;
      var picker = requester.querySelector('.so-day-choice:not([hidden]) [data-tt-day]');
      var main = requester.querySelector('[data-tt]');
      if (!picker || (main && !main.hidden)) picker = main;
      if (!picker) return;
      var to = picker.value + ' OF TRAVEL TIME', from = (picker.value === 'INCLUSIVE' ? 'EXCLUSIVE' : 'INCLUSIVE') + ' OF TRAVEL TIME';
      var walker = document.createTreeWalker(body, NodeFilter.SHOW_TEXT);
      for (var node = walker.nextNode(); node; node = walker.nextNode()) {
        if (node.nodeValue.indexOf(from) !== -1) { node.nodeValue = node.nodeValue.replace(from, to); return; }
        if (node.nodeValue.indexOf(to) !== -1) return;
      }
    }
    form.addEventListener('change', function (event) { if (event.target.matches('[data-tt], [data-tt-day]')) syncEffect(); });

    // The travel dates as the SO writes them (special_order_dates_text): "December 1-2, 2026", and the effect
    // line's first day "1 DECEMBER 2026". Changing the dates above the SO (Edit SO) rewrites them on the pages
    // right away: SO text, RTA request paragraph and the heading of the list of participants.
    var FULL_MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    function datesText(start, end) {
      var a = parseDay(start), b = parseDay(end);
      if (!a) return '';
      var day = function (d) { return FULL_MONTHS[d.getUTCMonth()] + ' ' + d.getUTCDate(); };
      if (!b || +b === +a) return day(a) + ', ' + a.getUTCFullYear();
      if (a.getUTCFullYear() === b.getUTCFullYear() && a.getUTCMonth() === b.getUTCMonth()) return day(a) + '-' + b.getUTCDate() + ', ' + b.getUTCFullYear();
      if (a.getUTCFullYear() === b.getUTCFullYear()) return day(a) + ' - ' + day(b) + ', ' + b.getUTCFullYear();
      return day(a) + ', ' + a.getUTCFullYear() + ' - ' + day(b) + ', ' + b.getUTCFullYear();
    }
    function effectDay(start) {
      var a = parseDay(start);
      return a ? a.getUTCDate() + ' ' + FULL_MONTHS[a.getUTCMonth()].toUpperCase() + ' ' + a.getUTCFullYear() : '';
    }
    function replaceText(root, from, to) {
      if (!root || !from || from === to) return;
      root.normalize(); // text split into pieces by typing reads as one
      var walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
      for (var node = walker.nextNode(); node; node = walker.nextNode()) {
        if (node.nodeValue.indexOf(from) !== -1) node.nodeValue = node.nodeValue.split(from).join(to);
        else if (node.nodeValue.indexOf("\u00a0") !== -1 && node.nodeValue.replace(/\u00a0/g, ' ').indexOf(from) !== -1) node.nodeValue = node.nodeValue.replace(/\u00a0/g, ' ').split(from).join(to); // spaces typed in the editor
      }
    }
    var soStartInput = form.querySelector('[data-so-date="start"]'), soEndInput = form.querySelector('[data-so-date="end"]');
    if (soStartInput && soEndInput) {
      var shownStart = soStartInput.value, shownEnd = soEndInput.value;
      var bodyStart = shownStart, typingBody = false; // the start day the effect line shows; dates typed into the SO text itself
      var followDates = function () {
        var start = soStartInput.value, end = soEndInput.value && soEndInput.value > start ? soEndInput.value : '';
        if (!start || (soEndInput.value && soEndInput.value < start)) return; // the server says what is wrong on saving
        var before = datesText(shownStart, shownEnd), after = datesText(start, end);
        var body = form.querySelector('.so-edit[data-name="soBody"]');
        if (!typingBody) { // the text being typed in is left alone (caret); its effect line follows when it is left (focusout)
          replaceText(body, before, after);
          replaceText(body, effectDay(bodyStart), effectDay(start));
          bodyStart = start;
        }
        var holder = form.querySelector('[data-memo-before]');
        if (holder) {
          replaceText(holder.querySelector('.so-edit[data-name="memoBody"]'), before, after);
          holder.dataset.memoAfter = holder.dataset.memoAfter.split(before).join(after); // still recognised as the system's sentence (syncMemo)
        }
        form.querySelectorAll('.participants-sheet p.day').forEach(function (heading) { replaceText(heading, before.toUpperCase(), after.toUpperCase()); });
        shownStart = start; shownEnd = end;
      };
      soStartInput.addEventListener('change', followDates);
      soEndInput.addEventListener('change', followDates);

      // Dates typed straight into the SO text ("… from December 7-11, 2026") count as the SO's dates too: the
      // dates above, the RTA paragraph, the participants' headings and the day groups follow them. The phrase
      // looked at is the one nearest where the dates stood (other dates in the text are left alone).
      var MONTH_RE = FULL_MONTHS.join('|');
      var DATES_RE = new RegExp('(' + MONTH_RE + ')\\s+(\\d{1,2})(?:,\\s*(\\d{4}))?(?:\\s*[-\u2013\u2014]\\s*(?:(' + MONTH_RE + ')\\s+)?(\\d{1,2}))?,\\s*(\\d{4})', 'g');
      var isoDay = function (y, month, d) {
        var m = FULL_MONTHS.indexOf(month) + 1, date = new Date(Date.UTC(+y, m - 1, +d));
        if (!m || date.getUTCMonth() !== m - 1 || date.getUTCDate() !== +d) return ''; // e.g. February 30
        return y + '-' + String(m).padStart(2, '0') + '-' + String(d).padStart(2, '0');
      };
      var soBody = form.querySelector('.so-edit[data-name="soBody"]');
      if (soBody) {
        var bodyText = function () { return soBody.textContent.replace(/\u00a0/g, ' '); };
        var datesAt = bodyText().indexOf(datesText(shownStart, shownEnd));
        var bodyTimer = null;
        var readBodyDates = function () {
          var text = bodyText(), shown = datesText(shownStart, shownEnd);
          var here = text.indexOf(shown);
          if (here !== -1) { datesAt = here; return; } // unchanged
          if (datesAt < 0) datesAt = 0; // the text doesn't show the SO's dates (typed in before): its first dates count
          var best = null, match;
          DATES_RE.lastIndex = 0;
          while ((match = DATES_RE.exec(text))) {
            if (!best || Math.abs(match.index - datesAt) < Math.abs(best.index - datesAt)) best = match;
          }
          if (!best) return;
          var start = isoDay(best[3] || best[6], best[1], best[2]);
          var end = best[5] ? isoDay(best[6], best[4] || best[1], best[5]) : '';
          if (!start || (best[5] && (!end || end <= start))) return; // still typing ("December 7-1, 2026")
          datesAt = best.index;
          if (start === soStartInput.value && end === soEndInput.value) return;
          soStartInput.value = start; soEndInput.value = end;
          typingBody = true;
          soEndInput.dispatchEvent(new Event('change', { bubbles: true })); // followDates and the day groups
          typingBody = false;
        };
        soBody.addEventListener('input', function () { clearTimeout(bodyTimer); bodyTimer = setTimeout(readBodyDates, 400); });
        soBody.addEventListener('focusout', function () {
          clearTimeout(bodyTimer); readBodyDates();
          if (bodyStart !== shownStart) { replaceText(soBody, effectDay(bodyStart), effectDay(shownStart)); bodyStart = shownStart; }
        });
      }
    }
    // The expense paragraphs of the SO text follow who is on the list, as the server writes them
    // (special_order_default_body): EO No. 298 for Regular and Co-Term, OM 2025-175 for Job Order and
    // Contract of Service Workers. Each sits after the intro paragraph (EO first), as its own paragraph.
    var EXPENSE_PARAGRAPHS = [
      { types: ['Regular', 'Co-Term'], text: 'Payment/reimbursement of allowable traveling expenses based on EO No. 298 series of 2004 and resulting differential pursuant to EO No. 77 series of 2019 is chargeable to general fund, subject to the usual accounting and auditing rules and regulations.' },
      { types: ['Job Order', 'Contract of Service Worker'], text: 'Job Order/Contract of Service Worker shall be entitled to payment of travelling expenses following Office Memorandum 2025-175 subject to the usual accounting and auditing rules and regulations.' }
    ];
    function bodyParagraph(body, start) {
      var walker = document.createTreeWalker(body, NodeFilter.SHOW_TEXT);
      for (var node = walker.nextNode(); node; node = walker.nextNode()) {
        if (node.nodeValue.replace(/^\s+/, '').indexOf(start) === 0) return node;
      }
      return null;
    }
    // A paragraph is a text node between line breaks (plain text: "…<br><br>…") or a block of its own (<p>/<div>).
    function paragraphBlock(node, body) {
      var parent = node.parentNode;
      return parent !== body && /^(P|DIV)$/.test(parent.nodeName) && parent.textContent.trim() === node.nodeValue.trim() ? parent : null;
    }
    function removeParagraph(node, body) {
      var block = paragraphBlock(node, body);
      if (block) { // with the blank line before it
        var gap = block.previousElementSibling;
        if (gap && !gap.textContent.trim() && !gap.querySelector('img')) gap.remove();
        block.remove();
        return;
      }
      var breaks = 0, prev = node.previousSibling;
      while (prev && breaks < 2 && (prev.nodeName === 'BR' || (prev.nodeType === 3 && !prev.nodeValue.trim()))) {
        var gone = prev; prev = prev.previousSibling;
        if (gone.nodeName === 'BR') breaks++;
        gone.remove();
      }
      node.remove();
    }
    function addParagraph(text, after, body) {
      var block = paragraphBlock(after, body);
      if (block) {
        var copy = document.createElement(block.nodeName);
        copy.textContent = text;
        var gap = block.nextElementSibling; // the blank line between paragraphs, repeated before the new one
        if (gap && !gap.textContent.trim() && !gap.querySelector('img')) block.after(gap.cloneNode(true), copy);
        else block.after(copy);
        return copy.firstChild;
      }
      var added = document.createTextNode(text);
      after.after(document.createElement('br'), document.createElement('br'), added);
      return added;
    }
    function syncExpenses(rows) {
      var body = form.querySelector('.so-edit[data-name="soBody"]');
      if (!body) return;
      var intro = bodyParagraph(body, 'You are hereby') || bodyParagraph(body, 'The PSA Officials and Personnel');
      var after = intro;
      EXPENSE_PARAGRAPHS.forEach(function (paragraph) {
        var wanted = rows.some(function (row) { return paragraph.types.indexOf(row.dataset.type || '') !== -1; });
        var node = bodyParagraph(body, paragraph.text.slice(0, 60));
        if (node && !wanted) removeParagraph(node, body);
        else if (!node && wanted && after) node = addParagraph(paragraph.text, after, body);
        if (node && node.isConnected) after = node;
      });
    }
    function personName(row) {
      var name = row.cells[0].firstChild.textContent.trim();
      var names = name.split(',');
      return (names.length > 1 ? names[1].trim() + ' ' + names[0].trim() : name).toUpperCase();
    }
    // The RTA's "Respectfully requesting … of <names> to …" names the people on the list (bold), unless
    // someone rewrote the sentence (special_order_memo_body / special_order_memo_is_auto on the server).
    function syncMemo(rows) {
      var holder = form.querySelector('[data-memo-before]');
      var memo = holder && holder.querySelector('.so-edit[data-name="memoBody"]');
      if (!memo) return;
      var before = holder.dataset.memoBefore, after = holder.dataset.memoAfter;
      var text = memo.textContent.replace(/\u00a0/g, ' ').replace(/\s+/g, ' ').trim();
      if (text.indexOf(before) !== 0 || text.length <= before.length + after.length || text.slice(-after.length) !== after) return;
      var names;
      if (rows.length > 3) {
        names = 'the PSA Officials and Personnel in the attached list';
      } else {
        var bold = rows.map(function (row) { return '<b>' + escapeHtml(personName(row)) + '</b>'; });
        names = bold.length > 1 ? bold.slice(0, -1).join(', ') + ' and ' + bold[bold.length - 1] : (bold[0] || '');
      }
      memo.innerHTML = escapeHtml(before) + names + escapeHtml(after);
    }
    function syncRecipients() {
      var field = form.querySelector('[data-auto-recipient="1"] .so-recipient-list');
      if (!table) return;
      var rows = Array.prototype.slice.call(table.querySelectorAll('tr[data-emp]'));
      syncIntro(rows.length);
      syncExpenses(rows);
      // The requester first, then the others in the list's (alphabetical) order, as the server writes it.
      rows.sort(function (a, b) { return b.hasAttribute('data-requester') - a.hasAttribute('data-requester'); });
      syncMemo(rows);      if (!field) return;
      if (rows.length > 3 || !rows.length) {
        // Anyone from another office (OFFICE/PSO column): the region's wording (special_order_recipient_line).
        var home = (field.parentNode.dataset.homeOffice || '').toLowerCase();
        var joint = rows.some(function (row) { return home && row.cells[1].textContent.trim().toLowerCase() !== home; });
        field.textContent = joint ? 'ALL CONCERNED PSA RSSO 10 OFFICIALS AND EMPLOYEES' : field.parentNode.dataset.allConcerned;
        return;
      }
      field.innerHTML = rows.map(function (row) {
        return '<b>' + escapeHtml(personName(row)) + '</b><br><span>' + escapeHtml(row.cells[2].textContent.trim()) + '</span>';
      }).join('<br><br>');
    }
    function select(kind, values, chosen) {
      var element = document.createElement('select');
      element.className = 'so-select';
      element.setAttribute('data-' + kind, '');
      values.forEach(function (value) { var option = new Option(value, value, false, value === chosen); element.add(option); });
      return element;
    }
    if (table) {
      table.addEventListener('click', function (event) {
        var remove = event.target.closest('.so-remove');
        if (!remove) return;
        remove.closest('tr').remove();
        syncPicker();
        syncRecipients();
      });
    }
    // A new row of the list, kept alphabetical as on the office's list.
    function addRow(id, label, officeText, titleText, type) {
        var row = document.createElement('tr');
        row.dataset.emp = id;
        row.dataset.type = type || ''; // employment type: the expense paragraphs (syncExpenses)
        var name = document.createElement('td');
        name.textContent = label;
        var remove = document.createElement('button');
        remove.type = 'button'; remove.className = 'so-remove'; remove.textContent = '×';
        remove.title = 'Remove from this SO'; remove.setAttribute('aria-label', 'Remove ' + label);
        name.appendChild(remove);
        var office = document.createElement('td'); office.textContent = officeText;
        var title = document.createElement('td'); title.textContent = titleText;
        var acc = document.createElement('td'); acc.className = 'c'; acc.appendChild(select('acc', ['LIVE-OUT', 'LIVE-IN'], 'LIVE-OUT'));
        var tt = document.createElement('td'); tt.className = 'mid'; tt.appendChild(select('tt', ['INCLUSIVE', 'EXCLUSIVE'], 'INCLUSIVE'));
        [name, office, title, acc, tt].forEach(function (cell) { row.appendChild(cell); });
        if (daysBox) row.appendChild(daysCell());
        var after = Array.prototype.find.call(table.rows, function (existing) { return existing.cells[0].firstChild.textContent.localeCompare(label) > 0; });
        table.insertBefore(row, after || null);
        if (daysBox) syncDayChoices();
        syncPicker();
        syncRecipients();
        return row;
    }
    // Someone from another office (special_order_guest_inputs): typed in, kept on the SO with a key x1, x2 …
    // The same form adds a person or, after ✎ on their row, changes them. Name, office and position are required.
    var guestForm = form.querySelector('[data-add-guest]');
    if (guestForm && table) {
      var guestField = function (name) { return guestForm.querySelector('[data-guest-field="' + name + '"]'); };
      var guestMessage = guestForm.querySelector('[data-guest-message]');
      var guestHint = guestMessage.textContent;
      var guestAdd = guestForm.querySelector('[data-guest-add]');
      var guestCancel = guestForm.querySelector('[data-guest-cancel]');
      var guestLegend = guestForm.querySelector('legend');
      var guestTitleText = guestLegend.textContent;
      var editingGuest = null;
      var GUEST_FIELDS = { name: 'the name', office: 'the office/PSO', title: 'the position' };
      // "Other (type it)" on the office or position shows a box to type it in (someone from outside PSA).
      var guestOther = function (name) { return guestForm.querySelector('[data-guest-other="' + name + '"]'); };
      function isOther(field) { return !!guestOther(field) && guestField(field).value === '__other'; }
      function showOther(field) {
        var other = guestOther(field);
        if (!other) return;
        other.hidden = !isOther(field);
        if (other.hidden) { other.value = ''; other.removeAttribute('aria-invalid'); }
      }
      function guestInput(field) { return isOther(field) ? guestOther(field) : guestField(field); }
      function guestValue(field) { return guestInput(field).value.replace(/\s+/g, ' ').trim(); }
      function guestReset() {
        editingGuest = null;
        Object.keys(GUEST_FIELDS).forEach(function (field) { guestField(field).value = ''; guestField(field).removeAttribute('aria-invalid'); showOther(field); });
        guestMessage.textContent = guestHint;
        guestMessage.removeAttribute('data-error');
        guestAdd.textContent = 'Add to the list';
        guestLegend.textContent = guestTitleText;
        guestCancel.hidden = true;
        table.querySelectorAll('tr.so-guest-editing').forEach(function (row) { row.classList.remove('so-guest-editing'); });
      }
      function editButton(row) {
        var edit = document.createElement('button');
        edit.type = 'button'; edit.className = 'so-guest-edit'; edit.textContent = '✎';
        edit.title = 'Change this person'; edit.setAttribute('aria-label', 'Change ' + row.dataset.guestName);
        row.cells[0].insertBefore(edit, row.cells[0].querySelector('.so-remove'));
      }
      // An office or position that isn't on its list (typed with "Other") goes back into the typing box.
      function chooseOption(field, value) {
        var select = guestField(field);
        var listed = Array.prototype.some.call(select.options, function (option) { return option.value === value && value !== '__other'; });
        select.value = !value || listed ? value : '__other';
        showOther(field);
        if (isOther(field)) guestOther(field).value = value;
      }
      guestAdd.addEventListener('click', function () {
        var values = {};
        var missing = Object.keys(GUEST_FIELDS).filter(function (field) {
          values[field] = guestValue(field);
          guestInput(field).toggleAttribute('aria-invalid', !values[field]);
          return !values[field];
        });
        if (missing.length) {
          guestMessage.textContent = 'Fill in ' + missing.map(function (field) { return GUEST_FIELDS[field]; }).join(', ').replace(/, ([^,]*)$/, ' and $1') + '.';
          guestMessage.setAttribute('data-error', '');
          guestInput(missing[0]).focus();
          return;
        }
        var row = editingGuest;
        if (row) {
          // Changing someone already listed: their row keeps its key, accommodation, travel time and days.
          row.cells[0].firstChild.textContent = values.name;
          row.cells[1].textContent = values.office;
          row.cells[2].textContent = values.title;
          var after = Array.prototype.find.call(table.rows, function (existing) { return existing !== row && existing.cells[0].firstChild.textContent.localeCompare(values.name) > 0; });
          table.insertBefore(row, after || null);
        } else {
          var next = 1;
          table.querySelectorAll('tr[data-guest]').forEach(function (existing) { next = Math.max(next, parseInt(existing.dataset.emp.slice(1), 10) + 1 || next); });
          row = addRow('x' + next, values.name, values.office, values.title);
          row.setAttribute('data-guest', '');
        }
        row.dataset.guestName = values.name; row.dataset.guestOffice = values.office; row.dataset.guestTitle = values.title;
        if (!row.querySelector('.so-guest-edit')) editButton(row);
        row.querySelector('.so-guest-edit').setAttribute('aria-label', 'Change ' + values.name);
        row.classList.remove('so-invalid-row');
        syncRecipients();
        guestReset();
        guestField('name').focus();
      });
      guestCancel.addEventListener('click', function () { guestReset(); });
      table.addEventListener('click', function (event) {
        var edit = event.target.closest('.so-guest-edit');
        if (!edit) return;
        var row = edit.closest('tr');
        guestReset();
        editingGuest = row;
        row.classList.add('so-guest-editing');
        guestField('name').value = row.dataset.guestName || '';
        chooseOption('office', row.dataset.guestOffice || '');
        chooseOption('title', row.dataset.guestTitle || '');
        guestAdd.textContent = 'Save changes';
        guestLegend.textContent = 'Change ' + (row.dataset.guestName || 'this person');
        guestCancel.hidden = false;
        guestForm.scrollIntoView({ block: 'nearest' });
        guestField('name').focus();
      });
      // Removing the person being changed ends the change.
      table.addEventListener('click', function (event) {
        if (editingGuest && event.target.closest('.so-remove') && event.target.closest('tr') === editingGuest) guestReset();
      });
      guestForm.addEventListener('input', function (event) { if (event.target.value.trim()) event.target.removeAttribute('aria-invalid'); });
      guestForm.addEventListener('change', function (event) {
        if (event.target.value) event.target.removeAttribute('aria-invalid');
        var field = event.target.dataset.guestField;
        if (field === 'office' || field === 'title') {
          showOther(field);
          if (isOther(field)) guestOther(field).focus();
        }
      });
      // Enter in a field adds (or saves) the person instead of saving the whole SO; Escape cancels a change.
      guestForm.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' && event.target.matches('input, select')) { event.preventDefault(); guestAdd.click(); }
        if (event.key === 'Escape' && editingGuest) { event.preventDefault(); guestReset(); }
      });
    }
    if (picker && table) {
      picker.addEventListener('change', function () {
        var option = picker.selectedOptions[0];
        if (!option || !option.value) return;
        addRow(option.value, option.dataset.name, option.dataset.office, option.dataset.title, option.dataset.type);
        picker.value = '';
      });
      syncPicker();
    }
    // Required parts are checked before saving, so nothing typed is lost to an error from the server
    // (which checks the same: special_order_check_rta and the required fields in act_special_order_generate).
    var labels = { soBody: 'Order text', signatoryName: 'Name of the signatory', signatoryTitle: 'Position of the signatory', to: 'TO',
      subject: 'Subject', issueDate: 'Date', memoBody: 'Travel authority request', plate: 'Plate Number (vehicle)', driver: 'Driver/s', transport: 'Mode of transportation', others: 'Others, specify',
      dayStart: 'the first date of every day group', days: 'at least one day ticked for every participant',
      guests: 'the name, office/PSO and position of every participant from another office (✎ on their row)' };
    function fieldOf(name) { return form.querySelector('.so-edit[data-name="' + name + '"], [contenteditable][data-name="' + name + '"]'); }
    function blank(field) { return !!field && !field.textContent.replace(/ /g, ' ').trim(); }
    function checked(name, value) { return !!form.querySelector('input[name="' + name + '"]' + (value ? '[value="' + value + '"]' : '') + ':checked'); }
    function missingFields() {
      var missing = ['soBody', 'signatoryName', 'signatoryTitle', 'to', 'subject', 'issueDate', 'memoBody'].filter(function (name) { return blank(fieldOf(name)); });
      if (checked('vehicle', 'official')) ['plate', 'driver'].forEach(function (name) { if (blank(fieldOf(name))) missing.push(name); });
      else if (blank(fieldOf('transport'))) missing.push('transport');
      if (checked('othersOn') && blank(fieldOf('others'))) missing.push('others');
      if (table) {
        var incomplete = Array.prototype.filter.call(table.querySelectorAll('tr[data-guest]'), function (row) {
          var bad = !(row.dataset.guestName || '').trim() || !(row.dataset.guestOffice || '').trim() || !(row.dataset.guestTitle || '').trim();
          row.classList.toggle('so-invalid-row', bad);
          return bad;
        });
        if (incomplete.length) missing.push('guests');
      }
      if (daysBox && dayItems().length > 1) {
        if (dayItems().some(function (item) { return !item.querySelector('[data-day-start]').value; })) missing.push('dayStart');
        if (table && Array.prototype.some.call(table.querySelectorAll('tr[data-emp]'), function (row) { return !row.querySelector('[data-day-check]:checked'); })) missing.push('days');
      }
      return missing;
    }
    var notice = document.createElement('div');
    notice.className = 'so-validation';
    notice.setAttribute('role', 'alert');
    notice.hidden = true;
    var controls = form.querySelector('.so-editor-controls');
    if (controls) controls.after(notice);
    function clearMarks() {
      form.querySelectorAll('.so-invalid').forEach(function (field) { field.classList.remove('so-invalid'); });
      notice.hidden = true;
    }
    // Fixing a field (or changing the choice that needs it) takes its mark away.
    form.addEventListener('input', function (event) {
      var field = event.target.closest && event.target.closest('.so-invalid');
      if (field && !blank(field)) field.classList.remove('so-invalid');
      if (!form.querySelector('.so-invalid')) notice.hidden = true;
    });
    form.addEventListener('change', function (event) {
      if (!['vehicle', 'othersOn'].includes(event.target.name) || !form.querySelector('.so-invalid')) return;
      var still = missingFields();
      form.querySelectorAll('.so-invalid').forEach(function (field) { if (still.indexOf(field.dataset.name) === -1) field.classList.remove('so-invalid'); });
      if (!form.querySelector('.so-invalid')) notice.hidden = true;
    });

    form.addEventListener('submit', function (event) {
      clearMarks();
      var missing = missingFields();
      if (missing.length) {
        event.preventDefault();
        missing.forEach(function (name) { var field = fieldOf(name); if (field) field.classList.add('so-invalid'); });
        var vehicleNote = missing.indexOf('plate') !== -1 || missing.indexOf('driver') !== -1
          ? ' “With official vehicle” is ticked: choose the vehicle and driver/s, or tick “Without official vehicle”.' : '';
        if (missing.indexOf('transport') !== -1) vehicleNote += ' “Without official vehicle” is ticked: fill in the mode of transportation, or tick “With official vehicle”.';
        var othersNote = missing.indexOf('others') !== -1 ? ' “Others” is ticked: specify the expense, or untick it.' : '';
        notice.textContent = 'Not saved. Fill in the parts marked in red: ' + missing.map(function (name) { return labels[name] || name; }).join(', ') + '.' + vehicleNote + othersNote;
        notice.hidden = false;
        var first = fieldOf(missing[0]);
        if (first) { first.scrollIntoView({ block: 'center', behavior: 'smooth' }); first.focus({ preventScroll: true }); }
        return;
      }
      form.querySelectorAll('.so-generated').forEach(function (input) { input.remove(); });
      function add(name, value) {
        var input = document.createElement('input');
        input.type = 'hidden'; input.className = 'so-generated'; input.name = name; input.value = value;
        form.appendChild(input);
      }
      if (form.hasAttribute('data-so-requester')) {
        ['allowances', 'meals', 'incidental', 'lodging', 'expenses', 'otherExpenses', 'terminal', 'fuel', 'othersOn'].forEach(function (name) {
          if (!form.querySelector('input[name="' + name + '"]:checked')) add(name, '0');
        });
      }
      form.querySelectorAll('.so-edit[data-name]').forEach(function (field) {
        if (field.dataset.name.slice(-2) === '[]') return; // routing cells, below
        // Preserve supported rich formatting; the server validates tags, links, images and styles.
        var html = field.innerHTML.replace(/ /g, ' ').trim();
        if (field.style.lineHeight && !/<\/?(?:p|div)\b/i.test(html)) html = '<div style="line-height:' + field.style.lineHeight + '">' + html + '</div>';
        if (!/<\/?(?:b|strong|i|em|u|br|p|div|span|ul|ol|li|a|img|font|blockquote)\b/i.test(html)) html = '<span>' + html + '</span>';
        add(field.dataset.name, html);
      });
      // Routing slip rows → "Designation | Initial" lines.
      var routing = [];
      form.querySelectorAll('[data-routing] tr').forEach(function (row) {
        var designation = row.querySelector('[data-name="routingDesignation[]"]');
        var initial = row.querySelector('[data-name="routingInitial[]"]');
        if (designation && designation.textContent.trim()) routing.push(designation.innerHTML.trim() + ' | ' + (initial ? initial.innerHTML.trim() : ''));
      });
      if (form.querySelector('[data-routing]')) add('routing', routing.join('\n'));
      if (table) {
        table.querySelectorAll('tr[data-emp]').forEach(function (row) {
          var id = row.dataset.emp;
          if (row.hasAttribute('data-guest')) { // typed in: someone from another office
            add('guest[' + id + '][name]', row.dataset.guestName || '');
            add('guest[' + id + '][office]', row.dataset.guestOffice || '');
            add('guest[' + id + '][title]', row.dataset.guestTitle || '');
          } else {
            add('p[]', id);
          }
          // With day groups, the row's own accommodation and travel time are those of its first day.
          var perDay = daysBox && dayItems().length > 1;
          DAY_CHOICES.forEach(function (choice) {
            var first = perDay ? row.querySelector('.so-day-choice:not([hidden]) [data-' + choice.kind + '-day]') : null;
            add(choice.kind + '[' + id + ']', (first || row.querySelector('[data-' + choice.kind + ']')).value);
          });
        });
        // Day groups (special_order_day_groups): their dates, and the groups each person attends.
        if (daysBox) {
          var index = {};
          dayItems().forEach(function (item, i) {
            index[item.dataset.dayKey] = i;
            add('dayStart[]', item.querySelector('[data-day-start]').value);
            add('dayEnd[]', item.querySelector('[data-day-end]').value);
          });
          table.querySelectorAll('tr[data-emp]').forEach(function (row) {
            row.querySelectorAll('.so-day-tick').forEach(function (tick) {
              if (tick.querySelector('[data-day-check]').checked && tick.dataset.dayKey in index) add('days[' + row.dataset.emp + '][]', index[tick.dataset.dayKey]);
            });
            // Each day's accommodation and travel time (special_order_day_groups: accDay, ttDay), with two or more groups.
            if (dayItems().length > 1) DAY_CHOICES.forEach(function (choice) {
              row.querySelectorAll('[data-' + choice.kind + '-day]').forEach(function (picker) {
                var day = picker.closest('.so-day-choice');
                if (!day.hidden && day.dataset.dayKey in index) add(choice.kind + 'Day[' + row.dataset.emp + '][' + index[day.dataset.dayKey] + ']', picker.value);
              });
            });
          });
        }      }
    });
  });
}());
