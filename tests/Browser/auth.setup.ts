import { mkdir, realpath } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { dirname, isAbsolute, join, resolve, sep } from 'node:path';

import { expect, test, type Page } from '@playwright/test';

/**
 * Origin development root satu-satunya untuk login browser QA.
 */
const ROOT_ORIGIN = 'https://prime-google.test';

/**
 * Setup autentikasi browser untuk akun QA Admin dan Operator root.
 *
 * Login selalu melalui form normal PRIME (POST /login pada Login.vue root)
 * agar pipeline Fortify, mandatory password change, expiry, dan session
 * lifecycle existing tetap berlaku. Outcome login dideteksi secara
 * eksplisit sebelum state disimpan: berhasil ke tujuan role, credential
 * ditolak, mandatory password change, rate limit, atau redirect tak
 * terduga. Authentication state hanya disimpan setelah URL asal terbukti
 * root, halaman tujuan role terbukti, dan identitas pengguna pada Topbar
 * cocok dengan akun yang diminta.
 */
const authDir = process.env.PRIME_QA_AUTH_DIR
    ?? join(tmpdir(), 'prime-google-browser-auth', 'development');

const accounts = [
    {
        role: 'admin',
        usernameEnv: 'PRIME_QA_ADMIN_USERNAME',
        passwordEnv: 'PRIME_QA_ADMIN_PASSWORD',
        expectedPath: '/dashboard',
        expectedName: 'QA Admin',
        statePath: join(authDir, 'admin.json'),
    },
    {
        role: 'operator',
        usernameEnv: 'PRIME_QA_OPERATOR_USERNAME',
        passwordEnv: 'PRIME_QA_OPERATOR_PASSWORD',
        expectedPath: '/machine-access',
        expectedName: 'QA Operator',
        statePath: join(authDir, 'operator.json'),
    },
] as const;

/**
 * Validasi direktori state berada di luar repository kerja.
 *
 * Direktori kerja proses Playwright adalah root repository; state yang
 * berada di bawahnya ditolak agar cookie sesi tidak pernah masuk Git atau
 * sinkronisasi proyek. Direktori yang belum ada dibuat lebih dahulu, lalu
 * jalur kanonisnya dibandingkan terhadap direktori kerja kanonis.
 */
async function assertStatePathOutsideRepository(statePaths: readonly string[]): Promise<void> {
    const repositoryDir = await realpath(process.cwd());
    const repositoryPrefix = repositoryDir.endsWith(sep)
        ? repositoryDir
        : `${repositoryDir}${sep}`;

    for (const statePath of statePaths) {
        const absoluteStatePath = resolve(statePath);
        await mkdir(dirname(absoluteStatePath), { recursive: true });
        const canonicalDir = await realpath(dirname(absoluteStatePath));
        const canonicalPath = join(canonicalDir, absoluteStatePath.split(sep).at(-1) ?? '');

        if (!isAbsolute(canonicalPath) || canonicalPath.startsWith(repositoryPrefix)) {
            throw new Error(
                'Direktori authentication state browser QA wajib berada di luar repository.',
            );
        }
    }
}

/**
 * Deteksi outcome login root tanpa menunggu timeout panjang.
 *
 * Urutan pemeriksaan mengikuti kontrak UI root: pesan kegagalan sesi pada
 * alert/field Login.vue, halaman mandatory change, rate limit, lalu URL
 * tujuan role. Kegagalan apa pun melempar Error diagnostik tanpa nilai
 * credential dan tanpa menyimpan state.
 */
