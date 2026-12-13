/**
 * Uji regresi perilaku form login Vue/Inertia pada Auth/Login.vue.
 *
 * Pola harness mengikuti candidate-apply-request.test.js: SFC asli
 * dikompilasi dengan vue/compiler-sfc, script ditranspile TypeScript, dan
 * hanya boundary Inertia/Vuetify/layout yang diganti stub agar test
 * memeriksa DOM dan state nyata tanpa server. Form memakai POST native
 * ke endpoint existing; password tidak boleh masuk old input props.
 */

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { JSDOM } from 'jsdom';
import ts from 'typescript';
import { compileScript, parse } from 'vue/compiler-sfc';

const { window } = new JSDOM('<!doctype html><html><head><meta name="csrf-token" content="test-csrf"></head><body></body></html>', { pretendToBeVisual: true });
Object.assign(globalThis, {
    window,
    document: window.document,
    Element: window.Element,
    SVGElement: window.SVGElement,
    requestAnimationFrame: window.requestAnimationFrame.bind(window),
});

// Vue harus diimpor setelah global DOM jsdom terpasang.
const { createApp, h, nextTick, shallowRef } = await import('vue');

const loginPath = new URL('../../resources/js/pages/Auth/Login.vue', import.meta.url);

// String persis dari backend (read-only untuk test ini):
// EnsurePrimeAuthenticated::revokeSession dan EnsureOperatorSessionLifetime
// mengirim pesan sesi sebagai error username ke halaman login.
const SESSION_EXPIRED_MESSAGE = 'Sesi telah berakhir. Silakan login kembali.';
const OPERATOR_SESSION_MESSAGE = 'Sesi operator sudah habis (8 jam). Silakan login kembali.';
// Pesan generik kegagalan autentikasi Fortify (auth.failed).
const GENERIC_AUTH_MESSAGE = 'Username atau password tidak valid.';
const USERNAME_REQUIRED_MESSAGE = 'Username wajib diisi.';
const PASSWORD_REQUIRED_MESSAGE = 'Kata sandi wajib diisi.';

/**
 * Stub Vuetify minimal yang mempertahankan nilai field dan error messages
 * agar assertion dapat membaca perilaku form tanpa dependensi visual.
 */
function makeFieldStubs() {
    const textField = {
        props: ['modelValue', 'label', 'name', 'type', 'autocomplete', 'errorMessages', 'error', 'disabled', 'readonly', 'id'],
        emits: ['update:modelValue', 'click:append-inner'],
        setup: (field, { emit, slots }) => () => {
            const inputProps = {
                id: field.id,
                name: field.name,
                type: field.type === 'password' && field.modelValue === '' ? 'password' : (field.type ?? 'text'),
                value: field.modelValue ?? '',
                autocomplete: field.autocomplete ?? 'off',
                disabled: Boolean(field.disabled),
                readonly: Boolean(field.readonly),
                'aria-label': field.label,
                onInput: ({ target }) => emit('update:modelValue', target.value),
            };
            const errors = (field.errorMessages ?? []).join(' ');
            return h('div', { class: field.name === 'password' ? 'password-field' : undefined, 'data-field': field.name, 'data-error-state': field.error ? 'true' : 'false' }, [
                h('input', inputProps),
                errors ? h('span', { class: 'field-error', 'data-field-error': field.name }, errors) : null,
                h('button', {
                    type: 'button',
                    class: 'append-toggle',
                    'aria-label': field.name === 'password' ? 'Tampilkan password' : undefined,
                    onClick: () => emit('click:append-inner'),
                }, slots.append?.() ?? []),
            ]);
        },
    };

    const passSlots = (_props, { slots }) => slots.default?.();
    const form = {
        props: ['action', 'method'],
        emits: ['submit'],
        setup: (field, { emit, slots }) => () => h('form', {
            action: field.action,
            method: field.method,
            novalidate: true,
            onSubmit: (event) => emit('submit', event),
        }, slots.default?.()),
    };
    const button = {
        props: ['type', 'disabled', 'loading'],
        emits: ['click'],
        setup: (field, { emit, slots }) => () => h('button', {
            type: field.type ?? 'button',
            disabled: Boolean(field.disabled) || Boolean(field.loading),
            onClick: (event) => emit('click', event),
        }, slots.default?.()),
    };
    const tabs = {
        props: ['modelValue'],
        emits: ['update:modelValue'],
        setup: (field, { emit, slots }) => () => h('div', [
            h('button', { type: 'button', class: 'tab-staff', onClick: () => emit('update:modelValue', 'staff') }, 'Login Akun'),
            h('button', { type: 'button', class: 'tab-guest', onClick: () => emit('update:modelValue', 'guest') }, 'Login Tamu'),
            slots.default?.(),
        ]),
    };
    const windowStub = {
        props: ['modelValue'],
        setup: (field, { slots }) => () => h('div', { 'data-active-tab': field.modelValue }, slots.default?.()),
    };
    const windowItem = {
        props: ['value'],
        setup: (field, { slots }) => () => h('div', { 'data-window-item': field.value }, slots.default?.()),
    };

    const alert = {
        props: ['type'],
        setup: (props, { slots }) => () => h('div', {
            class: 'login-alert',
            role: 'alert',
            'data-alert-type': props.type,
        }, slots.default?.()),
    };

    return { passSlots, alert, textField, form, button, tabs, windowStub, windowItem };
}

