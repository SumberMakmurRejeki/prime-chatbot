import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { JSDOM } from 'jsdom';
import ts from 'typescript';
import { compileScript, parse } from 'vue/compiler-sfc';

// Harness mount mengikuti pola existing candidate-apply-request: SFC asli
// dikompilasi, hanya boundary Inertia/Vuetify yang distub, lalu DOM rendered
// yang berinteraksi. Ini membuktikan rendering tanpa source.includes().
const { window: domWindow } = new JSDOM('<!doctype html><html><body></body></html>', {
    pretendToBeVisual: true,
    url: 'https://prime-google.test/pm/review/99/edit',
});
Object.assign(globalThis, {
    window: domWindow,
    document: domWindow.document,
    Element: domWindow.Element,
    SVGElement: domWindow.SVGElement,
    HTMLElement: domWindow.HTMLElement,
    MouseEvent: domWindow.MouseEvent,
    Event: domWindow.Event,
    requestAnimationFrame: domWindow.requestAnimationFrame?.bind(domWindow) ?? ((callback) => setTimeout(callback, 0)),
});
const vue = await import('vue');
const { createApp, h, nextTick, reactive, watch } = vue;
const reviewContract = await import('../../resources/js/pages/PM/Review/review-contract.ts');
import {
    buildEditPayload,
    createEditBaseline,
    createEditDraft,
    partNoteId,
    partNoteLocked as reviewPartNoteLocked,
} from '../../resources/js/pages/PM/Review/review-contract.ts';

const executorSource = await readFile(new URL('../../resources/js/pages/PM/Executor/executor-form.ts', import.meta.url), 'utf8');
const executorCompiled = ts.transpileModule(executorSource, {
    compilerOptions: { module: ts.ModuleKind.ESNext, target: ts.ScriptTarget.ES2022 },
}).outputText;
const {
    buildExecutorPayload,
    canEditStandardNote,
    createExecutorForm,
    partNoteLocked: executorPartNoteLocked,
} = await import(`data:text/javascript;base64,${Buffer.from(executorCompiled).toString('base64')}`);

const action = (id) => ({ action_id: id, label: `Aksi ${id}`, semantic_code: 'ok' });

const executorNumeric = (id, overrides = {}) => ({
    id,
    name: `Standard numeric ${id}`,
    inputType: 'number',
    selectionMode: 'single',
    required: true,
    actionOptions: [],
    selectedActions: [],
    actionValue: null,
    numberValue: '0',
    targetValue: null,
    minValue: null,
    maxValue: null,
    unit: 'bar',
    warningMessage: null,
    isWarning: false,
    standardNote: 'Catatan standard lama',
    standardNoteSupported: true,
    description: null,
    contextual: null,
    media: [],
    ...overrides,
});

const executorContextual = (id, overrides = {}) => ({
    id,
    name: `Standard contextual ${id}`,
    inputType: 'action',
    selectionMode: 'contextual',
    required: true,
    actionOptions: [],
    selectedActions: [],
    actionValue: null,
    numberValue: null,
    targetValue: null,
    minValue: null,
    maxValue: null,
    unit: null,
    warningMessage: null,
    isWarning: false,
    standardNote: 'Catatan contextual lama',
    standardNoteSupported: true,
    description: null,
    contextual: {
        version: 'v2',
        selection_mode: 'contextual',
        condition_actions: [action(10)],
        maintenance_actions: [action(20)],
        result: {
            condition_action_id: null,
            condition_semantic_code: null,
            maintenance_state: null,
            maintenance_action_ids: [],
        },
    },
    media: [],
    ...overrides,
});

const executorPart = (key, executionPartId, standards, overrides = {}) => ({
    id: 900,
    key,
    executionPartId,
    name: `Part ${key}`,
    description: null,
    note: 'Catatan awal',
    standards,
    historicalMedia: [],
    ...overrides,
});

