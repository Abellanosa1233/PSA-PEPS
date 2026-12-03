/* Chat (views/pages/messenger.php): draws the chat list and the open chat, and keeps them live.
   Talks to index.php's "messenger-api" (api/lib/chat.php):
   - every 3 s while the page is visible (15 s in a background tab) it asks for news: the chat list,
     new messages in the open chat, who is typing, who is online and how far each member has read;
   - sends messages (with a photo or file), "typing…", and group changes.
   Everything shown is built with textContent, never as HTML, so messages can't inject markup. */
(() => {
  const app = document.getElementById('chat-app');
  if (!app) return;
  const data = JSON.parse(document.getElementById('chat-data').textContent);
  const api = app.dataset.api;
  const token = app.dataset.token;
  const me = data.me;
  const contacts = data.contacts;
  const $ = (id) => document.getElementById(id);

  const state = {
    active: data.active || 0,
    lastId: 0,
    firstId: 0,
    detail: null,
    list: [],
    presence: {},
    listKey: '',
    polling: false,
    sending: false,
    typingSentAt: 0,
    editing: 0, // id of my message being edited in the composer
    replyTo: 0, // id of the message the next message replies to
  };

  /* ---------- helpers ---------- */
  function el(tag, props = {}, children = []) {
    const node = document.createElement(tag);
    for (const [key, value] of Object.entries(props)) {
      if (value === undefined || value === null || value === false) continue;
      if (key === 'class') node.className = value;
      else if (key === 'text') node.textContent = value;
      else if (key === 'dataset') Object.assign(node.dataset, value);
      else if (key.startsWith('on')) node.addEventListener(key.slice(2), value);
      else node.setAttribute(key, value === true ? '' : value);
    }
    for (const child of [].concat(children)) if (child) node.append(child);
    return node;
  }
  function hue(name) {
    let h = 0;
    for (const ch of String(name).toLowerCase()) h = (h * 31 + ch.codePointAt(0)) % 360;
    return h;
  }
  function initials(name) {
    return String(name).trim().split(/\s+/).slice(0, 2).map((w) => w[0] || '').join('').toUpperCase() || '?';
  }
  function avatar(name, { group = false, online = false, size = '', photo = null } = {}) {
    const a = el('span', { class: 'chat-avatar' + (group ? ' is-group' : '') + (size ? ' ' + size : ''), 'aria-hidden': 'true' });
    a.style.setProperty('--av-h', hue(name));
    a.textContent = group ? '' : initials(name);
    if (group) a.append(iconUsers());
    else if (photo) {
      // Their profile picture over the initials (the initials stay if it can't load).
      const img = el('img', { class: 'chat-avatar-img', src: photo, alt: '', loading: 'lazy' });
      img.addEventListener('error', () => img.remove());
      a.append(img);
    }
    if (online) a.append(el('span', { class: 'chat-dot', title: 'Online' }));
    return a;
  }
  function iconUsers() {
    const ns = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24'); svg.setAttribute('width', '18'); svg.setAttribute('height', '18');
    svg.setAttribute('fill', 'none'); svg.setAttribute('stroke', 'currentColor'); svg.setAttribute('stroke-width', '1.8');
    svg.setAttribute('stroke-linecap', 'round'); svg.setAttribute('stroke-linejoin', 'round');
    for (const d of ['M2.5 20v-1a5 5 0 0 1 5-5h3a5 5 0 0 1 5 5v1', 'M16 4.6a3.5 3.5 0 0 1 0 6.8', 'M18.5 14.2a5 5 0 0 1 3 4.8v1']) {
      const p = document.createElementNS(ns, 'path'); p.setAttribute('d', d); svg.append(p);
    }
    const c = document.createElementNS(ns, 'circle'); c.setAttribute('cx', '9'); c.setAttribute('cy', '8'); c.setAttribute('r', '3.5'); svg.append(c);
    return svg;
  }
  function ago(iso) {
    if (!iso) return '';
    const s = Math.max(0, (Date.now() - new Date(iso).getTime()) / 1000);
    if (s < 90) return 'just now';
    if (s < 3600) return Math.round(s / 60) + ' min ago';
    if (s < 86400) return Math.round(s / 3600) + ' h ago';
    const d = new Date(iso);
    return d.toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
  }
  function dayLabel(ymd) {
    const d = new Date(ymd + 'T00:00:00');
    const today = new Date(); today.setHours(0, 0, 0, 0);
    const diff = Math.round((today - d) / 86400000);
    if (diff === 0) return 'Today';
    if (diff === 1) return 'Yesterday';
    return d.toLocaleDateString(undefined, { weekday: 'long', month: 'short', day: 'numeric', year: 'numeric' });
  }
  // Message text with clickable links (as text nodes and <a>, never HTML).
  function richText(text) {
    const frag = document.createDocumentFragment();
    const re = /\bhttps?:\/\/[^\s<>"']+/g;
    let last = 0;
    for (const m of text.matchAll(re)) {
      frag.append(text.slice(last, m.index));
      frag.append(el('a', { href: m[0], target: '_blank', rel: 'noopener noreferrer', text: m[0] }));
      last = m.index + m[0].length;
    }
    frag.append(text.slice(last));
    return frag;
  }
  async function call(op, fields = {}, file = null) {
    const body = new FormData();
    body.append('op', op);
    for (const [k, v] of Object.entries(fields)) {
      if (Array.isArray(v)) v.forEach((x) => body.append(k + '[]', x));
      else body.append(k, v);
    }
    if (file) body.append('attachment', file);
    const res = await fetch(api, { method: 'POST', body, headers: { 'X-CSRF-Token': token }, credentials: 'same-origin' });
    const json = await res.json().catch(() => ({ error: 'Something went wrong. Try again.' }));
    if (!res.ok || json.error) throw new Error(json.error || 'Something went wrong. Try again.');
    return json;
  }
  function showError(node, message) {
    node.textContent = message || '';
    node.hidden = !message;
  }

  /* ---------- chat list ---------- */
  function renderList() {
    const filter = $('chat-filter').value.trim().toLowerCase();
    const key = JSON.stringify([state.list, state.presence, state.active, filter]);
    if (key === state.listKey) return;
    state.listKey = key;
    const ul = $('chat-list');
    ul.replaceChildren();
    const rows = state.list.filter((c) => !filter || (c.title + ' ' + c.preview).toLowerCase().includes(filter));
    if (!rows.length) {
      ul.append(el('li', { class: 'chat-list-empty', text: state.list.length ? 'No chats match your search.' : 'No chats yet. Start one with the pencil button.' }));
      return;
    }
    for (const c of rows) {
      const online = !c.isGroup && state.presence[c.otherId] && state.presence[c.otherId].online;
      ul.append(el('li', {}, el('button', {
        type: 'button', class: 'chat-item' + (c.id === state.active ? ' active' : '') + (c.unread ? ' is-unread' : ''),
        onclick: () => openChat(c.id), 'aria-current': c.id === state.active ? 'true' : null,
      }, [
        avatar(c.title, { group: c.isGroup, online, photo: c.photo }),
        el('span', { class: 'chat-item-main' }, [
          el('span', { class: 'chat-item-top' }, [el('strong', { text: c.title }), el('time', { text: c.when, datetime: c.at })]),
          el('span', { class: 'chat-item-bottom' }, [
            el('span', { class: 'chat-item-preview', text: c.preview || (c.isGroup ? c.subtitle : 'Say hello 👋') }),
            c.unread ? el('span', { class: 'chat-badge', text: String(c.unread) }) : null,
          ]),
        ]),
      ])));
    }
  }

  /* ---------- the open chat ---------- */
  function currentListItem() {
    return state.list.find((c) => c.id === state.active);
  }
  function renderHead() {
    const d = state.detail;
    if (!d) return;
    const others = d.members.filter((m) => !m.me);
    const title = d.isGroup ? d.name : (others[0] ? others[0].name : 'Former user');
    $('chat-room-name').textContent = title;
    const status = $('chat-room-status');
    status.className = '';
    if (d.isGroup) {
      const online = others.filter((m) => m.online).length;
      status.textContent = d.members.length + ' members' + (online ? ' · ' + online + ' online' : '');
    } else if (others[0]) {
      const o = others[0];
      status.textContent = (o.online ? 'Online' : (o.lastSeen ? 'Last seen ' + ago(o.lastSeen) : 'Offline')) + (o.role ? ' · ' + o.role : '');
      if (o.online) status.className = 'is-online';
    }
    $('chat-room-avatar').replaceChildren(avatar(title, { group: d.isGroup, online: !d.isGroup && others[0] && others[0].online, photo: !d.isGroup && others[0] ? others[0].photo : null }));
    $('chat-members-btn').hidden = !d.isGroup;
  }

  function messageNode(m, prev) {
    if (m.system) return el('div', { class: 'chat-notice', dataset: { id: m.id } }, el('span', { text: m.body }));
    const grouped = prev && !prev.system && prev.senderId === m.senderId && prev.date === m.date
      && (new Date(m.at) - new Date(prev.at)) < 5 * 60 * 1000;
    const isGroup = state.detail && state.detail.isGroup;
    const bubble = el('div', { class: 'chat-bubble' + (m.deleted ? ' is-deleted' : '') });
    if (isGroup && !m.mine && !grouped) {
      const name = el('span', { class: 'chat-sender', text: m.senderName });
      name.style.setProperty('--av-h', hue(m.senderName));
      bubble.append(name);
    }
    if (m.deleted) {
      bubble.append(el('div', { class: 'chat-text', text: m.mine ? 'You deleted a message' : (m.senderName.split(' ')[0] + ' deleted a message') }));
      bubble.append(el('span', { class: 'chat-time', text: m.time, title: new Date(m.at).toLocaleString() }));
      return el('div', { class: 'chat-msg' + (m.mine ? ' mine' : '') + (grouped ? ' grouped' : ''), dataset: { id: m.id, sender: m.senderId } }, [
        !m.mine && isGroup ? (grouped ? el('span', { class: 'chat-avatar-space' }) : avatar(m.senderName, { size: 'sm', photo: m.senderPhoto })) : null,
        el('div', { class: 'chat-stack' }, [bubble, el('div', { class: 'chat-reacts', dataset: { for: m.id } })]),
      ]);
    }
    if (m.reply) {
      // The quoted message; clicking it jumps to the original when it's on screen.
      const self = m.reply.mine === m.mine && m.reply.senderName === m.senderName;
      const to = self ? (m.mine ? 'yourself' : 'themself') : (m.reply.mine ? 'you' : m.reply.senderName.split(' ')[0]);
      bubble.append(el('button', {
        type: 'button', class: 'chat-quote' + (m.reply.deleted ? ' is-deleted' : ''), title: 'Go to the original message',
        onclick: () => jumpTo(m.reply.id),
      }, [el('strong', { text: (m.mine ? 'You' : m.senderName.split(' ')[0]) + ' replied to ' + to }), el('span', { text: m.reply.text })]));
    }
    if (m.file) {
      // Photos and PDFs open in the chat's viewer; other files download. No new tabs.
      const media = { kind: m.file.kind === 'image' ? 'image' : 'pdf', url: m.file.url, name: m.file.name, meta: m.file.size, sender: m.mine ? 'You' : m.senderName, at: m.at };
      if (m.file.kind === 'image') {
        bubble.append(viewable(el('a', { class: 'chat-photo', href: m.file.url, title: 'View photo' },
          el('img', { src: m.file.url, alt: m.file.name, loading: 'lazy', onload: () => keepAtBottom() })), media));
      } else {
        const pdf = m.file.kind === 'pdf';
        const link = el('a', { class: 'chat-file', href: m.file.url, title: pdf ? 'View PDF' : 'Download ' + m.file.name, download: pdf ? undefined : m.file.name }, [
          el('span', { class: 'chat-file-badge kind-' + m.file.kind, text: { pdf: 'PDF', word: 'DOC', excel: 'XLS' }[m.file.kind] || 'FILE' }),
          el('span', { class: 'chat-file-text' }, [el('strong', { text: m.file.name }), el('small', { text: m.file.size })]),
        ]);
        bubble.append(pdf ? viewable(link, media) : link);
      }
    }
    if (m.gif) {
      bubble.classList.add('has-gif');
      const media = { kind: 'gif', url: m.gif, name: 'GIF', meta: '', sender: m.mine ? 'You' : m.senderName, at: m.at };
      bubble.append(viewable(el('button', { type: 'button', class: 'chat-gif', title: 'View GIF', 'aria-label': 'View GIF' }, [
        el('img', { src: m.gif, alt: 'GIF', loading: 'lazy', referrerpolicy: 'no-referrer', onload: () => keepAtBottom() }),
        el('span', { class: 'chat-gif-tag', text: 'GIF' }),
      ]), media));
    }
    if (m.body) bubble.append(el('div', { class: 'chat-text' }, richText(m.body)));
    bubble.append(el('span', { class: 'chat-time', text: (m.edited ? 'Edited · ' : '') + m.time, title: new Date(m.at).toLocaleString() + (m.edited ? ' (edited)' : '') }));
    const reactBtn = el('span', { class: 'chat-msg-tools' }, [
      el('button', { type: 'button', class: 'chat-react-btn', title: 'React', 'aria-label': 'React to this message', onclick: (e) => openReactBar(m.id, e.currentTarget) }, '☺'),
      el('button', { type: 'button', class: 'chat-react-btn chat-reply-btn', title: 'Reply', 'aria-label': 'Reply to this message', onclick: () => startReply(m) }, '↩'),
    ]);
    // My own messages: a "⋯" button with Edit and Delete.
    const moreBtn = m.mine ? el('button', { type: 'button', class: 'chat-react-btn chat-more-btn', title: 'More', 'aria-label': 'Edit or delete this message', 'aria-haspopup': 'menu', onclick: (e) => openMsgMenu(m.id, e.currentTarget) }, '⋯') : null;
    if (moreBtn) reactBtn.append(moreBtn);
    return el('div', { class: 'chat-msg' + (m.mine ? ' mine' : '') + (grouped ? ' grouped' : '') + (state.editing === m.id ? ' is-editing' : ''), dataset: { id: m.id, sender: m.senderId } }, [
      !m.mine && isGroup ? (grouped ? el('span', { class: 'chat-avatar-space' }) : avatar(m.senderName, { size: 'sm', photo: m.senderPhoto })) : null,
      el('div', { class: 'chat-stack' }, [bubble, el('div', { class: 'chat-reacts', dataset: { for: m.id } })]),
      reactBtn,
    ]);
  }

  /* ---------- replying to a message ---------- */
  function startReply(m) {
    stopEdit();
    state.replyTo = m.id;
    $('chat-reply-name').textContent = 'Replying to ' + (m.mine ? 'yourself' : m.senderName);
    let text = m.body ? m.body.replace(/\s+/g, ' ') : (m.gif ? 'GIF' : m.file ? (m.file.kind === 'image' ? '📷 Photo' : '📎 ' + m.file.name) : '');
    if (text.length > 120) text = text.slice(0, 119) + '…';
    $('chat-reply-text').textContent = text;
    $('chat-reply-bar').hidden = false;
    input.focus();
  }
  function stopReply() {
    state.replyTo = 0;
    $('chat-reply-bar').hidden = true;
  }
  function jumpTo(id) {
    const node = document.querySelector('.chat-msg[data-id="' + id + '"]');
    if (!node) return;
    node.scrollIntoView({ behavior: 'smooth', block: 'center' });
    node.classList.remove('is-flash');
    void node.offsetWidth; // restart the highlight
    node.classList.add('is-flash');
  }

  /* ---------- editing and deleting my messages ---------- */
  const msgMenu = el('div', { class: 'chat-msg-menu', role: 'menu', hidden: true });
  document.body.append(msgMenu);
  function openMsgMenu(messageId, anchor) {
    closePanels();
    const m = rendered.find((r) => r.id === messageId);
    if (!m || m.deleted) return;
    msgMenu.replaceChildren(
      el('button', { type: 'button', role: 'menuitem', text: 'Edit', onclick: () => { msgMenu.hidden = true; startEdit(m); } }),
      el('button', { type: 'button', role: 'menuitem', class: 'danger', text: 'Delete', onclick: () => { msgMenu.hidden = true; deleteMessage(m); } }),
    );
    msgMenu.hidden = false;
    const r = anchor.getBoundingClientRect();
    const w = msgMenu.offsetWidth;
    msgMenu.style.left = Math.max(8, Math.min(window.innerWidth - w - 8, r.left + r.width / 2 - w / 2)) + 'px';
    msgMenu.style.top = Math.max(8, r.top - msgMenu.offsetHeight - 6) + 'px';
    msgMenu.querySelector('button').focus();
  }
  function markEditing() {
    document.querySelectorAll('.chat-msg.is-editing').forEach((n) => n.classList.remove('is-editing'));
    if (state.editing) {
      const node = document.querySelector('.chat-msg[data-id="' + state.editing + '"]');
      if (node) node.classList.add('is-editing');
    }
  }
  function startEdit(m) {
    stopReply();
    clearFile();
    state.editing = m.id;
    input.value = m.body;
    $('chat-edit-chip').hidden = false;
    $('chat-composer').classList.add('is-editing'); // no attaching while editing
    markEditing();
    growInput();
    input.focus();
    input.selectionStart = input.selectionEnd = input.value.length;
  }
  function stopEdit({ clear = true } = {}) {
    if (!state.editing) return;
    state.editing = 0;
    $('chat-edit-chip').hidden = true;
    $('chat-composer').classList.remove('is-editing');
    if (clear) { input.value = ''; growInput(); }
    markEditing();
  }
  async function deleteMessage(m) {
    if (!window.confirm('Delete this message for everyone? This can’t be undone.')) return;
    try {
      await call('delete', { id: m.id });
      if (state.editing === m.id) stopEdit();
      await poll();
    } catch (e) {
      showError($('chat-error'), e.message);
    }
  }
  // Edited or deleted messages from the poll: redraw just those bubbles.
  function applyChanges(map) {
    if (!map) return;
    for (const [id, m] of Object.entries(map)) {
      const i = rendered.findIndex((r) => r.id === +id);
      if (i < 0) continue;
      if (JSON.stringify(rendered[i]) === JSON.stringify(m)) continue;
      rendered[i] = m;
      const node = document.querySelector('.chat-msg[data-id="' + id + '"]');
      if (node) node.replaceWith(messageNode(m, rendered[i - 1]));
      if (m.deleted && state.editing === m.id) stopEdit();
      if (m.deleted && state.replyTo === m.id) stopReply();
      reactionsKey = ''; // the chips live inside the redrawn bubble
    }
  }

  /* ---------- reactions ---------- */
  let reactionsKey = '';
  function applyReactions(map) {
    const key = JSON.stringify(map || {});
    if (key === reactionsKey) return;
    reactionsKey = key;
    document.querySelectorAll('.chat-reacts').forEach((box) => {
      const list = (map && map[box.dataset.for]) || [];
      box.replaceChildren(...list.map((r) => el('button', {
        type: 'button', class: 'chat-react-chip' + (r.mine ? ' mine' : ''),
        title: r.names.join(', ') + ' reacted ' + r.emoji + (r.mine ? ' (click to remove yours)' : ''),
        onclick: () => react(+box.dataset.for, r.emoji),
      }, [el('span', { text: r.emoji }), r.count > 1 ? el('span', { class: 'n', text: String(r.count) }) : null])));
    });
  }
  const reactBar = el('div', { class: 'chat-react-bar', role: 'menu', hidden: true });
  document.body.append(reactBar);
  function openReactBar(messageId, anchor) {
    closePanels();
    reactBar.replaceChildren(...data.reactions.map((e) => el('button', {
      type: 'button', role: 'menuitem', 'aria-label': 'React ' + e, text: e,
      onclick: () => { reactBar.hidden = true; react(messageId, e); },
    })));
    reactBar.hidden = false;
    const r = anchor.getBoundingClientRect();
    const w = reactBar.offsetWidth;
    reactBar.style.left = Math.max(8, Math.min(window.innerWidth - w - 8, r.left + r.width / 2 - w / 2)) + 'px';
    reactBar.style.top = Math.max(8, r.top - reactBar.offsetHeight - 6) + 'px';
    reactBar.querySelector('button').focus();
  }
  async function react(messageId, emoji) {
    try {
      await call('react', { id: messageId, emoji });
      reactionsKey = '';
      await poll();
    } catch (e) {
      showError($('chat-error'), e.message);
    }
  }

  let rendered = []; // the messages on screen, oldest first
  function appendMessages(messages, { prepend = false } = {}) {
    const box = $('chat-messages');
    if (prepend) {
      // Earlier messages: redraw everything so day separators and grouping stay right.
      rendered = messages.concat(rendered);
      redrawAll();
      return;
    }
    for (const m of messages) {
      if (rendered.some((r) => r.id === m.id)) continue;
      const prev = rendered[rendered.length - 1];
      if (!prev || prev.date !== m.date) box.append(el('div', { class: 'chat-day' }, el('span', { text: dayLabel(m.date) })));
      const node = messageNode(m, prev);
      if (state.lastId) node.classList.add('is-new');
      box.append(node);
      rendered.push(m);
      reactionsKey = ''; // new message: fill in its reactions on this poll
    }
  }
  function redrawAll() {
    reactionsKey = ''; // the reaction chips are redrawn with the messages
    const box = $('chat-messages');
    box.replaceChildren();
    const all = rendered;
    rendered = [];
    const saved = state.lastId;
    state.lastId = 0;
    appendMessages(all);
    state.lastId = saved;
  }
  /* Read receipts, as in Messenger: each other member's tiny profile picture sits under the last
     message they've seen, and moves down as they read on. My newest message nobody has seen yet says "Sent". */
  const SEEN_HEADS_MAX = 6;
  function renderSeen() {
    const d = state.detail;
    document.querySelectorAll('.chat-seen').forEach((n) => n.remove());
    if (!d) return;
    const messages = rendered.filter((m) => !m.system);
    const heads = new Map(); // message id -> members whose last seen message it is
    for (const member of d.members) {
      if (member.me) continue;
      let at = null;
      for (const m of messages) { if (m.id <= member.lastRead) at = m; else break; }
      // Nothing seen, or the last thing they saw is their own message (sending it says they saw it).
      if (!at || at.senderId === member.id) continue;
      if (!heads.has(at.id)) heads.set(at.id, []);
      heads.get(at.id).push(member);
    }
    for (const [id, people] of heads) {
      const node = document.querySelector('.chat-msg[data-id="' + id + '"]');
      if (!node) continue;
      const names = people.map((p) => p.name).join(', ');
      const row = el('div', { class: 'chat-seen chat-seen-heads', title: 'Seen by ' + names, 'aria-label': 'Seen by ' + names, role: 'img' },
        people.slice(0, SEEN_HEADS_MAX).map((p) => avatar(p.name, { size: 'xs', photo: p.photo })));
      if (people.length > SEEN_HEADS_MAX) row.append(el('span', { class: 'chat-seen-more', text: '+' + (people.length - SEEN_HEADS_MAX) }));
      node.after(row);
    }
    const mine = messages.filter((m) => m.mine);
    const last = mine[mine.length - 1];
    if (!last) return;
    const seen = d.members.some((m) => !m.me && m.lastRead >= last.id);
    const node = document.querySelector('.chat-msg[data-id="' + last.id + '"]');
    if (!seen && node) node.after(el('div', { class: 'chat-seen', text: 'Sent' }));
  }
  function renderTyping() {
    const names = (state.detail && state.detail.typing) || [];
    const box = $('chat-typing');
    box.replaceChildren();
    if (!names.length) return;
    const who = names.length === 1 ? names[0].split(' ')[0] + ' is typing' : names.length === 2 ? names.map((n) => n.split(' ')[0]).join(' and ') + ' are typing' : 'Several people are typing';
    box.append(el('span', { class: 'chat-typing-dots', 'aria-hidden': 'true' }, [el('i'), el('i'), el('i')]), who + '…');
  }

  function nearBottom() {
    const s = $('chat-scroll');
    return s.scrollHeight - s.scrollTop - s.clientHeight < 120;
  }
  let stickToBottom = true;
  function keepAtBottom() {
    if (stickToBottom) $('chat-scroll').scrollTop = $('chat-scroll').scrollHeight;
  }

  function openChat(id, { push = true } = {}) {
    if (id === state.active && state.detail) {
      app.classList.add('has-active');
      return;
    }
    state.active = id;
    state.lastId = 0;
    state.firstId = 0;
    state.detail = null;
    rendered = [];
    stopEdit();
    stopReply();
    $('chat-messages').replaceChildren();
    $('chat-typing').replaceChildren();
    $('chat-input').value = '';
    clearFile();
    closePanels();
    reactionsKey = '';
    showError($('chat-error'), '');
    $('chat-empty').hidden = !!id;
    $('chat-room').hidden = !id;
    app.classList.toggle('has-active', !!id);
    const item = currentListItem();
    if (item) {
      $('chat-room-name').textContent = item.title;
      $('chat-room-status').textContent = item.subtitle;
      $('chat-room-avatar').replaceChildren(avatar(item.title, { group: item.isGroup, photo: item.photo }));
    }
    if (push) history.replaceState(null, '', id ? '?c=' + id : window.location.pathname);
    stickToBottom = true;
    state.listKey = '';
    renderList();
    poll();
    if (id && window.matchMedia('(min-width: 761px)').matches) $('chat-input').focus();
  }

  /* ---------- live updates ---------- */
  async function poll() {
    if (state.polling) return;
    state.polling = true;
    const forChat = state.active;
    try {
      const params = new URLSearchParams({ op: 'poll' });
      if (forChat) {
        params.set('c', forChat);
        params.set('after', state.lastId);
        params.set('from', rendered[0] ? rendered[0].id : 0); // reactions for everything on screen
        if (!document.hidden) params.set('seen', '1');
      }
      const res = await fetch(api + '?' + params, { cache: 'no-store', credentials: 'same-origin' });
      if (res.status === 401) return; // signed out: session-status.js takes over
      const json = await res.json();
      if (forChat !== state.active) return; // switched chats meanwhile
      state.list = json.conversations || [];
      state.presence = json.presence || {};
      setNavCount(json.unread || 0);
      renderList();
      if (forChat && !json.active) {
        // Left the group or it no longer exists.
        openChat(0);
        return;
      }
      if (json.active) {
        const firstLoad = !state.detail;
        state.detail = json.active;
        const msgs = json.active.messages || [];
        stickToBottom = firstLoad || nearBottom() || msgs.some((m) => m.mine);
        if (msgs.length) {
          appendMessages(msgs);
          state.lastId = msgs[msgs.length - 1].id;
          if (!state.firstId) state.firstId = msgs[0].id;
        }
        if (firstLoad) $('chat-older').hidden = msgs.length < 80;
        renderHead();
        applyChanges(json.active.changed);
        applyReactions(json.active.reactions);
        renderSeen();
        renderTyping();
        keepAtBottom();
        fillMembersDialog();
      }
    } catch {
      // Try again at the next check.
    } finally {
      state.polling = false;
    }
  }
  function setNavCount(unread) {
    const link = [...document.querySelectorAll('.nav a')].find((a) => a.pathname.endsWith('/messenger'));
    if (!link) return;
    let count = link.querySelector('.count');
    if (!unread) { if (count) count.remove(); return; }
    if (!count) { count = el('span', { class: 'count' }); link.append(count); }
    count.textContent = unread;
  }
  let timer = null;
  function schedule() {
    clearTimeout(timer);
    timer = setTimeout(async () => { await poll(); schedule(); }, document.hidden ? 15000 : 3000); // gentle on the free host's daily request limit
  }
  document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); schedule(); });

  $('chat-older').addEventListener('click', async () => {
    const btn = $('chat-older');
    btn.disabled = true;
    try {
      const res = await fetch(api + '?' + new URLSearchParams({ op: 'older', c: state.active, before: rendered[0] ? rendered[0].id : 0 }), { credentials: 'same-origin' });
      const json = await res.json();
      const s = $('chat-scroll');
      const fromBottom = s.scrollHeight - s.scrollTop;
      if (json.messages && json.messages.length) appendMessages(json.messages, { prepend: true });
      renderSeen();
      s.scrollTop = s.scrollHeight - fromBottom;
      btn.hidden = !json.messages || json.messages.length < 80;
    } finally {
      btn.disabled = false;
    }
  });
  $('chat-scroll').addEventListener('scroll', () => { stickToBottom = nearBottom(); });

  /* ---------- composer ---------- */
  const input = $('chat-input');
  const fileInput = $('chat-file');
  function growInput() {
    input.style.height = 'auto';
    input.style.height = Math.min(input.scrollHeight, 160) + 'px';
  }
  function clearFile() {
    fileInput.value = '';
    $('chat-file-chip').hidden = true;
  }
  fileInput.addEventListener('change', () => {
    const f = fileInput.files[0];
    if (!f) return clearFile();
    if (f.size > data.maxMb * 1024 * 1024) {
      showError($('chat-error'), 'That file is too large. Send a file up to ' + data.maxMb + ' MB.');
      return clearFile();
    }
    showError($('chat-error'), '');
    $('chat-file-name').textContent = f.name;
    $('chat-file-chip').hidden = false;
    input.focus();
  });
  $('chat-file-clear').addEventListener('click', clearFile);
  $('chat-edit-cancel').addEventListener('click', () => { stopEdit(); input.focus(); });
  $('chat-reply-cancel').addEventListener('click', () => { stopReply(); input.focus(); });
  input.addEventListener('input', () => {
    growInput();
    const now = Date.now();
    if (input.value.trim() && now - state.typingSentAt > 3000 && state.active) {
      state.typingSentAt = now;
      call('typing', { c: state.active, on: 1 }).catch(() => {});
    }
  });
  input.addEventListener('keydown', (event) => {
    // Enter sends; Shift+Enter makes a new line (as in most messengers).
    if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
      event.preventDefault();
      $('chat-composer').requestSubmit();
    }
    if (event.key === 'Escape' && state.editing) stopEdit();
    else if (event.key === 'Escape' && state.replyTo) stopReply();
    // Up arrow in an empty box edits my last message, as in most messengers.
    if (event.key === 'ArrowUp' && !input.value && !state.editing) {
      const last = [...rendered].reverse().find((m) => m.mine && !m.deleted);
      if (last) { event.preventDefault(); startEdit(last); }
    }
  });
  $('chat-composer').addEventListener('submit', async (event) => {
    event.preventDefault();
    const body = input.value.trim();
    const file = fileInput.files[0] || null;
    const editing = state.editing;
    if ((!body && !file && !editing) || state.sending || !state.active) return;
    state.sending = true;
    $('chat-send').disabled = true;
    showError($('chat-error'), '');
    try {
      if (editing) {
        await call('edit', { id: editing, body });
        stopEdit();
        await poll();
        return;
      }
      await call('send', { c: state.active, body, replyTo: state.replyTo }, file);
      stopReply();
      input.value = '';
      growInput();
      clearFile();
      state.typingSentAt = 0;
      stickToBottom = true;
      await poll();
    } catch (e) {
      showError($('chat-error'), e.message);
    } finally {
      state.sending = false;
      $('chat-send').disabled = false;
      input.focus();
    }
  });
  $('chat-back').addEventListener('click', () => {
    app.classList.remove('has-active');
  });
  $('chat-filter').addEventListener('input', renderList);

  /* ---------- emoji picker ---------- */
  const EMOJI = {
    'Smileys': '😀 😃 😄 😁 😆 😅 🤣 😂 🙂 😉 😊 😇 🥰 😍 🤩 😘 😗 😚 😋 😛 😜 🤪 😝 🤑 🤗 🤭 🤫 🤔 🤐 🤨 😐 😑 😶 😏 😒 🙄 😬 😌 😔 😪 😴 😷 🤒 🤕 🥵 🥶 🥴 😵 🤯 🥳 😎 🤓 🧐 😕 😟 🙁 😮 😯 😲 😳 🥺 😦 😧 😨 😰 😥 😢 😭 😱 😖 😣 😞 😓 😩 😫 🥱 😤 😡 😠 🤬',
    'Gestures': '👍 👎 👌 🤌 🤏 ✌️ 🤞 🤟 🤘 🤙 👈 👉 👆 👇 ☝️ ✋ 🤚 🖐️ 🖖 👋 🤝 🙏 👏 🙌 👐 🤲 💪 ✍️ 🫡 🫶',
    'Hearts': '❤️ 🧡 💛 💚 💙 💜 🖤 🤍 🤎 💔 ❣️ 💕 💞 💓 💗 💖 💘 💝 💯 ✨ ⭐ 🌟 🔥 💥',
    'Work': '✅ ☑️ ✔️ ❌ ❗ ❓ ⚠️ 📌 📍 📎 🖇️ 📝 ✏️ 🖊️ 📄 📃 📑 📊 📈 📉 🗂️ 📁 📅 📆 🗓️ ⏰ ⏳ ⌛ 💼 🏢 🖥️ 💻 ⌨️ 🖨️ 📞 📱 ✉️ 📧 📨 📤 📥 🔔 🔍 🔒 🔑 💡 📢',
    'Celebrate': '🎉 🎊 🥳 🎂 🍰 🎁 🎈 🏆 🥇 🎯 👏 🙌 🍾 🥂 ☕ 🍵 🍔 🍕 🍜 🍚 🍲 🍩 🍪 🍫 🌞 🌈 🌸 🌻 🌴 🇵🇭',
    'Travel': '🚗 🚕 🚌 🚐 🚑 🚓 🛵 🚲 ✈️ 🛫 🛬 🚢 ⛴️ 🚉 🗺️ 🧭 🏨 🏝️ ⛰️ 🌧️ ⛈️ 🌀 ☀️',
  };
  const RECENT_KEY = 'hrms-chat-recent-emoji';
  function recentEmoji() {
    try { return JSON.parse(localStorage.getItem(RECENT_KEY) || '[]').slice(0, 24); } catch { return []; }
  }
  function rememberEmoji(e) {
    try { localStorage.setItem(RECENT_KEY, JSON.stringify([e, ...recentEmoji().filter((x) => x !== e)].slice(0, 24))); } catch { /* private window */ }
  }
  let emojiTab = null;
  function drawEmojiTab(name) {
    emojiTab = name;
    const list = name === 'Recent' ? recentEmoji() : EMOJI[name].split(' ');
    $('chat-emoji-tabs').querySelectorAll('button').forEach((b) => b.setAttribute('aria-selected', String(b.dataset.tab === name)));
    $('chat-emoji-grid').replaceChildren(...(list.length ? list.map((e) => el('button', { type: 'button', text: e, 'aria-label': e, onclick: () => insertEmoji(e) }))
      : [el('p', { class: 'chat-panel-note', text: 'Emojis you use will show here.' })]));
  }
  function buildEmojiTabs() {
    const tabs = [['Recent', '🕘'], ['Smileys', '😀'], ['Gestures', '👍'], ['Hearts', '❤️'], ['Work', '📝'], ['Celebrate', '🎉'], ['Travel', '🚗']];
    $('chat-emoji-tabs').replaceChildren(...tabs.map(([name, icon]) => el('button', {
      type: 'button', role: 'tab', title: name, 'aria-label': name, text: icon, dataset: { tab: name }, onclick: () => drawEmojiTab(name),
    })));
  }
  function insertEmoji(e) {
    const start = input.selectionStart ?? input.value.length;
    const end = input.selectionEnd ?? input.value.length;
    input.value = input.value.slice(0, start) + e + input.value.slice(end);
    input.selectionStart = input.selectionEnd = start + e.length;
    rememberEmoji(e);
    growInput();
    input.focus();
  }

  /* ---------- GIFs ---------- */
  let gifTimer = null;
  let gifQuery = null;
  async function loadGifs(q) {
    if (q === gifQuery) return;
    gifQuery = q;
    const grid = $('chat-gif-grid');
    grid.replaceChildren(el('p', { class: 'chat-panel-note', text: 'Loading GIFs…' }));
    try {
      const res = await fetch(api + '?' + new URLSearchParams({ op: 'gifs', q }), { credentials: 'same-origin' });
      const json = await res.json();
      if (q !== gifQuery) return;
      $('chat-gif-search').closest('.chat-search').hidden = !json.enabled;
      document.querySelector('.chat-giphy').hidden = !json.enabled;
      if (!json.enabled) {
        grid.replaceChildren(el('p', { class: 'chat-panel-note' }, [
          'GIF search isn’t turned on for this system yet. You can still send a GIF from your computer below. ',
          el('span', { class: 'muted', text: '(HR: add a free GIPHY API key as GIPHY_API_KEY in api/config.php.)' }),
        ]));
        return;
      }
      if (json.error || !json.gifs.length) {
        grid.replaceChildren(el('p', { class: 'chat-panel-note', text: json.error || 'No GIFs found. Try another word.' }));
        return;
      }
      grid.replaceChildren(...json.gifs.map((g) => el('button', { type: 'button', class: 'chat-gif-pick', title: g.title, 'aria-label': 'Send GIF: ' + g.title, onclick: () => sendGif(g.url) },
        el('img', { src: g.preview, alt: g.title, loading: 'lazy', referrerpolicy: 'no-referrer' }))));
    } catch {
      grid.replaceChildren(el('p', { class: 'chat-panel-note', text: 'GIFs couldn’t be loaded right now. Try again.' }));
      gifQuery = null;
    }
  }
  async function sendGif(url) {
    closePanels();
    if (!state.active) return;
    try {
      await call('send', { c: state.active, gif: url, body: '', replyTo: state.replyTo });
      stopReply();
      stickToBottom = true;
      await poll();
    } catch (e) {
      showError($('chat-error'), e.message);
    }
  }
  $('chat-gif-search').addEventListener('input', (event) => {
    clearTimeout(gifTimer);
    gifTimer = setTimeout(() => loadGifs(event.target.value.trim()), 350);
  });
  $('chat-gif-file').addEventListener('change', async (event) => {
    const f = event.target.files[0];
    event.target.value = '';
    if (!f || !state.active) return;
    closePanels();
    if (f.size > data.maxMb * 1024 * 1024) return showError($('chat-error'), 'That GIF is too large. Send one up to ' + data.maxMb + ' MB.');
    try {
      await call('send', { c: state.active, body: '', replyTo: state.replyTo }, f);
      stopReply();
      stickToBottom = true;
      await poll();
    } catch (e) {
      showError($('chat-error'), e.message);
    }
  });

  /* ---------- the two pop-up panels ---------- */
  function closePanels() {
    for (const [panel, btn] of [['chat-emoji-panel', 'chat-emoji-btn'], ['chat-gif-panel', 'chat-gif-btn']]) {
      $(panel).hidden = true;
      $(btn).setAttribute('aria-expanded', 'false');
    }
    reactBar.hidden = true;
    msgMenu.hidden = true;
  }
  function togglePanel(panel, btn) {
    const opening = $(panel).hidden;
    closePanels();
    if (!opening) return;
    $(panel).hidden = false;
    $(btn).setAttribute('aria-expanded', 'true');
    if (panel === 'chat-emoji-panel') {
      if (!emojiTab) buildEmojiTabs();
      drawEmojiTab(emojiTab || (recentEmoji().length ? 'Recent' : 'Smileys'));
    } else {
      loadGifs($('chat-gif-search').value.trim());
      if (!$('chat-gif-search').closest('.chat-search').hidden) $('chat-gif-search').focus();
    }
  }
  $('chat-emoji-btn').addEventListener('click', () => togglePanel('chat-emoji-panel', 'chat-emoji-btn'));
  $('chat-gif-btn').addEventListener('click', () => togglePanel('chat-gif-panel', 'chat-gif-btn'));
  document.addEventListener('click', (event) => {
    if (event.target.closest('.chat-panel, #chat-emoji-btn, #chat-gif-btn, .chat-react-bar, .chat-react-btn, .chat-msg-menu')) return;
    closePanels();
  });
  document.addEventListener('keydown', (event) => { if (event.key === 'Escape') closePanels(); });
  $('chat-scroll').addEventListener('scroll', () => { reactBar.hidden = true; msgMenu.hidden = true; });

  /* ---------- dialogs: new chat, new group, members ---------- */
  function peopleList(ul, mode, exclude = []) {
    ul.replaceChildren();
    const people = contacts.filter((c) => !exclude.includes(c.id));
    if (!people.length) ul.append(el('li', { class: 'chat-list-empty', text: 'Everyone is already here.' }));
    for (const c of people) {
      const online = state.presence[c.id] && state.presence[c.id].online;
      const inner = [avatar(c.name, { online }), el('span', { class: 'chat-person-text' }, [el('strong', { text: c.name }), el('small', { text: c.role })])];
      if (mode === 'start') {
        ul.append(el('li', { dataset: { search: (c.name + ' ' + c.role).toLowerCase() } }, el('button', { type: 'button', class: 'chat-person', onclick: () => startWith(c.id) }, inner)));
      } else {
        ul.append(el('li', { dataset: { search: (c.name + ' ' + c.role).toLowerCase() } }, el('label', { class: 'chat-person' }, [
          ...inner, el('input', { type: 'checkbox', name: 'members', value: c.id, class: 'chat-check' }),
        ])));
      }
    }
  }
  document.addEventListener('input', (event) => {
    const filter = event.target.closest('[data-people-filter]');
    if (!filter) return;
    const q = filter.value.trim().toLowerCase();
    filter.closest('.modal-body, form').querySelectorAll('.chat-people li[data-search]').forEach((li) => { li.hidden = q && !li.dataset.search.includes(q); });
  });
  function openDialog(id) {
    const dialog = $(id);
    dialog.querySelectorAll('[data-dialog-error]').forEach((n) => showError(n, ''));
    dialog.querySelectorAll('[data-people-filter]').forEach((n) => { n.value = ''; });
    if (id === 'chat-new-dialog') peopleList(dialog.querySelector('[data-people="start"]'), 'start');
    if (id === 'chat-group-dialog') {
      dialog.querySelector('form').reset();
      peopleList(dialog.querySelector('[data-people="pick"]'), 'pick');
    }
    if (id === 'chat-members-dialog') fillMembersDialog(true);
    dialog.showModal();
  }
  document.addEventListener('click', (event) => {
    const opener = event.target.closest('[data-open]');
    if (opener) openDialog(opener.dataset.open);
    const closer = event.target.closest('[data-close]');
    if (closer) closer.closest('dialog').close();
  });
  async function startWith(userId) {
    try {
      const { id } = await call('start', { with: userId });
      $('chat-new-dialog').close();
      state.detail = null;
      await poll();
      openChat(id);
    } catch (e) {
      alert(e.message);
    }
  }
  $('chat-group-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    const form = event.target;
    const members = [...form.querySelectorAll('input[name="members"]:checked')].map((i) => i.value);
    try {
      const { id } = await call('group', { name: form.elements.name.value, members });
      $('chat-group-dialog').close();
      await poll();
      openChat(id);
    } catch (e) {
      showError(form.querySelector('[data-dialog-error]'), e.message);
    }
  });
  function fillMembersDialog(full = false) {
    const d = state.detail;
    const dialog = $('chat-members-dialog');
    if (!d || !d.isGroup || (!dialog.open && !full)) return;
    $('chat-members-title').textContent = d.name;
    if (full) dialog.querySelector('#chat-rename-form').elements.name.value = d.name;
    const ul = $('chat-member-list');
    ul.replaceChildren();
    for (const m of d.members) {
      ul.append(el('li', {}, el('div', { class: 'chat-person' }, [
        avatar(m.name, { online: m.online, photo: m.photo }),
        el('span', { class: 'chat-person-text' }, [
          el('strong', { text: m.name + (m.me ? ' (you)' : '') }),
          el('small', { text: (m.online ? 'Online' : m.lastSeen ? 'Last seen ' + ago(m.lastSeen) : 'Offline') + (m.role ? ' · ' + m.role : '') }),
        ]),
        !m.me ? el('button', { type: 'button', class: 'chat-icon-btn', title: 'Message ' + m.name, 'aria-label': 'Message ' + m.name, onclick: () => { dialog.close(); startWith(m.id); } }, '💬') : null,
      ])));
    }
    if (full) {
      dialog.querySelector('details.chat-add').open = false;
      peopleList(dialog.querySelector('[data-people="add"]'), 'pick', d.members.map((m) => m.id));
    }
  }
  $('chat-rename-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    try {
      await call('rename', { c: state.active, name: event.target.elements.name.value });
      await poll();
      fillMembersDialog(true);
    } catch (e) {
      showError($('chat-members-dialog').querySelector('[data-dialog-error]'), e.message);
    }
  });
  $('chat-add-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    const members = [...event.target.querySelectorAll('input[name="members"]:checked')].map((i) => i.value);
    try {
      await call('add', { c: state.active, members });
      await poll();
      fillMembersDialog(true);
    } catch (e) {
      showError($('chat-members-dialog').querySelector('[data-dialog-error]'), e.message);
    }
  });
  $('chat-leave').addEventListener('click', async () => {
    if (!confirm('Leave this group? You will stop getting its messages.')) return;
    try {
      await call('leave', { c: state.active });
      $('chat-members-dialog').close();
      openChat(0);
    } catch (e) {
      showError($('chat-members-dialog').querySelector('[data-dialog-error]'), e.message);
    }
  });
  // Stop "typing…" when leaving the page.
  window.addEventListener('pagehide', () => {
    if (state.active && state.typingSentAt) {
      fetch(api, { method: 'POST', keepalive: true, headers: { 'X-CSRF-Token': token }, body: new URLSearchParams({ op: 'typing', c: state.active, on: '' }) }).catch(() => {});
    }
  });

  /* ---------- photo / GIF / PDF viewer ----------
     Opens what was sent in the chat over the page instead of in a new tab. Ctrl/⌘/middle-click on a
     photo or PDF still opens it in a new tab, as a link normally would. ← → move between the
     photos, GIFs and PDFs of the open chat; Esc or a click beside the picture closes it. */
  const viewer = $('chat-viewer');
  const mediaOf = new WeakMap();
  let gallery = [];
  let galleryIndex = 0;
  let viewerBlobUrl = null;

  function viewable(node, media) {
    mediaOf.set(node, media);
    node.addEventListener('click', (event) => {
      if (event.ctrlKey || event.metaKey || event.shiftKey || event.button !== 0) return;
      event.preventDefault();
      openViewer(node);
    });
    return node;
  }

  function openViewer(node) {
    if (!viewer) return;
    gallery = [...$('chat-messages').querySelectorAll('.chat-photo, .chat-gif, .chat-file')].filter((n) => mediaOf.has(n));
    galleryIndex = Math.max(0, gallery.indexOf(node));
    showMedia();
    if (!viewer.open) viewer.showModal();
  }

  function releaseBlob() {
    if (viewerBlobUrl) URL.revokeObjectURL(viewerBlobUrl);
    viewerBlobUrl = null;
  }

  function showMedia() {
    const media = mediaOf.get(gallery[galleryIndex]);
    if (!media) return;
    releaseBlob();
    const stage = $('chat-viewer-stage');
    const when = media.at ? new Date(media.at).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' }) : '';
    $('chat-viewer-name').textContent = media.kind === 'gif' ? 'GIF' : media.name;
    $('chat-viewer-meta').textContent = [media.sender, when, media.meta, gallery.length > 1 ? `${galleryIndex + 1} of ${gallery.length}` : ''].filter(Boolean).join(' · ');
    const download = $('chat-viewer-download');
    download.href = media.url;
    download.setAttribute('download', media.kind === 'gif' ? 'chat.gif' : media.name);
    stage.classList.toggle('is-pdf', media.kind === 'pdf');
    if (media.kind === 'pdf') {
      // The file is served sandboxed (no PDF viewer in a frame), so show a local copy of it.
      stage.replaceChildren(el('p', { class: 'chat-viewer-note', text: 'Loading PDF…' }));
      const shownIndex = galleryIndex;
      fetch(media.url, { credentials: 'same-origin' })
        .then((res) => (res.ok ? res.blob() : Promise.reject(new Error(String(res.status)))))
        .then((blob) => {
          if (!viewer.open || shownIndex !== galleryIndex) return;
          viewerBlobUrl = URL.createObjectURL(new Blob([blob], { type: 'application/pdf' }));
          stage.replaceChildren(el('iframe', { class: 'chat-viewer-pdf', src: viewerBlobUrl, title: media.name }));
        })
        .catch(() => {
          if (shownIndex === galleryIndex) stage.replaceChildren(el('p', { class: 'chat-viewer-note', text: 'This PDF could not be loaded. Use the download button to save it.' }));
        });
    } else {
      stage.replaceChildren(el('img', {
        class: 'chat-viewer-img', src: media.url, alt: media.kind === 'gif' ? 'GIF' : media.name,
        referrerpolicy: media.kind === 'gif' ? 'no-referrer' : undefined,
      }));
    }
    $('chat-viewer-prev').hidden = $('chat-viewer-next').hidden = gallery.length < 2;
    $('chat-viewer-prev').disabled = galleryIndex === 0;
    $('chat-viewer-next').disabled = galleryIndex === gallery.length - 1;
  }

  function stepViewer(step) {
    const next = galleryIndex + step;
    if (next < 0 || next >= gallery.length) return;
    galleryIndex = next;
    showMedia();
  }

  if (viewer) {
    $('chat-viewer-close').addEventListener('click', () => viewer.close());
    $('chat-viewer-prev').addEventListener('click', () => stepViewer(-1));
    $('chat-viewer-next').addEventListener('click', () => stepViewer(1));
    viewer.addEventListener('keydown', (event) => {
      if (event.key === 'ArrowLeft') { event.preventDefault(); stepViewer(-1); }
      if (event.key === 'ArrowRight') { event.preventDefault(); stepViewer(1); }
    });
    // A click on the dark area around the picture closes the viewer.
    viewer.addEventListener('click', (event) => {
      if (event.target === viewer || event.target === $('chat-viewer-stage')) viewer.close();
    });
    viewer.addEventListener('close', () => {
      releaseBlob();
      $('chat-viewer-stage').replaceChildren();
    });
    // GIFs come from another site, where a plain download link would just open the picture:
    // fetch it and save the copy instead.
    $('chat-viewer-download').addEventListener('click', async (event) => {
      const media = mediaOf.get(gallery[galleryIndex]);
      if (!media || media.kind !== 'gif') return;
      event.preventDefault();
      try {
        const res = await fetch(media.url, { referrerPolicy: 'no-referrer' });
        if (!res.ok) throw new Error(String(res.status));
        const url = URL.createObjectURL(await res.blob());
        const a = el('a', { href: url, download: 'chat.gif' });
        document.body.append(a);
        a.click();
        a.remove();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
      } catch {
        $('chat-viewer-meta').textContent = 'This GIF could not be downloaded.';
      }
    });
  }

  /* ---------- start ---------- */
  (async () => {
    if (data.with) {
      await startWith(data.with);
    } else {
      openChat(state.active, { push: false });
    }
    if (!state.active) poll();
    schedule();
  })();
})();