/**
 * Mount Login.vue asli dengan props Inertia yang dapat diatur per kasus.
 * Router/Inertia XHR tidak dipakai halaman (POST native), jadi usePage
 * cukup mengembalikan props yang diberikan test.
 */
function mountLogin(t, props, options = {}) {
    const filename = fileURLToPath(loginPath);
    const { descriptor } = parse(readFileSync(filename, 'utf8'), { filename });
    const { content } = compileScript(descriptor, { id: 'Auth/Login', inlineTemplate: true });
    const { outputText } = ts.transpileModule(content, {
        compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
    });

    const requirePage = createRequire(filename);
    const module = { exports: {} };
    const { passSlots, alert, textField, form, button, tabs, windowStub, windowItem } = makeFieldStubs();
    const reactivity = { shallowRef };
    const dependencies = (specifier) => {
        if (specifier === '@inertiajs/vue3') {
            return {
                Head: () => null,
                usePage: () => ({ props }),
            };
        }
        if (specifier === '../../components/auth/LoginShowcase.vue' || specifier.endsWith('.vue')) {
            return { default: passSlots };
        }
        if (specifier === 'vue') return reactivity;
        return requirePage(specifier);
    };

    // SFC hasil transpile membutuhkan binding helper Vue selain shallowRef.
    const vue = requirePage('vue');
    dependencies.vue = undefined;
    const depsWithVue = (specifier) => (specifier === 'vue' ? vue : dependencies(specifier));
    new Function('require', 'module', 'exports', outputText)(depsWithVue, module, module.exports);

    const root = document.createElement('div');
    document.body.append(root);
    const app = createApp(module.exports.default);
    app.component('Head', () => null);
    app.component('AuthLayout', passSlots);
    app.component('LoginShowcase', passSlots);
    app.component('VAlert', alert);
    app.component('VForm', options.faithfulForm ?? form);
    app.component('VTabs', tabs);
    app.component('VTab', passSlots);
    app.component('VWindow', windowStub);
    app.component('VWindowItem', windowItem);
    app.component('VTextField', textField);
    app.component('VBtn', button);
    app.mount(root);
    t.after(() => {
        app.unmount();
        root.remove();
    });

    const byName = (name) => root.querySelector(`input[name="${name}"]`);
    const buttonWithText = (text) => [...root.querySelectorAll('button')].find((element) => element.textContent.trim() === text);
    const alerts = () => [...root.querySelectorAll('.login-alert')];
    const fieldError = (name) => root.querySelector(`[data-field-error="${name}"]`);
    const fieldErrorState = (name) => root.querySelector(`[data-field="${name}"]`)?.getAttribute('data-error-state');

    return { root, byName, buttonWithText, alerts, fieldError, fieldErrorState };
}

test('form akun mengirim username/password ke /login dan tamu mengirim guest_name ke /guest-login', async (t) => {
    const { root, byName } = mountLogin(t, { errors: {}, flash: {}, old: {} });

    const staffForm = root.querySelector('form[action="/login"]');
    const guestForm = root.querySelector('form[action="/guest-login"]');

    assert.ok(staffForm, 'form login akun harus menargetkan /login');
    assert.ok(guestForm, 'form login tamu harus menargetkan /guest-login');
    assert.equal(byName('username')?.getAttribute('autocomplete'), 'username');
    assert.equal(byName('password')?.type, 'password');
    assert.equal(byName('password')?.getAttribute('autocomplete'), 'current-password');
    assert.equal(byName('guest_name')?.getAttribute('autocomplete'), 'name');
    assert.equal(staffForm.method.toLowerCase(), 'post');
    assert.equal(guestForm.method.toLowerCase(), 'post');

    // Isi field memakai event input agar v-model komponen ikut berubah.
    const setValue = async (selector, value) => {
        const input = root.querySelector(selector);
        input.value = value;
        input.dispatchEvent(new window.Event('input', { bubbles: true }));
        await nextTick();
    };

    await setValue('input[name="username"]', 'operator.ui');
    await setValue('input[name="password"]', 'password-login-ui');
    await setValue('input[name="guest_name"]', 'Tamu UI');

    assert.equal(byName('username').value, 'operator.ui');
    assert.equal(byName('password').value, 'password-login-ui');
    assert.equal(byName('guest_name').value, 'Tamu UI');
});

