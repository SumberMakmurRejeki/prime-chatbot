/**
 * Uji regresi alur reset password JSON pada halaman Pengaturan User
 * Vue/Inertia (Settings/Users/Index.vue + ResetPasswordDialog.vue +
 * TemporaryPasswordDialog.vue produksi).
 *
 * Suite ini sebelumnya menguji handler Blade/app.js yang sudah dibersihkan.
 * Seluruh skenario dipertahankan pada komponen Vue aktual: 201 tampil
 * sekali, 422 per field, guard submit ganda, pagehide, 201 tanpa password,
 * response terlambat setelah target berubah, dan 429. Kredensial Admin
 * dikosongkan oleh parent/dialog setelah setiap request selesai.
 */

import assert from 'node:assert/strict';
import test from 'node:test';

import { mountUsersPageForTests, flush } from './settings-users-vue.test.js';

/** Buka dialog reset untuk Operator Tujuh dan isi admin_password. */
async function openResetAndFill(mounted, password = 'admin-secret-123') {
    const { buttonWithLabel, inputWithLabel, setInput } = mounted;
    buttonWithLabel('Reset password user Operator Tujuh').click();
    await flush();
    const adminInput = inputWithLabel('Password Anda');
    assert.ok(adminInput, 'field Password Anda harus dirender');
    await setInput(adminInput, password);
    return adminInput;
}

async function submitReset(mounted) {
    const { root, buttonWithLabel } = mounted;
    const button = buttonWithLabel('Buat password sementara');
    assert.ok(button, 'tombol Buat password sementara harus ada');
    button.click();
    await flush();
    await flush();
    void root;
}

function displayedTemporaryPassword(root) {
    const field = [...root.querySelectorAll('input')].find(
        (input) => input.getAttribute('aria-label') === 'Password Sementara',
    );
    return field?.value ?? '';
}

function temporaryDialogVisible(root) {
    return root.textContent?.includes('Password ini hanya ditampilkan sekali.') ?? false;
}

test('201 menampilkan password sementara satu kali dan membersihkan admin_password', async (t) => {
    const storageWrites = [];
    Object.defineProperty(window, 'localStorage', {
        configurable: true,
        value: {
            getItem: () => null,
            setItem: (key) => storageWrites.push(['local', key]),
            removeItem: () => {},
        },
    });

    const mounted = mountUsersPageForTests(t, {
        fetchImpl: async () => ({
            status: 201,
            json: async () => ({
                temporary_password: 'Ab3xY7kLm9Qz',
                expires_at: '2026-12-13T05:00:00+00:00',
            }),
        }),
    });
    const { root, buttonWithLabel, inputWithLabel } = mounted;

    await openResetAndFill(mounted);
    await submitReset(mounted);

    assert.equal(temporaryDialogVisible(root), true, 'dialog password harus dibuka');
    assert.equal(displayedTemporaryPassword(root), '••••••••••', 'password awalnya tersembunyi');

    const toggle = [...root.querySelectorAll('button')].find(
        (element) => element.getAttribute('aria-label') === 'Tampilkan password sementara',
    );
    toggle?.click();
    await flush();
    assert.equal(displayedTemporaryPassword(root), 'Ab3xY7kLm9Qz');

    // Dialog reset sudah ditutup parent; field admin_password tidak lagi
    // memuat credential yang baru saja dipakai.
    const adminInput = [...root.querySelectorAll('input')].find(
        (input) => input.getAttribute('aria-label') === 'Password Anda',
    );
    assert.equal(adminInput?.value ?? '', '', 'admin_password harus dibersihkan setelah reset');
    assert.equal(buttonWithLabel('Buat password sementara')?.disabled ?? false, false);

    buttonWithLabel('Selesai').click();
    await flush();

    assert.equal(displayedTemporaryPassword(root), '', 'password harus kosong setelah Selesai');
    assert.deepEqual(storageWrites, [], 'credential tidak boleh ditulis ke storage');
    assert.equal(window.location.href.includes('Ab3xY7kLm9Qz'), false);
    assert.equal(window.location.href.includes('admin-secret-123'), false);
    void inputWithLabel;
});

test('422 menampilkan error admin_password per field dan membersihkan credential', async (t) => {
    const mounted = mountUsersPageForTests(t, {
        fetchImpl: async () => ({
            status: 422,
            json: async () => ({
                message: 'The given data was invalid.',
                errors: { admin_password: ['Password Anda tidak sesuai.'] },
            }),
        }),
    });
    const { root, inputWithLabel } = mounted;

    await openResetAndFill(mounted);
    await submitReset(mounted);

    const adminInput = inputWithLabel('Password Anda');
    assert.equal(adminInput.value, '', 'admin_password harus dibersihkan setelah 422');
    assert.equal(root.textContent.includes('Password Anda tidak sesuai.'), true);
    assert.match(root.textContent, /Periksa kembali password Anda/);
    assert.equal(displayedTemporaryPassword(root), '');
    assert.equal(temporaryDialogVisible(root), false);
});

