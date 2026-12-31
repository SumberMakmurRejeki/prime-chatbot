import { expect, test, type Browser, type BrowserContext, type Page } from '@playwright/test';

/**
 * Browser acceptance FND-01-T01 untuk login akun Admin dan Operator.
 *
 * Semua context dibuat baru tanpa storageState agar cookie dan session
 * antar-skenario tidak saling memengaruhi. Credential QA dibaca dari
 * environment yang diisi oleh mekanisme QA existing dan tidak pernah
 * dicetak, disimpan, atau dimasukkan ke artefak.
 */
const ROOT_ORIGIN = 'https://prime-google.test';

const RUN_SUFFIX = `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`;
const INVALID_USERNAME = `qa_tidak_terdaftar_fnd01_${RUN_SUFFIX}`;
const THROTTLE_USERNAME = `qa_throttle_fnd01_${RUN_SUFFIX}`;
const INACTIVE_FIXTURE_USERNAME = 'qa_operator_revocation';
const INVALID_PASSWORD = 'SandiSalahFND01T01!2026';

const GENERIC_ERROR = 'Username atau password tidak valid.';

function envCredential(name: string): string {
    const value = process.env[name];

    if (!value) {
        throw new Error(`Environment ${name} wajib diisi untuk browser acceptance login QA.`);
    }

    return value;
}

async function openIsolatedContext(browser: Browser): Promise<BrowserContext> {
    return browser.newContext({ baseURL: ROOT_ORIGIN });
}

async function fillStaffForm(page: Page, username: string, password: string): Promise<void> {
    await page.goto('/login');
    await page.getByLabel('Username', { exact: true }).fill(username);
    await page.getByLabel('Password', { exact: true }).fill(password);
    await page.getByRole('button', { name: 'Masuk', exact: true }).click();
}

/**
 * Login yang diharapkan berhasil; kegagalan dilaporkan dengan pesan UI
 * tanpa nilai credential.
 */
async function submitStaffLoginExpectingRedirect(page: Page, username: string, password: string): Promise<void> {
    await fillStaffForm(page, username, password);

    const navigated = await page.waitForURL(
        (url) => url.origin === ROOT_ORIGIN && url.pathname !== '/login',
        { timeout: 10_000 },
    ).then(() => true).catch(() => false);

    if (navigated) {
        return;
    }

    const alertText = (await page.getByRole('alert').first().textContent().catch(() => null))?.trim() ?? '';
    throw new Error(`Login QA tidak mencapai halaman tujuan. Pesan UI: ${alertText || 'tidak ada'}`);
}

async function expectNoRememberCookie(context: BrowserContext): Promise<void> {
    const cookies = await context.cookies(ROOT_ORIGIN);
    const recallers = cookies.filter((cookie) => cookie.name.startsWith('remember_web_'));

    expect(recallers).toEqual([]);
}

async function logoutViaUi(page: Page): Promise<void> {
    await page.getByRole('button', { name: /Menu akun/ }).click();
    await page.getByRole('button', { name: 'Keluar', exact: true }).click();
    await expect(page).toHaveURL(/\/login$/);
}