test('password dibersihkan saat berpindah tab dan tidak pernah diisi dari props', async (t) => {
    const { root, byName } = mountLogin(t, {
        errors: {},
        flash: {},
        old: { username: 'operator.ui', guest_name: null },
    });

    const password = byName('password');
    assert.equal(password.value, '', 'password awal tidak boleh berasal dari props');
    assert.equal(byName('username').value, 'operator.ui', 'username lama non-rahasia boleh diisi ulang');

    password.value = 'rahasia-sementara';
    password.dispatchEvent(new window.Event('input', { bubbles: true }));
    await nextTick();
    assert.equal(byName('password').value, 'rahasia-sementara');

    root.querySelector('.tab-guest').click();
    await nextTick();

    assert.equal(byName('password').value, '', 'password harus dibersihkan saat tab berubah');
});

test('error server dipetakan ke field username, password, dan guest_name', async (t) => {
    const { root } = mountLogin(t, {
        errors: {
            username: 'Username wajib diisi.',
            password: 'Kata sandi wajib diisi.',
            guest_name: 'Nama lengkap wajib diisi.',
        },
        flash: {},
        old: { username: '', guest_name: '' },
    });

    const text = root.textContent;
    assert.match(text, /Username wajib diisi\./);
    assert.match(text, /Kata sandi wajib diisi\./);
    assert.match(text, /Nama lengkap wajib diisi\./);
    assert.equal(root.querySelector('[data-active-tab="guest"]') !== null, true, 'error tamu membuka tab tamu');
});

test('toggle visibilitas tidak menulis password ke storage atau history', async (t) => {
    const storageWrites = [];
    // jsdom origin opak menolak akses localStorage; ganti dengan stub
    // pencatat agar test membuktikan komponen tidak menulis credential.
    Object.defineProperty(window, 'localStorage', {
        configurable: true,
        value: {
            getItem: () => null,
            setItem: (key) => storageWrites.push(['local', key]),
            removeItem: () => {},
        },
    });

    const { root, byName } = mountLogin(t, { errors: {}, flash: {}, old: {} });
    const password = byName('password');
    password.value = 'rahasia-terlihat';
    password.dispatchEvent(new window.Event('input', { bubbles: true }));
    await nextTick();

    root.querySelector('.password-field .append-toggle').click();
    await nextTick();

    assert.equal(byName('password').value, 'rahasia-terlihat');
    assert.deepEqual(storageWrites, []);
    assert.equal(window.location.href.includes('rahasia-terlihat'), false);
    assert.equal(document.body.innerHTML.includes('rahasia-terlihat'), true, 'nilai hanya boleh hidup pada input password itu sendiri');
});

/**
 * Uji regresi feedback sesi (TASK-19.03 Deliverable B).
 *
 * Middleware mengirim pesan sesi berakhir/dicabut sebagai error `username`.
 * Halaman tidak boleh menampilkannya dua kali (alert umum + error inline
 * Username) karena pengguna seolah salah mengisi username. Invariant:
 * pesan sesi tampil satu kali sebagai alert tanpa error state palsu pada
 * Username; validasi username yang sah, pesan generik login salah,
 * password, dan tamu tampil satu kali pada field masing-masing tanpa
 * terduplikasi menjadi alert umum (fallback promosi field-error lama
 * pada generalError hanya dipertahankan untuk pesan sesi).
 */
function occurrences(root, text) {
    return root.textContent.split(text).length - 1;
}

