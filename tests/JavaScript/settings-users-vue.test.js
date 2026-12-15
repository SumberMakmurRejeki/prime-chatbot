/**
 * Uji regresi halaman Manajemen Pengguna Vue/Inertia (Settings/Users/Index.vue).
 *
 * Pola harness mengikuti candidate-apply-request.test.js: SFC asli
 * dikompilasi dengan vue/compiler-sfc dan script ditranspile TypeScript.
 * Hanya boundary shell/layout, PrimePagination, Vuetify display, dan
 * transport router Inertia yang diganti stub; dialog user memakai
 * komponen produksi asli agar payload dan siklus credential teruji nyata.
 *
 * Fokus berkas ini adalah kontrak yang belum tercakup suite legacy:
 * create payload tanpa field password, edit submit ganda lewat router,
 * endpoint status/delete, serta filter/paginasi server-side.
 */

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { JSDOM } from 'jsdom';
import ts from 'typescript';
import { compileScript, parse } from 'vue/compiler-sfc';

const { window } = new JSDOM(
    '<!doctype html><html><head><meta name="csrf-token" content="test-csrf"></head><body></body></html>',
    { url: 'https://prime-google.test/settings/users', pretendToBeVisual: true },
);
Object.assign(globalThis, {
    window,
    document: window.document,
    Element: window.Element,
    HTMLElement: window.HTMLElement,
    SVGElement: window.SVGElement,
    Event: window.Event,
    AbortController: window.AbortController,
    requestAnimationFrame: window.requestAnimationFrame.bind(window),
});
// window/globalThis harus merujuk objek yang sama agar listener pagehide
// yang dipasang SFC melalui `window` menerima event dari test.
globalThis.window = window;
// Node menyediakan navigator bawaan tanpa clipboard; SFC membaca
// navigator.clipboard melalui global ini, jadi ganti dengan navigator jsdom.
Object.defineProperty(globalThis, 'navigator', {
    configurable: true,
    value: window.navigator,
});

// Vue diimpor setelah global DOM jsdom terpasang.
const vue = await import('vue');
const { createApp, h, nextTick, shallowRef } = vue;

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

function managedUser(overrides = {}) {
    return {
        id: 7,
        name: 'Operator Tujuh',
        username: 'operator.tujuh',
        role: 'operator',
        is_active: true,
        manage_ai: false,
        last_login_at: null,
        ...overrides,
    };
}

function pageProps(overrides = {}) {
    return {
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
            data: [managedUser()],
            current_page: 1,
            last_page: 2,
            per_page: 10,
            total: 11,
            from: 1,
            to: 10,
        },
        filters: { search: '', role: '', status: '' },
        loadingError: null,
        modalState: { action: null, user_id: null },
        editingUser: null,
        resetPasswordUser: null,
        ...overrides,
    };
}

