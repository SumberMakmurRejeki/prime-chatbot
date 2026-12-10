import assert from 'node:assert/strict';
import test from 'node:test';
import { readFile } from 'node:fs/promises';
import ts from 'typescript';

const source = await readFile(new URL('../../resources/js/pages/PM/Executor/executor-form.ts', import.meta.url), 'utf8');
const compiled = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.ESNext, target: ts.ScriptTarget.ES2022 },
}).outputText;
const { buildExecutorPayload, createExecutorForm, supportsStandardNote } = await import(`data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`);

/**
 * Fixture kontrak legacy: kontrak penyimpanan tanpa frozen snapshot V2. Identitas
 * Standard tetap id master, catatan Standard tidak didukung, dan contextual null.
 */
const legacyStandard = (id) => ({
    id,
    name: `Standard legacy ${id}`,
    inputType: 'action',
    selectionMode: 'single',
    required: true,
    actionOptions: ['OK', 'NG'],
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
    contextual: null,
    media: [],
    standardNoteSupported: false,
});

const v2Standard = (id) => ({
    ...legacyStandard(id),
    name: `Standard V2 ${id}`,
    standardNote: null,
    standardNoteSupported: true,
});

const legacyNumeric = (id) => ({
    ...legacyStandard(id),
    name: `Standard numeric legacy ${id}`,
    inputType: 'number',
    targetValue: 2.5,
    numberValue: '2.5',
    unit: 'bar',
});

const part = (standards) => ({ id: 1, key: 'part-1', name: 'Part satu', description: null, note: null, standards, historicalMedia: [] });

// Part dengan item contextual beku: guard backend menolak part_notes untuk
// Part ini, sehingga frontend mengunci catatan dan menghilangkan key payload.
const contextualV2 = (id) => ({
    ...v2Standard(id),
    name: `Standard contextual ${id}`,
    selectionMode: 'contextual',
    contextual: {
        version: 'v2',
        selection_mode: 'contextual',
        condition_actions: [{ action_id: 10, label: 'Aksi 10' }],
        maintenance_actions: [{ action_id: 20, label: 'Aksi 20' }],
        result: { condition_action_id: null, condition_semantic_code: null, maintenance_state: null, maintenance_action_ids: [] },
    },
});

test('payload kontrak legacy tidak membawa standard_notes apa pun', () => {
    const parts = [part([legacyStandard(11), legacyStandard(12)])];
    const form = createExecutorForm(parts);
    form.actions['11'] = 'OK';
    form.actions['12'] = 'NG';

    const payload = buildExecutorPayload(parts, form, 3, 4);
    assert.deepEqual(payload.standard_notes, {});
});

test('payload kontrak V2 tetap membawa standard_notes untuk Standard yang mendukungnya', () => {
    const parts = [part([v2Standard(21), v2Standard(22)])];
    const form = createExecutorForm(parts);
    form.actions['21'] = 'OK';
    form.actions['22'] = 'NG';
    form.standardNotes['22'] = 'Pelumasan ulang dilakukan';

    const payload = buildExecutorPayload(parts, form, 3, 4);
    // Standard V2 lain tetap mengirim string kosong (paritas kontrak dengan test
    // contextual existing); hanya Standard dengan catatan yang membawa isinya.
    assert.equal(payload.standard_notes['21'], '');
    assert.equal(payload.standard_notes['22'], 'Pelumasan ulang dilakukan');
    assert.equal(Object.hasOwn(payload.standard_notes, '21'), true);
    assert.equal(Object.hasOwn(payload.standard_notes, '22'), true);
});

test('proyeksi V2 tanpa flag eksplisit tetap infer dukungan catatan dari marker kontrak', () => {
    const contextualMarker = { ...v2Standard(31), standardNoteSupported: undefined, contextual: { version: 'v2' } };
    const storedNoteMarker = { ...v2Standard(32), standardNoteSupported: undefined, standardNote: 'Catatan tersimpan' };
    const legacyNoMarker = { ...legacyStandard(33), standardNoteSupported: undefined };

    assert.equal(supportsStandardNote(contextualMarker), true);
    assert.equal(supportsStandardNote(storedNoteMarker), true);
    assert.equal(supportsStandardNote(legacyNoMarker), false);
});