test('submit ganda selama reset berjalan hanya mengirim satu request', async (t) => {
    let requestCount = 0;
    let resolveFetch;
    const pending = new Promise((resolve) => { resolveFetch = resolve; });
    const mounted = mountUsersPageForTests(t, {
        fetchImpl: () => {
            requestCount += 1;
            return pending;
        },
    });
    const { root, buttonWithLabel, inputWithLabel } = mounted;

    await openResetAndFill(mounted);
    await submitReset(mounted);
    await submitReset(mounted);

    assert.equal(requestCount, 1, 'request kedua harus diabaikan selama request pertama berjalan');

    resolveFetch({
        status: 500,
        json: async () => ({}),
    });
    await flush();
    await flush();

    assert.equal(inputWithLabel('Password Anda').value, '', 'admin_password harus dibersihkan setelah kegagalan jaringan');
    assert.match(root.textContent, /Hasil reset tidak dapat dipastikan/);
    void buttonWithLabel;
});

test('pagehide membersihkan admin_password dan response terlambat tidak menampilkan password', async (t) => {
    let resolveFetch;
    const pending = new Promise((resolve) => { resolveFetch = resolve; });
    const mounted = mountUsersPageForTests(t, {
        fetchImpl: () => pending,
    });
    const { root, inputWithLabel } = mounted;

    await openResetAndFill(mounted);
    const button = mounted.buttonWithLabel('Buat password sementara');
    button.click();
    await flush();

    window.dispatchEvent(new window.Event('pagehide'));
    await flush();

    resolveFetch({
        status: 201,
        json: async () => ({ temporary_password: 'Ab3xY7kLm9Qz', expires_at: '2026-12-13T05:00:00+00:00' }),
    });
    await flush();
    await flush();

    assert.equal(inputWithLabel('Password Anda')?.value ?? '', '', 'pagehide harus mengosongkan admin_password');
    assert.equal(displayedTemporaryPassword(root), '');
    assert.equal(temporaryDialogVisible(root), false);
});

test('201 tanpa temporary_password diperlakukan sebagai error tanpa membuka dialog', async (t) => {
    const mounted = mountUsersPageForTests(t, {
        fetchImpl: async () => ({
            status: 201,
            json: async () => ({ expires_at: '2026-12-13T05:00:00+00:00' }),
        }),
    });
    const { root, inputWithLabel } = mounted;

    await openResetAndFill(mounted);
    await submitReset(mounted);

    assert.equal(temporaryDialogVisible(root), false);
    assert.equal(displayedTemporaryPassword(root), '');
    assert.match(root.textContent, /Password sementara mungkin sudah dibuat/);
    assert.equal(inputWithLabel('Password Anda').value, '', 'admin_password harus tetap dibersihkan');
});

test('response terlambat setelah dialog ditargetkan ulang tidak menampilkan secret user pertama', async (t) => {
    let resolveFetch;
    const pending = new Promise((resolve) => { resolveFetch = resolve; });
    const secondUser = {
        id: 9,
        name: 'Operator Sembilan',
        username: 'operator.sembilan',
        role: 'operator',
        is_active: true,
        manage_ai: false,
        last_login_at: null,
    };
    const mounted = mountUsersPageForTests(t, {
        props: {
            auth: { name: 'Admin PRIME', role: 'admin' },
            actorName: 'Admin PRIME',
            role: 'admin',
            flash: { success: null, error: null },
            old: { username: null, guest_name: null },
            errors: {},
            manageAi: false,
            canManageAi: false,
            notificationEndpoints: null,
            users: {
                data: [
                    { id: 7, name: 'Operator Tujuh', username: 'operator.tujuh', role: 'operator', is_active: true, manage_ai: false, last_login_at: null },
                    secondUser,
                ],
                current_page: 1,
                last_page: 1,
                per_page: 10,
                total: 2,
                from: 1,
                to: 2,
            },
            filters: { search: '', role: '', status: '' },
            loadingError: null,
            modalState: { action: null, user_id: null },
            editingUser: null,
            resetPasswordUser: null,
        },
        fetchImpl: () => pending,
    });
    const { root, buttonWithLabel, inputWithLabel } = mounted;

    await openResetAndFill(mounted);
    buttonWithLabel('Buat password sementara').click();
    await flush();

    // Produksi tidak mengizinkan Batal saat submitting (closeReset
    // early-return); jalur retarget yang sah adalah membuka reset untuk
    // user lain melalui startReset, yang meng-invalidate request lama
    // dan mengganti target sebelum response pertama tiba.
    buttonWithLabel('Reset password user Operator Sembilan').click();
    await flush();

    resolveFetch({
        status: 201,
        json: async () => ({ temporary_password: 'Ab3xY7kLm9Qz', expires_at: '2026-12-13T05:00:00+00:00' }),
    });
    await flush();
    await flush();

    assert.equal(temporaryDialogVisible(root), false, 'dialog secret tidak boleh dibuka untuk response usang');
    assert.equal(displayedTemporaryPassword(root), '');
    assert.equal(inputWithLabel('Password Anda')?.value ?? '', '', 'admin_password harus tetap dibersihkan');
});

test('429 menampilkan pesan terlalu banyak percobaan bukan hasil tidak pasti', async (t) => {
    const mounted = mountUsersPageForTests(t, {
        fetchImpl: async () => ({
            status: 429,
            json: async () => ({ message: 'Terlalu banyak percobaan. Silakan coba lagi nanti.' }),
        }),
    });
    const { root, inputWithLabel } = mounted;

    await openResetAndFill(mounted);
    await submitReset(mounted);

    assert.match(root.textContent, /Terlalu banyak percobaan/);
    assert.equal(displayedTemporaryPassword(root), '');
    assert.equal(temporaryDialogVisible(root), false);
    assert.equal(inputWithLabel('Password Anda').value, '', 'admin_password harus dibersihkan setelah 429');
});