test('pesan sesi berakhir tampil satu kali sebagai alert tanpa error state palsu pada username', (t) => {
    const { root, alerts, fieldError, fieldErrorState } = mountLogin(t, {
        errors: { username: SESSION_EXPIRED_MESSAGE },
        flash: {},
        old: {},
    });

    assert.equal(occurrences(root, SESSION_EXPIRED_MESSAGE), 1, 'pesan sesi tidak boleh tampil ganda');
    assert.equal(alerts().some((alert) => alert.textContent.includes(SESSION_EXPIRED_MESSAGE)), true, 'pesan sesi tampil sebagai alert');
    assert.equal(fieldError('username'), null, 'pesan sesi tidak boleh menjadi error inline username');
    assert.equal(fieldErrorState('username'), 'false', 'input username tidak boleh memiliki error state');
});

test('pesan sesi operator habis tampil satu kali sebagai alert tanpa error inline username', (t) => {
    const { root, alerts, fieldError, fieldErrorState } = mountLogin(t, {
        errors: { username: OPERATOR_SESSION_MESSAGE },
        flash: {},
        old: {},
    });

    assert.equal(occurrences(root, OPERATOR_SESSION_MESSAGE), 1, 'pesan sesi operator tidak boleh tampil ganda');
    assert.equal(alerts().some((alert) => alert.textContent.includes(OPERATOR_SESSION_MESSAGE)), true, 'pesan sesi operator tampil sebagai alert');
    assert.equal(fieldError('username'), null, 'pesan sesi operator tidak boleh menjadi error inline username');
    assert.equal(fieldErrorState('username'), 'false', 'input username tidak boleh memiliki error state');
});

test('pesan sesi yang sama pada flash dan error username tetap tampil satu kali', (t) => {
    const { root, alerts, fieldError } = mountLogin(t, {
        errors: { username: SESSION_EXPIRED_MESSAGE },
        flash: { error: SESSION_EXPIRED_MESSAGE },
        old: {},
    });

    assert.equal(occurrences(root, SESSION_EXPIRED_MESSAGE), 1, 'pesan sesi tidak boleh tampil ganda lintas kanal');
    assert.equal(alerts().some((alert) => alert.textContent.includes(SESSION_EXPIRED_MESSAGE)), true, 'pesan sesi tampil sebagai alert');
    assert.equal(fieldError('username'), null, 'pesan sesi tidak boleh menjadi error inline username');
});

test('pesan generik login salah tampil satu kali pada field username tanpa alert umum', (t) => {
    const { root, alerts, fieldError } = mountLogin(t, {
        errors: { username: GENERIC_AUTH_MESSAGE },
        flash: {},
        old: { username: 'operator' },
    });

    assert.equal(occurrences(root, GENERIC_AUTH_MESSAGE), 1, 'pesan generik login salah tampil tepat satu kali');
    assert.equal(fieldError('username')?.textContent, GENERIC_AUTH_MESSAGE, 'pesan generik login salah tetap tampil pada field username');
    assert.equal(alerts().some((alert) => alert.textContent.includes(GENERIC_AUTH_MESSAGE)), false, 'pesan generik tidak boleh terduplikasi sebagai alert umum');
});

test('validasi username yang sah tetap tampil pada field username dengan error state', (t) => {
    const { root, fieldError, fieldErrorState } = mountLogin(t, {
        errors: { username: USERNAME_REQUIRED_MESSAGE },
        flash: {},
        old: {},
    });

    assert.equal(occurrences(root, USERNAME_REQUIRED_MESSAGE), 1, 'validasi username sah tampil tepat satu kali');
    assert.equal(fieldError('username')?.textContent, USERNAME_REQUIRED_MESSAGE, 'validasi username tampil pada field username');
    assert.equal(fieldErrorState('username'), 'true', 'field username mempertahankan error state untuk kesalahan nyata');
});

test('validasi password tampil satu kali pada field password tanpa alert umum', (t) => {
    const { root, fieldError } = mountLogin(t, {
        errors: { password: PASSWORD_REQUIRED_MESSAGE },
        flash: {},
        old: { username: 'operator' },
    });

    assert.equal(occurrences(root, PASSWORD_REQUIRED_MESSAGE), 1, 'validasi password tampil tepat satu kali');
    assert.equal(fieldError('password')?.textContent, PASSWORD_REQUIRED_MESSAGE, 'validasi password tampil pada field password');
    assert.equal(root.querySelectorAll('.login-alert').length, 0, 'validasi password tidak boleh terduplikasi sebagai alert umum');
});

const GUEST_NAME_REQUIRED_MESSAGE = 'Nama lengkap wajib diisi.';

