/* Live Mail (and the Chat badge): every few seconds, asks the server (page "message-live") whether any message to or
   from this account arrived, was sent or was read. If so, it updates the Messages count in the sidebar
   and, on the Messages and conversation pages, reloads just the parts marked data-live="…" in place,
   so nobody has to refresh. A half-written reply or new message is never touched. */
(() => {
  const INTERVAL = 4000;
  const page = document.querySelector('[data-msg-sig]');
  let sig = page ? page.dataset.msgSig : null;
  let checking = false;

  function setSidebarCount(unread, page = 'messages') {
    const link = [...document.querySelectorAll('.nav a')].find((a) => a.pathname.endsWith('/' + page));
    if (!link) return;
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
    const response = await fetch(window.location.href, { cache: 'no-store', credentials: 'same-origin' });
    if (!response.ok) return false;
    const next = new DOMParser().parseFromString(await response.text(), 'text/html');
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
      setSidebarCount(state.unread);
      setSidebarCount(state.chatUnread, 'messenger');
      if (page && state.sig !== sig) await refreshPage();
    } catch {
      // Try again at the next check if the network is briefly unavailable.
    } finally {
      checking = false;
    }
  }

  window.setInterval(check, INTERVAL);
  document.addEventListener('visibilitychange', check);
  check(); // right away too: opening a conversation reads its messages, so the sidebar count drops at once
})();
