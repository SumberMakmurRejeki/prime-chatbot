import { expect, test } from '@playwright/test';

/**
 * Kontrak authorization tanpa authentication.
 *
 * Project ini sengaja tidak memakai storageState role sehingga browser
 * memulai context kosong. Protected route harus meminta authentication
 * melalui halaman login PRIME.
 */
test.describe('Unauthenticated QA', () => {
    test('protected route meminta login ketika tidak ada authentication state', async ({ page }) => {
        await page.goto('/dashboard');

        await expect(page).toHaveURL(/\/login$/);
        // Login.vue root memakai heading Masuk ke PRIME.
        await expect(page.getByRole('heading', { name: 'Masuk ke PRIME', exact: true })).toBeVisible();
    });
});
