import { chromium } from 'playwright';
import fs from 'fs';
import path from 'path';

const BASE = process.env.UAT_TENANT_URL || 'http://demo.siupknext.test';
const OUT = path.resolve('docs/test-runs/2026-11-25-live-uat');
fs.mkdirSync(OUT, { recursive: true });

const results = [];
const consoleErrors = [];
let shot = 0;

function log(...args) { console.log(...args); }

async function shotPage(page, name, fullPage = false) {
    shot += 1;
    const file = path.join(OUT, `${String(shot).padStart(2, '0')}-${name}.png`);
    await page.screenshot({ path: file, fullPage });
    log(`SHOT ${file}`);
}

const browser = await chromium.launch({
    headless: false,
    executablePath: 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
    slowMo: 90,
    args: ['--start-maximized'],
});
const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, ignoreHTTPSErrors: true });
const page = await context.newPage();
page.setDefaultTimeout(20000);
page.setDefaultNavigationTimeout(25000);

let currentPath = '';
page.on('pageerror', (e) => consoleErrors.push({ path: currentPath, kind: 'pageerror', text: e.message.slice(0, 300) }));
page.on('console', (msg) => {
    if (msg.type() === 'error') {
        const text = msg.text();
        if (/favicon|DevTools|Download the React/i.test(text)) return;
        consoleErrors.push({ path: currentPath, kind: 'console', text: text.slice(0, 300) });
    }
});

try {
    log(`== LOGIN TENANT ${BASE} ==`);
    await page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded' });
    await page.locator('input[autocomplete="username"]').first().fill('demo.admin');
    await page.locator('input[autocomplete="current-password"]').first().fill('Demo#2026!');
    await page.locator('form button[type="submit"]').first().click();
    await page.waitForURL((u) => !u.toString().includes('/login'), { timeout: 30000 });
    await page.waitForLoadState('networkidle').catch(() => {});
    currentPath = new URL(page.url()).pathname;
    log(`LOGIN_OK url=${page.url()} title=${await page.title()}`);
    await shotPage(page, 'tenant-dashboard', true);

    const nav = await page.evaluate(() => {
        const seen = new Set();
        const out = [];
        for (const a of document.querySelectorAll('a[href]')) {
            const href = a.getAttribute('href');
            const text = (a.textContent || '').trim().replace(/\s+/g, ' ');
            if (!href || !href.startsWith('/') || href.startsWith('//')) continue;
            if (href === '/logout' || /logout|impersonat|switch-user|mark-read/i.test(href)) continue;
            if (/\.(pdf|zip|xlsx?|csv|png|jpe?g)(\?|$)/i.test(href)) continue;
            if (/export|download|print/i.test(href)) continue;
            const key = href.split('?')[0];
            if (seen.has(key)) continue;
            seen.add(key);
            out.push({ href, text });
        }
        return out;
    });

    log(`NAV_LINKS=${nav.length}`);
    log(JSON.stringify(nav.slice(0, 60)));

    const keyPatterns = [/dashboard/i, /members/i, /savings/i, /lending\/loans/i, /accounting/i, /reports/i, /settings/i, /users/i, /roles/i, /website/i];
    const maxPages = 55;
    const visited = nav.slice(0, maxPages);

    for (const item of visited) {
        currentPath = item.href.split('?')[0];
        let status = 0;
        let heading = '';
        let error = '';
        try {
            const resp = await page.goto(`${BASE}${item.href}`, { waitUntil: 'domcontentloaded' });
            status = resp ? resp.status() : 0;
            await page.waitForLoadState('networkidle').catch(() => {});
            heading = await page.evaluate(() => {
                const h = document.querySelector('h1, h2');
                return h ? (h.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 120) : '';
            });
            const isKey = keyPatterns.some((re) => re.test(item.href));
            if (isKey && shot < 14) await shotPage(page, `tenant-${item.href.replace(/[^a-z0-9]+/gi, '-').replace(/^-|-$/g, '').slice(0, 50)}`);
        } catch (e) {
            error = e.message.split('\n')[0];
        }
        results.push({ text: item.text, href: item.href, status, heading, error });
        log(`${status === 0 ? 'ERR' : status} ${item.href} | ${heading}${error ? ' | ' + error : ''}`);
        await page.waitForTimeout(180);
    }

    // Public site (GET only).
    for (const pub of ['/', '/blog', '/contact']) {
        currentPath = pub;
        try {
            const resp = await page.goto(`${BASE}${pub}`, { waitUntil: 'domcontentloaded' });
            const status = resp ? resp.status() : 0;
            const heading = await page.evaluate(() => {
                const h = document.querySelector('h1, h2');
                return h ? (h.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 120) : '';
            });
            results.push({ text: 'public', href: pub, status, heading, error: '' });
            log(`PUBLIC ${status} ${pub} | ${heading}`);
            if (pub === '/') await shotPage(page, 'tenant-public-home', true);
        } catch (e) {
            results.push({ text: 'public', href: pub, status: 0, heading: '', error: e.message });
        }
    }
} catch (e) {
    log(`FAILED=${e.message}`);
    results.push({ text: 'fatal', href: page.url(), status: 0, heading: '', error: e.message });
    await shotPage(page, 'tenant-tour-failure', true).catch(() => {});
} finally {
    const bad = results.filter((r) => r.status === 0 || r.status >= 400);
    const summary = {
        total: results.length,
        ok: results.filter((r) => r.status >= 200 && r.status < 400).length,
        bad,
        consoleErrors: consoleErrors.slice(0, 50),
    };
    fs.writeFileSync(path.join(OUT, 'tenant-tour-result.json'), JSON.stringify({ results, consoleErrors }, null, 2));
    log(`SUMMARY=${JSON.stringify({ total: summary.total, ok: summary.ok, bad: summary.bad.length, consoleErrors: summary.consoleErrors.length })}`);
    if (summary.bad.length) log(`BAD=${JSON.stringify(summary.bad)}`);
    if (summary.consoleErrors.length) log(`CONSOLE_ERRORS=${JSON.stringify(summary.consoleErrors.slice(0, 15))}`);
    await page.waitForTimeout(1000);
    await browser.close();
}