test.describe('Login akun QA', () => {
    test('B01 Admin aktif dapat login dan membuka halaman terlindungi', async ({ browser }) => {
        const context = await openIsolatedContext(browser);

        try {
            const page = await context.newPage();

            await page.goto('/login');
            await expect(page.locator('input[name="remember"]')).toHaveCount(0);

            await submitStaffLoginExpectingRedirect(
                page,
                envCredential('PRIME_QA_ADMIN_USERNAME'),
                envCredential('PRIME_QA_ADMIN_PASSWORD'),
            );

            await expect(page).toHaveURL(/\/dashboard$/);
            await expect(page.getByRole('button', { name: /Menu akun/ })).toBeVisible();
            await expectNoRememberCookie(context);

            await page.reload();
            await expect(page).toHaveURL(/\/dashboard$/);
        } finally {
            await context.close();
        }
    });

    test('B02 Operator aktif dapat login dan membuka halaman terlindungi', async ({ browser }) => {
        const context = await openIsolatedContext(browser);

        try {
            const page = await context.newPage();

            await page.goto('/login');
            await expect(page.locator('input[name="remember"]')).toHaveCount(0);

            await submitStaffLoginExpectingRedirect(
                page,
                envCredential('PRIME_QA_OPERATOR_USERNAME'),
                envCredential('PRIME_QA_OPERATOR_PASSWORD'),
            );

            await expect(page).toHaveURL(/\/machine-access$/);
            await expect(page.getByRole('button', { name: /Menu akun/ })).toBeVisible();
            await expectNoRememberCookie(context);

            await page.reload();
            await expect(page).toHaveURL(/\/machine-access$/);
        } finally {
            await context.close();
        }
    });

    test('B03 kredensial tidak valid ditolak tanpa membocorkan status akun', async ({ browser }) => {
        const context = await openIsolatedContext(browser);

        try {
            const page = await context.newPage();

            await page.goto('/login');
            await expect(page.locator('input[name="remember"]')).toHaveCount(0);
            await expect(page.getByLabel(/ingat|remember/i)).toHaveCount(0);

            await fillStaffForm(page, INVALID_USERNAME, INVALID_PASSWORD);

            await expect(page).toHaveURL(/\/login$/);
            await expect(page.getByRole('alert')).toHaveText(GENERIC_ERROR);
            await expect(page.locator('#username')).toHaveValue(INVALID_USERNAME);
            await expect(page.locator('#password')).toHaveValue('');
            await expect(page.locator('#password-messages')).toHaveCount(0);
            await expectNoRememberCookie(context);

            await page.goto('/dashboard');
            await expect(page).toHaveURL(/\/login$/);
        } finally {
            await context.close();
        }
    });

    test('B04 akun nonaktif ditolak dengan pesan generik yang sama', async ({ browser }) => {
        const context = await openIsolatedContext(browser);

        try {
            const page = await context.newPage();

            // Fixture QA nonaktif existing dipakai tanpa mengubah datanya.
            // Password benar tidak diketahui browser; bukti password benar
            // dibuktikan pada PHPUnit, sedangkan browser membuktikan pesan
            // penolakan tidak membedakan status akun.
            await fillStaffForm(page, INACTIVE_FIXTURE_USERNAME, INVALID_PASSWORD);

            await expect(page).toHaveURL(/\/login$/);
            await expect(page.getByRole('alert')).toHaveText(GENERIC_ERROR);
            await expectNoRememberCookie(context);

            await page.goto('/dashboard');
            await expect(page).toHaveURL(/\/login$/);
        } finally {
            await context.close();
        }
    });

    test('B05 throttle menampilkan waktu tunggu dan pulih setelah jendela berakhir', async ({ browser }) => {
        test.setTimeout(180_000);

        const context = await openIsolatedContext(browser);

        try {
            const page = await context.newPage();

            for (let attempt = 1; attempt <= 5; attempt++) {
                await fillStaffForm(page, THROTTLE_USERNAME, INVALID_PASSWORD);
                await expect(page.getByRole('alert')).toHaveText(GENERIC_ERROR);
            }

            await fillStaffForm(page, THROTTLE_USERNAME, INVALID_PASSWORD);

            const errorLocator = page.getByRole('alert');
            await expect(errorLocator).toContainText('Terlalu banyak percobaan login.');
            const throttleMessage = (await errorLocator.textContent())?.trim() ?? '';
            expect(throttleMessage).toMatch(/Terlalu banyak percobaan login\. Silakan coba lagi dalam \d+ detik\./);
            expect(throttleMessage).not.toContain(':seconds');

            // Amati penempatan pesan pada UI untuk evaluasi microcopy:
            // apakah tampil sebagai alert umum halaman atau error field.
            const generalAlertCount = await page.locator('.login-page__alert[role="alert"]').count();
            const usernameFieldMessageCount = await page.locator('#username-messages').count();
            const usernameValue = await page.locator('#username').inputValue();
            const passwordValue = await page.locator('#password').inputValue();
            console.log(
                `B05 placement: generalAlert=${generalAlertCount}, usernameFieldMessage=${usernameFieldMessageCount}, usernameRetained=${usernameValue === THROTTLE_USERNAME}, passwordCleared=${passwordValue === ''}, message="${throttleMessage}"`,
            );

            // Setelah jendela 60 detik berakhir, percobaan kembali diproses
            // sebagai kredensial salah biasa, bukan pesan throttle.
            await page.waitForTimeout(61_000);
            await fillStaffForm(page, THROTTLE_USERNAME, INVALID_PASSWORD);
            await expect(page.getByRole('alert')).toHaveText(GENERIC_ERROR);
        } finally {
            await context.close();
        }
    });

    test('B06 multi-perangkat Admin memakai dua context independen', async ({ browser }) => {
        const username = envCredential('PRIME_QA_ADMIN_USERNAME');
        const password = envCredential('PRIME_QA_ADMIN_PASSWORD');
        const contextA = await openIsolatedContext(browser);
        const contextB = await openIsolatedContext(browser);

        try {
            const pageA = await contextA.newPage();
            const pageB = await contextB.newPage();

            await submitStaffLoginExpectingRedirect(pageA, username, password);
            await expect(pageA).toHaveURL(/\/dashboard$/);

            await submitStaffLoginExpectingRedirect(pageB, username, password);
            await expect(pageB).toHaveURL(/\/dashboard$/);

            // Login context B tidak memutus context A.
            await pageA.goto('/dashboard');
            await expect(pageA).toHaveURL(/\/dashboard$/);
            await expect(pageA.getByRole('button', { name: /Menu akun/ })).toBeVisible();
            await expect(pageB.getByRole('button', { name: /Menu akun/ })).toBeVisible();

            await logoutViaUi(pageA);

            await pageA.goto('/dashboard');
            await expect(pageA).toHaveURL(/\/login$/);

            // Context B tetap terautentikasi setelah reload dan navigasi baru.
            await pageB.reload();
            await expect(pageB).toHaveURL(/\/dashboard$/);
            await pageB.goto('/dashboard');
            await expect(pageB).toHaveURL(/\/dashboard$/);
            await expect(pageB.getByRole('button', { name: /Menu akun/ })).toBeVisible();

            // Logout context B melalui UI setelah pembuktian selesai.
            await logoutViaUi(pageB);
        } finally {
            await contextA.close();
            await contextB.close();
        }
    });

    test('B06 multi-perangkat Operator memakai dua context independen', async ({ browser }) => {
        const username = envCredential('PRIME_QA_OPERATOR_USERNAME');
        const password = envCredential('PRIME_QA_OPERATOR_PASSWORD');
        const contextA = await openIsolatedContext(browser);
        const contextB = await openIsolatedContext(browser);

        try {
            const pageA = await contextA.newPage();
            const pageB = await contextB.newPage();

            await submitStaffLoginExpectingRedirect(pageA, username, password);
            await expect(pageA).toHaveURL(/\/machine-access$/);

            await submitStaffLoginExpectingRedirect(pageB, username, password);
            await expect(pageB).toHaveURL(/\/machine-access$/);

            await pageA.goto('/machine-access');
            await expect(pageA).toHaveURL(/\/machine-access$/);
            await expect(pageA.getByRole('button', { name: /Menu akun/ })).toBeVisible();
            await expect(pageB.getByRole('button', { name: /Menu akun/ })).toBeVisible();

            await logoutViaUi(pageA);

            await pageA.goto('/machine-access');
            await expect(pageA).toHaveURL(/\/login$/);

            await pageB.reload();
            await expect(pageB).toHaveURL(/\/machine-access$/);
            await pageB.goto('/machine-access');
            await expect(pageB).toHaveURL(/\/machine-access$/);
            await expect(pageB.getByRole('button', { name: /Menu akun/ })).toBeVisible();

            // Logout context B melalui UI setelah pembuktian selesai.
            await logoutViaUi(pageB);
        } finally {
            await contextA.close();
            await contextB.close();
        }
    });
});
