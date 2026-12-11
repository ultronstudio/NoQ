/*
 * End-to-end test in a real Chrome (DevTools Protocol, no extra dependencies).
 *
 *   npm run build && node tests/browser/e2e.mjs        (HEADED=1 to watch)
 *
 * Starts its own PHP server and SQLite database in a temporary directory, so
 * the development database is never touched. It stops, breaks and restarts the
 * server to exercise outages. Needs php on PATH and Chrome (CHROME=path).
 */
import { spawn, execFileSync } from 'node:child_process';
import { mkdtempSync, writeFileSync, appendFileSync, readFileSync, existsSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { DatabaseSync } from 'node:sqlite';
import { randomBytes } from 'node:crypto';

const root = resolve(import.meta.dirname, '../..');
const work = process.env.E2E_DIR ?? mkdtempSync(join(tmpdir(), 'noq-e2e-'));
const chromePath = process.env.CHROME ?? 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const sleep = (ms) => new Promise((done) => setTimeout(done, ms));

if (existsSync(join(root, 'public/hot'))) {
    console.error('Stop the Vite dev server first (public/hot exists): the test uses built assets.');
    process.exit(2);
}

// ------------------------------------------------------------------ servers ---

function instance(name, port, extra = {}) {
    const database = join(work, `${name}.sqlite`);
    writeFileSync(database, '');
    const env = {
        ...process.env,
        APP_ENV: 'local', APP_URL: `http://127.0.0.1:${port}`, NOQ_INSTANCE: name,
        DB_CONNECTION: 'sqlite', DB_DATABASE: database, DB_URL: '',
        SESSION_DRIVER: 'database', SESSION_COOKIE: `noq_e2e_${name}`,
        CACHE_STORE: 'file', CACHE_PREFIX: `noqe2e${name}${Date.now()}_`,
        BROADCAST_CONNECTION: 'log', LOG_CHANNEL: 'stderr', QUEUE_CONNECTION: 'sync',
        NOQ_FIRST_SETUP_EMAIL: 'spravce@noq.example', NOQ_FIRST_SETUP_TOKEN: 'e2e'.repeat(16),
        ...extra,
    };
    const log = join(work, `${name}-server.log`);
    let child = null;

    const server = {
        base: `http://127.0.0.1:${port}`,
        log,
        artisan: (...args) => execFileSync('php', ['artisan', ...args], { cwd: root, env, encoding: 'utf8' }),
        db: () => { const db = new DatabaseSync(database); db.exec('PRAGMA busy_timeout = 10000'); return db; },
        async start(overrides = {}) {
            child = spawn('php', ['-S', `127.0.0.1:${port}`, '../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'],
                { cwd: join(root, 'public'), env: { ...env, ...overrides } });
            child.stderr.on('data', (data) => appendFileSync(log, data));
            child.stdout.on('data', () => {});
            for (let i = 0; i < 50; i++) {
                try { await fetch(`${server.base}/robots.txt`); return; } catch { await sleep(100); }
            }
            throw new Error('Server did not start');
        },
        async stop() {
            const exited = new Promise((done) => child.once('exit', done));
            child.kill();
            await exited;
        },
    };

    return server;
}

// ------------------------------------------------------------------ browser ---

const chrome = spawn(chromePath, [
    ...(process.env.HEADED ? [] : ['--headless=new']),
    '--remote-debugging-port=9444', `--user-data-dir=${join(work, 'chrome')}`, '--no-first-run', '--window-size=1280,900',
    '--disable-background-timer-throttling', '--disable-backgrounding-occluded-windows', '--disable-renderer-backgrounding',
    'about:blank',
]);

let endpoint;
for (let i = 0; i < 80 && !endpoint; i++) {
    await sleep(250);
    try { endpoint = (await (await fetch('http://127.0.0.1:9444/json/version')).json()).webSocketDebuggerUrl; } catch {}
}

const socket = new WebSocket(endpoint);
await new Promise((done) => socket.addEventListener('open', done));
let sequence = 0;
const waiting = new Map();
const sessions = new Map();
const problems = [];
let expectFailures = null; // label of a phase in which failed requests are intended

socket.addEventListener('message', ({ data }) => {
    const message = JSON.parse(data);

    if (message.id) {
        const { done, fail } = waiting.get(message.id);
        waiting.delete(message.id);
        message.error ? fail(new Error(message.error.message)) : done(message.result);

        return;
    }

    const actor = sessions.get(message.sessionId);

    if (!actor) return;

    if (message.method === 'Runtime.exceptionThrown') {
        problems.push(`[${actor.name}] JS exception: ${message.params.exceptionDetails.exception?.description?.split('\n')[0]}`);
    }
    if (message.method === 'Network.responseReceived' && message.params.response.status >= 500 && !expectFailures) {
        problems.push(`[${actor.name}] HTTP ${message.params.response.status} ${message.params.response.url}`);
    }
});

const send = (method, params = {}, sessionId) => new Promise((done, fail) => {
    waiting.set(++sequence, { done, fail });
    socket.send(JSON.stringify({ id: sequence, method, params, sessionId }));
});

// Helpers injected into every page: they act like a person (visible controls only).
const helpers = `
window.__toasts = [];
window.__busy = 0;
const originalFetch = window.fetch;
window.fetch = (...args) => { window.__busy++; return originalFetch(...args).finally(() => window.__busy--); };
document.addEventListener('DOMContentLoaded', () => {
    new MutationObserver(() => {
        const title = document.querySelector('.swal2-toast .swal2-title')?.textContent;
        if (title && window.__toasts.at(-1) !== title) window.__toasts.push(title);
    }).observe(document.body, { subtree: true, childList: true, characterData: true });
});
const norm = (text) => (text ?? '').replace(/\\s+/g, ' ').trim();
const shown = (element) => element.getClientRects().length > 0 && getComputedStyle(element).visibility !== 'hidden';
window.__find = (label, scope) => {
    const controls = (root) => [...root.querySelectorAll('button, a.btn, a.nav-link, a')]
        .filter((e) => shown(e) && !e.closest('.swal2-container'))
        .filter((e) => norm(e.textContent) === label || e.getAttribute('aria-label') === label || norm(e.textContent).startsWith(label + ' '));
    if (!scope) return controls(document)[0] ?? null;
    return [...document.querySelectorAll('tr, li, .card, .col, [wire\\\\:key]')]
        .filter((e) => norm(e.textContent).includes(scope) && controls(e).length)
        .sort((a, b) => a.textContent.length - b.textContent.length)
        .map((e) => controls(e)[0])[0] ?? null;
};
window.__field = (selector) => {
    const element = document.querySelector(selector);
    if (!element) return null;
    return element;
};
window.__set = (selector, value) => {
    const element = document.querySelector(selector);
    if (!element) throw new Error('No field ' + selector);
    element.value = value;
    for (const type of ['input', 'change', 'blur']) element.dispatchEvent(new Event(type, { bubbles: true }));
};
window.__text = () => norm(document.body.innerText);
`;

class Actor {
    static async create(name, server, { width = 1280, height = 900 } = {}) {
        const actor = new Actor();
        actor.name = name;
        actor.server = server;
        const { browserContextId } = await send('Target.createBrowserContext');
        const { targetId } = await send('Target.createTarget', { url: 'about:blank', browserContextId, newWindow: true });
        actor.session = (await send('Target.attachToTarget', { targetId, flatten: true })).sessionId;
        sessions.set(actor.session, actor);
        for (const domain of ['Page', 'Runtime', 'Network']) await actor.send(`${domain}.enable`);
        await actor.send('Page.addScriptToEvaluateOnNewDocument', { source: helpers });
        await actor.send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: width < 500 });

        return actor;
    }

    send(method, params) { return send(method, params, this.session); }

    async js(expression) {
        const { result, exceptionDetails } = await this.send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
        if (exceptionDetails) throw new Error(exceptionDetails.exception?.description?.split('\n')[0] ?? 'JS error');

        return result.value;
    }

    async goto(path) {
        await this.send('Page.navigate', { url: path.startsWith('http') ? path : this.server.base + path });
        await sleep(150);
        await this.waitFor(`document.readyState === 'complete' && (!document.querySelector('[wire\\\\:id]') || !!window.Livewire)`, 10000);
        await this.settle();
    }

    async waitFor(expression, timeout = 9000) {
        const end = Date.now() + timeout;
        let last;
        while (Date.now() < end) {
            try { if (await this.js(expression)) return true; } catch (error) { last = error; }
            await sleep(200);
        }
        throw new Error(`${this.name}: timed out waiting for ${expression}${last ? ` (${last.message})` : ''}`);
    }

    see(text, timeout) { return this.waitFor(`window.__text().includes(${JSON.stringify(text)})`, timeout); }
    gone(text, timeout) { return this.waitFor(`!window.__text().includes(${JSON.stringify(text)})`, timeout); }
    has(text) { return this.js(`window.__text().includes(${JSON.stringify(text)})`); }
    button(label, scope) { return this.js(`!!window.__find(${JSON.stringify(label)}, ${JSON.stringify(scope ?? null)})`); }
    path() { return this.js('location.pathname'); }

    async settle() {
        await sleep(350);
        await this.waitFor('window.__busy === 0', 8000).catch(() => {});
        await sleep(150);
    }

    async click(label, scope) {
        await this.waitFor(`!!window.__find(${JSON.stringify(label)}, ${JSON.stringify(scope ?? null)})`);
        await this.js(`window.__find(${JSON.stringify(label)}, ${JSON.stringify(scope ?? null)}).click()`);
        await this.settle();
    }

    async fill(selector, value) {
        await this.waitFor(`!!document.querySelector(${JSON.stringify(selector)})`);
        await this.js(`window.__set(${JSON.stringify(selector)}, ${JSON.stringify(value)})`);
        await sleep(80);
    }

    async check(selector, wanted = true) {
        await this.waitFor(`!!document.querySelector(${JSON.stringify(selector)})`);
        await this.js(`{ const box = document.querySelector(${JSON.stringify(selector)}); if (box.checked !== ${wanted}) box.click(); }`);
        await this.settle();
    }

    async select(selector, optionText) {
        await this.waitFor(`[...(document.querySelector(${JSON.stringify(selector)})?.options ?? [])].some((o) => o.textContent.trim() === ${JSON.stringify(optionText)})`);
        await this.js(`window.__set(${JSON.stringify(selector)}, [...document.querySelector(${JSON.stringify(selector)}).options].find((o) => o.textContent.trim() === ${JSON.stringify(optionText)}).value)`);
        await this.settle();
    }

    /** Fills the mandatory reason dialog. */
    async reason(preset, custom) {
        await this.waitFor(`!!document.querySelector('.reason-form select')`);
        await this.js(`{ const s = document.querySelector('.reason-form select'); s.value = ${JSON.stringify(custom ? '__other__' : preset)}; s.dispatchEvent(new Event('change')); }`);
        if (custom) await this.js(`document.querySelector('.reason-form textarea').value = ${JSON.stringify(custom)}`);
        await this.js(`document.querySelector('.swal2-confirm').click()`);
        await this.settle();
    }

    async confirm() {
        await this.waitFor(`!!document.querySelector('.swal2-popup:not(.swal2-toast) .swal2-confirm')`);
        await this.js(`document.querySelector('.swal2-popup:not(.swal2-toast) .swal2-confirm').click()`);
        await this.settle();
    }

    toast(text, timeout) { return this.waitFor(`window.__toasts.some((t) => t.includes(${JSON.stringify(text)}))`, timeout); }

    /** A Livewire call the page does not offer, as typed into the console. */
    async craft(componentContains, method, ...args) {
        await this.js(`{ const el = [...document.querySelectorAll('[wire\\\\:id]')].find((e) => e.getAttribute('wire:snapshot').includes(${JSON.stringify(componentContains)})); window.Livewire.find(el.getAttribute('wire:id')).$call(${JSON.stringify(method)}, ...${JSON.stringify(args)}).catch(() => {}); } 0`);
        await this.settle();
    }

    async login(email, password) {
        await this.goto('/login');
        await this.fill('#email', email);
        await this.settle();
        await this.fill('#password', password);
        await this.click('Přihlásit se');
        await sleep(600);
    }

    async logout() {
        await this.js(`document.querySelector('form[action$="/logout"]').submit()`);
        await sleep(900);
    }

    async changeTemporaryPassword(current, next) {
        await this.fill('#current_password', current);
        await this.fill('#password', next);
        await this.fill('#password_confirmation', next);
        await this.js(`document.querySelector('form button[type=submit]:not(.btn-outline-secondary)').click()`);
        await this.settle();
        await sleep(600);
    }

    async shot(name) {
        const { data } = await this.send('Page.captureScreenshot', { format: 'png' });
        writeFileSync(join(work, `${name}.png`), Buffer.from(data, 'base64'));
    }

    offline(value) {
        return this.send('Network.emulateNetworkConditions', { offline: value, latency: 0, downloadThroughput: -1, uploadThroughput: -1 });
    }
}

