/**
 * Uji regresi alur create user JSON dan password sementara pada halaman
 * Pengaturan User Vue/Inertia (Settings/Users/Index.vue beserta
 * UserFormDialog.vue dan TemporaryPasswordDialog.vue produksi).
 *
 * Suite ini sebelumnya menguji handler Blade/app.js yang sudah dibersihkan.
 * Seluruh skenario bisnis dipertahankan dan dipetakan ke komponen Vue
 * aktual: 422 per field tanpa kehilangan isian, guard submit ganda,
 * response 201 tanpa temporary_password, pembersihan password saat dialog
 * ditutup/pagehide, response terlambat setelah pagehide, dan clipboard
 * tanpa storage/history. Perbedaan permukaan yang disengaja: password
 * sementara kini tersembunyi di balik toggle (••••) sampai Admin
 * menampilkannya, bukan input teks polos.
 *
 * Pola harness mengikuti candidate-apply-request.test.js dan
 * settings-users-vue.test.js: SFC produksi dikompilasi, hanya boundary
 * shell/router/Vuetify yang diganti stub.
 */

import assert from 'node:assert/strict';
import test from 'node:test';

// Harness mount Vue bersama diimpor dari suite halaman pengguna.
import { mountUsersPageForTests, flush, managedUser } from './settings-users-vue.test.js';

/**
 * Buka dialog create, isi form minimum yang valid, lalu submit.
 * Mengembalikan helper yang sama seperti fixture legacy.
 */
async function openCreateAndSubmit(mounted) {
    const { root, buttonWithLabel, inputWithLabel, setInput, submitFormContaining } = mounted;
    buttonWithLabel('Tambah User').click();
    await flush();

    const nameInput = inputWithLabel('Nama');
    await setInput(nameInput, 'Budi');
    await setInput(inputWithLabel('Username'), 'budi');
    const roleSelect = root.querySelector('select[aria-label="Role"]');
    roleSelect.value = 'operator';
    roleSelect.selectedIndex = [...roleSelect.options].findIndex((option) => option.value === 'operator');
    roleSelect.dispatchEvent(new window.Event('change', { bubbles: true }));
    await flush();

    await submitFormContaining(nameInput);
    return { nameInput };
}

/** Baca nilai password sementara yang sedang tampil (setelah toggle). */
function displayedTemporaryPassword(root) {
    const inputs = [...root.querySelectorAll('input')];
    const field = inputs.find((input) => input.getAttribute('aria-label') === 'Password Sementara');
    return field?.value ?? '';
}

function temporaryDialogVisible(root) {
    return root.textContent?.includes('Password ini hanya ditampilkan sekali.') ?? false;
}

test('422 mempertahankan isian dan menampilkan error per field tanpa menonaktifkan tombol', async (t) => {
    const mounted = mountUsersPageForTests(t, {
        fetchImpl: async () => ({
            status: 422,
            json: async () => ({
                message: 'The given data was invalid.',
                errors: { username: ['Username sudah digunakan.'] },
            }),
        }),
    });

    const { nameInput } = await openCreateAndSubmit(mounted);
    const { root, inputWithLabel } = mounted;

    assert.equal(inputWithLabel('Nama').value, 'Budi', 'isian nama tidak boleh hilang setelah 422');
    assert.equal(inputWithLabel('Username').value, 'budi', 'isian username tidak boleh hilang setelah 422');
    assert.equal(root.textContent.includes('Username sudah digunakan.'), true);
    assert.equal(temporaryDialogVisible(root), false, '422 tidak boleh membuka dialog password');
    assert.equal(displayedTemporaryPassword(root), '');
    assert.equal(nameInput.disabled, false, 'tombol submit harus aktif kembali setelah 422');
});

test('submit ganda selama request berjalan hanya mengirim satu request', async (t) => {
    let requestCount = 0;
    let resolveFetch;
    const pending = new Promise((resolve) => { resolveFetch = resolve; });
    const mounted = mountUsersPageForTests(t, {
        fetchImpl: () => {
            requestCount += 1;
            return pending;
        },
    });

    const { root, buttonWithLabel, inputWithLabel, setInput, submitFormContaining } = mounted;
    buttonWithLabel('Tambah User').click();
    await flush();
    const nameInput = inputWithLabel('Nama');
    await setInput(nameInput, 'Budi');
    await setInput(inputWithLabel('Username'), 'budi');
    const roleSelect = root.querySelector('select[aria-label="Role"]');
    roleSelect.value = 'operator';
    roleSelect.selectedIndex = [...roleSelect.options].findIndex((option) => option.value === 'operator');
    roleSelect.dispatchEvent(new window.Event('change', { bubbles: true }));
    await flush();

    await submitFormContaining(nameInput);
    await submitFormContaining(nameInput);

    assert.equal(requestCount, 1, 'request kedua harus diabaikan selama request pertama berjalan');

    resolveFetch({
        status: 500,
        json: async () => ({}),
    });
    await flush();
    assert.match(root.textContent, /Hasil pembuatan tidak dapat dipastikan/);
});

test('response terlambat setelah pagehide tidak menampilkan password', async (t) => {
    let resolveFetch;
    const pending = new Promise((resolve) => { resolveFetch = resolve; });
    const mounted = mountUsersPageForTests(t, {
        fetchImpl: () => pending,
    });

    const { root } = mounted;
    await openCreateAndSubmit(mounted);

    window.dispatchEvent(new window.Event('pagehide'));
    resolveFetch({
        status: 201,
        json: async () => ({ temporary_password: 'Ab3xY7kLm9Qz', expires_at: '2026-12-13T05:00:00+00:00' }),
    });
    await flush();

    assert.equal(displayedTemporaryPassword(root), '');
    assert.equal(temporaryDialogVisible(root), false, 'dialog password tidak boleh terbuka dari response usang');
});