/** Stub Vuetify yang mempertahankan field, error, dan klik nyata. */
function createStubs() {
    const passSlots = (_props, { slots }) => slots.default?.();

    const textField = {
        props: ['modelValue', 'label', 'name', 'type', 'autocomplete', 'errorMessages', 'disabled', 'readonly', 'maxlength', 'appendInnerIcon', 'ariaLabel'],
        emits: ['update:modelValue', 'click:append-inner'],
        setup: (field, { emit }) => () => h('div', { class: 'text-field' }, [
            h('input', {
                name: field.name,
                type: field.type ?? 'text',
                value: field.modelValue ?? '',
                autocomplete: field.autocomplete ?? 'off',
                maxlength: field.maxlength,
                disabled: Boolean(field.disabled),
                readonly: Boolean(field.readonly),
                'aria-label': field.label,
                placeholder: field.label,
                onInput: ({ target }) => emit('update:modelValue', target.value),
            }),
            ...(field.errorMessages ?? []).map((message) => h('span', { class: 'field-error' }, message)),
            field.appendInnerIcon
                ? h('button', {
                    type: 'button',
                    class: 'append-toggle',
                    // Aria-label toggle diteruskan dari SFC produksi agar
                    // test dapat membedakan tampil/sembunyi password.
                    'aria-label': field.ariaLabel ?? 'toggle',
                    onClick: () => emit('click:append-inner'),
                })
                : null,
        ]),
    };

    const select = {
        props: ['modelValue', 'items', 'label', 'placeholder', 'errorMessages', 'disabled'],
        emits: ['update:modelValue'],
        setup: (field, { emit }) => () => h('select', {
            'aria-label': field.label,
            disabled: Boolean(field.disabled),
            value: String(field.modelValue ?? ''),
            onChange: ({ target }) => {
                const option = target.options[target.selectedIndex];
                const raw = option?.value ?? '';
                // Nilai option hasil render stub selalu string; kembalikan
                // tipe boolean asli untuk item status Aktif/Nonaktif.
                const item = (field.items ?? []).find((candidate) => String(candidate.value ?? candidate) === raw);
                emit('update:modelValue', item && 'value' in item ? item.value : raw);
            },
        }, [
            h('option', { value: '' }, field.placeholder ?? field.label),
            ...(field.items ?? []).map((item) => h('option', {
                value: String(item.value ?? item),
                selected: String(field.modelValue) === String(item.value ?? item),
            }, item.title ?? item)),
        ]),
    };

    const button = {
        props: ['type', 'disabled', 'loading', 'icon', 'ariaLabel', 'prependIcon', 'color', 'variant', 'size'],
        emits: ['click'],
        setup: (field, { emit, slots, expose }) => {
            // Ref tombol produksi dipakai untuk restoreFocus; stub harus
            // mengekspos focus() seperti instance komponen Vuetify.
            let rootElement = null;
            expose({
                focus: () => rootElement?.focus?.(),
                blur: () => rootElement?.blur?.(),
            });
            return () => {
                const element = h('button', {
                    type: field.type ?? 'button',
                    disabled: Boolean(field.disabled) || Boolean(field.loading),
                    'aria-label': field.ariaLabel,
                    'data-icon': field.icon,
                    ref: (instance) => { rootElement = instance; },
                    onClick: (event) => emit('click', event),
                }, slots.default?.());
                return element;
            };
        },
    };

    const dialog = {
        props: ['modelValue', 'persistent'],
        emits: ['update:modelValue', 'after-leave'],
        setup: (field, { emit, slots }) => () => (field.modelValue
            ? h('div', { class: 'v-dialog' }, [
                h('button', {
                    type: 'button',
                    class: 'dialog-dismiss',
                    onClick: () => {
                        if (!field.persistent) {
                            emit('update:modelValue', false);
                        }
                    },
                }),
                slots.default?.(),
            ])
            : null),
    };

    const dataTable = {
        props: ['headers', 'items', 'itemsLength', 'page', 'itemsPerPage', 'loading', 'itemValue', 'noDataText'],
        emits: ['update:options'],
        setup: (field, { emit, slots }) => () => h('div', { class: 'data-table' }, [
            h('button', {
                type: 'button',
                class: 'goto-next-page',
                onClick: () => emit('update:options', { page: field.page + 1 }),
            }, 'Halaman berikutnya'),
            ...(field.items ?? []).flatMap((item, index) => {
                const slotProps = { item, index, itemRef: () => {} };
                return [
                    slots['item.no']?.(slotProps),
                    slots['item.name']?.(slotProps),
                    slots['item.username']?.(slotProps),
                    slots['item.role']?.(slotProps),
                    slots['item.is_active']?.(slotProps),
                    slots['item.manage_ai']?.(slotProps),
                    slots['item.last_login_at']?.(slotProps),
                    slots['item.actions']?.(slotProps),
                ];
            }),
        ]),
    };

    const form = {
        emits: ['submit'],
        setup: (_field, { emit, slots }) => () => h('form', {
            novalidate: true,
            onSubmit: (event) => {
                event.preventDefault();
                emit('submit', event);
            },
        }, slots.default?.()),
    };

    const alert = {
        props: ['text', 'type'],
        setup: (field, { slots }) => () => h('div', { role: 'alert', class: 'v-alert' }, [
            field.text,
            slots.default?.(),
            slots.append?.(),
        ]),
    };

    const checkbox = {
        props: ['modelValue', 'label', 'disabled'],
        emits: ['update:modelValue'],
        setup: (field, { emit }) => () => h('input', {
            type: 'checkbox',
            checked: Boolean(field.modelValue),
            disabled: Boolean(field.disabled),
            'aria-label': field.label,
            onChange: ({ target }) => emit('update:modelValue', target.checked),
        }),
    };

    return { passSlots, textField, select, button, dialog, dataTable, form, alert, checkbox };
}

