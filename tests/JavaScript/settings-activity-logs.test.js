/**
 * Uji Riwayat Aktivitas: helper murni dan interaksi halaman Vue asli.
 *
 * Harness mengikuti settings-users-vue.test.js. SFC produksi dikompilasi
 * dengan vue/compiler-sfc; hanya boundary shell, PrimePagination,
 * Vuetify display, komponen Vuetify presentasional, dan router Inertia
 * yang diganti stub. Dialog detail memakai komponen produksi asli agar
 * perilaku draft rentang kustom benar-benar dibuktikan lewat DOM dan
 * panggilan router, bukan lewat teks source.
 */

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { JSDOM } from 'jsdom';
import ts from 'typescript';
import { compileScript, parse } from 'vue/compiler-sfc';

import {
    actorIdentityLabel,
    actorTypeLabel,
    affectedIdentityLabel,
    buildActivityQuery,
    buildModuleFilterOptions,
    buildUserFilterOptions,
    countActiveAdvancedFilters,
    DEFAULT_ACTIVITY_FILTERS,
    DEFAULT_ACTIVITY_TIME_ZONE,
    formatActivityValue,
    formatOccurredAt,
    hasActiveActivityFilters,
    isCompleteCustomRange,
    normalizeActivityFilters,
    outcomeMeta,
    OUTCOME_OPTIONS,
    parseActivityDetail,
    PERIOD_OPTIONS,
} from '../../resources/js/components/settings/activity-logs/activityLog.ts';

