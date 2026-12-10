import assert from 'node:assert/strict';
import test from 'node:test';
import { readFile } from 'node:fs/promises';
import ts from 'typescript';

const source = await readFile(new URL('../../resources/js/pages/PM/Executor/executor-form.ts', import.meta.url), 'utf8');
const compiled = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.ESNext, target: ts.ScriptTarget.ES2022 },
}).outputText;
const { assessNumericWarning, buildExecutorPayload, createExecutorForm, executorProgress, isStandardComplete, isValidDecimal } = await import(`data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`);

const contextual = (id, conditionActions, maintenanceActions, result = {}) => ({
    id,
    name: `Standard ${id}`,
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
    standardNote: null,
    description: null,
    contextual: {
        version: 'v2', selection_mode: 'contextual', condition_actions: conditionActions, maintenance_actions: maintenanceActions,
        result: { condition_action_id: null, condition_semantic_code: null, maintenance_state: null, maintenance_action_ids: [], ...result },
    },
    media: [],
});
const action = (id) => ({ action_id: id, label: `Aksi ${id}`, semantic_code: 'ok' });
const part = (standards) => ({ id: 1, key: 'part-1', name: 'Part satu', description: null, note: null, standards, historicalMedia: [] });

test('kategori contextual yang tidak tersedia dihilangkan dari payload', () => {
    const conditionOnly = contextual(1, [action(10)], []);
    const maintenanceOnly = contextual(2, [], [action(20)]);
    const parts = [part([conditionOnly, maintenanceOnly])];
    const form = createExecutorForm(parts);
    form.contextual['1'].condition_action_id = 10;
    form.contextual['2'].maintenance = { state: 'performed', action_ids: [20] };

    const payload = buildExecutorPayload(parts, form, 3, 4);
    assert.deepEqual(payload.execution_contextual['1'], { condition_action_id: 10 });
    assert.deepEqual(payload.execution_contextual['2'], { maintenance: { state: 'performed', action_ids: [20] } });
});

test('Mixed memisahkan kondisi belum dipilih, Tanpa Tindakan, dan clear eksplisit', () => {
    const standard = contextual(1, [action(10)], [action(20)]);
    const parts = [part([standard])];
    const form = createExecutorForm(parts);

    const unanswered = buildExecutorPayload(parts, form, 3, 4);
    assert.deepEqual(unanswered.execution_contextual['1'], { condition_action_id: null, maintenance: null });
    assert.equal(isStandardComplete(standard, form), false);

    form.contextual['1'].condition_action_id = 10;
    assert.equal(isStandardComplete(standard, form), true);
    form.contextual['1'].maintenance = { state: 'none' };
    const nonePayload = buildExecutorPayload(parts, form, 3, 4);
    assert.deepEqual(nonePayload.execution_contextual['1'].maintenance, { state: 'none' });

    form.contextual['1'].maintenance = null;
    const clearPayload = buildExecutorPayload(parts, form, 3, 4);
    assert.equal(Object.hasOwn(clearPayload.execution_contextual['1'], 'maintenance'), true);
    assert.equal(clearPayload.execution_contextual['1'].maintenance, null);
});

test('clear Maintenance yang sudah tersimpan mengirim null agar backend dapat mengonversinya', () => {
    const standard = contextual(1, [action(10)], [action(20)], {
        condition_action_id: 10,
        maintenance_state: 'performed',
        maintenance_action_ids: [20],
    });
    const parts = [part([standard])];
    const form = createExecutorForm(parts);

    assert.deepEqual(form.contextual['1'].maintenance, { state: 'performed', action_ids: [20] });
    form.contextual['1'].maintenance = null;

    const payload = buildExecutorPayload(parts, form, 3, 4);
    assert.equal(Object.hasOwn(payload.execution_contextual['1'], 'maintenance'), true);
    assert.equal(payload.execution_contextual['1'].maintenance, null);
});