const reviewNumeric = (id, actual = '2', overrides = {}) => ({
    id,
    name: `Standard numeric ${id}`,
    description: null,
    definitionVersion: 'v2',
    inputType: 'range',
    selectionMode: null,
    required: false,
    result: { kind: 'numeric', actual, target: null, min: '0', max: '5', unit: 'bar' },
    standardNote: 'Catatan standard lama',
    warning: { active: false, message: null },
    media: [],
    ...overrides,
});

const reviewContextual = (id, overrides = {}) => ({
    id,
    name: `Standard contextual ${id}`,
    description: null,
    definitionVersion: 'v2',
    inputType: 'action',
    selectionMode: 'contextual',
    required: false,
    result: {
        kind: 'contextual',
        version: 'v1',
        selection_mode: 'contextual',
        condition_actions: [{ action_id: 1, label: 'In & Out', semantic_code: 'ok' }],
        maintenance_actions: [{ action_id: 2, label: 'Lubrikasi', semantic_code: null }],
        result: {
            condition_action_id: 1,
            condition_semantic_code: 'ok',
            maintenance_state: null,
            maintenance_action_ids: [],
        },
    },
    standardNote: 'Catatan contextual lama',
    warning: { active: false, message: null },
    media: [],
    ...overrides,
});

const reviewPart = (key, partId, executionPartId, partNote, standards) => ({
    key,
    partId,
    executionPartId,
    name: `Part ${key}`,
    description: null,
    partNote,
    standards,
});

test('Executor part_v1: editor Standard mati, kunci Part mengikuti Execution Part ID', () => {
    const numeric = executorNumeric(1);
    const contextual = executorContextual(2);
    const mixedPart = executorPart('501', 501, [numeric, contextual]);
    const numericPart = executorPart('502', 502, [numeric]);
    const missingIdentityPart = executorPart('preview-1', null, [executorNumeric(3)]);

    assert.equal(canEditStandardNote(numeric, 'previous'), true);
    assert.equal(canEditStandardNote(numeric, 'part_v1'), false);
    assert.equal(canEditStandardNote(contextual, 'part_v1'), false);
    assert.equal(executorPartNoteLocked(mixedPart, 'part_v1'), false);
    assert.equal(executorPartNoteLocked(numericPart, 'part_v1'), false);
    assert.equal(executorPartNoteLocked(missingIdentityPart, 'part_v1'), true);

    const form = createExecutorForm([mixedPart, missingIdentityPart], 'part_v1');
    assert.deepEqual(form.standardNotes, {});
    assert.equal(form.partNotes['501'], 'Catatan awal');
    assert.equal(Object.hasOwn(form.partNotes, 'preview-1'), false);
});

test('Executor part_v1: payload sparse, dua Part tidak tertukar, numerik 0 bertahan', () => {
    const numericPart = executorPart('501', 501, [executorNumeric(1)]);
    const contextualPart = executorPart('502', 502, [executorContextual(2)]);
    const parts = [numericPart, contextualPart];
    const form = createExecutorForm(parts, 'part_v1');

    const untouched = buildExecutorPayload(parts, form, 9, 3, 'part_v1');
    assert.deepEqual(untouched.standard_notes, {});
    assert.deepEqual(untouched.part_notes, {});
    assert.equal(untouched.execution_number['1'], '0');

    form.partNotes['502'] = 'Catatan Part kedua';
    form.partNotes['501'] = '';
    form.standardNotes['1'] = 'Catatan yang harus diabaikan';
    form.standardNotes['2'] = 'Catatan yang harus diabaikan';

    const payload = buildExecutorPayload(parts, form, 9, 3, 'part_v1');
    assert.deepEqual(payload.part_notes, { 501: '', 502: 'Catatan Part kedua' });
    assert.deepEqual(payload.standard_notes, {});
    assert.equal(payload.execution_number['1'], '0');
});

