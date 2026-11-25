import { chromium } from 'playwright';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

const BASE = 'http://siupknext.test';
const TENANT_HOST = 'demo.siupknext.test';
const TENANT = `http://${TENANT_HOST}`;
const OUT = path.resolve('docs/test-runs/2026-11-25-tenant-purge');

fs.mkdirSync(OUT, { recursive: true });

const result = { startedAt: new Date().toISOString(), steps: [], screenshots: [], errors: [] };
const log = (m) => console.log(`[${new Date().toISOString().slice(11, 19)}] ${m}`);
const note = (name, detail = '') => {
    result.steps.push({ name, detail, at: new Date().toISOString() });
    log(`${name}${detail ? ` :: ${detail}` : ''}`);
};

const browser = await chromium.launch({
    headless: false,
    slowMo: 350,
    args: ['--start-maximized'],
});
const context = await browser.newContext({ viewport: null, locale: 'id-ID' });
const page = await context.newPage();
page.setDefaultTimeout(90_000);
page.setDefaultNavigationTimeout(90_000);

const shot = async (name) => {
    await page.waitForTimeout(400);
    const file = path.join(OUT, `${name}.png`);
    await page.screenshot({ path: file, fullPage: true });
    result.screenshots.push(file);
    log(`screenshot -> ${file}`);
};

try {
    // 1) Login superadmin
    await page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded' });
    await page.locator('input[autocomplete="username"]').fill('superadmin');
    await page.locator('input[autocomplete="current-password"]').fill('password');
    await page.locator('button[type="submit"]').first().click();
    await page.waitForURL(/\/admin/, { timeout: 60_000 });
    note('Login superadmin', page.url());
    await shot('01-superadmin-dashboard');

    // 2) Buka tenant demo dari daftar
    await page.goto(`${BASE}/admin/tenants`, { waitUntil: 'domcontentloaded' });
    await shot('02-daftar-tenant');

    const demoLink = page.locator('a[href^="/admin/tenants/"]').filter({ hasText: 'Demo' }).first();
    if ((await demoLink.count()) === 0) {
        throw new Error('Tenant demo tidak ditemukan di daftar. Jalankan tenancy:recreate-demo dulu.');
    }

    const href = await demoLink.getAttribute('href');
    await page.goto(`${BASE}${href}`, { waitUntil: 'domcontentloaded' });
    note('Buka detail tenant demo', page.url());
    await page.getByText('Hapus Tenant', { exact: true }).first().scrollIntoViewIfNeeded();
    await shot('03-zona-hapus-tenant');

    // 3) Klik Hapus Tenant -> dialog konfirmasi
    await page.getByRole('button', { name: 'Hapus Tenant' }).first().click();
    const requireInput = page.locator('input[spellcheck="false"]').last();
    await requireInput.waitFor({ state: 'visible' });
    await shot('04-dialog-konfirmasi');

    const confirmButton = page.getByRole('button', { name: 'Hapus permanen' }).first();
    const disabledBefore = await confirmButton.isDisabled();

    await requireInput.fill('salah');
    await page.waitForTimeout(300);
    const disabledWrong = await confirmButton.isDisabled();
    await shot('05-konfirmasi-salah-disabled');

    if (disabledBefore !== true || disabledWrong !== true) {
        throw new Error('Tombol konfirmasi seharusnya disabled sebelum kode tenant cocok.');
    }
    note('Guard UI bekerja', 'tombol konfirmasi disabled saat kode belum cocok');

    await requireInput.fill('demo');
    await page.waitForTimeout(300);
    const disabledCorrect = await confirmButton.isDisabled();
    if (disabledCorrect !== false) {
        throw new Error('Tombol konfirmasi seharusnya aktif setelah kode tenant benar.');
    }
    await shot('06-konfirmasi-benar-aktif');

    await confirmButton.click();
    await page.waitForURL(/\/admin\/tenants$/, { timeout: 60_000 });
    note('Purge via UI selesai', page.url());
    await page.waitForTimeout(1200);
    await shot('07-setelah-purge-daftar');

    const demoGone = (await page.locator('a[href^="/admin/tenants/"]').filter({ hasText: 'Demo' }).count()) === 0;
    if (!demoGone) {
        throw new Error('Tenant demo masih muncul di daftar setelah purge.');
    }
    note('Tenant demo hilang dari daftar', 'OK');

    // 4) Domain tenant harus 404 setelah dihapus
    const goneResponse = await page.goto(`${TENANT}/login`, { waitUntil: 'domcontentloaded' });
    const goneStatus = goneResponse?.status();
    await shot('08-domain-login-404');
    note('Domain setelah purge', `HTTP ${goneStatus}`);
    if (goneStatus !== 404) {
        throw new Error(`Domain tenant terhapus seharusnya 404, dapat ${goneStatus}.`);
    }

    // 5) Recreate via command resmi
    const output = execFileSync('php', ['artisan', 'tenancy:recreate-demo', '--password=Demo#2026!', '--no-ansi'], {
        cwd: process.cwd(),
        encoding: 'utf8',
    });
    note('Recreate via command', output.trim().split('\n').slice(-4).join(' | '));

    // 6) Domain dan login tenant kembali normal
    const backResponse = await page.goto(`${TENANT}/login`, { waitUntil: 'domcontentloaded' });
    const backStatus = backResponse?.status();
    await shot('09-domain-login-kembali-200');
    note('Domain setelah recreate', `HTTP ${backStatus}`);
    if (backStatus !== 200) {
        throw new Error(`Domain tenant setelah recreate seharusnya 200, dapat ${backStatus}.`);
    }

    // 7) Login tenant dengan kredensial hasil recreate
    const tenantContext = await browser.newContext({ viewport: null, locale: 'id-ID' });
    const tenantPage = await tenantContext.newPage();
    tenantPage.setDefaultTimeout(90_000);
    await tenantPage.goto(`${TENANT}/login`, { waitUntil: 'domcontentloaded' });
    await tenantPage.locator('input[autocomplete="username"]').fill('demo.admin');
    await tenantPage.locator('input[autocomplete="current-password"]').fill('Demo#2026!');
    await tenantPage.locator('button[type="submit"]').first().click();
    await tenantPage.waitForURL(/\/dashboard/, { timeout: 60_000 });
    const tenantFile = path.join(OUT, '10-tenant-dashboard.png');
    await tenantPage.screenshot({ path: tenantFile, fullPage: true });
    result.screenshots.push(tenantFile);
    note('Login tenant berhasil', tenantPage.url());
    await tenantContext.close();

    result.ok = true;
} catch (error) {
    result.ok = false;
    result.errors.push(String(error?.stack || error));
    log(`ERROR: ${error?.message || error}`);
    try {
        await shot('99-error');
    } catch {
        // ignore screenshot failure
    }
    process.exitCode = 1;
} finally {
    result.finishedAt = new Date().toISOString();
    fs.writeFileSync(path.join(OUT, 'result-purge.json'), JSON.stringify(result, null, 2));
    await browser.close();
}
