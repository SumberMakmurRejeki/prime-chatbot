import assert from 'node:assert/strict';
import test from 'node:test';

import {
    actionCategoryItems,
    buildPresetActionPayload,
    createActionFormState,
    createPresetCreateState,
    createPresetEditState,
    mergePresetChoices,
    presetChoiceItemProps,
    validatePresetMembers,
} from '../../resources/js/pages/Master/Action/preset-contract.ts';

const condition = (id, semantic_code, is_active = true) => ({
    id,
    action_label: `Condition ${id}`,
    category: 'condition',
    semantic_code,
    is_active,
});

const maintenance = (id, is_active = true) => ({
    id,
    action_label: `Maintenance ${id}`,
    category: 'maintenance',
    semantic_code: null,
    is_active,
});

test('Create Action dimulai tanpa kategori terpilih', () => {
    assert.deepEqual(createActionFormState(), { action_label: '', category: null });
});

test('Edit Preset memuat nama, deskripsi, urutan, dan penilaian; Create berikutnya kosong', () => {
    const edit = createPresetEditState({
        preset_name: 'Bearing',
        description: 'Pemeriksaan bearing',
        actions: [condition(8, 'ng'), maintenance(4)],
    });

    assert.equal(edit.preset_name, 'Bearing');
    assert.equal(edit.description, 'Pemeriksaan bearing');
    assert.deepEqual(edit.selectedActionIds, [8, 4]);
    assert.deepEqual(edit.assessments, { 4: null, 8: 'ng' });
    assert.deepEqual(createPresetCreateState(), {
        preset_name: '',
        description: '',
        actions: [],
        selectedActionIds: [],
        assessments: {},
    });
});

test('Kategori Edit menyediakan Kondisi dan Maintenance, serta Legacy hanya untuk Action Legacy', () => {
    assert.deepEqual(actionCategoryItems(null).map((item) => item.value), ['condition', 'maintenance']);
    assert.deepEqual(actionCategoryItems('condition').map((item) => item.value), ['condition', 'maintenance']);
    assert.deepEqual(actionCategoryItems('maintenance').map((item) => item.value), ['condition', 'maintenance']);
    assert.deepEqual(actionCategoryItems('legacy_unclassified').map((item) => item.value), [
        'legacy_unclassified',
        'condition',
        'maintenance',
    ]);
});

test('Pilihan anggota Preset tidak memiliki ID duplikat dan mempertahankan anggota lama', () => {
    const catalog = [
        { id: 1, action_label: 'NORMAL', category: 'condition', is_active: true },
        { id: 2, action_label: 'LUBRIKASI', category: 'maintenance', is_active: true },
    ];
    const existing = [
        { id: 2, action_label: 'LUBRIKASI', category: 'maintenance', semantic_code: null, is_active: true },
        { id: 9, action_label: 'AUS', category: 'legacy_unclassified', semantic_code: null, is_active: false },
    ];

    const choices = mergePresetChoices(catalog, existing);

    assert.deepEqual(choices.map((choice) => choice.id), [1, 2, 9]);
    assert.equal(new Set(choices.map((choice) => choice.id)).size, choices.length);
});

test('Condition belum dinilai bukan anggota invalid dan menahan validasi kelompok', () => {
    const result = validatePresetMembers([condition(1, null), condition(2, 'ok'), maintenance(3)]);

    assert.equal(result.hasIneligibleMembers, false);
    assert.deepEqual(result.unassessedConditionIds, [1]);
    assert.equal(result.showIncompleteConditionGroup, false);
});

test('Kelompok Condition yang sudah dinilai tetapi tidak lengkap dilaporkan terpisah', () => {
    const result = validatePresetMembers([condition(1, 'ok'), condition(2, 'ok')]);

    assert.equal(result.hasIneligibleMembers, false);
    assert.deepEqual(result.unassessedConditionIds, []);
    assert.equal(result.showIncompleteConditionGroup, true);
});

test('Kelompok Condition lengkap dan Maintenance-only sama-sama valid', () => {
    const complete = validatePresetMembers([condition(1, 'ok'), condition(2, 'ng'), maintenance(3)]);
    const maintenanceOnly = validatePresetMembers([maintenance(4), maintenance(5)]);

    assert.equal(complete.showIncompleteConditionGroup, false);
    assert.deepEqual(complete.unassessedConditionIds, []);
    assert.equal(maintenanceOnly.hasIneligibleMembers, false);
    assert.equal(maintenanceOnly.showIncompleteConditionGroup, false);
});

test('Anggota nonaktif atau Legacy terdeteksi sebagai tidak memenuhi syarat dan tidak hilang', () => {
    const result = validatePresetMembers([maintenance(1, false), { ...condition(2, 'ok'), category: 'legacy_unclassified' }]);

    assert.equal(result.hasIneligibleMembers, true);
});

test('Payload memakai penilaian pivot dan Maintenance selalu null', () => {
    const payload = buildPresetActionPayload([condition(5, 'ng'), maintenance(6)]);

    assert.deepEqual(payload, [
        { id: 5, semantic_code: 'ng' },
        { id: 6, semantic_code: null },
    ]);
});

test('Payload mempertahankan penilaian per ID setelah urutan berubah', () => {
    const members = [condition(5, 'ok'), condition(7, 'ng')];
    const reordered = [...members].reverse();
    const before = buildPresetActionPayload(members);
    const after = buildPresetActionPayload(reordered);

    assert.deepEqual(before, [{ id: 5, semantic_code: 'ok' }, { id: 7, semantic_code: 'ng' }]);
    assert.deepEqual(after, [{ id: 7, semantic_code: 'ng' }, { id: 5, semantic_code: 'ok' }]);
});

test('Pilihan Action menampilkan kategori sebelum dipilih tanpa mengubah identitas pilihan', () => {
    const choices = [
        { id: 5, action_label: 'Suhu ruang', category: 'condition', is_active: true },
        { id: 6, action_label: 'Pelumasan', category: 'maintenance', is_active: true },
        { id: 7, action_label: 'Lama', category: 'legacy_unclassified', is_active: false },
    ];
    const snapshot = choices.map((choice) => ({ ...choice }));

    assert.deepEqual(
        choices.map((choice) => presetChoiceItemProps(choice)),
        [{ subtitle: 'Kondisi' }, { subtitle: 'Maintenance' }, { subtitle: 'Belum diklasifikasikan' }],
    );
    assert.deepEqual(choices, snapshot);
});
