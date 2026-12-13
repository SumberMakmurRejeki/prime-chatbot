import assert from 'node:assert/strict';
import test from 'node:test';

import {
    buildEditPayload,
    buildIndexQuery,
    createEditBaseline,
    createEditDraft,
    createIndexLocationState,
    formatReviewDateTime,
    jakartaLocalToUtcIso,
    hasSparseChanges,
    isMixedContextual,
    partNoteLocked,
    selectIndexLocation,
    toggleMaintenanceSelection,
    validateEditDraft,
} from '../../resources/js/pages/PM/Review/review-contract.ts';

const option = (id, label, semanticCode = null) => ({
    action_id: id,
    label,
    semantic_code: semanticCode,
});

const standardBase = (id, overrides) => ({
    id,
    name: `Standard ${id}`,
    description: null,
    definitionVersion: 'v2',
    inputType: 'action',
    selectionMode: null,
    required: false,
    result: null,
    standardNote: null,
    warning: { active: false, message: null },
    media: [],
    ...overrides,
});

const numeric = (id, actual, overrides = {}) => standardBase(id, {
    inputType: 'range',
    result: { kind: 'numeric', actual, target: null, min: '2', max: '5', unit: 'bar' },
    ...overrides,
});

const legacySingle = (id, scalar, overrides = {}) => standardBase(id, {
    selectionMode: 'single',
    result: { kind: 'legacyAction', options: ['OK', 'NG'], selected: [], scalar },
    ...overrides,
});

const legacyMultiple = (id, selected, overrides = {}) => standardBase(id, {
    selectionMode: 'multiple',
    result: { kind: 'legacyAction', options: ['OK', 'LUBRIKASI', 'TAMBAH OLI'], selected, scalar: null },
    ...overrides,
});

const legacyMultipleScalar = (id, scalar) => standardBase(id, {
    selectionMode: 'multiple',
    result: { kind: 'legacyAction', options: ['OK', 'NG'], selected: [], scalar },
});

const contextual = (id, { condition = null, maintenance = null } = {}, overrides = {}) => standardBase(id, {
    selectionMode: 'contextual',
    result: {
        kind: 'contextual',
        version: 'v1',
        selection_mode: 'contextual',
        condition_actions: [option(1, 'In & Out', 'ok'), option(2, 'Bocor', 'ng')],
        maintenance_actions: [option(3, 'Lubrikasi'), option(4, 'Tambah Oli')],
        result: {
            condition_action_id: condition,
            condition_semantic_code: condition === 2 ? 'ng' : (condition === 1 ? 'ok' : null),
            maintenance_state: maintenance?.state ?? null,
            maintenance_action_ids: maintenance?.action_ids ?? [],
        },
    },
    ...overrides,
});

const maintenanceOnly = (id, maintenance = null, required = false) => standardBase(id, {
    selectionMode: 'contextual',
    required,
    result: {
        kind: 'contextual',
        version: 'v1',
        selection_mode: 'contextual',
        condition_actions: [],
        maintenance_actions: [option(3, 'Lubrikasi')],
        result: {
            condition_action_id: null,
            condition_semantic_code: null,
            maintenance_state: maintenance?.state ?? null,
            maintenance_action_ids: maintenance?.action_ids ?? [],
        },
    },
});

const part = (key, partId, standards, overrides = {}) => ({
    key,
    partId,
    name: `Part ${key}`,
    description: null,
    partNote: null,
    standards,
    ...overrides,
});

const makeBaseline = (parts) => createEditBaseline(parts, '2026-12-02T16:01', 'Catatan review awal');

test('Index mempertahankan location_id lama sampai lokasi diubah atau reset', () => {
    const legacy = createIndexLocationState({ location: '', location_id: 7 });
    assert.deepEqual(legacy, { mode: 'legacy', locationId: 7 });

    const opaq = '{"code":"LOC-1","name":"Utara"}';
    assert.deepEqual(
        createIndexLocationState({ location: opaq, location_id: 7 }),
        { mode: 'opaque', location: opaq },
    );
    assert.deepEqual(createIndexLocationState({ location: '', location_id: 0 }), { mode: 'all' });
    assert.deepEqual(selectIndexLocation(''), { mode: 'all' });
    assert.deepEqual(selectIndexLocation(opaq), { mode: 'opaque', location: opaq });
});