test('validasi guest_name tampil satu kali pada field tamu tanpa alert umum', (t) => {
    const { root, alerts, fieldError } = mountLogin(t, {
        errors: { guest_name: GUEST_NAME_REQUIRED_MESSAGE },
        flash: {},
        old: {},
    });

    assert.equal(occurrences(root, GUEST_NAME_REQUIRED_MESSAGE), 1, 'validasi guest_name tampil tepat satu kali');
    assert.equal(fieldError('guest_name')?.textContent, GUEST_NAME_REQUIRED_MESSAGE, 'validasi guest_name tampil pada field tamu');
    assert.equal(alerts().some((alert) => alert.textContent.includes(GUEST_NAME_REQUIRED_MESSAGE)), false, 'validasi guest_name tidak boleh terduplikasi sebagai alert umum');
});

test('tamu bersih tanpa error: form native dan tombol submit akun serta tamu tetap utuh', async (t) => {
    const { root, byName, buttonWithText, alerts } = mountLogin(t, {
        errors: {},
        flash: {},
        old: {},
    });

    assert.deepEqual(alerts(), [], 'tidak ada alert pada render tamu bersih');
    assert.equal(root.querySelector('form[action="/login"]') !== null, true, 'form Login Akun tetap native POST');
    assert.equal(root.querySelector('form[action="/guest-login"]') !== null, true, 'form Login Tamu tetap native POST');
    assert.equal(buttonWithText('Masuk')?.getAttribute('type'), 'submit', 'tombol Login Akun tetap submit native');
    assert.equal(buttonWithText('Masuk sebagai Tamu')?.getAttribute('type'), 'submit', 'tombol Login Tamu tetap submit native');

    // Submit native (klik tombol/Enter memicu jalur yang sama pada browser)
    // harus menjalankan handler halaman: password dibersihkan setelah submit.
    const password = byName('password');
    password.value = 'rahasia-submit';
    password.dispatchEvent(new window.Event('input', { bubbles: true }));
    await nextTick();

    root.querySelector('form[action="/login"]').dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
    await Promise.resolve();
    await nextTick();

    assert.equal(byName('password').value, '', 'handler submit native berjalan dan membersihkan password');
});

test('pesan sukses flash tampil satu kali tanpa duplikasi alert umum', (t) => {
    const success = 'Anda berhasil keluar.';
    const { root, alerts } = mountLogin(t, {
        errors: {},
        flash: { success },
        old: {},
    });

    assert.equal(occurrences(root, success), 1, 'pesan sukses tampil tepat satu kali');
    assert.equal(alerts().some((alert) => alert.textContent.includes(success)), true, 'pesan sukses tampil sebagai alert sukses');
});
/**
 * Uji regresi ganda-submit pada fase validasi VForm asli (TASK-19.03
 * Deliverable B).
 *
 * Stub VForm pada blok ini mereplikasi PERSIS urutan handler submit
 * Vuetify 4.3.4 terpasang (node_modules/vuetify/lib/components/VForm/
 * VForm.js:29-45): validate() dipanggil lebih dulu, then/catch/finally
 * promise validasi diikat ke event, handler halaman di-emit sehingga
 * callback finally-nya terdaftar lebih dulu, callback then() internal
 * VForm untuk submit native terdaftar sesudah emit (hanya apabila event
 * belum defaultPrevented), lalu preventDefault() dipanggil. Deferred
 * promise pada test ini HANYA mengendalikan fase validasi — ia bukan
 * request autentikasi dan bukan response network; halaman login memakai
 * POST native yang pada browser sungguhan menavigasi pergi, sehingga
 * tidak ada lifecycle response in-page untuk disimulasikan. Jumlah POST
 * dihitung dari spy HTMLFormElement.prototype.submit jsdom (attempt
 * submit native yang oleh browser sungguhan menjadi navigasi POST).
 */

/**
 * Stub VForm setia urutan VForm.js:29-45. Promise validasi diambil dari
 * holder yang dapat diganti test antar percobaan submit (gate mutable)
 * agar skenario validasi-gagal-lalu-submit-ulang dapat memakai deferred
 * baru tanpa remount. Handler halaman menerima event native yang
 * diperluas then/catch/finally persis seperti VForm asli.
 */
function makeFaithfulFormStub(gateHolder) {
    return {
        props: ['action', 'method'],
        emits: ['submit'],
        setup: (field, { emit, slots }) => () => h('form', {
            action: field.action,
            method: field.method,
            novalidate: true,
            onSubmit: (event) => {
                const ready = gateHolder.current.promise;
                event.then = ready.then.bind(ready);
                event.catch = ready.catch.bind(ready);
                event.finally = ready.finally.bind(ready);
                emit('submit', event);
                if (!event.defaultPrevented) {
                    ready.then(({ valid }) => {
                        if (valid) {
                            event.target.submit();
                        }
                    });
                }
                event.preventDefault();
            },
        }, slots.default?.()),
    };
}

