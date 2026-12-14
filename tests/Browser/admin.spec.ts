import { expect, test } from '@playwright/test';

/**
 * Regression browser role Admin memakai authentication state terpisah.
 *
 * Skenario bersifat read-only. Penolakan authorization dibuktikan melalui
 * redirect aplikasi ke halaman terlarang, bukan sekadar menu yang tersembunyi.
 */
test.describe('Admin QA', () => {
    test('dashboard dapat dibuka dengan authentication state Admin', async ({ page }) => {
        await page.goto('/dashboard');

        await expect(page).toHaveURL(/\/dashboard$/);
        await expect(page).toHaveTitle(/Dashboard PRIME/);
    });

    test('Master PM Checksheet dapat dibuka oleh Admin', async ({ page }) => {
        await page.goto('/pm/master-checksheet');

        await expect(page).toHaveURL(/\/pm\/master-checksheet$/);
        // AppShell root membungkus konten dalam <main>; judul konten
        // adalah PageHeader h1 di dalam main, sedangkan judul layout
        // berada di luar main sehingga scoping ini unik tanpa .first().
        await expect(page.getByRole('main').getByRole('heading', {
            name: 'Master PM Checksheet',
            exact: true,
            level: 1,
        })).toBeVisible();
    });

    test('Machine Access khusus Operator ditolak untuk Admin', async ({ page }) => {
        await page.goto('/machine-access');

        await expect(page).toHaveURL(/\/403$/);
    });
});