test('state none eksplisit legacy tetap diterima saat Draft dan tidak berubah menjadi unanswered', () => {
    const standard = contextual(1, [], [action(20)], { maintenance_state: 'none' });
    const parts = [part([standard])];
    const form = createExecutorForm(parts);

    assert.deepEqual(form.contextual['1'].maintenance, { state: 'none' });
    assert.equal(isStandardComplete(standard, form), true);
    assert.deepEqual(buildExecutorPayload(parts, form, 3, 4).execution_contextual['1'], {
        maintenance: { state: 'none' },
    });
});

test('Maintenance-only mempertahankan pilihan none eksplisit dan eksklusivitas', () => {
    const standard = contextual(2, [], [action(20)]);
    const parts = [part([standard])];
    const form = createExecutorForm(parts);

    form.contextual['2'].maintenance = { state: 'none' };
    assert.deepEqual(buildExecutorPayload(parts, form, 3, 4).execution_contextual['2'], {
        maintenance: { state: 'none' },
    });

    form.contextual['2'].maintenance = { state: 'performed', action_ids: [20] };
    assert.deepEqual(buildExecutorPayload(parts, form, 3, 4).execution_contextual['2'], {
        maintenance: { state: 'performed', action_ids: [20] },
    });
});

test('Mixed optional yang kosong tetap unanswered dan maintenance tanpa Condition tetap dikirim untuk validasi server', () => {
    const mixed = { ...contextual(3, [action(30)], [action(40)]), required: false };
    const parts = [part([mixed])];
    const form = createExecutorForm(parts);

    assert.equal(isStandardComplete(mixed, form), false);
    assert.deepEqual(buildExecutorPayload(parts, form, 3, 4).execution_contextual['3'], {
        condition_action_id: null,
        maintenance: null,
    });

    form.contextual['3'].maintenance = { state: 'performed', action_ids: [40] };
    assert.equal(isStandardComplete(mixed, form), false);
    assert.deepEqual(buildExecutorPayload(parts, form, 3, 4).execution_contextual['3'], {
        condition_action_id: null,
        maintenance: { state: 'performed', action_ids: [40] },
    });
});

test('angka desimal mempertahankan batas dua digit dan progress tidak menerima nilai kosong', () => {
    const standard = {
        id: 5, name: 'Target', inputType: 'number', selectionMode: 'single', required: true, actionOptions: [], selectedActions: [],
        actionValue: null, numberValue: null, targetValue: 12.5, minValue: null, maxValue: null, unit: 'bar', warningMessage: null,
        isWarning: false, standardNote: null, description: null, contextual: null, media: [],
    };
    const form = createExecutorForm([part([standard])]);
    assert.equal(isValidDecimal('12,50'), true);
    assert.equal(isValidDecimal('12.555'), false);
    assert.equal(isStandardComplete(standard, form), false);
    form.numbers['5'] = '12,50';
    assert.equal(isStandardComplete(standard, form), true);
});

test('warning numeric mengikuti hasil saat ini dan mengabaikan nilai tidak valid', () => {
    const target = {
        id: 5, name: 'Target', inputType: 'number', selectionMode: 'single', required: true, actionOptions: [], selectedActions: [],
        actionValue: null, numberValue: null, targetValue: 12.5, minValue: null, maxValue: null, unit: 'bar', warningMessage: null,
        isWarning: true, standardNote: null, description: null, contextual: null, media: [],
    };
    const range = { ...target, id: 6, inputType: 'range', targetValue: null, minValue: 2, maxValue: 3 };

    assert.equal(assessNumericWarning(target, '12,50'), false);
    assert.equal(assessNumericWarning(target, '13'), true);
    assert.equal(assessNumericWarning(target, 'invalid'), false);
    assert.equal(assessNumericWarning(range, '2.5'), false);
    assert.equal(assessNumericWarning(range, '3.1'), true);
    assert.equal(assessNumericWarning({ ...range, minValue: null }, '3.1'), false);
});

