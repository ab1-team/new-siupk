import { chromium } from 'playwright';
import fs from 'fs';
import path from 'path';

const BASE = 'http://siupknext.test';
const OUT = path.resolve('docs/test-runs/2026-11-25-live-uat');
fs.mkdirSync(OUT, { recursive: true });

const browser = await chromium.launch({
    headless: false,
    executablePath: 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
    slowMo: 250,
    args: ['--start-maximized'],
});
const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, ignoreHTTPSErrors: true });
const page = await context.newPage();
page.setDefaultTimeout(30000);

async function shot(name) {
    const file = path.join(OUT, `lifecycle-${name}.png`);
    await page.screenshot({ path: file, fullPage: true });
    console.log(`SHOT ${file}`);
}

try {
    await page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded' });
    await page.locator('input[autocomplete="username"]').first().fill('superadmin');
    await page.locator('input[autocomplete="current-password"]').first().fill('password');
    await page.locator('form button[type="submit"]').first().click();
    await page.waitForURL((u) => !u.toString().includes('/login'), { timeout: 30000 });
    await page.waitForLoadState('networkidle').catch(() => {});

    await page.goto(`${BASE}/admin/tenants`, { waitUntil: 'domcontentloaded' });
    await page.waitForLoadState('networkidle').catch(() => {});
    const href = await page.evaluate(() => {
        const links = [...document.querySelectorAll('a[href*="/admin/tenants/"]')];
        const demo = links.find((a) => /demo/i.test(a.textContent || ''));
        return demo ? demo.getAttribute('href') : null;
    });
    if (!href) throw new Error('demo tenant link not found');
    await page.goto(new URL(href, BASE).toString(), { waitUntil: 'domcontentloaded' });
    await page.waitForLoadState('networkidle').catch(() => {});
    console.log(`DETAIL=${page.url()}`);
    await shot('01-before-purge');

    await page.getByRole('button', { name: /Hapus Tenant|Delete Tenant/i }).last().click();
    await page.waitForTimeout(600);

    const dialog = page.locator('[role="dialog"]').last();
    await dialog.locator('input[type="text"]').last().fill('demo');
    await page.waitForTimeout(300);

    const confirm = dialog.getByRole('button', { name: /Hapus permanen|Delete permanently/i }).last();
    const enabled = await confirm.isEnabled();
    console.log(`CONFIRM_ENABLED=${enabled}`);
    await shot('02-typed-code');

    await confirm.click();
    await page.waitForURL((u) => /\/admin\/tenants\/?$/.test(u.toString()), { timeout: 60000 });
    await page.waitForLoadState('networkidle').catch(() => {});
    console.log(`REDIRECT=${page.url()}`);
    const body = await page.locator('body').innerText();
    const success = body.split('\n').map((s) => s.trim()).filter((s) => /dihapus|berhasil|success|tenant/i.test(s)).slice(0, 10);
    console.log(`FLASH=${JSON.stringify(success)}`);
    await shot('03-after-purge-index');

    const loginResp = await context.request.get('http://demo.siupknext.test/login', { maxRedirects: 0, failOnStatusCode: false });
    console.log(`DEMO_LOGIN_STATUS=${loginResp.status()}`);
} catch (e) {
    console.log(`FAILED=${e.message}`);
    await shot('failure').catch(() => {});
} finally {
    await page.waitForTimeout(1000);
    await browser.close();
}