/** Deferred validation: test menyelesaikan fase validasi secara deterministik. */
function makeValidationGate() {
    let resolve;
    const promise = new Promise((res) => { resolve = res; });
    return { promise, resolve };
}

/** Flush microtask + render Vue agar state loading/disabled dan spy submit stabil. */
async function flushAsync() {
    await Promise.resolve();
    await Promise.resolve();
    await nextTick();
    await Promise.resolve();
    await nextTick();
}

/**
 * Mount Login.vue dengan VForm setia di atas dan spy submit native jsdom.
 * Spy merekam action form DAN snapshot payload FormData pada saat submit
 * native dipanggil — titik yang oleh browser sungguhan dibaca untuk
 * serialisasi POST — sehingga test membuktikan field username/password
 * (atau guest_name) benar-benar ikut terkirim dan tidak hilang karena
 * disabled terlalu awal. Dua invocation spy pada jsdom dibaca sebagai
 * dua attempt submit native; browser sungguhan tidak menampilkan
 * response in-page karena POST native menavigasi pergi.
 */
function mountLoginFaithful(t, props, gateHolder) {
    const base = mountLogin(t, props, { faithfulForm: makeFaithfulFormStub(gateHolder) });
    const nativeSubmits = [];
    const originalSubmit = window.HTMLFormElement.prototype.submit;
    window.HTMLFormElement.prototype.submit = function recordNativeSubmit() {
        const payload = {};
        for (const [key, value] of new window.FormData(this).entries()) {
            payload[key] = value;
        }
        nativeSubmits.push({ action: this.getAttribute('action'), payload });
    };
    t.after(() => {
        window.HTMLFormElement.prototype.submit = originalSubmit;
    });
    const actions = () => nativeSubmits.map((entry) => entry.action);
    return { ...base, nativeSubmits, actions };
}

test('validasi pertama pending: submit kedua tidak menghasilkan POST duplikat', async (t) => {
    const gateHolder = { current: makeValidationGate() };
    const { root, byName, buttonWithText, nativeSubmits, actions } = mountLoginFaithful(t, { errors: {}, flash: {}, old: {} }, gateHolder);

    const username = byName('username');
    const password = byName('password');
    username.value = 'operator.ui';
    username.dispatchEvent(new window.Event('input', { bubbles: true }));
    password.value = 'password-login-ui';
    password.dispatchEvent(new window.Event('input', { bubbles: true }));
    await nextTick();

    const staffForm = root.querySelector('form[action="/login"]');
    const submitButton = buttonWithText('Masuk');
    assert.ok(staffForm, 'form login akun harus ada');
    assert.ok(submitButton, 'tombol Masuk harus ada');

    // Submit pertama: fase validasi VForm menggantung pada deferred gate.
    staffForm.dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
    await flushAsync();
    assert.deepEqual(actions(), [], 'belum ada attempt submit native selama validasi pertama pending');

    // Selama validasi pending, tombol submit nonaktif (guard in-flight
    // sinkron), tetapi field username/password SENGAJA tetap aktif:
    // keduanya wajib terserialisasi oleh submit native setelah validasi
    // — field disabled tidak ikut dalam payload POST.
    assert.equal(submitButton.disabled, true, 'tombol Masuk harus disabled selama validasi pending');
    assert.equal(byName('username').disabled, false, 'input Username tetap aktif selama validasi pending agar ikut terserialisasi');
    assert.equal(byName('password').disabled, false, 'input Password tetap aktif selama validasi pending agar ikut terserialisasi');

    // Percobaan submit kedua lewat jalur programatik yang sama dengan
    // Enter/click (requestSubmit melewati tombol disabled seperti browser).
    staffForm.requestSubmit();
    await flushAsync();

    // Validasi pertama selesai valid.
    gateHolder.current.resolve({ valid: true, errors: [] });
    await flushAsync();

    assert.deepEqual(actions(), ['/login'], 'tepat satu attempt submit native ke /login; submit kedua selama validasi pending tidak boleh menghasilkan attempt tambahan');
    assert.equal(nativeSubmits[0].payload.username, 'operator.ui', 'payload attempt native memuat username');
    assert.equal(nativeSubmits[0].payload.password, 'password-login-ui', 'payload attempt native memuat password utuh');
});

