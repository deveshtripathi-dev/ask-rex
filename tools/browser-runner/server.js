// REX browser runner (RD-391, Ask REX Tester mode): a headless Chromium the backoffice drives over HTTP, so the AI can
// run a test plan like a tester. The AI never talks to this service directly: the backoffice (Qa\BrowserClient) does,
// and it only exposes a few tools (click, type, select, navigate, wait) to the model.
//
// Safety:
//  - listens on 127.0.0.1 only and every request needs the shared secret (header X-Runner-Secret);
//  - pages may only navigate within RUNNER_ALLOWED_ORIGINS (the server's own backoffice); other page loads are blocked;
//  - the login is a session cookie the backoffice hands over (no password ever passes here);
//  - limits per session: actions, minutes, idle time.
//
// Settings (environment variables):
//   RUNNER_SECRET            required, the same as ai.browser_tests.runner_secret in config.inc.php
//   RUNNER_ALLOWED_ORIGINS   required, comma separated, e.g. "http://localhost" or "https://test.example.com"
//   RUNNER_PORT              default 8790
//   RUNNER_MAX_ACTIONS       default 300 per session
//   RUNNER_MAX_MINUTES       default 30 per session
//   RUNNER_IDLE_MINUTES      default 10
'use strict';

const http = require('http');
const crypto = require('crypto');
const { chromium } = require('playwright');

const SECRET = process.env.RUNNER_SECRET || '';
const ALLOWED = (process.env.RUNNER_ALLOWED_ORIGINS || '').split(',').map((o) => o.trim().replace(/\/+$/, '')).filter(Boolean);
const PORT = parseInt(process.env.RUNNER_PORT || '8790', 10);
const MAX_ACTIONS = parseInt(process.env.RUNNER_MAX_ACTIONS || '300', 10);
const MAX_MINUTES = parseInt(process.env.RUNNER_MAX_MINUTES || '30', 10);
const IDLE_MINUTES = parseInt(process.env.RUNNER_IDLE_MINUTES || '10', 10);
const MAX_ELEMENTS = 250;
const MAX_TEXT = 5000;
const VIEWPORTS = { desktop: { width: 1440, height: 900 }, phone: { width: 390, height: 844 } };

if (SECRET.length < 16 || ALLOWED.length === 0) {
  console.error('Set RUNNER_SECRET (at least 16 characters) and RUNNER_ALLOWED_ORIGINS.');
  process.exit(1);
}

let browser = null;
const sessions = new Map();

function allowedUrl(url) {
  try {
    return ALLOWED.indexOf(new URL(url).origin) > -1;
  } catch (e) {
    return false;
  }
}

function secretOk(req) {
  const given = Buffer.from(String(req.headers['x-runner-secret'] || ''));
  const wanted = Buffer.from(SECRET);
  return given.length === wanted.length && crypto.timingSafeEqual(given, wanted);
}

function send(res, status, body, type) {
  const data = type ? body : JSON.stringify(body);
  res.writeHead(status, { 'Content-Type': type || 'application/json' });
  res.end(data);
}

function readJson(req) {
  return new Promise((resolve, reject) => {
    let raw = '';
    req.on('data', (chunk) => {
      raw += chunk;
      if (raw.length > 100000) req.destroy();
    });
    req.on('end', () => {
      try {
        resolve(raw ? JSON.parse(raw) : {});
      } catch (e) {
        reject(new Error('Invalid JSON'));
      }
    });
  });
}