test('Standard numeric legacy tetap mengirim execution_number dan tetap tanpa standard_notes', () => {
    const parts = [part([legacyNumeric(41)])];
    const form = createExecutorForm(parts);
    form.numbers['41'] = '2.5';

    const payload = buildExecutorPayload(parts, form, 3, 4);
    assert.equal(payload.execution_number['41'], '2.5');
    assert.deepEqual(payload.standard_notes, {});
});

// part_notes kembali sparse: hanya Part yang diedit Operator yang dikirim,
// sehingga catatan Part historis pada Part yang tidak disentuh tetap terjaga.
test('payload membawa part_notes hanya untuk Part yang diedit Operator', () => {
    const untouched = { ...part([legacyStandard(51)]), id: 61, key: 'part-a', note: 'Catatan Part lama' };
    const edited = { ...part([legacyStandard(52)]), id: 62, key: 'part-b', note: 'Catatan awal' };
    const parts = [untouched, edited];
    const form = createExecutorForm(parts);
    form.partNotes['part-b'] = 'Catatan Part diperbarui';

    const payload = buildExecutorPayload(parts, form, 3, 4);
    assert.deepEqual(payload.part_notes, { 'part-b': 'Catatan Part diperbarui' });
    assert.equal(Object.hasOwn(payload.part_notes, 'part-a'), false);
});

test('part_notes kosong ketika tidak ada Part yang diedit', () => {
    const parts = [part([legacyStandard(53)])];
    const form = createExecutorForm(parts);

    const payload = buildExecutorPayload(parts, form, 3, 4);
    assert.deepEqual(payload.part_notes, {});
});

test('mengosongkan catatan Part dikirim sebagai string kosong untuk menghapus histori', () => {
    const edited = { ...part([legacyStandard(54)]), key: 'part-c', note: 'Catatan yang dihapus' };
    const parts = [edited];
    const form = createExecutorForm(parts);
    form.partNotes['part-c'] = '';

    const payload = buildExecutorPayload(parts, form, 3, 4);
    assert.deepEqual(payload.part_notes, { 'part-c': '' });
});

test('payload tidak membawa part_notes untuk Part dengan item contextual beku', () => {
    const locked = { ...part([contextualV2(71)]), id: 81, key: 'part-lock', note: 'Catatan historis' };
    const editable = { ...part([legacyStandard(72)]), id: 82, key: 'part-open', note: '' };
    const parts = [locked, editable];
    const form = createExecutorForm(parts);
    form.partNotes['part-lock'] = 'Percobaan ubah catatan';
    form.partNotes['part-open'] = 'Catatan diperbolehkan';

    const payload = buildExecutorPayload(parts, form, 3, 4);
    // Part terkunci tidak pernah membawa key walau state lokal diubah;
    // Part lain tetap sparse sesuai perubahan Operator.
    assert.equal(Object.hasOwn(payload.part_notes, 'part-lock'), false);
    assert.deepEqual(payload.part_notes, { 'part-open': 'Catatan diperbolehkan' });
});

test('lock Part tetap berlaku saat pilihan contextual belum diisi', () => {
    // Result contextual kosong tetap terkunci: guard backend memakai snapshot
    // V2 + mode contextual, bukan terisinya kondisi.
    const locked = { ...part([contextualV2(73)]), id: 83, key: 'part-unset', note: null };
    const form = createExecutorForm([locked]);
    form.partNotes['part-unset'] = 'Ubah saat belum dipilih';

    const payload = buildExecutorPayload([locked], form, 3, 4);
    assert.deepEqual(payload.part_notes, {});
});