test('fase pengiriman pending: tombol tetap disabled dan guard menolak submit tambahan', async (t) => {
    const gateHolder = { current: makeValidationGate() };
    const { root, byName, buttonWithText, nativeSubmits, actions } = mountLoginFaithful(t, { errors: {}, flash: {}, old: {} }, gateHolder);

    byName('username').value = 'operator.ui';
    byName('username').dispatchEvent(new window.Event('input', { bubbles: true }));
    byName('password').value = 'password-login-ui';
    byName('password').dispatchEvent(new window.Event('input', { bubbles: true }));
    await nextTick();

    const staffForm = root.querySelector('form[action="/login"]');
    const submitButton = buttonWithText('Masuk');

    staffForm.dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
    await flushAsync();
    assert.equal(submitButton.disabled, true, 'tombol Masuk disabled selama fase pending (guard in-flight)');

    // Validasi selesai valid: attempt submit native pertama terjadi
    // dengan payload lengkap (browser sungguhan menavigasi pergi pada
    // titik ini; tidak ada response in-page untuk disimulasikan di jsdom).
    gateHolder.current.resolve({ valid: true, errors: [] });
    await flushAsync();
    assert.deepEqual(actions(), ['/login'], 'satu attempt submit native setelah validasi valid');
    assert.equal(nativeSubmits[0].payload.username, 'operator.ui', 'payload memuat username');
    assert.equal(nativeSubmits[0].payload.password, 'password-login-ui', 'payload memuat password');

    // Percobaan submit tambahan setelah fase pengiriman dimulai tetap
    // ditolak guard halaman: tidak ada attempt submit native kedua.
    staffForm.requestSubmit();
    await flushAsync();
    assert.deepEqual(actions(), ['/login'], 'guard menolak attempt tambahan setelah pengiriman dimulai');
    assert.equal(submitButton.disabled, true, 'tombol tetap disabled setelah pengiriman dimulai (navigasi native)');
});

test('validasi gagal: tidak ada POST, kontrol pulih, dan submit ulang yang valid berhasil', async (t) => {
    const gateHolder = { current: makeValidationGate() };
    const { root, byName, buttonWithText, nativeSubmits, actions } = mountLoginFaithful(t, { errors: {}, flash: {}, old: {} }, gateHolder);

    byName('username').value = 'operator.ui';
    byName('username').dispatchEvent(new window.Event('input', { bubbles: true }));
    byName('password').value = 'password-login-ui';
    byName('password').dispatchEvent(new window.Event('input', { bubbles: true }));
    await nextTick();

    const staffForm = root.querySelector('form[action="/login"]');
    const submitButton = buttonWithText('Masuk');

    staffForm.dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
    await flushAsync();
    // Validasi selesai tidak valid: tidak boleh ada attempt submit native.
    gateHolder.current.resolve({ valid: false, errors: [{ id: 'username', errorMessages: ['Username wajib diisi.'] }] });
    await flushAsync();
    assert.deepEqual(actions(), [], 'validasi gagal tidak boleh menghasilkan attempt submit native');

    // Kontrol pulih setelah kegagalan validasi agar pengguna dapat
    // memperbaiki input dan mencoba lagi; input tidak dihapus.
    assert.equal(submitButton.disabled, false, 'tombol harus aktif kembali setelah validasi gagal');
    assert.equal(byName('password').disabled, false, 'input Password harus aktif kembali setelah validasi gagal');
    assert.equal(byName('password').value, 'password-login-ui', 'password tidak boleh dibersihkan pada jalur validasi gagal');
    assert.equal(byName('username').value, 'operator.ui', 'username tidak boleh dihapus pada jalur validasi gagal');

    // Submit ulang dengan gate validasi baru yang valid.
    gateHolder.current = makeValidationGate();
    staffForm.dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
    await flushAsync();
    gateHolder.current.resolve({ valid: true, errors: [] });
    await flushAsync();
    assert.deepEqual(actions(), ['/login'], 'submit ulang yang valid menghasilkan tepat satu attempt submit native');
    assert.equal(nativeSubmits[0].payload.username, 'operator.ui', 'payload submit ulang memuat username');
    assert.equal(nativeSubmits[0].payload.password, 'password-login-ui', 'payload submit ulang memuat password');
});

