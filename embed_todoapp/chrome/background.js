// ---- CONFIGURATION: edit this (and host_permissions in manifest.json to match) ----
const BACKEND_URL = 'https://skwarestashify.com/rockinworld/embed_todoapp/backend.php';
// ------------------------------------------------------------------------------

const MENU_ID = 'save-todo';

chrome.runtime.onInstalled.addListener(() => {
  chrome.contextMenus.removeAll(() => {
    chrome.contextMenus.create({
      id: MENU_ID,
      title: 'Save to To-Do List',
      contexts: ['selection', 'link', 'page']
    });
  });
});

chrome.contextMenus.onClicked.addListener(async (info, tab) => {
  if (info.menuItemId !== MENU_ID || !tab) return;

  // Priority: selected text > right-clicked link > page URL (empty spot)
  let text = (info.selectionText || '').replace(/\s+/g, ' ').trim();
  let kind = 'text';
  if (!text && info.linkUrl) { text = info.linkUrl; kind = 'link'; }
  if (!text) { text = info.pageUrl || tab.url || ''; kind = 'page'; }

  try {
    await saveTodo(text);
    notify(tab, { ok: true, title: 'Saved to your to-do list', message: text, kind });
  } catch (err) {
    notify(tab, { ok: false, title: err.title || 'Something went wrong', message: err.message || '', hint: err.hint || '', type: err.type || 'server' });
  }
});

async function saveTodo(name) {
  const body = new URLSearchParams({
    action: 'add',
    todo_name: name,
    todo_when: '',        // no day
    todo_type: 'normal'   // backend.php expects the lowercase value
  });

  let res;
  try {
    res = await fetch(BACKEND_URL, { method: 'POST', body, headers: { Accept: 'application/json' } });
  } catch (e) {
    throw { type: 'network', title: 'Connection problem',
            message: 'The request could not be confirmed. It may have reached the server, but the response was blocked or the connection failed.',
            hint: `Check the extension host_permissions for BACKEND_URL and the server CORS/response configuration. ${e.message || ''}`.trim() };
  }

  let txt;
  try {
    txt = await res.text();
  } catch (e) {
    throw { type: 'network', title: 'Could not read server response',
            message: 'The request may have been saved, but the server response could not be read.',
            hint: `Check the server response and connection. ${e.message || ''}`.trim() };
  }

  let json;
  try { json = JSON.parse(txt); } catch (e) {
    throw { type: 'server', title: 'Unexpected server response',
            message: 'The server sent back something the extension could not understand.',
            hint: 'Check that backend.php is reachable and has no syntax errors.' };
  }
  if (!json.ok) {
    throw json.error || { type: 'server', title: 'Something went wrong', message: 'The request failed.' };
  }
  return json;
}

// Show a styled toast inside the page (no reload, no alert()).
async function notify(tab, payload) {
  try {
    await chrome.scripting.executeScript({ target: { tabId: tab.id }, func: injectToast, args: [payload] });
  } catch (e) {
    // Pages that block injection (chrome://, Web Store...): fall back to the toolbar badge.
    chrome.action.setBadgeBackgroundColor({ color: payload.ok ? '#12a37f' : '#e04848' });
    chrome.action.setBadgeText({ text: payload.ok ? '✓' : '!' });
    setTimeout(() => chrome.action.setBadgeText({ text: '' }), 3000);
  }
}

// Runs inside the page. Uses a shadow DOM so the page's CSS can't affect it.
function injectToast(p) {
  const old = document.getElementById('__td_ext_toast');
  if (old) old.remove();

  const host = document.createElement('div');
  host.id = '__td_ext_toast';
  host.style.cssText = 'all:initial;position:fixed;top:16px;right:16px;z-index:2147483647;';
  const root = host.attachShadow({ mode: 'open' });

  const isDb = p.type === 'database';
  const accent = p.ok ? '#12a37f' : (isDb ? '#e04848' : '#e8a21b');
  const bg = p.ok ? 'linear-gradient(135deg,#f2fcf8,#e4f8f1)'
                  : (isDb ? 'linear-gradient(135deg,#fff5f5,#ffeaea)' : 'linear-gradient(135deg,#fffaf0,#fff3dc)');
  const icon = p.ok ? '✅' : (isDb ? '🛢️' : '⚠️');

  root.innerHTML = `
    <style>
      .t{display:flex;gap:.7rem;align-items:flex-start;width:340px;max-width:90vw;padding:.85rem 1rem;border-radius:12px;
         background:${bg};border:1px solid ${accent}55;border-left:5px solid ${accent};
         box-shadow:0 8px 24px rgba(20,26,40,.22);font:14px/1.4 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;
         color:#1f2430;animation:in .2s ease-out;transition:opacity .25s}
      .t.out{opacity:0}
      .i{font-size:1.3rem;line-height:1.2}
      .b{flex:1;min-width:0}
      .h{font-weight:700;margin-bottom:.15rem}
      .m{font-size:.88rem;word-break:break-word;max-height:4.2em;overflow:hidden}
      .n{font-size:.8rem;color:#7a8394;margin-top:.35rem}
      .x{border:0;background:transparent;font-size:1.2rem;color:#8a93a5;cursor:pointer;padding:0 .2rem}
      @keyframes in{from{opacity:0;transform:translateY(-8px)}to{opacity:1;transform:none}}
    </style>
    <div class="t" role="${p.ok ? 'status' : 'alert'}">
      <div class="i"></div>
      <div class="b"><div class="h"></div><div class="m"></div><div class="n" hidden></div></div>
      <button class="x" aria-label="Dismiss">×</button>
    </div>`;

  root.querySelector('.i').textContent = icon;
  root.querySelector('.h').textContent = p.title || '';
  root.querySelector('.m').textContent = p.message || '';
  if (p.hint) { const n = root.querySelector('.n'); n.textContent = p.hint; n.hidden = false; }

  const t = root.querySelector('.t');
  const close = () => { t.classList.add('out'); setTimeout(() => host.remove(), 250); };
  root.querySelector('.x').addEventListener('click', close);
  setTimeout(close, p.ok ? 2800 : 8000);

  document.documentElement.appendChild(host);
}
