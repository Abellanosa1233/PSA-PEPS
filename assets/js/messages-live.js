/* Live Mail (and the Chat and HR request badges, and the dot on the top bar's tools menu): every few seconds, asks the server (page "message-live") whether any message to or
   from this account arrived, was sent or was read. If so, it updates the Messages count in the sidebar
   and, on the Messages and conversation pages, reloads just the parts marked data-live="…" in place,
   so nobody has to refresh. A half-written reply or new message is never touched. */
(() => {
  const INTERVAL = 4000;
  const page = document.querySelector('[data-msg-sig]');
  let sig = page ? page.dataset.msgSig : null;
  let checking = false;

  // A count on a page's link: in the sidebar and in the top bar's Mail, chat and administration menu.
  function setSidebarCount(unread, page = 'messages') {
    document.querySelectorAll('.nav a, .utility-menu a').forEach((link) => {
      if (link.pathname.endsWith('/' + page)) setLinkCount(link, unread);
    });
  }

  function setLinkCount(link, unread) {
    let count = link.querySelector('.count');
    if (!unread) {
      if (count) count.remove();
      return;
    }
    if (!count) {
      count = document.createElement('span');
      count.className = 'count';
      link.appendChild(count);
    }
    count.textContent = unread;
  }

  function nearBottom(el) {
    return el.scrollHeight - el.scrollTop - el.clientHeight < 140;
  }

  async function refreshPage() {
    const address = window.location.href;
    const response = await fetch(address, { cache: 'no-store', credentials: 'same-origin' });
    if (!response.ok) return false;
    const next = new DOMParser().parseFromString(await response.text(), 'text/html');
    if (window.location.href !== address) return false; // the search changed the list meanwhile: next check
    const nextPage = next.querySelector('[data-msg-sig]');
    if (!nextPage) return false; // signed out or the page changed: leave it to session-status.js
    const thread = document.querySelector('[data-live="thread"]');
    const followThread = thread && nearBottom(thread);
    const keepScroll = thread ? thread.scrollTop : 0;
    const seen = new Set([...document.querySelectorAll('[data-msg-id]')].map((m) => m.dataset.msgId));
    document.querySelectorAll('[data-live]').forEach((part) => {
      const fresh = next.querySelector('[data-live="' + part.dataset.live + '"]');
      if (fresh) part.replaceWith(document.importNode(fresh, true));
    });
    let newest = null;
    document.querySelectorAll('[data-msg-id]').forEach((m) => {
      if (!seen.has(m.dataset.msgId)) {
        m.classList.add('msg-arrived');
        newest = m;
      }
    });
    // The conversation scrolls inside its own box: stay where the reader was, or follow new messages.
    const newThread = document.querySelector('[data-live="thread"]');
    if (newThread) {
      newThread.scrollTop = keepScroll;
      if (followThread && newest) newThread.scrollTo({ top: newThread.scrollHeight, behavior: 'smooth' });
    }
    page.dataset.msgSig = nextPage.dataset.msgSig;
    sig = nextPage.dataset.msgSig;
    return true;
  }

  async function check() {
    if (checking || document.hidden) return;
    checking = true;
    try {
      const response = await fetch('message-live', { cache: 'no-store', credentials: 'same-origin' });
      if (!response.ok) return;
      const state = await response.json();
      if (!state.signedIn) return;
      if (state.bell !== bellVersion) checkBell();
      setSidebarCount(state.unread);
      setSidebarCount(state.chatUnread, 'messenger');
      if (state.hrWaiting !== null && state.hrWaiting !== undefined) setSidebarCount(state.hrWaiting, 'hr-requests');
      if (state.hrReplied !== null && state.hrReplied !== undefined) setSidebarCount(state.hrReplied, 'contact-hr');
      // The number on the menu's button: what's new in Mail, Chat and HR requests.
      const badge = document.querySelector('[data-tools-count]');
      if (badge) {
        const total = (state.unread || 0) + (state.chatUnread || 0) + (state.hrWaiting || 0) + (state.hrReplied || 0);
        badge.hidden = !total;
        badge.textContent = total > 99 ? '99+' : String(total);
        const button = badge.closest('[data-tools-label]');
        if (button) button.setAttribute('aria-label', button.dataset.toolsLabel + (total ? ', ' + total + ' new' : ''));
      }
      if (page && state.sig !== sig) await refreshPage();
    } catch {
      // Try again at the next check if the network is briefly unavailable.
    } finally {
      checking = false;
    }
  }

  // The notification bell: re-rendered by the server as soon as check() sees that something changed (its version),
  // and every BELL_INTERVAL for what changes by itself with time. Not in a hidden tab, and not while someone is on
  // its open list (it would jump under the pointer): then the next check() after they leave it does it.
  const BELL_INTERVAL = 60000;
  let bellVersion = null; // null: fetched once after the page opens, in case something changed meanwhile
  let checkingBell = false;
  function readingBell(wrap) {
    const list = wrap.querySelector('.notification-popover');
    return wrap.open && list && (list.matches(':hover') || list.contains(document.activeElement));
  }
  async function checkBell() {
    const wrap = document.querySelector('.web-notifications-wrap');
    if (!wrap || checkingBell || document.hidden || readingBell(wrap)) return;
    checkingBell = true;
    try {
      const response = await fetch('notifications-live', { cache: 'no-store', credentials: 'same-origin' });
      if (!response.ok) return;
      const state = await response.json();
      if (!state.signedIn || typeof state.html !== 'string' || readingBell(wrap)) return;
      const hadFocus = wrap.contains(document.activeElement);
      const scrolled = wrap.querySelector('.notification-popover')?.scrollTop || 0;
      wrap.innerHTML = state.html;
      bellVersion = state.version;
      document.getElementById('notification-bell')?.setAttribute('aria-expanded', wrap.open ? 'true' : 'false');
      if (scrolled) wrap.querySelector('.notification-popover').scrollTop = scrolled;
      if (hadFocus) document.getElementById('notification-bell')?.focus();
      for (const [key, count] of Object.entries(state.counts || {})) setSidebarCount(count, key);
    } catch {
      // Try again next time.
    } finally {
      checkingBell = false;
    }
  }

  // Opening a notification marks it read, and "Mark all as read" every one shown (route notification-read);
  // the bell's number then counts only unread ones. The link opens as usual.
  function markRead(keys) {
    const popover = document.getElementById('notification-popover');
    if (!popover || !keys.length) return;
    const body = new URLSearchParams({ _token: popover.dataset.token || '' });
    keys.forEach((key) => body.append('keys[]', key));
    fetch('notification-read', { method: 'POST', body, credentials: 'same-origin', keepalive: true }).catch(() => {});
    let unread = 0;
    popover.querySelectorAll('[data-notification-key]').forEach((item) => {
      if (keys.includes(item.dataset.notificationKey)) item.classList.add('is-read');
      if (!item.classList.contains('is-read')) unread++;
    });
    const count = document.querySelector('#notification-bell .icon-count');
    if (count) { count.hidden = !unread; count.textContent = unread > 99 ? '99+' : String(unread); }
    const pill = popover.querySelector('.notification-popover-head .pill');
    if (pill) pill.textContent = unread + ' new';
    if (!unread) popover.querySelectorAll('.notification-popover-head .pill, [data-notification-read-all]').forEach((el) => el.remove());
    document.getElementById('notification-bell')?.setAttribute('aria-label', 'Notifications' + (unread ? ', ' + unread + ' new' : ''));
  }
  document.addEventListener('click', (event) => {
    const all = event.target.closest('[data-notification-read-all]');
    if (all) {
      event.preventDefault();
      markRead([...document.querySelectorAll('#notification-popover [data-notification-key]:not(.is-read)')].map((item) => item.dataset.notificationKey));
      return;
    }
    const item = event.target.closest('#notification-popover [data-notification-key]');
    if (item && !item.classList.contains('is-read')) markRead([item.dataset.notificationKey]);
  });

  window.setInterval(check, INTERVAL);
  window.setInterval(checkBell, BELL_INTERVAL);
  document.addEventListener('visibilitychange', checkBell);
  document.addEventListener('visibilitychange', check);
  check(); // right away too: opening a conversation reads its messages, so the sidebar count drops at once
})();