/** Kompilasi satu SFC produksi dengan require stub hanya untuk boundary luar. */
function compileSfc(absolutePath, dependencies) {
    const filename = absolutePath;
    const { descriptor } = parse(readFileSync(filename, 'utf8'), { filename });
    const { content } = compileScript(descriptor, { id: filename, inlineTemplate: true });
    const { outputText } = ts.transpileModule(content, {
        compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
    });
    const requirePage = createRequire(filename);
    const module = { exports: {} };
    const requireStub = (specifier) => dependencies(specifier) ?? requirePage(specifier);
    new Function('require', 'module', 'exports', outputText)(requireStub, module, module.exports);
    return module.exports.default;
}

/**
 * Mount Index.vue produksi. Dialog adalah komponen asli; router Inertia
 * direkam sebagai stub agar endpoint mutasi dapat diaudit oleh test.
 */
/**
 * Harness mount bersama untuk suite create/reset legacy. Ekspor tambahan
 * tidak mengubah test berkas ini; suite lain memakainya agar tidak
 * menduplikasi kompilasi SFC dan stub produksi.
 */
export function mountUsersPageForTests(t, options = {}) {
    return mountUsersPage(t, options);
}

export { flush, managedUser };

function mountUsersPage(t, { props = pageProps(), fetchImpl = null } = {}) {
    const fetchCalls = [];
    const routerCalls = { get: [], put: [], patch: [], delete: [], reload: [] };
    const routerListeners = new Set();

    const routerStub = {
        get: (...args) => routerCalls.get.push(args),
        put: (...args) => routerCalls.put.push(args),
        patch: (...args) => routerCalls.patch.push(args),
        delete: (...args) => routerCalls.delete.push(args),
        reload: (...args) => routerCalls.reload.push(args),
        on: (event, callback) => {
            const listener = { event, callback };
            routerListeners.add(listener);
            return () => routerListeners.delete(listener);
        },
    };

    globalThis.fetch = async (url, options) => {
        fetchCalls.push({ url, options });
        if (fetchImpl) {
            return fetchImpl(url, options);
        }
        return { status: 201, json: async () => ({}) };
    };

    const pageUrl = new URL('https://prime-google.test/settings/users');
    const { passSlots, textField, select, button, dialog, dataTable, form, alert, checkbox } = createStubs();

    const fileFor = (relative) => fileURLToPath(new URL(relative, import.meta.url));
    const dialogPaths = {
        ResetPasswordDialog: '../../resources/js/components/settings/users/ResetPasswordDialog.vue',
        TemporaryPasswordDialog: '../../resources/js/components/settings/users/TemporaryPasswordDialog.vue',
        UserFormDialog: '../../resources/js/components/settings/users/UserFormDialog.vue',
    };
    const compiledDialogs = {};
    const dialogComponent = (name) => {
        if (!compiledDialogs[name]) {
            compiledDialogs[name] = compileSfc(fileFor(dialogPaths[name]), (specifier) => {
                if (specifier === 'vue') return vue;
                if (specifier.endsWith('/types') || specifier === '../../../types') return {};
                return undefined;
            });
        }
        return compiledDialogs[name];
    };

    const indexComponent = compileSfc(fileFor('../../resources/js/pages/Settings/Users/Index.vue'), (specifier) => {
        if (specifier === 'vue') return vue;
        if (specifier === 'vuetify') return { useDisplay: () => ({ width: shallowRef(1280) }) };
        if (specifier.includes('ResetPasswordDialog')) return { default: dialogComponent('ResetPasswordDialog') };
        if (specifier.includes('TemporaryPasswordDialog')) return { default: dialogComponent('TemporaryPasswordDialog') };
        if (specifier.includes('UserFormDialog')) return { default: dialogComponent('UserFormDialog') };
        if (specifier.endsWith('AppShell.vue') || specifier.endsWith('PageHeader.vue') || specifier.endsWith('PrimePagination.vue')) {
            return { default: passSlots };
        }
        if (specifier === '@inertiajs/vue3') {
            return {
                Head: () => null,
                router: routerStub,
                usePage: () => ({ props, url: pageUrl.pathname + pageUrl.search }),
            };
        }
        if (specifier.endsWith('/types')) return {};
        return undefined;
    });

    const root = document.createElement('div');
    document.body.append(root);
    const app = createApp(indexComponent, props);
    for (const [name, component] of Object.entries({
        Head: () => null,
        AppShell: passSlots,
        PageHeader: passSlots,
        PrimePagination: passSlots,
        VAlert: alert,
        VBtn: button,
        VCard: passSlots,
        VCardActions: passSlots,
        VCardText: passSlots,
        VCardTitle: passSlots,
        VCheckbox: checkbox,
        VChip: passSlots,
        VDataTableServer: dataTable,
        VDialog: dialog,
        VForm: form,
        VSelect: select,
        VSpacer: passSlots,
        VTextField: textField,
    })) {
        app.component(name, component);
    }
    app.mount(root);
    t.after(() => {
        app.unmount();
        root.remove();
    });

    const buttonWithLabel = (label) => [...root.querySelectorAll('button')].find(
        (element) => element.getAttribute('aria-label') === label || element.textContent.trim() === label,
    );
    const inputWithLabel = (label) => [...root.querySelectorAll('input')].find(
        (element) => element.getAttribute('aria-label') === label,
    );
    const setInput = async (input, value) => {
        input.value = value;
        input.dispatchEvent(new window.Event('input', { bubbles: true }));
        await nextTick();
    };
    // Filter daftar dan form dialog sama-sama merender select berlabel
    // "Role" serta "Status"; querySelector pertama selalu filter halaman.
    // Helper dialog wajib dibatasi ke elemen di dalam form dialog yang
    // sedang terbuka agar test tidak menggerakkan filter alih-alih field
    // role/status milik dialog.
    const dialogForm = () => [...root.querySelectorAll('form')]
        .find((element) => element.closest('.v-dialog'));
    const selectWithLabel = (label, { inDialog = false } = {}) => {
        const scope = inDialog ? dialogForm() : root;
        if (!scope) {
            return undefined;
        }
        return [...scope.querySelectorAll('select')]
            .find((element) => element.getAttribute('aria-label') === label);
    };
    // Ubah select seperti pengguna nyata: pilih option, picu event change
    // dari elemen select itu sendiri, lalu tunggu render Vue selesai.
    const setSelect = async (select, value) => {
        assert.ok(select, 'select target harus dirender');
        select.selectedIndex = [...select.options]
            .findIndex((option) => option.value === String(value));
        select.dispatchEvent(new window.Event('change', { bubbles: true }));
        await nextTick();
    };
    const checkboxWithLabel = (label) => {
        // Checkbox Kelola AI hanya ada di dialog; helper tetap membatasi
        // pencarian ke form dialog yang terbuka.
        const scope = dialogForm() ?? root;
        return [...scope.querySelectorAll('input[type="checkbox"]')]
            .find((element) => element.getAttribute('aria-label') === label);
    };
    const setCheckbox = async (checkbox, checked) => {
        checkbox.checked = checked;
        checkbox.dispatchEvent(new window.Event('change', { bubbles: true }));
        await nextTick();
    };
    const submitFormContaining = async (input) => {
        const formElement = input.closest('form');
        assert.ok(formElement, 'input harus berada di dalam form');
        formElement.dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
        await flush();
        await nextTick();
    };

    return { root, fetchCalls, routerCalls, buttonWithLabel, inputWithLabel, setInput, selectWithLabel, setSelect, checkboxWithLabel, setCheckbox, submitFormContaining, flush };
}