// ------------------------------------------------------------------- runner ---

const results = [];
let group = '';

async function step(name, body) {
    const label = `${group}: ${name}`;
    try {
        await body();
        results.push([true, label]);
        console.log(`PASS  ${label}`);
    } catch (error) {
        results.push([false, label]);
        console.log(`FAIL  ${label}\n      ${error.message}`);
        let index = 0;
        for (const actor of sessions.values()) {
            await actor.shot(`fail-${results.length}-${index++}-${actor.name}`).catch(() => {});
        }
    }
}

const expect = (condition, message) => { if (!condition) throw new Error(message); };

// Generated per run: no passwords in the repository.
const PASSWORD = `Aa1!${randomBytes(12).toString('hex')}`;
const NEW_PASSWORD = `Bb2!${randomBytes(12).toString('hex')}`;
const prague = (offsetMinutes = 0) => new Intl.DateTimeFormat('sv-SE', {
    timeZone: 'Europe/Prague', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit',
}).format(new Date(Date.now() + offsetMinutes * 60000)).replace(' ', 'T');
const isoWeekday = () => ((new Date(`${prague().slice(0, 10)}T12:00:00Z`).getUTCDay() + 6) % 7) + 1;

export const context = { Actor, instance, step, expect, results, problems, work, sleep, prague, isoWeekday, PASSWORD, NEW_PASSWORD,
    setGroup: (value) => { group = value; }, expectingFailures: (value) => { expectFailures = value; } };

try {
    const { default: scenarios } = await import('./scenarios.mjs');
    await scenarios(context);
} catch (error) {
    console.log(`ABORTED  ${error.stack}`);
    process.exitCode = 1;
}

const failed = results.filter(([ok]) => !ok);
console.log(`\n${results.length - failed.length}/${results.length} passed`);
console.log(`browser problems: ${problems.length ? '\n  ' + [...new Set(problems)].join('\n  ') : 'none'}`);
console.log(`artifacts: ${work}`);
socket.close();
chrome.kill();
process.exit(failed.length ? 1 : (process.exitCode ?? 0));