test('Index query hanya mengirim filter aktif, lokasi sesuai mode, dan halaman lebih dari satu', () => {
    const query = buildIndexQuery({
        search: '  ',
        status: '',
        startDate: '',
        endDate: '',
        sort: '',
        direction: 'desc',
    }, { mode: 'legacy', locationId: 7 }, 1);
    assert.deepEqual(query, { location_id: 7 });

    assert.deepEqual(
        buildIndexQuery({
            search: 'DEMO',
            status: 'waiting_review',
            startDate: '2026-12-01',
            endDate: '2026-12-31',
            sort: 'submitted_at',
            direction: 'desc',
        }, { mode: 'opaque', location: '{"code":"LOC-1","name":"Utara"}' }, 2),
        {
            search: 'DEMO',
            status: 'waiting_review',
            location: '{"code":"LOC-1","name":"Utara"}',
            start_date: '2026-12-01',
            end_date: '2026-12-31',
            sort: 'submitted_at',
            direction: 'desc',
            page: 2,
        },
    );

    assert.deepEqual(
        buildIndexQuery({ search: '', status: '', startDate: '', endDate: '', sort: 'drop_table', direction: 'asc' }, { mode: 'all' }, 1),
        {},
    );
});

test('Sparse numeric: nilai sama tidak dikirim, perubahan dikirim mentah, kosong menjadi null', () => {
    const baseline = makeBaseline([part('p1', 11, [numeric(33, '3.50')])]);
    const draft = createEditDraft(baseline);

    assert.deepEqual(buildEditPayload(draft, baseline, 3, 'Koreksi'), {
        expected_revision: 3,
        change_note: 'Koreksi',
    });

    draft.numbers[33] = '3,50';
    assert.equal('items' in buildEditPayload(draft, baseline, 3, 'Koreksi'), false);

    draft.numbers[33] = '3,75';
    assert.deepEqual(buildEditPayload(draft, baseline, 3, 'Koreksi').items, { 33: { number_value: '3,75' } });

    draft.numbers[33] = '';
    assert.deepEqual(buildEditPayload(draft, baseline, 3, 'Koreksi').items, { 33: { number_value: null } });

    const optional = makeBaseline([part('p1', 11, [numeric(34, null, { inputType: 'number' })])]);
    const optionalDraft = createEditDraft(optional);
    assert.equal('items' in buildEditPayload(optionalDraft, optional, 1, 'Koreksi'), false);
    optionalDraft.numbers[34] = '0';
    assert.deepEqual(buildEditPayload(optionalDraft, optional, 1, 'Koreksi').items, { 34: { number_value: '0' } });
});

test('Sparse legacy: multiple clear eksplisit, pilihan baru sebagai array, single sebagai scalar', () => {
    const baseline = makeBaseline([part('p1', 11, [
        legacyMultiple(501, ['OK', 'LUBRIKASI']),
        legacySingle(502, 'OK'),
    ])]);
    const draft = createEditDraft(baseline);

    draft.actions[501] = ['LUBRIKASI', 'OK'];
    draft.actions[502] = 'OK';
    assert.equal('execution_clear' in buildEditPayload(draft, baseline, 2, 'Koreksi'), false);
    assert.equal('items' in buildEditPayload(draft, baseline, 2, 'Koreksi'), false);

    draft.actions[501] = [];
    const cleared = buildEditPayload(draft, baseline, 2, 'Koreksi');
    assert.deepEqual(cleared.execution_clear, { 501: 1 });
    assert.equal('items' in cleared, false);

    draft.actions[501] = ['OK'];
    assert.deepEqual(buildEditPayload(draft, baseline, 2, 'Koreksi').items, { 501: { action_value: ['OK'] } });

    draft.actions[502] = 'NG';
    assert.deepEqual(buildEditPayload(draft, baseline, 2, 'Koreksi').items, {
        501: { action_value: ['OK'] },
        502: { action_value: 'NG' },
    });

    const scalarBaseline = makeBaseline([part('p1', 11, [legacyMultipleScalar(503, 'OK')])]);
    const scalarDraft = createEditDraft(scalarBaseline);
    assert.equal('execution_clear' in buildEditPayload(scalarDraft, scalarBaseline, 2, 'Koreksi'), false);
    scalarDraft.legacyClear[503] = true;
    assert.deepEqual(buildEditPayload(scalarDraft, scalarBaseline, 2, 'Koreksi').execution_clear, { 503: 1 });
});

