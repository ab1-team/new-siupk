import { chromium } from 'playwright';
import fs from 'fs';
import path from 'path';

const BASE = process.env.UAT_TENANT_URL || 'http://demo.siupknext.test';
const OUT = path.resolve('docs/test-runs/2026-11-25-live-uat');
fs.mkdirSync(OUT, { recursive: true });

const routes = [
    'master-data/members', 'master-data/members/create', 'master-data/groups', 'master-data/groups/create',
    'master-data/institutions', 'master-data/villages',
    'membership/members', 'membership/groups',
    'simpanan', 'simpanan/create', 'simpanan/bunga', 'simpanan/pengaturan',
    'lending/loans', 'lending/loans/create', 'lending/member-loans', 'lending/member-loans/create',
    'lending/proposals', 'lending/proposals/create', 'lending/simulation',
    'lending/reports/portfolio', 'lending/reports/overdue', 'lending/reports/due-today',
    'lending/reports/kolek-kelompok', 'lending/reports/kolek-individu', 'lending/reports/lpp-kelompok',
    'lending/reports/lpp-individu', 'lending/reports/cadangan-penghapusan', 'lending/reports/write-offs',
    'lending/reports/near-settlement',
    'accounting/accounts', 'accounting/chart-of-accounts', 'accounting/journals', 'accounting/journal-entries',
    'accounting/journal-entries/create', 'accounting/journal-entries/installment', 'accounting/period-close',
    'accounting/reports', 'accounting/reports/balance-sheet', 'accounting/reports/income-statement',
    'accounting/reports/cash-flow', 'accounting/reports/trial-balance', 'accounting/reports/general-ledger',
    'accounting/reports/financial-health', 'accounting/reports/calk', 'accounting/reports/budgeting',
    'accounting/tax-estimate', 'accounting/year-end/allocation', 'accounting/year-end/journal',
    'access/users', 'access/users/create', 'access/roles', 'access/roles/create',
    'assets', 'budgeting',
    'regulatory/ojk/profile', 'regulatory/ojk/collectibility', 'regulatory/ojk/health',
    'regulatory/ojk/savings', 'regulatory/ojk/active-loans', 'regulatory/ojk/balance-sheet',
    'regulatory/ojk/income-statement',
    'supervisor/notes', 'supervisor/notes/create',
    'settings', 'settings/sop', 'settings/whatsapp',
    'website/posts', 'website/posts/create', 'website/pages', 'website/pages/create',
    'website/settings', 'website/messages',
    'notifications/billing', 'billing/invoices', 'search', 'profile', 'changelog',
];

const results = [];
const badScreens = [];
let shot = 0;

const browser = await chromium.launch({
    headless: false,
    executablePath: 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
    slowMo: 45,
    args: ['--start-maximized'],
});
const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, ignoreHTTPSErrors: true });
const page = await context.newPage();
page.setDefaultTimeout(18000);
page.setDefaultNavigationTimeout(25000);

const pageErrors = [];
let current = '';
page.on('pageerror', (e) => pageErrors.push({ path: current, text: e.message.slice(0, 250) }));
page.on('console', (m) => {
    if (m.type() !== 'error') return;
    const t = m.text();
    if (/favicon|DevTools|React DevTools/i.test(t)) return;
    pageErrors.push({ path: current, text: t.slice(0, 250) });
});

try {
    await page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded' });
    await page.locator('input[autocomplete="username"]').first().fill('demo.admin');
    await page.locator('input[autocomplete="current-password"]').first().fill('Demo#2026!');
    await page.locator('form button[type="submit"]').first().click();
    await page.waitForURL((u) => !u.toString().includes('/login'), { timeout: 30000 });
    await page.waitForLoadState('networkidle').catch(() => {});
    console.log(`LOGIN_OK ${page.url()}`);

    for (const route of routes) {
        current = '/' + route;
        let status = 0;
        let heading = '';
        let inputCount = 0;
        let error = '';
        try {
            const resp = await page.goto(`${BASE}${current}`, { waitUntil: 'domcontentloaded' });
            status = resp ? resp.status() : 0;
            await page.waitForLoadState('networkidle').catch(() => {});
            const info = await page.evaluate(() => {
                const h = document.querySelector('h1, h2');
                return {
                    heading: h ? (h.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 100) : '',
                    inputs: document.querySelectorAll('input, select, textarea').length,
                };
            });
            heading = info.heading;
            inputCount = info.inputs;
        } catch (e) {
            error = e.message.split('\n')[0];
        }

        results.push({ route: current, status, heading, inputCount, error });
        const flag = status === 0 ? 'ERR' : String(status);
        console.log(`${flag} ${current} | ${heading} | inputs=${inputCount}${error ? ' | ' + error : ''}`);

        if (status === 0 || status >= 400) {
            shot += 1;
            const file = path.join(OUT, `bad-${String(shot).padStart(2, '0')}-${route.replace(/[^a-z0-9]+/gi, '-').slice(0, 60)}.png`);
            await page.screenshot({ path: file, fullPage: true }).catch(() => {});
            badScreens.push(file);
        }
        await page.waitForTimeout(120);
    }
} catch (e) {
    console.log(`FATAL=${e.message}`);
} finally {
    const ok = results.filter((r) => r.status >= 200 && r.status < 400).length;
    const restricted = results.filter((r) => r.status === 403).length;
    const errors5xx = results.filter((r) => r.status >= 500 || r.status === 0);
    const notFound = results.filter((r) => r.status === 404);
    fs.writeFileSync(path.join(OUT, 'module-sweep-result.json'), JSON.stringify({ results, pageErrors }, null, 2));
    console.log(`SWEEP total=${results.length} ok=${ok} restricted=${restricted} notFound=${notFound.length} errors=${errors5xx.length}`);
    if (notFound.length) console.log(`NOT_FOUND=${JSON.stringify(notFound)}`);
    if (errors5xx.length) console.log(`ERRORS=${JSON.stringify(errors5xx)}`);
    console.log(`PAGE_ERRORS=${JSON.stringify(pageErrors.slice(0, 20))}`);
    if (badScreens.length) console.log(`SCREENS=${JSON.stringify(badScreens)}`);
    await page.waitForTimeout(800);
    await browser.close();
}