test('create user mengirim payload tanpa field password ke POST /settings/users', async (t) => {
    const fetchImpl = async () => ({
        status: 201,
        json: async () => ({ temporary_password: 'Ab3xY7kLm9Qz', expires_at: '2026-12-13T05:00:00+00:00' }),
    });
    const { root, buttonWithLabel, inputWithLabel, setInput, selectWithLabel, setSelect, submitFormContaining } = mountUsersPage(t, { fetchImpl });

    buttonWithLabel('Tambah User').click();
    await nextTick();

    const nameInput = inputWithLabel('Nama');
    await setInput(nameInput, 'Budi Santoso');
    await setInput(inputWithLabel('Username'), 'BUDI.OPS');

    await setSelect(selectWithLabel('Role', { inDialog: true }), 'operator');

    await submitFormContaining(nameInput);

    assert.equal(root.textContent.includes('Password sementara'), true);
});

test('payload create tidak memuat password dan memakai header no-store', async (t) => {
    let captured;
    const fetchImpl = async (url, options) => {
        captured = { url, options };
        return {
            status: 201,
            json: async () => ({ temporary_password: 'Ab3xY7kLm9Qz', expires_at: null }),
        };
    };
    const { buttonWithLabel, inputWithLabel, setInput, selectWithLabel, setSelect, submitFormContaining, fetchCalls } = mountUsersPage(t, { fetchImpl });

    buttonWithLabel('Tambah User').click();
    await nextTick();
    const nameInput = inputWithLabel('Nama');
    await setInput(nameInput, 'Sari');
    await setInput(inputWithLabel('Username'), 'sari.ops');
    await setSelect(selectWithLabel('Role', { inDialog: true }), 'operator');
    await submitFormContaining(nameInput);

    assert.equal(fetchCalls.length, 1);
    assert.equal(captured.url, '/settings/users');
    assert.equal(captured.options.method, 'POST');
    assert.equal(captured.options.cache, 'no-store');
    const body = JSON.parse(captured.options.body);
    assert.deepEqual(Object.keys(body).sort(), ['is_active', 'name', 'role', 'username']);
    assert.equal('password' in body, false);
    assert.equal(body.username, 'sari.ops');
});

