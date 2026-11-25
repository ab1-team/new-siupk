import { chromium } from 'playwright';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

const BASE = 'http://siupknext.test';
const TENANT_HOST = 'demo.siupknext.test';
const TENANT = `http://${TENANT_HOST}`;
const PURGE_SCRIPT = 'C:/Users/fandi/AppData/Local/Temp/opencode/purge_tenant_demo.php';
const OUT = path.resolve('docs/test-runs/2026-11-25-demo-tenant');

fs.mkdirSync(OUT, { recursive: true });

const result = { startedAt: new Date().toISOString(), steps: [], screenshots: [], errors: [] };

const log = (message) => console.log(`[${new Date().toISOString().slice(11, 19)}] ${message}`);

const browser = await chromium.launch({
    headless: false,
    slowMo: 500,
    args: ['--start-maximized'],
});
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
    if (await searchBox.count()) {
        await searchBox.fill(search);
    }
    const option = listbox.getByRole('option').filter({ hasText: optionText }).first();
    await option.waitFor({ state: 'visible' });
    await option.click();
    await page.waitForTimeout(400);
}

try {
    // =====================================================================
    // FASE 0 - Kondisi awal
    // =====================================================================
    log('FASE 0 - Login pusat dan lihat kondisi awal tenant demo');
    await page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded' });
    await shot('01-login-pusat');

    await page.locator('input[autocomplete="username"]').fill('superadmin');
    await page.locator('input[autocomplete="current-password"]').fill('password');
    await page.locator('button[type="submit"]').first().click();
    await page.waitForURL(/\/admin/, { timeout: 60_000 });
    note('Login superadmin', page.url());
    await shot('02-admin-dashboard');

    await page.goto(`${BASE}/admin/tenants`, { waitUntil: 'domcontentloaded' });
    await page.getByText('Demo', { exact: true }).first().waitFor({ state: 'visible' });
    await shot('03-tenant-list-before');
    note('Daftar tenant sebelum hapus', 'baris Demo terlihat');

    const demoRowLink = page.locator('a[href^="/admin/tenants/"]').filter({ hasText: 'Demo' }).first();
    const demoHref = await demoRowLink.getAttribute('href');
    const demoId = Number((demoHref ?? '').split('/').pop());
    note('Tenant demo ditemukan', `row_id=${demoId}`);

    await page.goto(`${BASE}/admin/tenants/${demoId}`, { waitUntil: 'domcontentloaded' });
    await shot('04-tenant-detail-before');
    note('Detail tenant demo sebelum hapus', await page.title());

    await page.goto(`${TENANT}/login`, { waitUntil: 'domcontentloaded' });
    await shot('05-tenant-login-before');
    note('Login tenant demo masih hidup', page.url());

    // =====================================================================
    // FASE 1 - Hapus tenant (platform + shard)
    // =====================================================================
    log('FASE 1 - Menghapus tenant demo dari database platform + shard');
    const purgeOutput = execFileSync('php', ['artisan', 'tinker', PURGE_SCRIPT], {
        cwd: process.cwd(),
        encoding: 'utf8',
    });
    console.log(purgeOutput);
    const purgeJson = JSON.parse(purgeOutput.slice(purgeOutput.indexOf('{')));
    result.purge = purgeJson;
    note('Purge tenant selesai', `shard rows=${purgeJson.shard_rows_deleted}, dropped=${purgeJson.shard_tables_dropped.length}, tenant_deleted=${purgeJson.tenant_deleted}`);

    await page.goto(`${BASE}/admin/tenants`, { waitUntil: 'domcontentloaded' });
    await shot('06-tenant-list-after-delete');
    const demoStillListed = await page.getByText('Demo', { exact: true }).count();
    note('Daftar tenant setelah hapus', demoStillListed === 0 ? 'Demo sudah tidak ada' : `MASIH ADA (${demoStillListed})`);

    const gone = await page.goto(`${BASE}/admin/tenants/${demoId}`, { waitUntil: 'domcontentloaded' });
    await shot('07-tenant-detail-after-delete');
    note('Buka ulang detail tenant lama', `HTTP ${gone?.status()}`);

    const tenantGone = await page.goto(`${TENANT}/login`, { waitUntil: 'domcontentloaded' });
    await shot('08-tenant-domain-after-delete');
    note('Domain tenant setelah hapus', `HTTP ${tenantGone?.status()} :: ${page.url()}`);

    // =====================================================================
    // FASE 2 - Buat ulang tenant lewat UI pusat
    // =====================================================================
    log('FASE 2 - Membuat ulang tenant Demo lewat form admin');
    await page.goto(`${BASE}/admin/tenants/create`, { waitUntil: 'domcontentloaded' });
    await shot('09-create-form-empty');
    note('Form tambah tenant dibuka', page.url());

    await page.getByLabel('Nama Tenant').fill('Demo');
    await pickCombo(0, '32', 'JAWA BARAT');
    note('Provinsi dipilih', '32 - JAWA BARAT');
    await pickCombo(1, '3201', 'KABUPATEN BOGOR');
    note('Kabupaten dipilih', '3201 - KABUPATEN BOGOR');
    await pickCombo(2, '320104', 'SUKARAJA');
    note('Kecamatan dipilih', '320104 - SUKARAJA');

    const checkbox = page.locator('input[type="checkbox"]').first();
    if (!(await checkbox.isChecked())) {
        await checkbox.check({ force: true });
    }
    note('Modul Simpanan', 'dicantumkan');

    await shot('10-create-form-filled');

    await page.getByRole('button', { name: /Daftarkan Tenant/i }).click();

    await page.waitForURL(/\/admin\/tenants\/(\d+)$/, { timeout: 180_000 });
    const newId = Number(page.url().match(/\/admin\/tenants\/(\d+)$/)?.[1]);
    note('Tenant baru dibuat', `row_id=${newId} :: ${page.url()}`);

    // Toast berisi password awal.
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
    await shot('11-tenant-created-success');

    const password = flashText.match(/password awal:\s*([^\s)]+)/i)?.[1] ?? null;
    note('Password awal akun tenant', password ?? 'tidak terbaca');

    // =====================================================================
    // FASE 3 - Pasang custom domain demo.siupknext.test
    // =====================================================================
    log('FASE 3 - Menambahkan custom domain demo.siupknext.test');
    await page.goto(`${BASE}/admin/tenants/${newId}/edit`, { waitUntil: 'domcontentloaded' });
    await shot('12-edit-tenant');

    await page.getByLabel('Tambah Domain').fill(TENANT_HOST);
    await page.getByRole('button', { name: 'Tambah', exact: true }).click();
    await page.waitForTimeout(300);
    await shot('13-domain-added');

    await page.getByRole('button', { name: /Simpan Perubahan/i }).click();
    await page.waitForURL(new RegExp(`/admin/tenants/${newId}$`), { timeout: 60_000 });
    note('Domain disimpan', page.url());
    await shot('14-tenant-detail-after-domain');

    // =====================================================================
    // FASE 4 - Verifikasi domain tenant + login tenant
    // =====================================================================
    log('FASE 4 - Verifikasi domain tenant hidup dan login akun demo');
    const tenantHome = await page.goto(`${TENANT}/login`, { waitUntil: 'domcontentloaded' });
    note('Domain tenant aktif kembali', `HTTP ${tenantHome?.status()} :: ${page.url()}`);
    await shot('15-tenant-login-after');

    if (password) {
        await page.locator('input[autocomplete="username"]').fill('demo.admin');
        await page.locator('input[autocomplete="current-password"]').fill(password);
        await page.locator('button[type="submit"]').first().click();
        await page.waitForURL(/\/dashboard/, { timeout: 90_000 });
        note('Login tenant demo.admin berhasil', page.url());
        await shot('16-tenant-dashboard');

        await page.goto(`${TENANT}/master-data/members`, { waitUntil: 'domcontentloaded' });
        await shot('17-tenant-members-empty');
        note('Halaman anggota tenant baru', page.url());
    }

    result.ok = true;
} catch (error) {
    result.ok = false;
    result.errors.push(String(error?.stack ?? error));
    console.error(error);
    try {
        await shot('99-error');
    } catch {
        // ignore
    }
} finally {
    result.finishedAt = new Date().toISOString();
    fs.writeFileSync(path.join(OUT, 'result.json'), JSON.stringify(result, null, 2), 'utf8');
    log(`Ringkasan -> ${path.join(OUT, 'result.json')}`);
    await page.waitForTimeout(2500);
    await browser.close();
}