test('Sparse contextual: condition dan maintenance independen, none dan unanswered berbeda', () => {
    const baseline = makeBaseline([part('p1', 11, [
        contextual(101, { condition: 1, maintenance: { state: 'performed', action_ids: [3, 4] } }),
    ])]);
    const draft = createEditDraft(baseline);

    assert.equal('execution_contextual' in buildEditPayload(draft, baseline, 4, 'Koreksi'), false);

    draft.contextual[101].maintenance = { state: 'performed', action_ids: [4, 3] };
    assert.equal('execution_contextual' in buildEditPayload(draft, baseline, 4, 'Koreksi'), false);

    draft.contextual[101].maintenance = { state: 'none', action_ids: [] };
    assert.deepEqual(buildEditPayload(draft, baseline, 4, 'Koreksi').execution_contextual, {
        101: { maintenance: { state: 'none', action_ids: [] } },
    });

    draft.contextual[101].maintenance = null;
    assert.deepEqual(buildEditPayload(draft, baseline, 4, 'Koreksi').execution_contextual, {
        101: { maintenance: null },
    });

    draft.contextual[101].maintenance = { state: 'performed', action_ids: [3, 4] };
    draft.contextual[101].condition_action_id = 2;
    assert.deepEqual(buildEditPayload(draft, baseline, 4, 'Koreksi').execution_contextual, {
        101: { condition_action_id: 2 },
    });
});

test('Review Mixed: none tersimpan dapat diisi, clear semua menjadi none, field absen dipertahankan', () => {
    const noneBaseline = makeBaseline([part('p1', 11, [
        contextual(102, { condition: 1, maintenance: { state: 'none' } }),
    ])]);
    const noneDraft = createEditDraft(noneBaseline);

    assert.equal(isMixedContextual(noneBaseline.parts[0].standards[0]), true);
    assert.deepEqual(noneDraft.contextual[102].maintenance, { state: 'none', action_ids: [] });
    const untouched = buildEditPayload(noneDraft, noneBaseline, 6, 'Koreksi');
    assert.equal('execution_contextual' in untouched, false);
    assert.equal(hasSparseChanges(untouched), false);

    noneDraft.contextual[102].maintenance = toggleMaintenanceSelection(
        noneDraft.contextual[102].maintenance,
        3,
        true,
        true,
    );
    assert.deepEqual(buildEditPayload(noneDraft, noneBaseline, 6, 'Koreksi').execution_contextual, {
        102: { maintenance: { state: 'performed', action_ids: [3] } },
    });

    noneDraft.contextual[102].maintenance = toggleMaintenanceSelection(
        noneDraft.contextual[102].maintenance,
        3,
        false,
        true,
    );
    assert.equal('execution_contextual' in buildEditPayload(noneDraft, noneBaseline, 6, 'Koreksi'), false);

    delete noneDraft.contextual[102];
    assert.equal('execution_contextual' in buildEditPayload(noneDraft, noneBaseline, 6, 'Koreksi'), false);

    const performedBaseline = makeBaseline([part('p1', 11, [
        contextual(103, { condition: 1, maintenance: { state: 'performed', action_ids: [3, 4] } }),
    ])]);
    const performedDraft = createEditDraft(performedBaseline);
    performedDraft.contextual[103].maintenance = toggleMaintenanceSelection(
        performedDraft.contextual[103].maintenance,
        3,
        false,
        true,
    );
    performedDraft.contextual[103].maintenance = toggleMaintenanceSelection(
        performedDraft.contextual[103].maintenance,
        4,
        false,
        true,
    );
    assert.deepEqual(buildEditPayload(performedDraft, performedBaseline, 6, 'Koreksi').execution_contextual, {
        103: { maintenance: { state: 'none', action_ids: [] } },
    });

    assert.equal(
        toggleMaintenanceSelection({ state: 'performed', action_ids: [3] }, 3, false, false),
        null,
    );
});