test('Executor previous: Part contextual tetap read-only, Part numeric tetap dapat diubah', () => {
    const contextualPart = executorPart('501', 501, [executorContextual(1)]);
    const numericPart = executorPart('502', 502, [executorNumeric(2)]);
    const parts = [contextualPart, numericPart];
    const form = createExecutorForm(parts);

    assert.equal(executorPartNoteLocked(contextualPart), true);
    assert.equal(executorPartNoteLocked(numericPart), false);
    assert.equal(Object.hasOwn(form.partNotes, '501'), false);
    assert.equal(form.partNotes['502'], 'Catatan awal');
    assert.equal(form.standardNotes['1'], 'Catatan contextual lama');

    form.partNotes['501'] = 'Tidak boleh terkirim';
    form.partNotes['502'] = 'Catatan numeric baru';
    const payload = buildExecutorPayload(parts, form, 9, 3);
    assert.deepEqual(payload.part_notes, { 502: 'Catatan numeric baru' });
    assert.equal(payload.standard_notes['1'], 'Catatan contextual lama');
});

test('Review: identity dan kunci catatan mengikuti kontrak', () => {
    const validPartV1 = reviewPart('501', 11, 501, 'Awal', [reviewContextual(1)]);
    const missingIdentityPart = reviewPart('preview', 11, null, 'Awal', [reviewNumeric(2)]);
    const previousContextualPart = reviewPart('501', 11, 501, 'Awal', [reviewContextual(3)]);

    assert.equal(partNoteId(validPartV1, 'part_v1'), 501);
    assert.equal(partNoteId(missingIdentityPart, 'part_v1'), null);
    assert.equal(partNoteId(validPartV1, 'previous'), 11);
    assert.equal(reviewPartNoteLocked(validPartV1, 'part_v1'), false);
    assert.equal(reviewPartNoteLocked(missingIdentityPart, 'part_v1'), true);
    assert.equal(reviewPartNoteLocked(previousContextualPart, 'previous'), true);
    assert.equal(reviewPartNoteLocked(previousContextualPart), true);
});

test('Review part_v1: draft memakai Execution Part ID dan payload hanya sparse yang berubah', () => {
    const contextualPart = reviewPart('501', 11, 501, 'Catatan contextual', [reviewContextual(1)]);
    const numericPart = reviewPart('502', 12, 502, 'Catatan numeric', [reviewNumeric(2, '2')]);
    const baseline = createEditBaseline([contextualPart, numericPart], '2026-12-02T16:01', null, 'part_v1');
    const draft = createEditDraft(baseline);

    assert.deepEqual(draft.partNotes, { 501: 'Catatan contextual', 502: 'Catatan numeric' });
    assert.deepEqual(draft.standardNotes, {});

    const untouched = buildEditPayload(draft, baseline, 4, 'Koreksi');
    assert.equal(Object.hasOwn(untouched, 'part_notes'), false);
    assert.equal(Object.hasOwn(untouched, 'standard_notes'), false);

    draft.partNotes[502] = '';
    draft.numbers[2] = '0';
    draft.standardNotes[1] = 'Catatan Standard yang harus diabaikan';

    const payload = buildEditPayload(draft, baseline, 4, 'Koreksi');
    assert.deepEqual(payload.part_notes, { 502: '' });
    assert.equal(Object.hasOwn(payload, 'standard_notes'), false);
    assert.deepEqual(payload.items, { 2: { number_value: '0' } });
});