test('edit user memakai router.put dan submit ganda selama edit diabaikan', async (t) => {
    const { root, buttonWithLabel, routerCalls, inputWithLabel, setInput, submitFormContaining } = mountUsersPage(t);

    buttonWithLabel('Edit user Operator Tujuh').click();
    await nextTick();

    const nameInput = inputWithLabel('Nama');
    assert.equal(nameInput.value, 'Operator Tujuh');
    await setInput(nameInput, 'Operator Tujuh Baru');
    await submitFormContaining(nameInput);
    await submitFormContaining(nameInput);

    assert.equal(routerCalls.put.length, 1);
    const [url, payload] = routerCalls.put[0];
    assert.equal(url, '/settings/users/7');
    assert.equal(payload.name, 'Operator Tujuh Baru');
    assert.equal('password' in payload, false);
    assert.equal(root.textContent.includes('Edit User'), true);
});

test('kegagalan perubahan izin menampilkan persyaratan sesi tanpa menutup dialog', async (t) => {
    const { root, buttonWithLabel, routerCalls, inputWithLabel, submitFormContaining } = mountUsersPage(t);

    buttonWithLabel('Edit user Operator Tujuh').click();
    await nextTick();
    await submitFormContaining(inputWithLabel('Nama'));

    routerCalls.put[0][2].onError({ session: 'Perubahan akses AI memerlukan session driver database agar sesi lama dapat dicabut.' });
    await nextTick();

    assert.match(root.textContent, /Perubahan akses AI memerlukan session driver database/);
    assert.equal(root.textContent.includes('Edit User'), true);
});

