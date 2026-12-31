import { expect, test } from '@playwright/test';

/**
 * Regression browser role Operator memakai authentication state terpisah.
 *
 * Skenario bersifat read-only. Penolakan authorization dibuktikan melalui
 * respons HTTP 403 di tempat dan halaman Vue Auth/Forbidden, bukan sekadar
 * menu yang tersembunyi.
 */
test.describe('Operator QA', () => {
    test('Machine Access dapat dibuka dengan authentication state Operator', async ({ page }) => {
        await page.goto('/machine-access');

        await expect(page).toHaveURL(/\/machine-access$/);
        await expect(page.getByRole('heading', { name: 'Akses Mesin', exact: true })).toBeVisible();
    });

    test('Breakdown Input dapat dibuka oleh Operator', async ({ page }) => {
        await page.goto('/breakdown/input');

        await expect(page).toHaveURL(/\/breakdown\/input$/);
        await expect(page.getByRole('heading', { name: 'Input Breakdown', exact: true })).toBeVisible();
    });

    test('Master PM Checksheet khusus Admin ditolak untuk Operator', async ({ page }) => {
        const response = await page.goto('/pm/master-checksheet');

        expect(response?.status()).toBe(403);
        await expect(page).toHaveURL(/\/pm\/master-checksheet$/);
        await expect(page.getByRole('heading', { name: 'Akses tidak diizinkan', exact: true })).toBeVisible();
        await expect(page.getByRole('link', { name: 'Kembali ke Akses Mesin', exact: true })).toBeVisible();
    });
});