test('Review previous: Part contextual terkunci, catatan Standard historis tetap tersedia', () => {
    const contextualPart = reviewPart('501', 11, 501, 'Catatan lama', [reviewContextual(1)]);
    const numericPart = reviewPart('502', 12, 502, 'Catatan numeric', [reviewNumeric(2, '2')]);
    const baseline = createEditBaseline([contextualPart, numericPart], '2026-12-02T16:01', null, 'previous');
    const draft = createEditDraft(baseline);

    assert.deepEqual(draft.partNotes, { 12: 'Catatan numeric' });
    assert.equal(draft.standardNotes[1], 'Catatan contextual lama');

    draft.partNotes[11] = 'Tidak boleh terkirim';
    draft.partNotes[12] = '';
    draft.standardNotes[1] = 'Catatan Standard terkoreksi';

    const payload = buildEditPayload(draft, baseline, 5, 'Koreksi');
    assert.deepEqual(payload.part_notes, { 12: '' });
    assert.deepEqual(payload.standard_notes, { 1: 'Catatan Standard terkoreksi' });
});

test('Show Operator: unggah Part part_v1 memakai identity beku dan memvalidasi respons', async () => {
    const source = await readFile(new URL('../../resources/js/pages/PM/Executor/Show.vue', import.meta.url), 'utf8');

    assert.ok(source.includes("body.append('execution_part_id', String(part.executionPartId))"));
    assert.ok(source.includes('payload.executionPartId !== part.executionPartId'));
    assert.ok(source.includes('Respons dokumentasi tidak sesuai. Muat ulang halaman.'));
    assert.ok(source.includes("body.append('part_id', String(part.id))"), 'jalur previous tetap memakai part_id historis');
});

test('Discriminator kontrak memakai key backend masing-masing layar', async () => {
    const executorShow = await readFile(new URL('../../resources/js/pages/PM/Executor/Show.vue', import.meta.url), 'utf8');
    const reviewEdit = await readFile(new URL('../../resources/js/pages/PM/Review/Edit.vue', import.meta.url), 'utf8');
    const reviewShow = await readFile(new URL('../../resources/js/pages/PM/Review/Show.vue', import.meta.url), 'utf8');

    assert.ok(executorShow.includes('props.identity.execution?.notes_contract'), 'Executor memakai notes_contract snake_case dari identity.execution');
    assert.ok(reviewEdit.includes('execution.notesContract'), 'Review Edit memakai notesContract camelCase dari projection');
    assert.ok(reviewShow.includes('execution.value.notesContract'), 'Review Detail memakai notesContract camelCase dari projection');
    assert.equal(executorShow.includes('execution.value.notesContract'), false);
});

test('Executor part_v1: key Part adalah Execution Part ID yang sama dengan payload', () => {
    const parts = [executorPart('501', 501, [executorNumeric(1)]), executorPart('502', 502, [executorContextual(2)])];
    const form = createExecutorForm(parts, 'part_v1');

    for (const part of parts) {
        assert.equal(part.key, String(part.executionPartId));
    }

    form.partNotes['502'] = 'Catatan kedua berubah';
    const payload = buildExecutorPayload(parts, form, 9, 3, 'part_v1');
    assert.deepEqual(payload.part_notes, { 502: 'Catatan kedua berubah' });
});

// --- Harness mount Review Edit asli -------------------------------------
// SFC Edit dan komponen media existing dikompilasi apa adanya. Hanya
// boundary Inertia, layout, dan primitif Vuetify yang distub supaya test
// membuktikan integrasi rendered tanpa bergantung pada source.includes().
function renderPassSlot(tag = 'div') {
    return {
        setup(_props, { slots, attrs }) {
            return () => h(tag, { ...attrs }, slots.default?.());
        },
    };
}

function loadSfcComponent(filename, stubs = {}) {
    const { descriptor } = parse(readFileSync(filename, 'utf8'), { filename });
    const { content } = compileScript(descriptor, { id: filename, inlineTemplate: true });
    const { outputText } = ts.transpileModule(content, {
        compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
    });
    const requireFromFile = createRequire(filename);
    const module = { exports: {} };
    const localRequire = (specifier) => {
        if (Object.hasOwn(stubs, specifier)) {
            return stubs[specifier];
        }
        if (specifier.includes('review-contract')) {
            return reviewContract;
        }
        if (specifier.endsWith('.vue')) {
            const target = fileURLToPath(new URL(specifier, `file:///${filename.replaceAll('\\', '/')}`));

            return { default: loadSfcComponent(target, stubs) };
        }

        return requireFromFile(specifier);
    };

    new Function('require', 'module', 'exports', outputText)(localRequire, module, module.exports);

    return module.exports.default;
}