test('numeric 0 dianggap lengkap dan tidak memunculkan warning range', () => {
    const target = {
        id: 7, name: 'Nol', inputType: 'number', selectionMode: 'single', required: true, actionOptions: [], selectedActions: [],
        actionValue: null, numberValue: null, targetValue: 0, minValue: null, maxValue: null, unit: 'bar',
        warningMessage: null, isWarning: false, standardNote: null, description: null, contextual: null, media: [],
    };
    // Target 0: nilai 0 adalah jawaban lengkap tanpa warning; jawaban 2 memunculkan warning.
    const form = createExecutorForm([{ id: 1, key: 'p', name: 'P', description: null, note: null, standards: [target], historicalMedia: [] }]);
    form.numbers['7'] = '0';
    assert.equal(isStandardComplete(target, form), true);
    assert.equal(assessNumericWarning(target, '0'), false);
    assert.equal(assessNumericWarning(target, '2'), true);

    // Range meliputi 0: warning non-blocking tetap false pada batas bawah.
    const range = { ...target, id: 8, inputType: 'range', targetValue: null, minValue: -1, maxValue: 2 };
    assert.equal(assessNumericWarning(range, '0'), false);
    assert.equal(assessNumericWarning(range, '2.1'), true);
    assert.equal(assessNumericWarning(range, '-1'), false);
});



test('progress memakai rasio aktual untuk fill dan tidak pernah penuh sebelum lengkap', () => {
    assert.deepEqual(executorProgress(8, 0), { fill: 0, label: 0, hasRequired: true });
    assert.deepEqual(executorProgress(8, 3), { fill: 37.5, label: 37, hasRequired: true });
    assert.deepEqual(executorProgress(200, 199), { fill: 99.5, label: 99, hasRequired: true });
    assert.deepEqual(executorProgress(200, 200), { fill: 100, label: 100, hasRequired: true });
    assert.deepEqual(executorProgress(0, 0), { fill: 0, label: 0, hasRequired: false });
});

const mediaItem = { id: 71, fileName: 'kondisi-part.jpg', fileType: 'photo', fileSize: 2048, url: '/storage/pm/kondisi-part.jpg' };

test('media dokumentasi tidak mempengaruhi kelengkapan maupun payload jawaban', () => {
    const documented = { ...contextual(1, [action(10)], [action(20)]), media: [mediaItem] };
    const plain = { ...contextual(1, [action(10)], [action(20)]), media: [] };
    const documentedPart = { ...part([documented]), historicalMedia: [{ ...mediaItem, id: 72 }] };
    const plainPart = { ...part([plain]), historicalMedia: [] };
    const documentedForm = createExecutorForm([documentedPart]);
    const plainForm = createExecutorForm([plainPart]);

    assert.equal(isStandardComplete(documented, documentedForm), false);
    assert.equal(isStandardComplete(documented, documentedForm), isStandardComplete(plain, plainForm));
    assert.deepEqual(
        buildExecutorPayload([documentedPart], documentedForm, 3, 4),
        buildExecutorPayload([plainPart], plainForm, 3, 4),
    );

    documentedForm.contextual['1'] = { condition_action_id: 10, maintenance: { state: 'performed', action_ids: [20] } };
    plainForm.contextual['1'] = { condition_action_id: 10, maintenance: { state: 'performed', action_ids: [20] } };

    assert.equal(isStandardComplete(documented, documentedForm), true);
    assert.equal(isStandardComplete(plain, plainForm), true);
    assert.deepEqual(
        buildExecutorPayload([documentedPart], documentedForm, 3, 4),
        buildExecutorPayload([plainPart], plainForm, 3, 4),
    );
});

test('payload membawa part_notes kosong saat tidak ada Part yang diedit', () => {
    const standard = contextual(1, [action(10)], [action(20)]);
    const parts = [part([standard])];
    const form = createExecutorForm(parts);

    const payload = buildExecutorPayload(parts, form, 3, 4);
    // part_notes tetap ada sebagai kontrak sparse; kosong karena tidak ada
    // Part yang diedit, sehingga catatan Part historis tidak ikut terkirim.
    assert.equal(Object.hasOwn(payload, 'part_notes'), true);
    assert.deepEqual(payload.part_notes, {});
    assert.equal(Object.hasOwn(payload.standard_notes, '1'), true);
    assert.equal(payload.standard_notes['1'], '');
});