test('201 menampilkan password sementara sekali lalu membersihkannya saat Selesai ditekan', async (t) => {
    const storageWrites = [];
    const originalSetItem = window.localStorage?.setItem;
    Object.defineProperty(window, 'localStorage', {
        configurable: true,
        value: {
            getItem: () => null,
            setItem: (key) => storageWrites.push(['local', key]),
            removeItem: () => {},
        },
    });
    t.after(() => {
        Object.defineProperty(window, 'localStorage', { configurable: true, value: { setItem: originalSetItem } });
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

    await openCreateAndSubmit(mounted);
    const { root, buttonWithLabel } = mounted;

    assert.equal(temporaryDialogVisible(root), true, 'dialog password harus dibuka setelah 201');
    // Password awalnya tersembunyi; toggle menampilkannya ke Admin.
    assert.equal(displayedTemporaryPassword(root), '••••••••••');
    const toggle = [...root.querySelectorAll('button')].find(
        (element) => element.getAttribute('aria-label') === 'Tampilkan password sementara',
    );
    assert.ok(toggle, 'toggle tampilkan password harus tersedia');
    toggle.click();
    await flush();
    assert.equal(displayedTemporaryPassword(root), 'Ab3xY7kLm9Qz');

    buttonWithLabel('Selesai').click();
    await flush();

    assert.equal(displayedTemporaryPassword(root), '', 'password harus kosong setelah Selesai');
    assert.equal(temporaryDialogVisible(root), false);
    assert.deepEqual(storageWrites, [], 'password tidak boleh ditulis ke storage');
    assert.equal(window.location.href.includes('Ab3xY7kLm9Qz'), false, 'password tidak boleh masuk history/URL');
});

test('password sementara dibersihkan saat halaman ditinggalkan (pagehide)', async (t) => {
    const mounted = mountUsersPageForTests(t, {
        fetchImpl: async () => ({
            status: 201,
            json: async () => ({
                temporary_password: 'Ab3xY7kLm9Qz',
                expires_at: '2026-12-13T05:00:00+00:00',
            }),
        }),
    });

    await openCreateAndSubmit(mounted);
    const { root } = mounted;

    assert.equal(temporaryDialogVisible(root), true);
    const toggle = [...root.querySelectorAll('button')].find(
        (element) => element.getAttribute('aria-label') === 'Tampilkan password sementara',
    );
    toggle?.click();
    await flush();
    assert.equal(displayedTemporaryPassword(root), 'Ab3xY7kLm9Qz');

    window.dispatchEvent(new window.Event('pagehide'));
    await flush();

    // Oracle kuat: dialog me-reset toggle ke masked, LALU toggle dibuka
    // kembali. Bila parent gagal mengosongkan plaintext, re-reveal akan
    // menampilkan plaintext asli; kontrak aman menuntut nilai kosong.
    const retoggle = [...root.querySelectorAll('button')].find(
        (element) => element.getAttribute('aria-label') === 'Tampilkan password sementara',
    );
    assert.ok(retoggle, 'toggle harus kembali ke keadaan tersembunyi setelah pagehide');
    retoggle.click();
    await flush();

    assert.equal(displayedTemporaryPassword(root), '', 'pagehide harus mengosongkan plaintext parent, bukan hanya memask field');
    assert.equal(root.textContent.includes('Ab3xY7kLm9Qz'), false, 'plaintext tidak boleh tersisa di DOM setelah pagehide');
    assert.equal(root.innerHTML.includes('Ab3xY7kLm9Qz'), false, 'plaintext tidak boleh tersisa pada markup setelah pagehide');
});

test('201 tanpa temporary_password diperlakukan sebagai error tanpa membuka dialog', async (t) => {
    const mounted = mountUsersPageForTests(t, {
        fetchImpl: async () => ({
            status: 201,
            json: async () => ({ expires_at: '2026-12-13T05:00:00+00:00' }),
        }),
    });

    await openCreateAndSubmit(mounted);
    const { root } = mounted;

    assert.equal(temporaryDialogVisible(root), false);
    assert.equal(displayedTemporaryPassword(root), '');
    assert.match(root.textContent, /Akun mungkin sudah dibuat/);
    assert.match(root.textContent, /Periksa daftar pengguna/);
});

test('tombol Salin password menyalin nilai ke clipboard tanpa storage atau history', async (t) => {
    const copied = [];
    const storageWrites = [];
    Object.defineProperty(window.navigator, 'clipboard', {
        configurable: true,
        value: { writeText: async (value) => copied.push(value) },
    });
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

    await openCreateAndSubmit(mounted);
    const { root, buttonWithLabel } = mounted;

    buttonWithLabel('Salin password').click();
    await flush();
    await flush();

    assert.deepEqual(copied, ['Ab3xY7kLm9Qz']);
    assert.equal(root.textContent.includes('Password sementara berhasil disalin.'), true);
    assert.deepEqual(storageWrites, []);
    assert.equal(window.location.href.includes('Ab3xY7kLm9Qz'), false);
});

test('fixture user terkelola tersedia untuk skenario dialog bersama', () => {
    assert.equal(managedUser().username, 'operator.tujuh');
});