function mountReviewEdit(t, pageProps) {
    const captured = { form: null, visits: [] };
    const inertia = {
        Head: { setup: () => () => null },
        Link: {
            props: ['href'],
            setup: (props, { slots, attrs }) => () => h('a', { href: props.href, class: attrs.class }, slots.default?.()),
        },
        router: {
            on: () => () => {},
            visit: (...args) => captured.visits.push(args),
        },
        usePage: () => ({ props: pageProps, errors: {} }),
        useForm: (initial) => {
            const form = reactive({
                ...initial,
                errors: {},
                processing: false,
                transform(fn) {
                    form._transform = fn;

                    return form;
                },
                put(url, options) {
                    captured.visits.push(['put', url, options]);
                },
            });
            captured.form = form;

            return form;
        },
    };
    const stubs = {
        '@inertiajs/vue3': inertia,
        '../../../layouts/AppShell.vue': { default: renderPassSlot('div') },
        '../../../components/PageHeader.vue': {
            default: {
                props: ['title', 'description'],
                setup: (props) => () => h('div', [h('h1', props.title ?? '')]),
            },
        },
    };
    const filename = fileURLToPath(new URL('../../resources/js/pages/PM/Review/Edit.vue', import.meta.url));
    const component = loadSfcComponent(filename, stubs);
    const root = document.createElement('div');
    document.body.append(root);
    const app = createApp(component);

    app.component('VForm', {
        setup: (_props, { slots, attrs }) => () => h('form', { ...attrs }, slots.default?.()),
    });
    app.component('VExpansionPanels', {
        props: ['modelValue'],
        setup: (_props, { slots }) => () => h('div', slots.default?.()),
    });
    app.component('VExpansionPanel', {
        setup: (_props, { slots }) => () => h('section', [slots.title?.(), slots.text?.()]),
    });
    app.component('VBtn', {
        props: ['type', 'disabled'],
        setup: (props, { slots, attrs }) => () => h('button', {
            type: props.type ?? 'button',
            disabled: props.disabled,
            class: attrs.class,
            onClick: attrs.onClick,
        }, slots.default?.()),
    });
    app.component('VTextField', {
        props: ['modelValue', 'label', 'type'],
        emits: ['update:modelValue'],
        setup: (props, { emit, attrs }) => () => h('input', {
            ...attrs,
            type: props.type ?? 'text',
            value: props.modelValue ?? '',
            onInput: (event) => emit('update:modelValue', event.target.value),
        }),
    });
    app.component('VTextarea', {
        props: ['modelValue', 'label', 'rows'],
        emits: ['update:modelValue'],
        setup: (props, { emit, attrs }) => () => h('textarea', {
            ...attrs,
            value: props.modelValue ?? '',
            onInput: (event) => emit('update:modelValue', event.target.value),
        }),
    });
    app.component('VCheckbox', {
        props: ['modelValue', 'label', 'disabled'],
        emits: ['update:modelValue'],
        setup: (props, { emit }) => () => h('label', [
            h('input', {
                type: 'checkbox',
                checked: Boolean(props.modelValue),
                disabled: props.disabled,
                onChange: (event) => emit('update:modelValue', event.target.checked),
            }),
            props.label ?? '',
        ]),
    });
    app.component('VDialog', {
        props: ['modelValue'],
        emits: ['update:modelValue', 'after-leave'],
        setup: (props, { slots, emit }) => {
            watch(() => props.modelValue, (open, previous) => {
                if (previous === true && open === false) {
                    void nextTick(() => emit('after-leave'));
                }
            });

            return () => (props.modelValue
                ? h('div', { role: 'dialog', 'data-dialog-open': 'true' }, slots.default?.())
                : null);
        },
    });
    app.component('VImg', {
        props: ['src', 'alt'],
        setup: (props) => () => h('img', { src: props.src, alt: props.alt }),
    });
    app.component('VAlert', {
        props: ['text'],
        setup: (props, { slots, attrs }) => () => h('div', { ...attrs, role: 'alert' }, [props.text ?? '', ...(slots.default?.() ?? [])]),
    });
    for (const name of 'VCard VCardActions VCardText VCardTitle VChip VIcon VRadio VRadioGroup VSpacer'.split(' ')) {
        app.component(name, renderPassSlot(name === 'VIcon' ? 'span' : 'div'));
    }

    app.mount(root);
    t.after(() => {
        app.unmount();
        root.remove();
    });

    return { root, captured };
}

