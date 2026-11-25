import { chromium } from 'playwright';
import fs from 'node:fs';
import path from 'node:path';

const BASE = 'http://siupknext.test';
const TENANT_HOST = 'demo.siupknext.test';
const TENANT = `http://${TENANT_HOST}`;
const OUT = path.resolve('docs/test-runs/2026-11-25-demo-tenant');

fs.mkdirSync(OUT, { recursive: true });
const result = { startedAt: new Date().toISOString(), steps: [], screenshots: [], errors: [] };
const log = (m) => console.log(`[${new Date().toISOString().slice(11, 19)}] ${m}`);

const browser = await chromium.launch({ headless: false, slowMo: 500, args: ['--start-maximized'] });
const context = await browser.newContext({ viewport: null, locale: 'id-ID' });
const page = await context.newPage();
page.setDefaultTimeout(90_000);
page.setDefaultNavigationTimeout(90_000);

const shot = async (name) => {
    await page.waitForTimeout(500);
    const file = path.join(OUT, `${name}.png`);
    await page.screenshot({ path: file, fullPage: true });
    result.screenshots.push(file);
    log(`screenshot -> ${file}`);
};
const note = (name, detail = '') => {
    result.steps.push({ name, detail, at: new Date().toISOString() });
    log(`${name}${detail ? ` :: ${detail}` : ''}`);
};

async function pickCombo(index, search, optionText) {
    const combo = page.locator('button[role="combobox"]').nth(index);
    await combo.scrollIntoViewIfNeeded();
    await page.waitForFunction(
        (i) => {
            const el = document.querySelectorAll('button[role="combobox"]')[i];
            return el !== undefined && !el.disabled;
        },
        index,
        { timeout: 30_000 },
    );
    await combo.click();
    const listbox = page.locator('div[role="listbox"]').last();
    await listbox.waitFor({ state: 'visible' });
    const searchBox = listbox.locator('input[type="search"]');
    if (await searchBox.count()) await searchBox.fill(search);
    const option = listbox.getByRole('option').filter({ hasText: optionText }).first();
    await option.waitFor({ state: 'visible' });
    await option.click();
    await page.waitForTimeout(500);
}

try {
    log('Login superadmin');
    await page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded' });
    await page.locator('input[autocomplete="username"]').fill('superadmin');
    await page.locator('input[autocomplete="current-password"]').fill('password');
    await page.locator('button[type="submit"]').first().click();
    await page.waitForURL(/\/admin/, { timeout: 60_000 });
    note('Login superadmin', page.url());

    await page.goto(`${BASE}/admin/tenants`, { waitUntil: 'domcontentloaded' });
    await shot('20-tenant-list-after-cleanup');

    log('Buka form tambah tenant');
    await page.goto(`${BASE}/admin/tenants/create`, { waitUntil: 'domcontentloaded' });
    await page.getByLabel('Nama Tenant').fill('Demo');
    await pickCombo(0, '32', 'JAWA BARAT');
    await pickCombo(1, '3201', 'KABUPATEN BOGOR');
    await pickCombo(2, '320104', 'SUKARAJA');

    const checkbox = page.locator('input[type="checkbox"]').first();
    if (!(await checkbox.isChecked())) await checkbox.check({ force: true });

    await shot('21-create-form-filled');

    log('Kirim form pendaftaran tenant (provisioning berjalan...)');
    await page.getByRole('button', { name: /Daftarkan Tenant/i }).click();

    const outcome = await Promise.race([
        page.waitForURL(/\/admin\/tenants\/(\d+)$/, { timeout: 240_000 }).then(() => 'created'),
        page.waitForSelector('text=Internal Server Error', { timeout: 240_000 }).then(() => 'error'),
    ]).catch((e) => {
        log(`Tidak ada hasil terdeteksi: ${e.message}`);
        return 'timeout';
    });

    if (outcome !== 'created') {
        await shot('22-create-failed');
        throw new Error(`Pendaftaran tenant gagal: ${outcome} (url=${page.url()})`);
    }

    const newId = Number(page.url().match(/\/admin\/tenants\/(\d+)$/)?.[1]);
    note('Tenant baru dibuat', `row_id=${newId} :: ${page.url()}`);

    let flashText = '';
    try {
        const toast = page.locator('.toast-card, [role="status"]').first();
        await toast.waitFor({ state: 'visible', timeout: 15_000 });
        flashText = (await toast.innerText()).replace(/\s+/g, ' ').trim();
    } catch {
        flashText = (await page.locator('body').innerText()).replace(/\s+/g, ' ').trim();
    }
    result.flash = flashText;
    note('Pesan sukses', flashText);
    await shot('23-tenant-created');

    const password = flashText.match(/password awal:\s*([^\s)]+)/i)?.[1] ?? null;
    note('Password awal akun role', password ?? 'tidak terbaca');

    log('Tambahkan custom domain');
    await page.goto(`${BASE}/admin/tenants/${newId}/edit`, { waitUntil: 'domcontentloaded' });
    await page.getByLabel('Tambah Domain').fill(TENANT_HOST);
    await page.getByRole('button', { name: 'Tambah', exact: true }).click();
    await page.waitForTimeout(300);
    await shot('24-domain-added');
    await page.getByRole('button', { name: /Simpan Perubahan/i }).click();
    await page.waitForURL(new RegExp(`/admin/tenants/${newId}$`), { timeout: 60_000 });
    note('Domain disimpan', page.url());
    await shot('25-tenant-detail-after-domain');

    log('Verifikasi domain tenant + login tenant');
    const tenantHome = await page.goto(`${TENANT}/login`, { waitUntil: 'domcontentloaded' });
    note('Domain tenant aktif', `HTTP ${tenantHome?.status()} :: ${page.url()}`);
    await shot('26-tenant-login-after');

    if (password) {
        await page.locator('input[autocomplete="username"]').fill('demo.admin');
        await page.locator('input[autocomplete="current-password"]').fill(password);
        await page.locator('button[type="submit"]').first().click();
        await page.waitForURL(/\/dashboard/, { timeout: 90_000 });
        note('Login tenant demo.admin berhasil', page.url());
        await shot('27-tenant-dashboard');

        await page.goto(`${TENANT}/master-data/members`, { waitUntil: 'domcontentloaded' });
        note('Halaman anggota tenant baru', page.url());
        await shot('28-tenant-members');
    }

    result.ok = true;
    result.tenantId = newId;
    result.password = password;
} catch (error) {
    result.ok = false;
    result.errors.push(String(error?.stack ?? error));
    console.error(error);
    try {
        await shot('29-error');
    } catch {
        // ignore
    }
} finally {
    result.finishedAt = new Date().toISOString();
    fs.writeFileSync(path.join(OUT, 'result-create.json'), JSON.stringify(result, null, 2), 'utf8');
    log(`Ringkasan -> ${path.join(OUT, 'result-create.json')}`);
    await page.waitForTimeout(2500);
    await browser.close();
}