test('Admin biasa melihat status Kelola AI tetapi tidak dapat mengubahnya dari dialog edit', async (t) => {
    const { root, buttonWithLabel, routerCalls, inputWithLabel, checkboxWithLabel, submitFormContaining } = mountUsersPage(t, {
        props: pageProps({
            canManageAi: false,
            users: {
                data: [managedUser({ id: 8, name: 'Admin Delapan', username: 'admin.delapan', role: 'admin', manage_ai: true })],
                current_page: 1,
                last_page: 1,
                per_page: 10,
                total: 1,
                from: 1,
                to: 1,
            },
        }),
    });

    // Assert: kolom Kelola AI menampilkan status pada daftar.
    assert.equal(root.textContent.includes('Diizinkan'), true);

    buttonWithLabel('Edit user Admin Delapan').click();
    await nextTick();

    // Assert: checkbox tampak tercentang sesuai status, tetapi nonaktif
    // karena Admin biasa tidak memiliki hak grant/revoke; field password
    // tidak muncul selama tidak ada perubahan.
    const checkbox = checkboxWithLabel('Izinkan mengelola AI');
    assert.ok(checkbox, 'checkbox Kelola AI harus dirender pada mode edit');
    assert.equal(checkbox.checked, true);
    assert.equal(checkbox.disabled, true);
    assert.equal(inputWithLabel('Password saat ini'), undefined);

    await submitFormContaining(inputWithLabel('Nama'));

    assert.equal(routerCalls.put.length, 1);
    const [, payload] = routerCalls.put[0];
    assert.equal('manage_ai' in payload, false);
    assert.equal('current_password' in payload, false);
});

test('Pengelola AI menyertakan manage_ai dan current_password hanya saat checkbox berubah', async (t) => {
    const { buttonWithLabel, routerCalls, inputWithLabel, setInput, selectWithLabel, setSelect, checkboxWithLabel, setCheckbox, submitFormContaining } = mountUsersPage(t, {
        props: pageProps({ canManageAi: true }),
    });

    buttonWithLabel('Edit user Operator Tujuh').click();
    await nextTick();

    // Arrange: target masih Operator sehingga checkbox Kelola AI nonaktif.
    let checkbox = checkboxWithLabel('Izinkan mengelola AI');
    assert.ok(checkbox, 'checkbox Kelola AI harus dirender pada mode edit');
    assert.equal(checkbox.disabled, true);

    await setSelect(selectWithLabel('Role', { inDialog: true }), 'admin');

    // Assert: setelah role menjadi Admin, Pengelola AI boleh mengubah
    // checkbox; field password muncul hanya setelah checkbox berubah.
    checkbox = checkboxWithLabel('Izinkan mengelola AI');
    assert.equal(checkbox.disabled, false);
    assert.equal(inputWithLabel('Password saat ini'), undefined);

    await setCheckbox(checkbox, true);

    const passwordInput = inputWithLabel('Password saat ini');
    assert.ok(passwordInput, 'field password harus muncul ketika checkbox berubah');
    await setInput(passwordInput, 'password-rahasia');
    await submitFormContaining(passwordInput);

    assert.equal(routerCalls.put.length, 1);
    const [, payload] = routerCalls.put[0];
    assert.equal(payload.role, 'admin');
    assert.equal(payload.manage_ai, true);
    assert.equal(payload.current_password, 'password-rahasia');
});