const editMedia = (id, fileName, fileType, mimeType, partNameSnapshot) => ({
    id,
    fileName,
    fileType,
    mimeType,
    fileSize: 4096,
    url: `https://prime-google.test/storage/${fileName}`,
    partNameSnapshot,
});

const editPart = (name, key, partId, executionPartId, standards, historicalMedia) => ({
    key,
    partId,
    executionPartId,
    name,
    description: null,
    partNote: `Catatan ${name} awal`,
    standards,
    historicalMedia,
});

function editProps(notesContract, parts) {
    return {
        auth: {},
        manageAi: false,
        notificationEndpoints: null,
        flash: { success: null, error: null },
        execution: {
            id: 99,
            revision: 4,
            definitionVersion: 'v2',
            status: 'waiting_review',
            identity: { machineCode: 'MC-01', machineName: 'Mesin Uji' },
            checksheet: { id: 1, code: 'CS-01', name: 'Checksheet Uji' },
            scheduledDate: '2026-12-02',
            operatorName: 'Operator Uji',
            submittedAt: '2026-12-02T09:01:00+07:00',
            approvedAt: null,
            approvedByName: null,
            reviewNote: null,
            notesContract,
        },
        parts,
        submittedAtInput: '2026-12-02T16:01',
        updateUrl: '/pm/review/99/update',
        showUrl: '/pm/review/99',
    };
}

async function setNativeValue(element, value) {
    element.value = value;
    element.dispatchEvent(new domWindow.Event('input', { bubbles: true }));
    await nextTick();
}