test('Validasi Mixed membolehkan Maintenance kosong saat Condition terisi', () => {
    const mixed = contextual(105, { condition: 1, maintenance: null }, { required: true });
    const mixedBaseline = makeBaseline([part('p1', 11, [mixed])]);
    const mixedDraft = createEditDraft(mixedBaseline);
    assert.deepEqual(validateEditDraft(mixedDraft, mixedBaseline, 'Koreksi'), {});

    const requiredOnly = maintenanceOnly(106, null, true);
    const onlyBaseline = makeBaseline([part('p1', 11, [requiredOnly])]);
    const onlyDraft = createEditDraft(onlyBaseline);
    const errors = validateEditDraft(onlyDraft, onlyBaseline, 'Koreksi');
    assert.equal(
        errors['execution_contextual.106.maintenance'],
        'Tentukan Maintenance atau Tanpa Tindakan.',
    );
});

test('Sparse catatan: tidak berubah dihilangkan, catatan kosong eksplisit menghapus', () => {
    const baseline = createEditBaseline(
        [part('p1', 11, [numeric(33, '3.50', { standardNote: 'Catatan awal' })])],
        '2026-12-02T16:01',
        'Catatan review awal',
    );
    const draft = createEditDraft(baseline);

    draft.standardNotes[33] = 'Catatan awal';
    draft.reviewNote = 'Catatan review awal';
    assert.deepEqual(buildEditPayload(draft, baseline, 5, 'Koreksi'), {
        expected_revision: 5,
        change_note: 'Koreksi',
    });

    draft.standardNotes[33] = '';
    draft.reviewNote = '';
    draft.submittedAt = '2026-12-02T16:05';
    assert.deepEqual(buildEditPayload(draft, baseline, 5, 'Koreksi'), {
        expected_revision: 5,
        change_note: 'Koreksi',
        review_note: '',
        submitted_at: '2026-12-02T09:05:00.000Z',
        standard_notes: { 33: '' },
    });
});

test('Part note disiarkan hanya saat berubah dan dikunci pada identitas Part', () => {
    const baseline = createEditBaseline([
        part('p1', 21, [numeric(33, '3.50')], { partNote: 'Catatan Part awal' }),
        part('p2', null, [numeric(34, '3.50')], { partNote: 'Catatan tanpa identitas' }),
    ], '2026-12-02T16:01', 'Catatan review awal');
    const draft = createEditDraft(baseline);

    // Ahli Part hanya dikunci ke pId numerik; Part tanpa pId tidak punya
    // jalur backend dan tidak boleh menerima field catatan.
    assert.equal(draft.partNotes[21], 'Catatan Part awal');
    assert.deepEqual(draft.partNotes, { 21: 'Catatan Part awal' });

    // Unchanged dan Part tanpa pId tidak mengeluarkan field apa pun.
    assert.deepEqual(buildEditPayload(draft, baseline, 7, 'Koreksi catatan Part'), {
        expected_revision: 7,
        change_note: 'Koreksi catatan Part',
    });

    draft.partNotes[21] = '  Catatan Part baru  ';
    assert.deepEqual(buildEditPayload(draft, baseline, 2, 'Koreksi catatan Part'), {
        expected_revision: 2,
        change_note: 'Koreksi catatan Part',
        part_notes: { 21: 'Catatan Part baru' },
    });
    assert.equal(hasSparseChanges(buildEditPayload(draft, baseline, 2, '')), true);

    // Spasi-only dianggap belum berubah, agar tidak memicu penulisan
    // yang berlaku faktanya sama.
    draft.partNotes[21] = '   ';
    assert.deepEqual(buildEditPayload(draft, baseline, 2, ''), {
        expected_revision: 2,
        change_note: '',
        part_notes: { 21: '' },
    });
});