test('Enter (requestSubmit) pada form valid tetap mengirim tepat satu attempt native dengan payload lengkap', async (t) => {
    const gateHolder = { current: makeValidationGate() };
    const { root, byName, nativeSubmits, actions } = mountLoginFaithful(t, { errors: {}, flash: {}, old: {} }, gateHolder);

    byName('username').value = 'operator.ui';
    byName('username').dispatchEvent(new window.Event('input', { bubbles: true }));
    byName('password').value = 'password-login-ui';
    byName('password').dispatchEvent(new window.Event('input', { bubbles: true }));
    await nextTick();

    const staffForm = root.querySelector('form[action="/login"]');
    // Jalur Enter pada browser memicu requestSubmit yang sama.
    staffForm.requestSubmit();
    await flushAsync();
    gateHolder.current.resolve({ valid: true, errors: [] });
    await flushAsync();

    assert.deepEqual(actions(), ['/login'], 'Enter pada form valid menghasilkan tepat satu attempt submit native');
    assert.equal(nativeSubmits[0].payload.username, 'operator.ui', 'payload Enter memuat username');
    assert.equal(nativeSubmits[0].payload.password, 'password-login-ui', 'payload Enter memuat password');
});

test('Login Tamu: validasi pending menolak submit kedua, payload guest_name lengkap, dan kegagalan validasi memulihkan kontrol', async (t) => {
    const gateHolder = { current: makeValidationGate() };
    const { root, byName, buttonWithText, nativeSubmits, actions } = mountLoginFaithful(t, { errors: {}, flash: {}, old: {} }, gateHolder);

    byName('guest_name').value = 'Tamu UI';
    byName('guest_name').dispatchEvent(new window.Event('input', { bubbles: true }));
    await nextTick();

    const guestForm = root.querySelector('form[action="/guest-login"]');
    const guestButton = buttonWithText('Masuk sebagai Tamu');
    assert.ok(guestForm, 'form Login Tamu harus native POST ke /guest-login');
    assert.equal(guestForm.method.toLowerCase(), 'post');
    assert.equal(guestButton.type, 'submit', 'tombol tamu tetap submit native');

    guestForm.dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
    await flushAsync();
    // Tombol tamu disabled via guard in-flight selama validasi pending;
    // field guest_name tetap aktif agar ikut terserialisasi.
    assert.equal(guestButton.disabled, true, 'tombol tamu disabled selama validasi pending');
    assert.equal(byName('guest_name').disabled, false, 'field guest_name tetap aktif selama validasi pending agar ikut terserialisasi');

    guestForm.requestSubmit();
    await flushAsync();

    gateHolder.current.resolve({ valid: true, errors: [] });
    await flushAsync();
    assert.deepEqual(actions(), ['/guest-login'], 'tepat satu attempt submit native tamu; submit kedua saat pending ditolak');
    assert.equal(nativeSubmits[0].payload.guest_name, 'Tamu UI', 'payload attempt native tamu memuat guest_name');
    assert.equal(buttonWithText('Masuk sebagai Tamu').disabled, true, 'guard tamu tetap aktif setelah attempt native pertama (navigasi native)');

    // Jalur tamu terpisah: kegagalan validasi membuka guard tanpa
    // menghapus nama tamu, lalu submit ulang yang valid berhasil.
    const gateHolder2 = { current: makeValidationGate() };
    const second = mountLoginFaithful(t, { errors: {}, flash: {}, old: {} }, gateHolder2);
    second.byName('guest_name').value = 'Tamu Kedua';
    second.byName('guest_name').dispatchEvent(new window.Event('input', { bubbles: true }));
    await nextTick();
    const guestForm2 = second.root.querySelector('form[action="/guest-login"]');
    const guestButton2 = second.buttonWithText('Masuk sebagai Tamu');

    guestForm2.dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
    await flushAsync();
    gateHolder2.current.resolve({ valid: false, errors: [{ id: 'guest_name', errorMessages: ['Nama lengkap wajib diisi.'] }] });
    await flushAsync();
    assert.deepEqual(second.actions(), [], 'validasi tamu gagal tidak menghasilkan attempt submit native');
    assert.equal(guestButton2.disabled, false, 'tombol tamu aktif kembali setelah validasi gagal');
    assert.equal(second.byName('guest_name').value, 'Tamu Kedua', 'nama tamu tidak dihapus pada jalur validasi gagal');

    gateHolder2.current = makeValidationGate();
    guestForm2.dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
    await flushAsync();
    gateHolder2.current.resolve({ valid: true, errors: [] });
    await flushAsync();
    assert.deepEqual(second.actions(), ['/guest-login'], 'submit ulang tamu yang valid menghasilkan tepat satu attempt native');
    assert.equal(second.nativeSubmits[0].payload.guest_name, 'Tamu Kedua', 'payload submit ulang tamu memuat guest_name');
});