const { window } = new JSDOM(
    '<!doctype html><html><head><meta name="csrf-token" content="test-csrf"></head><body></body></html>',
    { url: 'https://prime-google.test/settings/activity-logs', pretendToBeVisual: true },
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
globalThis.window = window;
Object.defineProperty(globalThis, 'navigator', {
    configurable: true,
    value: window.navigator,
});

const vue = await import('vue');
const { createApp, h, nextTick, shallowRef } = vue;

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

function activitySummary(overrides = {}) {
    return {
        id: 42,
        occurred_at: '2026-12-14T02:30:00.000Z',
        actor: { type: 'user', name: 'Admin Riwayat', role_label: 'Admin', identity_kind: 'current_account' },
        affected: { type: 'user', id: 2, name: 'Operator Riwayat', role_label: 'Operator', identity_kind: 'current_account' },
        module: { code: 'auth', label: 'Autentikasi' },
        action: { code: 'login', label: 'Login' },
        outcome: 'success',
        ...overrides,
    };
}

function pageProps(overrides = {}) {
    return {
        auth: { name: 'Admin PRIME', role: 'admin' },
        actorName: 'Admin PRIME',
        role: 'admin',
        old: { username: null, guest_name: null },
        errors: {},
        manageAi: false,
        notificationEndpoints: null,
        activityTimeZone: 'Asia/Jakarta',
        activities: {
            data: [activitySummary()],
            current_page: 1,
            last_page: 2,
            per_page: 25,
            total: 26,
            from: 1,
            to: 25,
        },
        filters: { ...DEFAULT_ACTIVITY_FILTERS },
        filterOptions: {
            users: [{ title: 'Admin Ketiga · Admin', value: '3' }],
            modules: [{ title: 'Autentikasi', value: 'auth' }],
        },
        ...overrides,
    };
}

function createStubs() {
    const passSlots = (_props, { slots }) => slots.default?.();

    const textField = {
        props: ['modelValue', 'label', 'type', 'placeholder', 'persistentPlaceholder', 'persistent-placeholder', 'errorMessages', 'disabled', 'clearable'],
        emits: ['update:modelValue', 'click:clear'],
        setup(field, { emit }) {
            const hasPersistent = 'persistentPlaceholder' in field || 'persistent-placeholder' in field;
            return () => h('div', { class: 'text-field', 'data-persistent-placeholder': String(hasPersistent) }, [
                h('input', {
                    type: field.type ?? 'text',
                    value: field.modelValue ?? '',
                    disabled: Boolean(field.disabled),
                    'aria-label': field.label,
                    placeholder: field.placeholder ?? field.label,
                    onInput: ({ target }) => emit('update:modelValue', target.value),
                }),
                ...(field.errorMessages ?? []).map((message) => h('span', { class: 'field-error' }, message)),
                field.clearable
                    ? h('button', {
                        type: 'button',
                        class: 'clear-search',
                        'aria-label': `Hapus ${field.label}`,
                        onClick: () => emit('click:clear'),
                    }, 'Hapus')
                    : null,
            ]);
        },
    };

    const select = {
        props: ['modelValue', 'items', 'label', 'errorMessages', 'disabled'],
        emits: ['update:modelValue'],
        setup(field, { emit }) {
            return () => h('select', {
                'aria-label': field.label,
                disabled: Boolean(field.disabled),
                value: String(field.modelValue ?? ''),
                onChange: ({ target }) => {
                    const option = target.options[target.selectedIndex];
                    const raw = option?.value ?? '';
                    const item = (field.items ?? []).find((candidate) => String(candidate.value ?? candidate) === raw);
                    emit('update:modelValue', item && 'value' in item ? item.value : raw);
                },
            }, (field.items ?? []).map((item) => h('option', {
                value: String(item.value ?? item),
                selected: String(field.modelValue) === String(item.value ?? item),
            }, item.title ?? item)));
        },
    };

    const button = {
        props: ['type', 'disabled', 'loading', 'icon', 'ariaLabel', 'ariaExpanded', 'ariaControls', 'prependIcon', 'color', 'variant', 'size', 'autofocus'],
        emits: ['click'],
        setup(field, { emit, slots, expose }) {
            let rootElement = null;
            expose({
                focus: () => rootElement?.focus?.(),
                blur: () => rootElement?.blur?.(),
            });
            return () => h('button', {
                type: field.type ?? 'button',
                disabled: Boolean(field.disabled) || Boolean(field.loading),
                'aria-label': field.ariaLabel,
                'aria-expanded': field.ariaExpanded,
                'aria-controls': field.ariaControls,
                'data-icon': field.icon,
                'data-activity-detail-id': field.dataActivityDetailId,
                ref: (instance) => { rootElement = instance; },
                onClick: (event) => emit('click', event),
            }, slots.default?.());
        },
    };

    const dialog = {
        props: ['modelValue'],
        emits: ['update:modelValue'],
        setup(field, { emit, slots }) {
            return () => (field.modelValue
                ? h('div', { class: 'v-dialog' }, [
                    h('button', {
                        type: 'button',
                        class: 'dialog-dismiss',
                        onClick: () => emit('update:modelValue', false),
                    }, 'Tutup dialog'),
                    slots.default?.(),
                ])
                : null);
        },
    };

    const dataTable = {
        props: ['headers', 'items', 'itemsLength', 'page', 'itemsPerPage', 'loading', 'itemValue', 'noDataText'],
        emits: ['update:options'],
        setup(field, { emit, slots }) {
            return () => h('div', { class: 'data-table' }, [
                h('button', {
                    type: 'button',
                    class: 'goto-next-page',
                    onClick: () => emit('update:options', { page: field.page + 1 }),
                }, 'Halaman berikutnya'),
                ...(field.items ?? []).flatMap((item, index) => {
                    const slotProps = { item, index, itemRef: () => {} };
                    return [
                        slots['item.occurred_at']?.(slotProps),
                        slots['item.actor_name']?.(slotProps),
                        slots['item.module_label']?.(slotProps),
                        slots['item.action_label']?.(slotProps),
                        slots['item.outcome']?.(slotProps),
                        slots['item.detail']?.(slotProps),
                    ];
                }),
            ]);
        },
    };

    const alert = {
        props: ['text', 'type'],
        setup(field, { slots }) {
            return () => h('div', { role: 'alert', class: 'v-alert' }, [
                field.text,
                slots.default?.(),
                slots.append?.(),
            ]);
        },
    };

    const pagination = {
        props: ['page', 'lastPage', 'from', 'to', 'total', 'disabled'],
        emits: ['update:page'],
        setup(field, { emit }) {
            return () => h('div', { class: 'prime-pagination-stub' }, [
                h('button', {
                    type: 'button',
                    class: 'goto-page-two',
                    disabled: Boolean(field.disabled),
                    onClick: () => emit('update:page', 2),
                }, 'Ke halaman 2'),
            ]);
        },
    };

    return { passSlots, textField, select, button, dialog, dataTable, alert, pagination };
}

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

function mountActivityLogsPage(t, { props = pageProps(), fetchImpl = null } = {}) {
    const fetchCalls = [];
    const routerCalls = { get: [] };
    const routerListeners = new Set();
    const routerStub = {
        get: (...args) => routerCalls.get.push(args),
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
        return { ok: true, status: 200, json: async () => validDetail() };
    };

    const pageUrl = new URL('https://prime-google.test/settings/activity-logs');
    const stubs = createStubs();
    const fileFor = (relative) => fileURLToPath(new URL(relative, import.meta.url));

    const detailDialog = compileSfc(
        fileFor('../../resources/js/components/settings/activity-logs/ActivityLogDetailDialog.vue'),
        (specifier) => {
            if (specifier === 'vue') return vue;
            if (specifier.endsWith('/types') || specifier === '../../../types') return {};
            if (specifier.endsWith('activityLog')) return { actorIdentityLabel, actorTypeLabel, affectedIdentityLabel, formatActivityValue, formatOccurredAt, outcomeMeta, DEFAULT_ACTIVITY_TIME_ZONE };
            return undefined;
        },
    );

    const indexComponent = compileSfc(fileFor('../../resources/js/pages/Settings/ActivityLogs/Index.vue'), (specifier) => {
        if (specifier === 'vue') return vue;
        if (specifier === 'vuetify') return { useDisplay: () => ({ width: shallowRef(1280) }) };
        if (specifier.includes('ActivityLogDetailDialog')) return { default: detailDialog };
        if (specifier.endsWith('AppShell.vue') || specifier.endsWith('PageHeader.vue')) {
            return { default: stubs.passSlots };
        }
        if (specifier.endsWith('PrimePagination.vue')) {
            return { default: stubs.pagination };
        }
        if (specifier === '@inertiajs/vue3') {
            return {
                Head: () => null,
                router: routerStub,
                usePage: () => ({ props, url: pageUrl.pathname + pageUrl.search }),
            };
        }
        if (specifier.endsWith('/types')) return {};
        if (specifier.endsWith('activityLog')) {
            return {
                actorIdentityLabel,
                actorTypeLabel,
                affectedIdentityLabel,
                buildActivityQuery,
                buildModuleFilterOptions,
                buildUserFilterOptions,
                countActiveAdvancedFilters,
                DEFAULT_ACTIVITY_FILTERS,
                DEFAULT_ACTIVITY_TIME_ZONE,
                formatOccurredAt,
                hasActiveActivityFilters,
                isCompleteCustomRange,
                normalizeActivityFilters,
                outcomeMeta,
                OUTCOME_OPTIONS,
                parseActivityDetail,
                PERIOD_OPTIONS,
            };
        }
        return undefined;
    });

    const root = document.createElement('div');
    document.body.append(root);
    const app = createApp(indexComponent, props);
    for (const [name, component] of Object.entries({
        Head: () => null,
        AppShell: stubs.passSlots,
        PageHeader: stubs.passSlots,
        PrimePagination: stubs.pagination,
        VAlert: stubs.alert,
        VBtn: stubs.button,
        VCard: stubs.passSlots,
        VCardActions: stubs.passSlots,
        VCardText: stubs.passSlots,
        VCardTitle: stubs.passSlots,
        VChip: stubs.passSlots,
        VDataTableServer: stubs.dataTable,
        VDialog: stubs.dialog,
        VIcon: () => null,
        VSelect: stubs.select,
        VSpacer: stubs.passSlots,
        VSkeletonLoader: () => null,
        VTable: stubs.passSlots,
        VTextField: stubs.textField,
    })) {
        app.component(name, component);
    }
    app.mount(root);
    t.after(() => {
        app.unmount();
        root.remove();
    });

    const selectWithLabel = (label) => root.querySelector(`select[aria-label="${label}"]`);
    const inputWithLabel = (label) => [...root.querySelectorAll('input')].find(
        (element) => element.getAttribute('aria-label') === label,
    );
    const chooseSelect = async (label, value) => {
        const select = selectWithLabel(label);
        assert.ok(select, `select ${label} harus dirender`);
        const option = [...select.options].find((candidate) => candidate.value === value);
        assert.ok(option, `opsi ${value} pada ${label} harus dirender`);
        select.selectedIndex = option.index;
        select.dispatchEvent(new window.Event('change', { bubbles: true }));
        await nextTick();
    };
    const setInput = async (input, value) => {
        assert.ok(input, 'input harus dirender');
        input.value = value;
        input.dispatchEvent(new window.Event('input', { bubbles: true }));
        await nextTick();
    };
    const buttonWithLabel = (label) => [...root.querySelectorAll('button')].find(
        (element) => element.getAttribute('aria-label') === label || element.textContent.trim() === label,
    );

    return { root, fetchCalls, routerCalls, selectWithLabel, inputWithLabel, chooseSelect, setInput, buttonWithLabel, flush };
}

const BASE = { ...DEFAULT_ACTIVITY_FILTERS };

function validDetail(overrides = {}) {
    return {
        id: 42,
        occurred_at: '2026-12-14 09:30:00',
        actor: { type: 'user', name: 'Admin Riwayat', role_label: 'Admin', identity_kind: 'current_account' },
        affected: { type: 'user', id: 2, name: 'Operator Riwayat', role_label: 'Operator', identity_kind: 'current_account' },
        module: { code: 'auth', label: 'Autentikasi' },
        action: { code: 'login', label: 'Login' },
        outcome: 'success',
        description: 'Masuk ke sistem.',
        changes: [{ field: 'status', label: 'Status', before: null, after: true }],
        ...overrides,
    };
}

test('query default Hari ini hanya mengirim periode tanpa parameter kosong', () => {
    assert.deepEqual(buildActivityQuery(BASE, 1), { period: 'today' });
    assert.deepEqual(buildActivityQuery(BASE, 3), { period: 'today', page: 3 });
});

test('periode kustom mengirim tanggal apa adanya dan tetap melewati nilai aktor khusus secara verbatim', () => {
    assert.deepEqual(
        buildActivityQuery({ ...BASE, period: 'custom', date_from: '2026-12-01', date_to: '2026-12-14', user_id: 'deleted', module: 'auth', outcome: 'failed', search: 'login' }, 2),
        { period: 'custom', date_from: '2026-12-01', date_to: '2026-12-14', user_id: 'deleted', module: 'auth', outcome: 'failed', search: 'login', page: 2 },
    );
    assert.deepEqual(buildActivityQuery({ ...BASE, user_id: 'guest' }, 1), { period: 'today', user_id: 'guest' });
    assert.deepEqual(buildActivityQuery({ ...BASE, user_id: 'system' }, 1), { period: 'today', user_id: 'system' });
    assert.deepEqual(buildActivityQuery({ ...BASE, user_id: '17' }, 1), { period: 'today', user_id: '17' });
});

test('stale tanggal kustom tidak terkirim pada periode Hari ini', () => {
    assert.deepEqual(
        buildActivityQuery({ ...BASE, date_from: '2026-12-01', date_to: '2026-12-02' }, 1),
        { period: 'today' },
    );
});

test('normalisasi filter menjaga nilai server dan menurunkan periode asing menjadi today', () => {
    assert.deepEqual(
        normalizeActivityFilters({ period: 'custom', date_from: '2026-12-01', date_to: '2026-12-02', user_id: 'deleted', module: 'auth', outcome: 'denied', search: 'x' }),
        { period: 'custom', date_from: '2026-12-01', date_to: '2026-12-02', user_id: 'deleted', module: 'auth', outcome: 'denied', search: 'x' },
    );
    assert.deepEqual(normalizeActivityFilters({ period: 'asing', user_id: 7 }), { ...BASE, user_id: '7' });
    assert.deepEqual(normalizeActivityFilters(undefined), BASE);
    assert.deepEqual(normalizeActivityFilters(null), BASE);
});

test('deteksi filter aktif membedakan default Hari ini dari penyimpangan apa pun', () => {
    assert.equal(hasActiveActivityFilters(BASE), false);
    assert.equal(hasActiveActivityFilters({ ...BASE, period: 'custom' }), true);
    assert.equal(hasActiveActivityFilters({ ...BASE, user_id: 'deleted' }), true);
    assert.equal(hasActiveActivityFilters({ ...BASE, search: 'login' }), true);
});

test('tanggal hasil echo backend pada mode Hari ini bukan filter aktif', () => {
    // normalizedFilters backend mengisi date_from/date_to = hari ini untuk
    // periode today; banner reset tidak boleh muncul hanya karena itu.
    assert.equal(
        hasActiveActivityFilters({ ...BASE, date_from: '2026-12-14', date_to: '2026-12-14' }),
        false,
    );
    assert.equal(
        hasActiveActivityFilters({ ...BASE, period: 'custom', date_from: '2026-12-01', date_to: '2026-12-14' }),
        true,
    );
});

test('opsi pengguna menempatkan semua pengguna dan kategori khusus tanpa duplikasi', () => {
    assert.deepEqual(
        buildUserFilterOptions([
            { title: 'Semua pengguna', value: '' },
            { title: 'Pengguna #3', value: '3' },
            { title: 'Tamu (backend)', value: 'guest' },
        ]),
        [
            { title: 'Semua pengguna', value: '' },
            { title: 'Pengguna #3', value: '3' },
            { title: 'Akun terhapus / tidak diketahui', value: 'deleted' },
            { title: 'Tamu', value: 'guest' },
            { title: 'Sistem', value: 'system' },
        ],
    );
    assert.deepEqual(buildUserFilterOptions(undefined).map((option) => option.value), ['', 'deleted', 'guest', 'system']);
});

test('opsi modul berasal dari backend dengan pilihan semua modul di awal', () => {
    assert.deepEqual(
        buildModuleFilterOptions([{ title: 'Autentikasi', value: 'auth' }]),
        [{ title: 'Semua modul', value: '' }, { title: 'Autentikasi', value: 'auth' }],
    );
    assert.deepEqual(buildModuleFilterOptions(null), [{ title: 'Semua modul', value: '' }]);
});

test('meta outcome memakai label bisnis yang dibekukan dan nilai asing menjadi tidak diketahui', () => {
    assert.deepEqual(outcomeMeta('success'), { label: 'Berhasil', color: 'success', icon: 'mdi-check-circle-outline' });
    assert.deepEqual(outcomeMeta('failed'), { label: 'Gagal', color: 'error', icon: 'mdi-close-circle-outline' });
    assert.deepEqual(outcomeMeta('denied'), { label: 'Ditolak', color: 'warning', icon: 'mdi-shield-alert-outline' });
    assert.deepEqual(outcomeMeta('unknown'), { label: 'Tidak diketahui', color: 'grey', icon: 'mdi-help-circle-outline' });
    assert.equal(outcomeMeta('aneh').label, 'Tidak diketahui');
});

test('format nilai before/after menerjemahkan null, boolean, dan string kosong', () => {
    assert.equal(formatActivityValue(null), '-');
    assert.equal(formatActivityValue(''), '-');
    assert.equal(formatActivityValue(true), 'Ya');
    assert.equal(formatActivityValue(false), 'Tidak');
    assert.equal(formatActivityValue(0), '0');
    assert.equal(formatActivityValue('teks'), 'teks');
});

test('format waktu menangani nilai kosong dan tidak valid', () => {
    assert.equal(formatOccurredAt(null, 'Asia/Jakarta'), '-');
    assert.equal(formatOccurredAt('', 'Asia/Jakarta'), '-');
    assert.equal(formatOccurredAt('bukan-tanggal', 'Asia/Jakarta'), '-');
});

test('format waktu memakai WIB eksplisit sehingga instant UTC berpindah hari', () => {
    // Instant penerimaan: 2026-12-14T18:00:00Z adalah 15 Desember 2026
    // 01:00 WIB. Zona eksplisit pada Intl membuat hasil ini tidak bergantung
    // pada zona browser atau zona proses uji.
    assert.equal(formatOccurredAt('2026-12-14T18:00:00Z', 'Asia/Jakarta'), '2026-12-15 01:00 WIB');
    assert.equal(formatOccurredAt('2026-12-14T18:00:00Z', 'UTC'), '2026-12-14 18:00 UTC');
});

test('format waktu dengan zona tidak valid tetap WIB pada panggilan cache kedua', () => {
    // Panggilan pertama menyimpan formatter cadangan WIB pada kunci yang
    // tidak valid; panggilan kedua harus membaca zona efektif yang sama
    // dari cache, bukan kunci mentah, agar label tidak berubah.
    assert.equal(formatOccurredAt('2026-12-14T18:00:00Z', 'Zona/Tidak-Valid'), '2026-12-15 01:00 WIB');
    assert.equal(formatOccurredAt('2026-12-14T18:00:00Z', 'Zona/Tidak-Valid'), '2026-12-15 01:00 WIB');
    assert.equal(DEFAULT_ACTIVITY_TIME_ZONE, 'Asia/Jakarta');
});

test('jumlah filter lanjutan hanya menghitung pengguna modul dan hasil', () => {
    assert.equal(countActiveAdvancedFilters(BASE), 0);
    assert.equal(countActiveAdvancedFilters({ ...BASE, user_id: '3' }), 1);
    assert.equal(countActiveAdvancedFilters({ ...BASE, user_id: '3', outcome: 'denied' }), 2);
    assert.equal(countActiveAdvancedFilters({ ...BASE, user_id: 'deleted', module: 'auth', outcome: 'success' }), 3);
    assert.equal(countActiveAdvancedFilters({ ...BASE, period: 'custom', search: 'login' }), 0);
});

test('format nilai before/after mempertahankan penanda Disembunyikan dari backend', () => {
    assert.equal(formatActivityValue('Disembunyikan'), 'Disembunyikan');
    assert.equal(formatActivityValue(null), '-');
});

test('rentang kustom yang belum lengkap tidak dianggap siap kirim', () => {
    // Backend mewajibkan kedua tanggal untuk periode custom; draf lokal
    // yang belum lengkap tidak boleh berubah menjadi visit.
    assert.equal(isCompleteCustomRange({ ...BASE, period: 'custom' }), false);
    assert.equal(isCompleteCustomRange({ ...BASE, period: 'custom', date_from: '2026-12-01' }), false);
    assert.equal(isCompleteCustomRange({ ...BASE, period: 'custom', date_to: '2026-12-14' }), false);
    assert.equal(isCompleteCustomRange({ ...BASE, period: 'custom', date_from: '01/12/2026', date_to: '2026-12-14' }), false);
});

test('rentang kustom lengkap dan terurut adalah satu-satunya keadaan siap kirim', () => {
    assert.equal(isCompleteCustomRange({ ...BASE, period: 'custom', date_from: '2026-12-01', date_to: '2026-12-14' }), true);
    assert.equal(isCompleteCustomRange({ ...BASE, period: 'custom', date_from: '2026-12-14', date_to: '2026-12-01' }), false);
    assert.equal(isCompleteCustomRange({ ...BASE }), true);
    assert.equal(isCompleteCustomRange({ ...BASE, date_from: '2026-12-14', date_to: '2026-12-14' }), true);
});

test('rendered page keeps an incomplete custom range as a local draft', async (t) => {
    const { root, routerCalls, chooseSelect, setInput, inputWithLabel } = mountActivityLogsPage(t);

    await chooseSelect('Periode', 'custom');
    await flush();

    assert.equal(routerCalls.get.length, 0, 'memilih Kustom saja tidak boleh mengirim visit');
    assert.ok(root.textContent.includes('Lengkapi kedua tanggal'), 'pesan rentang belum lengkap harus tampil');

    await setInput(inputWithLabel('Dari tanggal'), '2026-12-01');
    await flush();

    assert.equal(routerCalls.get.length, 0, 'tanggal pertama saja tidak boleh mengirim visit');

    root.querySelector('.goto-next-page').click();
    await nextTick();
    assert.equal(routerCalls.get.length, 0, 'pagination tabel tidak boleh mengirim visit selama draf kustom belum lengkap');

    const paginationButton = root.querySelector('.goto-page-two');
    assert.ok(paginationButton, 'stub PrimePagination harus dirender oleh halaman');
    assert.equal(paginationButton.disabled, true, 'PrimePagination harus nonaktif selama draf kustom belum lengkap');
    paginationButton.click();
    await nextTick();
    assert.equal(routerCalls.get.length, 0, 'PrimePagination tidak boleh mengirim visit selama draf kustom belum lengkap');

    await setInput(inputWithLabel('Sampai tanggal'), '2026-12-14');
    await flush();

    assert.equal(routerCalls.get.length, 1, 'rentang lengkap harus mengirim tepat satu visit');
    assert.equal(routerCalls.get[0][0], '/settings/activity-logs');
    assert.deepEqual(routerCalls.get[0][1], {
        period: 'custom',
        date_from: '2026-12-01',
        date_to: '2026-12-14',
    });
});

test('parser detail menerima objek langsung yang sesuai kontrak', () => {
    const parsed = parseActivityDetail(validDetail());
    assert.equal(parsed?.id, 42);
    assert.equal(parsed?.outcome, 'success');
    assert.equal(parsed?.actor.identity_kind, 'current_account');
    assert.equal(parsed?.actor.role_label, 'Admin');
    assert.equal(parsed?.affected?.name, 'Operator Riwayat');
    assert.equal(parsed?.affected?.role_label, 'Operator');
    assert.equal(parsed?.affected?.identity_kind, 'current_account');
    assert.deepEqual(parsed?.changes, [{ field: 'status', label: 'Status', before: null, after: true }]);
    assert.equal(parseActivityDetail(validDetail({
        actor: { type: 'user', name: 'Pengguna #1', role_label: 42, identity_kind: 'current_account' },
    })), null);
    assert.equal(parseActivityDetail(validDetail({
        affected: { type: 'user', id: 2, name: 'Operator Riwayat', role_label: false, identity_kind: 'current_account' },
    })), null);
});

test('parser detail menolak wrapper, tipe aktor asing, dan perubahan non-skalar', () => {
    assert.equal(parseActivityDetail({ data: validDetail() }), null);
    assert.equal(parseActivityDetail(null), null);
    assert.equal(parseActivityDetail('teks'), null);
    assert.equal(parseActivityDetail(validDetail({ actor: { type: 'robot', name: 'X', identity_kind: 'current_account' } })), null);
    assert.equal(
        parseActivityDetail(validDetail({ changes: [{ field: 'x', label: 'X', before: { nested: 1 }, after: null }] })),
        null,
    );
    assert.equal(parseActivityDetail(validDetail({ changes: undefined })), null);
});

test('parser detail menurunkan outcome di luar kontrak menjadi unknown tanpa menolak detail lain', () => {
    assert.equal(parseActivityDetail(validDetail({ outcome: 'mungkin' }))?.outcome, 'unknown');
    assert.equal(parseActivityDetail(validDetail({ outcome: undefined }))?.outcome, 'unknown');
    assert.equal(parseActivityDetail(validDetail({ description: undefined }))?.description, null);
});

test('parser detail menolak shape identitas lama tanpa identity_kind atau affected wajib', () => {
    assert.equal(parseActivityDetail(validDetail({
        actor: { type: 'user', name: 'Pengguna #1' },
    })), null);
    assert.equal(parseActivityDetail(validDetail({
        actor: { type: 'user', name: 'Pengguna #1', role_label: null, identity_kind: 'historis' },
    })), null);
    const withoutAffected = validDetail();
    delete withoutAffected.affected;
    assert.equal(parseActivityDetail(withoutAffected), null);
    assert.equal(parseActivityDetail(validDetail({
        affected: { type: 'user', id: 0, name: 'Pengguna #0', role_label: null, identity_kind: 'current_account' },
    })), null);
    assert.equal(parseActivityDetail(validDetail({
        affected: { type: 'guest', id: 2, name: 'Tamu', role_label: null, identity_kind: 'guest' },
    })), null);
    assert.equal(parseActivityDetail(validDetail({
        affected: { type: 'user', id: 2, name: 'Pengguna #2', role_label: null, identity_kind: 'unauthenticated' },
    })), null);
    assert.equal(parseActivityDetail(validDetail({ affected: null }))?.affected, null);
});

test('format nilai bisnis membedakan status akun, kelola AI, dan role tanpa label teknis', () => {
    assert.equal(formatActivityValue(true, 'is_active'), 'Aktif');
    assert.equal(formatActivityValue(false, 'is_active'), 'Nonaktif');
    assert.equal(formatActivityValue(1, 'is_active'), 'Aktif');
    assert.equal(formatActivityValue(0, 'is_active'), 'Nonaktif');
    assert.equal(formatActivityValue('1', 'is_active'), 'Aktif');
    assert.equal(formatActivityValue('0', 'is_active'), 'Nonaktif');
    assert.equal(formatActivityValue(true, 'manage_ai'), 'Diizinkan');
    assert.equal(formatActivityValue(false, 'manage_ai'), 'Tidak diizinkan');
    assert.equal(formatActivityValue('admin', 'role'), 'Admin');
    assert.equal(formatActivityValue('operator', 'role'), 'Operator');
    // Nilai string asing untuk field bisnis khusus tidak pernah diecho
    // apa adanya; kontrak backend yang rusak tetap fail-closed.
    assert.equal(formatActivityValue('teks-mentah', 'is_active'), 'Disembunyikan');
    assert.equal(formatActivityValue('teks-mentah', 'manage_ai'), 'Disembunyikan');
    assert.equal(formatActivityValue('superadmin', 'role'), 'Disembunyikan');
    assert.equal(formatActivityValue(true), 'Ya');
    assert.equal(actorTypeLabel('guest'), 'Pengguna belum terautentikasi');
    assert.equal(actorIdentityLabel('current_account'), 'Akun saat ini');
    assert.equal(actorIdentityLabel('current_account', 'Admin'), 'Admin · Akun saat ini');
    assert.equal(actorIdentityLabel('unauthenticated'), 'Belum terautentikasi');
    assert.equal(affectedIdentityLabel('current_account', 'Operator'), 'Operator · Akun saat ini');
    assert.equal(affectedIdentityLabel('deleted_account'), 'Akun terhapus');
});

test('rendered detail dialog memisahkan pelaku dan pengguna terdampak tanpa nama field teknis', async (t) => {
    const detail = validDetail({
        action: { code: 'deactivate', label: 'Menonaktifkan Akun' },
        changes: [
            { field: 'is_active', label: 'Status akun', before: true, after: false },
            { field: 'role', label: 'Role', before: 'operator', after: 'admin' },
        ],
    });
    const { root, buttonWithLabel } = mountActivityLogsPage(t, {
        fetchImpl: async () => ({ ok: true, status: 200, json: async () => detail }),
    });

    buttonWithLabel('Detail')?.click();
    await nextTick();
    await flush();
    await nextTick();

    assert.ok(root.textContent.includes('Dilakukan oleh'));
    assert.ok(root.textContent.includes('Pengguna terdampak'));
    assert.ok(root.textContent.includes('Admin Riwayat'));
    assert.ok(root.textContent.includes('Operator Riwayat'));
    assert.ok(root.textContent.includes('Admin · Akun saat ini'));
    assert.ok(root.textContent.includes('Operator · Akun saat ini'));
    assert.ok(root.textContent.includes('Status akun'));
    assert.ok(root.textContent.includes('Aktif'));
    assert.ok(root.textContent.includes('Nonaktif'));
    assert.ok(root.textContent.includes('Operator'));
    assert.ok(root.textContent.includes('Admin'));
    assert.ok(!root.textContent.includes('is_active'));
    assert.ok(!root.textContent.includes('>name<'));
});

test('rendered page menampilkan label login gagal anonim tanpa label Tamu', async (t) => {
    const anonymousProps = pageProps({
        activities: {
            data: [activitySummary({
                actor: { type: 'guest', name: 'Pengguna belum terautentikasi', identity_kind: 'unauthenticated' },
                affected: null,
                action: { code: 'login_failed', label: 'Masuk Gagal' },
            })],
            current_page: 1,
            last_page: 1,
            per_page: 25,
            total: 1,
            from: 1,
            to: 1,
        },
    });
    const { root } = mountActivityLogsPage(t, { props: anonymousProps });

    // Opsi filter 'Tamu' adalah kontrol halaman yang sah, jadi larangan
    // label Tamu hanya berlaku pada sel aktor anonim yang dirender; sel
    // itu berisi nama aktor dan label identitasnya tanpa baris tabel.
    const anonymousActor = [...root.querySelectorAll('span')]
        .find((element) => element.textContent === 'Pengguna belum terautentikasi');
    assert.ok(anonymousActor, 'baris aktor anonim harus dirender');
    const anonymousCell = anonymousActor.parentElement;
    assert.ok(anonymousCell, 'sel aktor anonim harus dirender');
    assert.ok(anonymousCell.textContent.includes('Belum terautentikasi'));
    assert.ok(!anonymousCell.textContent.includes('Tamu'));
});

test('rendered page shows persistent search placeholder and WIB time from backend prop', async (t) => {
    const { root, inputWithLabel } = mountActivityLogsPage(t, {
        props: pageProps({ activityTimeZone: 'Asia/Jakarta' }),
    });

    const searchInput = inputWithLabel('Pencarian');
    assert.ok(searchInput, 'input pencarian harus dirender');
    assert.equal(searchInput.getAttribute('placeholder'), 'Cari aktivitas atau modul...');
    const searchField = searchInput.closest('.text-field');
    assert.equal(searchField?.getAttribute('data-persistent-placeholder'), 'true');

    assert.ok(root.textContent.includes('2026-12-14 09:30 WIB'), 'waktu tabel harus memakai WIB dari prop backend');
    assert.ok(!root.textContent.includes('02:30'), 'waktu UTC tidak boleh tampil mentah di halaman');
});

test('rendered page collapses advanced filters on mobile with active count', async (t) => {
    const initialProps = pageProps({
        filters: { ...DEFAULT_ACTIVITY_FILTERS, user_id: '3', outcome: 'failed' },
    });
    const { root } = mountActivityLogsPage(t, { props: initialProps });

    const toggle = [...root.querySelectorAll('button')].find(
        (element) => element.textContent.includes('Filter lanjutan'),
    );
    assert.ok(toggle, 'tombol filter lanjutan harus dirender dengan teks terlihat Filter lanjutan');
    assert.equal(toggle.getAttribute('aria-label'), null, 'nama aksesibel tidak boleh ditimpa aria-label dinamis');
    assert.equal(toggle.getAttribute('aria-expanded'), 'false');
    assert.equal(toggle.getAttribute('aria-controls'), 'activity-advanced-filters');
    assert.ok(toggle.textContent.includes('2 aktif'), 'jumlah filter lanjutan aktif harus tampil pada tombol');

    const region = root.querySelector('#activity-advanced-filters');
    assert.ok(region, 'region filter lanjutan harus dirender');
    assert.ok(region.className.includes('hidden'), 'region harus tersembunyi sebelum dibuka');
    assert.ok(region.className.includes('md:grid-cols-2'), 'region tablet harus dua kolom');
    assert.ok(region.className.includes('xl:grid-cols-3'), 'region desktop harus tiga kolom');
    assert.ok(region.querySelector('select[aria-label="Pengguna"]'), 'select pengguna tetap satu instance di dalam region');
    assert.ok(region.querySelector('select[aria-label="Modul"]'), 'select modul tetap satu instance di dalam region');
    assert.ok(region.querySelector('select[aria-label="Hasil"]'), 'select hasil tetap satu instance di dalam region');

    toggle.click();
    await nextTick();
    assert.equal(toggle.getAttribute('aria-expanded'), 'true');
    assert.ok(!region.className.includes('hidden'), 'region harus terlihat setelah tombol ditekan');
});

test('rendered page uses the required backend timezone prop explicitly', async (t) => {
    const { root } = mountActivityLogsPage(t, {
        props: pageProps({ activityTimeZone: 'UTC' }),
    });

    // Prop wajib dari backend menentukan zona tampilan; contoh UTC membuktikan
    // halaman tidak diam-diam memakai WIB ketika backend memilih zona lain.
    assert.ok(root.textContent.includes('2026-12-14 02:30 UTC'), 'halaman harus memakai zona wajib dari backend');
    assert.ok(!root.textContent.includes('2026-12-14 09:30 WIB'), 'halaman tidak boleh mengabaikan prop backend');
});

test('rendered detail dialog shows WIB time and verbatim Disembunyikan changes', async (t) => {
    const hiddenDetail = validDetail({
        occurred_at: '2026-12-14T18:00:00Z',
        changes: [
            { field: 'name', label: 'Nama', before: 'Disembunyikan', after: 'Disembunyikan' },
            { field: 'status', label: 'Status', before: null, after: true },
        ],
    });
    const { root, fetchCalls, buttonWithLabel } = mountActivityLogsPage(t, {
        fetchImpl: async () => ({ ok: true, status: 200, json: async () => hiddenDetail }),
    });

    buttonWithLabel('Detail')?.click();
    await nextTick();
    await flush();
    await nextTick();

    assert.equal(fetchCalls.length, 1);
    assert.ok(root.textContent.includes('2026-12-15 01:00 WIB'), 'waktu dialog harus memakai WIB dari instant UTC');
    assert.ok(root.textContent.includes('Disembunyikan'), 'penanda backend harus tampil apa adanya');
    assert.ok(root.textContent.includes('Sebelum'), 'label Sebelum harus tampil');
    assert.ok(root.textContent.includes('Sesudah'), 'label Sesudah harus tampil');
    assert.ok(buttonWithLabel('Tutup detail aktivitas'), 'tombol close kanan atas harus dirender');
});