test('Pengelola AI yang menurunkan role Pengelola AI lain mengirim revoke efektif dan password', async (t) => {
    const { buttonWithLabel, routerCalls, inputWithLabel, setInput, selectWithLabel, setSelect, checkboxWithLabel, submitFormContaining } = mountUsersPage(t, {
        props: pageProps({
            canManageAi: true,
            users: {
                data: [managedUser({ id: 9, name: 'Admin Sembilan', username: 'admin.sembilan', role: 'admin', manage_ai: true })],
                current_page: 1,
                last_page: 1,
                per_page: 10,
                total: 1,
                from: 1,
                to: 1,
            },
        }),
    });

    buttonWithLabel('Edit user Admin Sembilan').click();
    await nextTick();

    // Arrange: tanpa perubahan role, checkbox tercentang dari status awal
    // dan field password belum muncul.
    const checkbox = checkboxWithLabel('Izinkan mengelola AI');
    assert.ok(checkbox, 'checkbox Kelola AI harus dirender pada mode edit');
    assert.equal(checkbox.checked, true);
    assert.equal(inputWithLabel('Password saat ini'), undefined);

    await setSelect(selectWithLabel('Role', { inDialog: true }), 'operator');

    // Assert: penurunan role menyelesaikan kapabilitas menjadi false,
    // sehingga field password autentikasi muncul untuk revoke efektif.
    const passwordInput = inputWithLabel('Password saat ini');
    assert.ok(passwordInput, 'field password harus muncul pada penurunan role Pengelola AI');
    await setInput(passwordInput, 'password-rahasia');
    await submitFormContaining(passwordInput);

    assert.equal(routerCalls.put.length, 1);
    const [, payload] = routerCalls.put[0];
    assert.equal(payload.role, 'operator');
    assert.equal(payload.manage_ai, false);
    assert.equal(payload.current_password, 'password-rahasia');
});

test('konfirmasi status memakai endpoint nonaktifkan dan delete memakai router.delete', async (t) => {
    const { buttonWithLabel, routerCalls } = mountUsersPage(t);

    buttonWithLabel('Nonaktifkan user Operator Tujuh').click();
    await nextTick();
    buttonWithLabel('Nonaktifkan').click();
    await nextTick();

    assert.equal(routerCalls.patch.length, 1);
    assert.equal(routerCalls.patch[0][0], '/settings/users/7/nonaktifkan');

    // Dialog status pertama ditutup oleh onSuccess stub yang tidak berjalan;
    // buka dialog delete melalui aksi baris yang sama setelah reset target.
    buttonWithLabel('Delete user Operator Tujuh').click();
    await nextTick();
    buttonWithLabel('Delete').click();
    await nextTick();

    assert.equal(routerCalls.delete.length, 1);
    assert.equal(routerCalls.delete[0][0], '/settings/users/7');
});

test('filter role/status dan paginasi tabel memanggil router.get server-side', async (t) => {
    const { root, routerCalls } = mountUsersPage(t);

    const roleSelect = root.querySelector('select[aria-label="Role"]');
    const adminOption = [...roleSelect.options].find((option) => option.value === 'admin');
    assert.ok(adminOption, 'opsi Admin harus dirender');
    roleSelect.value = 'admin';
    roleSelect.selectedIndex = adminOption.index;
    roleSelect.dispatchEvent(new window.Event('change', { bubbles: true }));
    await nextTick();

    root.querySelector('.goto-next-page').click();
    await nextTick();

    assert.equal(routerCalls.get.length, 2);
    assert.deepEqual(routerCalls.get[0][1], { role: 'admin', page: 1 });
    assert.deepEqual(routerCalls.get[1][1], { page: 2 });
    // basePath berasal dari usePage().url pada stub harness.
    assert.equal(routerCalls.get[0][0], '/settings/users');
});