// Marks the visible interactive elements with data-rex-ref and lists them with a role and a readable name; the
// visible page text comes with it. Runs inside the page.
function pageSnapshot(limits) {
  const selector = 'a[href],button,input,select,textarea,summary,label[for],[role=button],[role=link],[role=tab],'
    + '[role=menuitem],[role=checkbox],[role=radio],[role=option],[role=switch],[onclick],[contenteditable=true]';
  window.__rexRef = window.__rexRef || 0;
  const visible = (el) => {
    const r = el.getBoundingClientRect();
    const s = window.getComputedStyle(el);
    return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && s.display !== 'none' && s.opacity !== '0';
  };
  const clean = (t) => String(t || '').replace(/\s+/g, ' ').trim().slice(0, 80);
  const roleOf = (el) => {
    if (el.getAttribute('role')) return el.getAttribute('role');
    const tag = el.tagName.toLowerCase();
    if (tag === 'a') return 'link';
    if (tag === 'select') return 'combobox';
    if (tag === 'textarea') return 'textbox';
    if (tag === 'input') {
      const type = (el.getAttribute('type') || 'text').toLowerCase();
      if (['checkbox', 'radio'].indexOf(type) > -1) return type;
      if (['button', 'submit', 'reset'].indexOf(type) > -1) return 'button';
      return 'textbox';
    }
    return tag === 'label' ? 'label' : 'button';
  };
  // Icon-only links and buttons: the icon's name (e.g. mdi-account-circle -> "account circle") or the link's address.
  const iconName = (el) => {
    const icon = el.querySelector && el.querySelector('i[class*="mdi-"], i[class*="fa-"]');
    const match = icon && String(icon.className).match(/(?:mdi|fa)-([a-z0-9-]+)/);
    return match ? 'icon: ' + match[1].replace(/-/g, ' ') : '';
  };
  const nameOf = (el) => {
    const label = el.id ? document.querySelector('label[for="' + CSS.escape(el.id) + '"]') : null;
    const img = el.querySelector && el.querySelector('img[alt]');
    const href = el.getAttribute('href');
    return clean(el.getAttribute('aria-label') || (label && label.innerText) || el.innerText || el.getAttribute('placeholder')
      || el.getAttribute('title') || el.getAttribute('data-original-title')
      || (el.tagName === 'INPUT' && ['button', 'submit'].indexOf(el.type) > -1 ? el.value : '')
      || (img && img.alt) || el.getAttribute('name') || iconName(el) || (href && !/^(#|javascript:)/i.test(href) ? 'link to ' + href : ''));
  };
  const elements = [];
  for (const el of document.querySelectorAll(selector)) {
    if (elements.length >= limits.maxElements || !visible(el)) continue;
    if (!el.dataset.rexRef) el.dataset.rexRef = 'e' + (++window.__rexRef);
    const item = { ref: el.dataset.rexRef, role: roleOf(el), name: nameOf(el) };
    if (el.disabled) item.disabled = true;
    if (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA') {
      if (el.type === 'password') item.value = el.value ? '***' : '';
      else if (el.type === 'checkbox' || el.type === 'radio') item.checked = el.checked;
      else item.value = String(el.value || '').slice(0, 80);
    }
    if (el.tagName === 'SELECT') {
      item.value = el.selectedOptions[0] ? clean(el.selectedOptions[0].text) : '';
      item.options = Array.from(el.options).slice(0, 20).map((o) => clean(o.text));
    }
    elements.push(item);
  }
  return {
    title: document.title,
    text: String(document.body ? document.body.innerText : '').replace(/\n\s*\n+/g, '\n').slice(0, limits.maxText),
    elements,
  };
}

async function snapshot(session) {
  const page = session.page;
  const data = await page.evaluate(pageSnapshot, { maxElements: MAX_ELEMENTS, maxText: MAX_TEXT });
  data.url = page.url();
  data.dialogs = session.dialogs.splice(0);
  data.errors = session.errors.splice(0);
  data.actions_left = MAX_ACTIONS - session.actions;
  return data;
}

async function settle(page) {
  await page.waitForLoadState('domcontentloaded', { timeout: 10000 }).catch(() => {});
  await page.waitForLoadState('networkidle', { timeout: 4000 }).catch(() => {});
}

async function startSession(body) {
  const startUrl = String(body.start_url || '');
  if (!allowedUrl(startUrl)) throw Object.assign(new Error('start_url is not an allowed origin'), { status: 400 });
  if (!browser) browser = await chromium.launch({ headless: true });
  const origin = new URL(startUrl).origin;
  const context = await browser.newContext({ viewport: VIEWPORTS[body.viewport] || VIEWPORTS.desktop, ignoreHTTPSErrors: !!body.ignore_https_errors });
  const cookies = (Array.isArray(body.cookies) ? body.cookies : []).map((c) => ({ name: String(c.name), value: String(c.value), url: origin }));
  if (cookies.length) await context.addCookies(cookies);
  const session = {
    id: crypto.randomUUID(), context, page: null, actions: 0, started: Date.now(), lastUsed: Date.now(), dialogs: [], errors: [],
    frame: null, frameNo: 0, // the live view: the latest screen-cast frame (JPEG)
  };
  // Only the allowed origins may be opened as a page (other resources, like CDN scripts, load normally).
  await context.route('**/*', (route) => {
    const request = route.request();
    if (request.isNavigationRequest() && request.frame() === request.frame().page().mainFrame() && !allowedUrl(request.url())) {
      session.errors.push('Blocked a page outside the allowed sites: ' + request.url().slice(0, 120));
      return route.abort('blockedbyclient');
    }
    return route.continue();
  });
  const page = await context.newPage();
  session.page = page;
  page.on('dialog', async (dialog) => {
    session.dialogs.push(dialog.type() + ': ' + dialog.message().slice(0, 300));
    await dialog.accept().catch(() => {});
  });
  page.on('pageerror', (error) => session.errors.push('Page error: ' + String(error.message).slice(0, 300)));
  page.on('console', (msg) => { if (msg.type() === 'error') session.errors.push('Console: ' + msg.text().slice(0, 300)); });
  await startScreencast(session);
  sessions.set(session.id, session);
  await page.goto(startUrl, { waitUntil: 'domcontentloaded', timeout: 30000 });
  await settle(page);
  return session;
}

// The live view: Chrome's screen-cast sends a JPEG whenever the page changes; the latest one is kept per session.
async function startScreencast(session) {
  const cdp = await session.context.newCDPSession(session.page);
  cdp.on('Page.screencastFrame', (frame) => {
    session.frame = Buffer.from(frame.data, 'base64');
    session.frameNo++;
    cdp.send('Page.screencastFrameAck', { sessionId: frame.sessionId }).catch(() => {});
  });
  await cdp.send('Page.startScreencast', { format: 'jpeg', quality: 60, maxWidth: 1440, maxHeight: 900, everyNthFrame: 1 });
}

// Like a person: a visible cursor glides to the element and the element is outlined, a moment before the action.
// Drawn in the page itself (no pointer events), so it shows in the live view and never blocks the click.
async function pointAt(page, locator) {
  await locator.scrollIntoViewIfNeeded({ timeout: 5000 }).catch(() => {});
  const box = await locator.boundingBox({ timeout: 5000 }).catch(() => null);
  if (!box) return;
  await page.evaluate((b) => {
    const make = (id, css, html) => {
      let el = document.getElementById(id);
      if (!el) {
        el = document.createElement('div');
        el.id = id;
        el.style.cssText = css;
        el.innerHTML = html || '';
        document.documentElement.appendChild(el);
      }
      return el;
    };
    const cursor = make('__rex_cursor', 'position:fixed;z-index:2147483647;pointer-events:none;left:' + (window.__rexX || 24) + 'px;top:'
      + (window.__rexY || 24) + 'px;transition:left .45s ease,top .45s ease;',
      '<svg width="24" height="24" viewBox="0 0 24 24"><path d="M4 2l6.5 18 2.6-7.4L20.5 10z" fill="#1d1d1f" stroke="#fff" stroke-width="1.6" stroke-linejoin="round"/></svg>');
    const outline = make('__rex_target', 'position:fixed;z-index:2147483646;pointer-events:none;border:2px solid #e53935;border-radius:6px;'
      + 'box-shadow:0 0 0 4px rgba(229,57,53,.18);transition:all .3s ease;');
    outline.style.display = 'block';
    outline.style.left = (b.x - 3) + 'px';
    outline.style.top = (b.y - 3) + 'px';
    outline.style.width = (b.width + 6) + 'px';
    outline.style.height = (b.height + 6) + 'px';
    window.__rexX = b.x + Math.min(b.width / 2, 40);
    window.__rexY = b.y + b.height / 2;
    requestAnimationFrame(() => {
      cursor.style.left = window.__rexX + 'px';
      cursor.style.top = window.__rexY + 'px';
    });
  }, box).catch(() => {});
  await page.waitForTimeout(550);
}

async function showCursor(page, visible) {
  await page.evaluate((v) => {
    const el = document.getElementById('__rex_cursor');
    if (el) el.style.visibility = v ? 'visible' : 'hidden';
  }, visible).catch(() => {});
}

async function hideOutline(page) {
  await page.evaluate(() => {
    const el = document.getElementById('__rex_target');
    if (el) el.style.display = 'none';
  }).catch(() => {}); // the page may have changed
}

async function act(session, body) {
  if (session.actions >= MAX_ACTIONS) throw Object.assign(new Error('The action limit of this session is reached'), { status: 429 });
  session.actions++;
  const page = session.page;
  const action = String(body.action || '');
  const target = () => {
    if (!/^e\d+$/.test(String(body.ref || ''))) throw Object.assign(new Error('ref must be like e12 (from the snapshot)'), { status: 400 });
    return page.locator('[data-rex-ref="' + body.ref + '"]').first();
  };
  if (['click', 'type', 'select'].indexOf(action) > -1) await pointAt(page, target());
  if (action === 'click') {
    await target().click({ timeout: 8000 });
  } else if (action === 'type') {
    const text = String(body.text || '');
    await target().fill('', { timeout: 8000 });
    // Short texts are typed key by key, so the tester sees them appear; long ones at once.
    if (text.length <= 60) await target().pressSequentially(text, { delay: 35, timeout: 8000 });
    else await target().fill(text, { timeout: 8000 });
    if (body.submit) await target().press('Enter');
  } else if (action === 'select') {
    const el = target();
    await el.selectOption({ label: String(body.text || '') }, { timeout: 8000 }).catch(() => el.selectOption(String(body.text || ''), { timeout: 8000 }));
  } else if (action === 'press') {
    await page.keyboard.press(String(body.key || 'Enter'));
  } else if (action === 'navigate') {
    const url = new URL(String(body.url || ''), page.url()).toString();
    if (!allowedUrl(url)) throw Object.assign(new Error('That page is outside the allowed sites'), { status: 400 });
    await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 30000 });
  } else if (action === 'scroll') {
    await page.mouse.wheel(0, body.direction === 'up' ? -700 : 700);
  } else if (action === 'wait') {
    await page.waitForTimeout(Math.min(10, Math.max(1, Number(body.seconds) || 2)) * 1000);
  } else {
    throw Object.assign(new Error('Unknown action ' + action), { status: 400 });
  }
  await settle(page);
  await hideOutline(page);
}

async function closeSession(id) {
  const session = sessions.get(id);
  if (!session) return;
  sessions.delete(id);
  await session.context.close().catch(() => {});
}

// Ends sessions that are idle or too old.
setInterval(() => {
  const now = Date.now();
  for (const [id, s] of sessions) {
    if (now - s.lastUsed > IDLE_MINUTES * 60000 || now - s.started > MAX_MINUTES * 60000) closeSession(id);
  }
}, 30000);

const server = http.createServer(async (req, res) => {
  if (!secretOk(req)) return send(res, 401, { error: 'Unauthorized' });
  const parts = req.url.split('?')[0].split('/').filter(Boolean); // sessions[/id[/snapshot|act|screenshot]]
  try {
    if (parts[0] !== 'sessions') return send(res, 404, { error: 'Not found' });
    if (parts.length === 1 && req.method === 'POST') {
      const session = await startSession(await readJson(req));
      return send(res, 200, Object.assign({ id: session.id }, await snapshot(session)));
    }
    const session = sessions.get(parts[1]);
    if (!session) return send(res, 404, { error: 'No such session (ended or timed out)' });
    session.lastUsed = Date.now();
    if (parts.length === 2 && req.method === 'DELETE') {
      await closeSession(session.id);
      return send(res, 200, { ok: true });
    }
    if (parts[2] === 'snapshot' && req.method === 'GET') return send(res, 200, await snapshot(session));
    if (parts[2] === 'frame' && req.method === 'GET') {
      // The live view: the latest screen-cast frame when it is newer than ?after=N, else 204.
      const after = parseInt((req.url.match(/[?&]after=(\d+)/) || [])[1] || '0', 10);
      if (!session.frame || session.frameNo <= after) {
        res.writeHead(204);
        return res.end();
      }
      res.writeHead(200, { 'Content-Type': 'image/jpeg', 'X-Frame-No': String(session.frameNo) });
      return res.end(session.frame);
    }
    if (parts[2] === 'act' && req.method === 'POST') {
      await act(session, await readJson(req));
      return send(res, 200, await snapshot(session));
    }
    if (parts[2] === 'screenshot' && req.method === 'GET') {
      // Evidence for a test result: without the cursor drawn for the live view.
      await showCursor(session.page, false);
      const png = await session.page.screenshot({ type: 'png' });
      await showCursor(session.page, true);
      return send(res, 200, png, 'image/png');
    }
    return send(res, 404, { error: 'Not found' });
  } catch (error) {
    // Playwright errors (an element that is not clickable, a timeout) go back to the AI as a normal failure.
    return send(res, error.status || 422, { error: String(error.message || error).split('\n')[0].slice(0, 400) });
  }
});

server.listen(PORT, '127.0.0.1', () => {
  console.log('REX browser runner on 127.0.0.1:' + PORT + ', allowed: ' + ALLOWED.join(', '));
});

async function shutdown() {
  for (const id of Array.from(sessions.keys())) await closeSession(id);
  if (browser) await browser.close().catch(() => {});
  process.exit(0);
}
process.on('SIGINT', shutdown);
process.on('SIGTERM', shutdown);