async function assertLoginOutcome(
    page: Page,
    expectedPath: string,
    expectedName: string,
    expectedRole: 'admin' | 'operator',
): Promise<void> {
    const currentUrl = page.url();

    if (!currentUrl.startsWith(`${ROOT_ORIGIN}/`)) {
        throw new Error(`Login QA diarahkan ke origin tak terduga: ${currentUrl}`);
    }

    const pathname = new URL(currentUrl).pathname;

    if (pathname === '/account/change-password') {
        throw new Error(
            'Login QA tertahan pada mandatory password change; state tidak disimpan. '
            .concat('Selesaikan pergantian password melalui alur normal PRIME terlebih dahulu.'),
        );
    }

    if (pathname === '/login') {
        const alertText = await page.getByRole('alert').first().textContent().catch(() => null);
        const usernameErrorText = await page.locator('#username-error').textContent().catch(() => null);
        const passwordErrorText = await page.locator('#password-error').textContent().catch(() => null);
        const diagnostic = [alertText, usernameErrorText, passwordErrorText]
            .filter((value): value is string => Boolean(value?.trim()))
            .map((value) => value.trim())
            .join(' | ');

        if (/terlalu banyak|batas percobaan|rate/i.test(diagnostic)) {
            throw new Error(`Login QA terkena rate limit. ${diagnostic}`.trim());
        }

        throw new Error(
            `Credential QA ditolak pada halaman login. ${diagnostic}`.trim(),
        );
    }

    if (pathname !== expectedPath) {
        throw new Error(
            `Login QA berakhir pada URL tak terduga ${pathname}; tujuan role yang diharapkan ${expectedPath}.`,
        );
    }

    // Identitas akun dibaca dari button menu akun yang dipakai layout
    // root (Topbar memuat nama dan role, OperatorLayout memuat nama pada
    // button). Halaman yang terbuka untuk role lain tidak boleh disimpan.
    // Role Operator terbukti dari tujuan /machine-access yang menolak
    // Admin; role Admin dibaca langsung dari teks role pada Topbar.
    const accountButton = page.getByRole('button', { name: /Menu akun/ });

    await expect(accountButton).toBeVisible();
    await expect(accountButton).toContainText(expectedName, { ignoreCase: true });

    if (expectedRole === 'admin') {
        // Span role Topbar berisi auth.role apa adanya ("admin") pada span
        // terpisah dari nama; exact match membedakannya dari kata "Admin"
        // di dalam nama akun.
        await expect(accountButton.getByText('admin', { exact: true })).toBeVisible();
    }
}

await assertStatePathOutsideRepository(accounts.map((account) => account.statePath));

for (const account of accounts) {
    test(`login QA ${account.role} melalui form normal`, async ({ page }) => {
        const username = process.env[account.usernameEnv];
        const password = process.env[account.passwordEnv];

        if (!username || !password) {
            throw new Error(
                `Environment ${account.usernameEnv}/${account.passwordEnv} wajib diisi untuk setup login QA ${account.role}.`,
            );
        }

        await page.goto('/login');

        if (!page.url().startsWith(`${ROOT_ORIGIN}/`)) {
            throw new Error(`Halaman login QA bukan origin root: ${page.url()}`);
        }

        // Locator mengikuti kontrak form aktual Login.vue root: label
        // statis Username/Password terhubung melalui atribut for/id, dan
        // tombol submit staff bernama Masuk.
        await page.getByLabel('Username', { exact: true }).fill(username);
        await page.getByLabel('Password', { exact: true }).fill(password);
        await page.getByRole('button', { name: 'Masuk', exact: true }).click();

        await page.waitForURL(
            (url) => url.origin === ROOT_ORIGIN && url.pathname !== '/login',
            { timeout: 10_000 },
        ).catch(async () => {
            // Tetap di /login atau mandatory change: bangun diagnosis
            // eksplisit dari UI, bukan timeout waitForURL generik.
            await assertLoginOutcome(page, account.expectedPath, account.expectedName, account.role);
            throw new Error('Login QA tidak mencapai halaman tujuan role.');
        });

        await assertLoginOutcome(page, account.expectedPath, account.expectedName, account.role);

        await mkdir(dirname(account.statePath), { recursive: true });
        await page.context().storageState({ path: account.statePath });
    });
}