test('Review Edit part_v1: dokumentasi Part tampil sekali dan dialog tidak mengubah draft', async (t) => {
    const bearing = editPart('Bearing', '501', 11, 501, [
        reviewNumeric(101, '2'),
        reviewNumeric(102, '3'),
    ], [
        editMedia(1, 'bearing-one.jpg', 'photo', 'image/jpeg', 'Bearing'),
        editMedia(2, 'bearing-two.jpg', 'photo', 'image/jpeg', 'Bearing'),
    ]);
    const motor = editPart('Motor', '502', 12, 502, [
        reviewNumeric(201, '1'),
        reviewNumeric(202, '1'),
    ], [
        editMedia(3, 'motor.webm', 'video', 'video/webm', 'Motor'),
    ]);
    const gearbox = editPart('Gearbox', '503', 13, 503, [
        reviewNumeric(301, '1'),
    ], []);
    const { root, captured } = mountReviewEdit(t, editProps('part_v1', [bearing, motor, gearbox]));
    await nextTick();

    // Bearing dua foto dan Motor satu video, masing-masing tepat sekali
    // meskipun Bearing/Motor memiliki dua Standard (tidak diduplikasi).
    const headings = [...root.querySelectorAll('h4')]
        .filter((heading) => heading.textContent.trim() === 'Dokumentasi bagian');
    assert.equal(headings.length, 2, 'Gearbox tanpa media tidak boleh memiliki area dokumentasi kosong');
    const mediaButtons = [...root.querySelectorAll('button[aria-label^="Buka "]')];
    assert.deepEqual(
        mediaButtons.map((button) => button.getAttribute('aria-label')),
        ['Buka foto bearing-one.jpg', 'Buka foto bearing-two.jpg', 'Buka video motor.webm'],
    );
    assert.equal(mediaButtons.every((button) => button.getAttribute('type') === 'button'), true);
    assert.match(mediaButtons[2].textContent, /Video/);

    // Ubah draft seperti Admin sebelum membuka dokumentasi.
    await setNativeValue(root.querySelector('#pm-review-part-501-note'), 'Catatan Bearing terkoreksi');
    await setNativeValue(root.querySelector('#pm-review-standard-101-field'), '3');
    await setNativeValue(root.querySelector('#pm-review-change-note'), 'Alasan koreksi');
    const formEl = root.querySelector('form');
    let submitCount = 0;
    formEl.addEventListener('submit', () => {
        submitCount += 1;
    });
    const snapshot = () => ({
        changeNote: captured.form.change_note,
        expectedRevision: captured.form.expected_revision,
        partNote: root.querySelector('#pm-review-part-501-note')?.value,
        numeric: root.querySelector('#pm-review-standard-101-field')?.value,
        reviewNote: root.querySelector('#pm-review-review-note')?.value,
        submittedAt: root.querySelector('#pm-review-submitted-at')?.value,
    });
    const before = snapshot();
    assert.deepEqual(before, {
        changeNote: 'Alasan koreksi',
        expectedRevision: 4,
        partNote: 'Catatan Bearing terkoreksi',
        numeric: '3',
        reviewNote: '',
        submittedAt: '2026-12-02T16:01',
    });

    // Buka foto Bearing melalui grid rendered; dialog existing harus
    // menampilkan foto yang dipilih tanpa menyentuh draft koreksi.
    mediaButtons[0].click();
    await nextTick();
    await nextTick();
    const dialog = root.querySelector('[data-dialog-open="true"]');
    assert.ok(dialog, 'dialog dokumentasi harus terbuka');
    assert.match(dialog.textContent, /bearing-one\.jpg/);
    assert.ok(dialog.querySelector('img[alt="Dokumentasi bearing-one.jpg"]'), 'foto yang dipilih harus tampil di dialog');
    assert.deepEqual(snapshot(), before);
    assert.equal(submitCount, 0);
    assert.deepEqual(captured.visits, []);

    // Tutup dialog: media dibersihkan dan fokus kembali ke tombol pemicu.
    const closeButton = [...dialog.querySelectorAll('button')].find((button) => button.textContent.trim() === 'Tutup');
    assert.ok(closeButton, 'tombol Tutup dialog harus tersedia');
    closeButton.click();
    await nextTick();
    await new Promise((resolve) => setTimeout(resolve, 0));
    await nextTick();
    assert.equal(root.querySelector('[data-dialog-open="true"]'), null);
    assert.equal(document.activeElement, mediaButtons[0], 'fokus harus kembali ke tombol media pemicu');
    assert.deepEqual(snapshot(), before);
    assert.equal(submitCount, 0);
    assert.deepEqual(captured.visits, []);
});

test('Review Edit previous: area dokumentasi Part baru tidak tampil', async (t) => {
    const bearing = editPart('Bearing', '501', 11, null, [
        reviewNumeric(101, '2'),
    ], [
        editMedia(1, 'bearing-one.jpg', 'photo', 'image/jpeg', 'Bearing'),
    ]);
    const { root } = mountReviewEdit(t, editProps('previous', [bearing]));
    await nextTick();

    assert.equal(root.querySelectorAll('button[aria-label^="Buka "]').length, 0);
    assert.equal([...root.querySelectorAll('h4')].some((heading) => heading.textContent.trim() === 'Dokumentasi bagian'), false);
});
