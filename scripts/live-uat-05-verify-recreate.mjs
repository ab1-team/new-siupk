import { chromium } from 'playwright';
import fs from 'fs';
import path from 'path';

const TENANT = 'http://demo.siupknext.test';
const OUT = path.resolve('docs/test-runs/2026-11-25-live-uat');
fs.mkdirSync(OUT, { recursive: true });

const browser = await chromium.launch({
    headless: false,
    executablePath: 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
    slowMo: 200,
    args: ['--start-maximized'],
});
const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, ignoreHTTPSErrors: true });
const page = await context.newPage();
page.setDefaultTimeout(25000);

const consoleErrors = [];
page.on('console', (m) => { if (m.type() === 'error' && !/favicon|DevTools/i.test(m.text())) consoleErrors.push(m.text().slice(0, 200)); });

async function shot(name, fullPage = true) {
    const file = path.join(OUT, `recreate-${name}.png`);
    await page.screenshot({ path: file, fullPage });
    console.log(`SHOT ${file}`);
}

try {
    const loginResp = await context.request.get(`${TENANT}/login`, { failOnStatusCode: false });
    console.log(`DEMO_LOGIN_STATUS=${loginResp.status()}`);

    await page.goto(`${TENANT}/login`, { waitUntil: 'domcontentloaded' });
    await page.locator('input[autocomplete="username"]').first().fill('demo.admin');
    await page.locator('input[autocomplete="current-password"]').first().fill('Demo#2026!');
    await page.locator('form button[type="submit"]').first().click();
    await page.waitForURL((u) => !u.toString().includes('/login'), { timeout: 30000 });
    await page.waitForLoadState('networkidle').catch(() => {});
    console.log(`LOGIN_OK=${page.url()}`);
    await shot('01-dashboard');

    for (const route of ['/master-data/members/create', '/simpanan', '/lending/loans', '/accounting/reports']) {
        const resp = await page.goto(`${TENANT}${route}`, { waitUntil: 'domcontentloaded' });
        await page.waitForLoadState('networkidle').catch(() => {});
        const heading = await page.evaluate(() => {
            const h = document.querySelector('h1, h2');
            return h ? (h.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 100) : '';
        });
        console.log(`PAGE ${resp ? resp.status() : 0} ${route} | ${heading}`);
    }
    await shot('02-accounting-reports');

    await page.goto(`${TENANT}/`, { waitUntil: 'domcontentloaded' });
    await page.waitForLoadState('networkidle').catch(() => {});
    const publicLinks = await page.evaluate(() => {
        const out = [];
        const seen = new Set();
        for (const a of document.querySelectorAll('a[href]')) {
            const href = a.getAttribute('href');
            const text = (a.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 40);
            if (!href || !href.startsWith('/') || href.startsWith('//') || href === '/') continue;
            if (seen.has(href)) continue;
            seen.add(href);
            out.push({ text, href });
        }
        return out;
    });
    console.log(`PUBLIC_LINKS=${JSON.stringify(publicLinks)}`);
    await shot('03-public-home');
} catch (e) {
    console.log(`FAILED=${e.message}`);
    await shot('failure').catch(() => {});
} finally {
    console.log(`CONSOLE_ERRORS=${JSON.stringify(consoleErrors.slice(0, 10))}`);
    await page.waitForTimeout(800);
    await browser.close();
}
