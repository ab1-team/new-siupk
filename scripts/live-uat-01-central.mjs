import { chromium } from 'playwright';
import fs from 'fs';
import path from 'path';

const BASE = 'http://siupknext.test';
const OUT = path.resolve('docs/test-runs/2026-11-25-live-uat');
fs.mkdirSync(OUT, { recursive: true });

let shot = 0;
const results = [];
const consoleErrors = [];

function log(msg) { console.log(msg); }

async function snap(page, name, fullPage = true) {
    shot += 1;
    const file = path.join(OUT, `${String(shot).padStart(2, '0')}-${name}.png`);
    await page.screenshot({ path: file, fullPage });
    log(`SHOT ${file}`);
    return file;
}

async function login(page, base, user, pass) {
    await page.goto(`${base}/login`, { waitUntil: 'domcontentloaded' });
    await page.locator('input[autocomplete="username"]').first().fill(user);
    await page.locator('input[autocomplete="current-password"]').first().fill(pass);
    await page.locator('form button[type="submit"]').first().click();
    await page.waitForURL((u) => !u.toString().includes('/login'), { timeout: 30000 });
    await page.waitForLoadState('networkidle').catch(() => {});
}

async function pageInfo(page) {
    return await page.evaluate(() => ({
        url: location.href,
        title: document.title,
        headings: [...document.querySelectorAll('h1,h2,h3')]
            .map((e) => (e.textContent || '').trim().replace(/\s+/g, ' '))
            .filter(Boolean)
            .slice(0, 12),
        links: [...document.querySelectorAll('a[href]')]
            .map((a) => ({
                text: (a.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 70),
                href: a.getAttribute('href'),
            }))
            .filter((x) => x.text && x.href)
            .slice(0, 200),
    }));
}

const browser = await chromium.launch({
    headless: false,
    executablePath: 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
    slowMo: 250,
    args: ['--start-maximized'],
});
const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, ignoreHTTPSErrors: true });
const page = await context.newPage();
page.setDefaultTimeout(30000);
page.on('pageerror', (err) => consoleErrors.push(`pageerror: ${err.message}`));
page.on('console', (msg) => {
    if (msg.type() === 'error') consoleErrors.push(`console: ${msg.text().slice(0, 300)}`);
});

try {
    log('== LOGIN SUPERADMIN ==');
    await login(page, BASE, 'superadmin', 'password');
    const dash = await pageInfo(page);
    log(`URL: ${dash.url}`);
    log(`HEADINGS: ${JSON.stringify(dash.headings)}`);
    results.push({ step: 'superadmin login', url: dash.url, headings: dash.headings });
    await snap(page, 'central-dashboard');

    log('== TENANTS INDEX ==');
    await page.goto(`${BASE}/admin/tenants`, { waitUntil: 'domcontentloaded' });
    await page.waitForLoadState('networkidle').catch(() => {});
    const tenants = await pageInfo(page);
    log(`URL: ${tenants.url}`);
    log(`HEADINGS: ${JSON.stringify(tenants.headings)}`);
    const demoLinks = tenants.links.filter((l) => /demo/i.test(l.text) || /\/admin\/tenants\/\d+/.test(l.href || ''));
    log(`TENANT LINKS: ${JSON.stringify(demoLinks.slice(0, 20))}`);
    results.push({ step: 'tenants index', url: tenants.url, demoLinks: demoLinks.slice(0, 20) });
    await snap(page, 'tenants-index');

    const demo = demoLinks.find((l) => /demo/i.test(l.text)) || demoLinks.find((l) => /\/admin\/tenants\/14/.test(l.href || ''));
    if (!demo) throw new Error('Link tenant demo tidak ditemukan di halaman index');

    log('== TENANT DEMO DETAIL ==');
    await page.goto(new URL(demo.href, BASE).toString(), { waitUntil: 'domcontentloaded' });
    await page.waitForLoadState('networkidle').catch(() => {});
    const detail = await pageInfo(page);
    log(`URL: ${detail.url}`);
    log(`HEADINGS: ${JSON.stringify(detail.headings)}`);
    const body = await page.locator('body').innerText();
    const hasDelete = /Hapus Tenant|Delete Tenant/i.test(body);
    log(`HAS_HAPUS_TENANT=${hasDelete}`);
    results.push({ step: 'tenant detail', url: detail.url, hasDeleteZone: hasDelete, headings: detail.headings });
    await snap(page, 'tenant-demo-detail');

    log('== OPEN PURGE DIALOG (NO DELETE) ==');
    const danger = page.getByText(/Hapus Tenant|Delete Tenant/i).last();
    await danger.scrollIntoViewIfNeeded();
    await page.waitForTimeout(500);
    await snap(page, 'tenant-demo-danger-zone');

    const purgeButton = page.getByRole('button', { name: /Hapus Tenant|Delete Tenant/i }).last();
    await purgeButton.click();
    await page.waitForTimeout(800);

    const dialogText = await page.locator('[role="dialog"]').last().innerText().catch(() => '');
    log(`DIALOG: ${dialogText.replace(/\s+/g, ' ').slice(0, 600)}`);
    await snap(page, 'purge-dialog-open');

    const dialog = page.locator('[role="dialog"]').last();
    await dialog.locator('input[type="text"]').last().fill('kode-salah');
    await page.waitForTimeout(300);

    const guard = await page.evaluate(() => {
        const d = [...document.querySelectorAll('[role="dialog"]')].pop();
        const button = [...d.querySelectorAll('button')].find((b) => /Hapus permanen|Delete permanently/i.test(b.textContent || ''));
        return { value: d.querySelector('input[type="text"]')?.value, disabled: button?.disabled };
    });
    const wrongCodeBlocked = guard.disabled === true;
    log(`WRONG_CODE_BLOCKED=${wrongCodeBlocked} (value=${guard.value})`);
    await snap(page, 'purge-dialog-wrong-code');
    results.push({ step: 'purge dialog wrong code', blocked: wrongCodeBlocked });

    if (!wrongCodeBlocked) {
        // Jangan pernah menekan tombol hapus saat guard gagal: batalkan saja.
        log('WARNING: tombol konfirmasi aktif dengan kode salah; dibatalkan tanpa menghapus.');
    }

    await dialog.getByRole('button', { name: /Batal|Cancel/i }).last().click().catch(() => {});
    await page.waitForTimeout(500);

    log('== END STAGE 1 ==');
} catch (err) {
    log(`FAILED: ${err.message}`);
    await snap(page, 'central-failure').catch(() => {});
    results.push({ step: 'failure', error: err.message });
} finally {
    fs.writeFileSync(path.join(OUT, 'stage1-result.json'), JSON.stringify({ results, consoleErrors }, null, 2));
    log(`CONSOLE_ERRORS=${JSON.stringify(consoleErrors.slice(0, 20))}`);
    await page.waitForTimeout(1500);
    await browser.close();
}