test('part_notes dihilangkan untuk Part yang memuat Standard contextual', () => {
    const baseline = createEditBaseline([
        part('lock', 31, [contextual(101, { condition: null, maintenance: null })], { partNote: 'Catatan historis terkunci' }),
        part('open', 32, [numeric(102, '3.50')], { partNote: 'Catatan biasa' }),
    ], '2026-12-02T16:01', '');
    const draft = createEditDraft(baseline);

    // Part contextual tidak di-seed pada draft, sehingga tetap read-only.
    assert.deepEqual(draft.partNotes, { 32: 'Catatan biasa' });
    assert.equal(partNoteLocked(baseline.parts[0]), true);
    assert.equal(partNoteLocked(baseline.parts[1]), false);

    // Payload tidak membawa part_notes sama sekali: Part terkunci tidak boleh
    // terkirim, dan Part lain belum berubah sehingga sparse.
    draft.partNotes[31] = 'Percobaan';
    const payload = buildEditPayload(draft, baseline, 7, 'Koreksi catatan');
    assert.equal('part_notes' in payload, false);

    // Perubahan pada Part lain tetap dikirim secara sparse.
    draft.partNotes[32] = 'Catatan diperbarui';
    const changed = buildEditPayload(draft, baseline, 7, 'Koreksi catatan');
    assert.deepEqual(changed.part_notes, { 32: 'Catatan diperbarui' });
});

test('Dirty dan validasi klien memakai path error backend', () => {
    const baseline = makeBaseline([part('p1', 11, [
        numeric(33, '3.50', { required: true }),
        contextual(101, { condition: null, maintenance: null }),
    ])]);
    const draft = createEditDraft(baseline);

    assert.equal(hasSparseChanges(buildEditPayload(draft, baseline, 1, '')), false);
    draft.standardNotes[33] = 'Catatan baru';
    assert.equal(hasSparseChanges(buildEditPayload(draft, baseline, 1, '')), true);
    draft.numbers[33] = '';

    const errors = validateEditDraft(draft, baseline);
    assert.equal(errors['items.33.number_value'], 'Nilai wajib diisi.');
    assert.equal(errors.change_note, 'Alasan perubahan wajib diisi.');

    draft.numbers[33] = '3,50';
    draft.contextual[101].maintenance = { state: 'performed', action_ids: [3] };
    const mixed = validateEditDraft(draft, baseline);
    assert.equal(mixed['execution_contextual.101.maintenance'], 'Pilih Condition sebelum Maintenance.');
    assert.equal(mixed['items.33.number_value'], undefined);
});

test('Numeric non-clearable wajib diisi dan catatan legacy tidak dikirim', () => {
    const legacyNumeric = standardBase(35, {
        definitionVersion: 'legacy',
        inputType: 'number',
        result: { kind: 'numeric', actual: '2.00', target: null, min: null, max: null, unit: null },
    });
    const requiredNumeric = numeric(37, '1.00', { required: true });
    const baseline = makeBaseline([part('p1', 11, [
        legacyNumeric,
        requiredNumeric,
        legacySingle(36, 'OK', { definitionVersion: 'legacy', standardNote: 'Catatan lama' }),
    ])]);
    const draft = createEditDraft(baseline);
    draft.numbers[35] = '';
    draft.numbers[37] = '';
    draft.standardNotes[36] = 'Catatan baru';

    const payload = buildEditPayload(draft, baseline, 1, 'Koreksi');
    assert.equal('items' in payload, false);
    assert.equal('standard_notes' in payload, false);

    const errors = validateEditDraft(draft, baseline, 'Koreksi');
    assert.equal(errors['items.35.number_value'], 'Nilai wajib diisi.');
    assert.equal(errors['items.37.number_value'], 'Nilai wajib diisi.');
});


test('Waktu submit Asia/Jakarta tampil konsisten dan dikirim sebagai UTC', () => {
    // Detail, daftar dan input Edit memakai zona yang sama (WIB).
    assert.match(formatReviewDateTime('2026-12-03T04:52:00Z'), /11\.52/);
    assert.equal(jakartaLocalToUtcIso('2026-12-03T11:52'), '2026-12-03T04:52:00.000Z');
    assert.equal(jakartaLocalToUtcIso('2026-12-03T11:52:30'), '2026-12-03T04:52:30.000Z');
    assert.equal(jakartaLocalToUtcIso(''), '');
});