import assert from 'node:assert/strict';
import test from 'node:test';


import {
    buildCandidateApplyRequest,
    candidateErrorStep,
    candidateRangeGuidance,
    candidateStandardSummary,
    duplicateCandidatePart,
    duplicateCandidateStandard,
    groupStandardActions,
    normalizeCandidateStandards,
    presetMembersForDraft,
    serializeCandidateStandards,
    withCandidateStandardDraftKeys,
} from '../../resources/js/pages/Master/Checksheet/candidate-apply-request.js';
import { reactive, toRaw } from 'vue';

test('persisted Edit Parts and Standards duplicate from nested reactive draft data', () => {
    const inertiaProps = reactive({
        payload: {
            selected_machine_ids: [12],
            parts: { '12': [{ id: '12-3', name: 'Gearbox', description: '' }] },
            standards: {
                '12-3': [{
                    id: 71,
                    name: 'Pelumasan',
                    input_type: 'action',
                    selection_mode: 'contextual',
                    action_members: [{ id: 8, semantic_code: null }],
                }],
            },
            schedule: { frequency_type: 'weekly', weekly_days: [1], monthly_day: null, operational_from: '2026-12-01' },
        },
    });
    const source = inertiaProps.payload;
    const draft = reactive({
        selected_machine_ids: source.selected_machine_ids,
        parts: source.parts,
        standards: withCandidateStandardDraftKeys(normalizeCandidateStandards(source.standards)),
        schedule: source.schedule,
    });
    const sourcePart = draft.parts['12'][0];
    const sourceStandard = draft.standards['12-3'][0];
    const sourceSnapshot = JSON.stringify(sourceStandard);

    assert.equal(draft.parts['12'].length, 1);
    assert.equal(draft.standards['12-3'].length, 1);
    const partCopy = duplicateCandidatePart(toRaw(sourcePart), toRaw(draft.standards['12-3']), toRaw(draft.parts['12']), '12-copy');
    draft.parts['12'].push(partCopy.part);
    draft.standards[partCopy.part.id] = partCopy.standards;
    const standardCopy = duplicateCandidateStandard(toRaw(sourceStandard), toRaw(draft.standards['12-3']));
    draft.standards['12-3'].push(standardCopy);

    assert.equal(draft.parts['12'].length, 2);
    assert.equal(draft.standards['12-3'].length, 2);
    assert.equal(draft.parts['12'][1].name, 'Gearbox (salinan)');
    assert.equal(draft.standards['12-copy'][0].name, 'Pelumasan');
    assert.equal(draft.standards['12-3'][1].name, 'Pelumasan (salinan)');
    assert.equal('id' in draft.standards['12-copy'][0], false);
    assert.equal('id' in draft.standards['12-3'][1], false);
    assert.notEqual(draft.standards['12-copy'][0].draftKey, sourceStandard.draftKey);
    assert.notEqual(draft.standards['12-copy'][0].action_members, sourceStandard.action_members);
    assert.deepEqual(draft.standards['12-copy'][0].action_members, [{ id: 8, semantic_code: null }]);
    const serialized = serializeCandidateStandards(draft.standards)['12-copy'][0];
    assert.equal('id' in serialized, false);
    assert.equal('draftKey' in serialized, false);
    assert.deepEqual(serialized.action_members, [{ id: 8, semantic_code: null }]);
    assert.equal(serialized.selection_mode, 'contextual');

    draft.standards['12-copy'][0].action_members[0].semantic_code = 'ok';
    assert.equal(sourceStandard.action_members[0].semantic_code, null);
    assert.equal(JSON.stringify(sourceStandard), sourceSnapshot);
});
test('repeated Standard duplication keeps unique salinan names within one parent', () => {
    const rows = [{ id: 5, name: 'Putaran', input_type: 'number', target_value: 0 }];
    rows.push(duplicateCandidateStandard(rows[0], rows));
    rows.push(duplicateCandidateStandard(rows[1], rows));

    assert.deepEqual(rows.map((row) => row.name), ['Putaran', 'Putaran (salinan)', 'Putaran (salinan 2)']);
    assert.equal(new Set(rows.map((row) => row.draftKey)).size, 3);
    assert.deepEqual(rows.map((row) => row.target_value), [0, 0, 0]);
});

test('repeated Part duplication keeps nested Standard names and fresh draft identities', () => {
    const parts = [{ id: '1', name: 'Pompa', description: '' }];
    const first = duplicateCandidatePart(parts[0], [{ id: 3, name: 'Tekanan', draftKey: 'standard-3', input_type: 'number', target_value: 0 }], parts, 'p-1');
    parts.push(first.part);
    const second = duplicateCandidatePart(parts[1], first.standards, parts, 'p-2');

    assert.deepEqual(parts.map((part) => part.name), ['Pompa', 'Pompa (salinan)']);
    assert.equal(second.part.name, 'Pompa (salinan 2)');
    assert.equal(second.standards[0].name, 'Tekanan');
    assert.equal(second.standards[0].target_value, 0);
    assert.notEqual(second.standards[0].draftKey, first.standards[0].draftKey);
    assert.notEqual(second.standards[0], first.standards[0]);
});


test('candidate Apply request includes the master fields required by its update request', () => {
    const form = {
        checksheet_code: 'PM-CANDIDATE-01',
        checksheet_name: 'Candidate checksheet',
        description: 'Candidate description',
        is_active: '0',
    };
    const wizardPayload = '{"selected_machine_ids":[12],"schedule":{"frequency_type":"daily"}}';
    const token = 'a'.repeat(64);

    assert.deepEqual(buildCandidateApplyRequest(form, wizardPayload, token), {
        checksheet_code: 'PM-CANDIDATE-01',
        checksheet_name: 'Candidate checksheet',
        description: 'Candidate description',
        is_active: '0',
        wizard_payload: wizardPayload,
        token,
        confirmed: 1,
    });
});


test('malformed standard row maps normalize without throwing', async () => {
    const { normalizeCandidateStandards } = await import('../../resources/js/pages/Master/Checksheet/candidate-apply-request.js');

    assert.deepEqual(normalizeCandidateStandards({
        'part-1': { unexpected: 'shape' },
        'part-2': [null, 12, 'invalid', { input_type: 'action', action_ids: ['4'], selection_mode: 'multiple' }],
    }), {
        'part-1': [{}],
        'part-2': [{}, {}, {}, { input_type: 'action', action_ids: [4], selection_mode: 'multiple' }],
    });
});

test('contextual Condition membership keeps order and semantics through serialize and normalize', async () => {
    const { normalizeCandidateStandards, serializeCandidateStandards } = await import('../../resources/js/pages/Master/Checksheet/candidate-apply-request.js');
    const standards = {
        'part-1': [
            {
                id: 9,
                name: 'Kondisi Pompa',
                input_type: 'action',
                selection_mode: 'contextual',
                action_options: ['LEGACY'],
                action_ids: ['99'],
                action_members: [
                    { id: '4', semantic_code: 'ng', position: 1 },
                    { id: 7, semantic_code: 'ok' },
                ],
            },
            { name: 'Tekanan', input_type: 'number', action_members: [{ id: 4, semantic_code: 'ok' }] },
        ],
    };

    assert.deepEqual(serializeCandidateStandards(standards), {
        'part-1': [
            {
                id: 9,
                name: 'Kondisi Pompa',
                input_type: 'action',
                selection_mode: 'contextual',
                action_members: [
                    { id: 4, semantic_code: 'ng' },
                    { id: 7, semantic_code: 'ok' },
                ],
            },
            { name: 'Tekanan', input_type: 'number' },
        ],
    });
    assert.deepEqual(normalizeCandidateStandards(serializeCandidateStandards(standards)), serializeCandidateStandards(standards));
});

test('duplicate Standard creates unique salinan names without sharing identity or nested draft data', () => {
    const source = {
        id: 42,
        draftKey: 'standard-42',
        name: 'Kondisi Pompa',
        input_type: 'action',
        selection_mode: 'contextual',
        action_members: [
            { id: 8, semantic_code: 'ok' },
            { id: 3, semantic_code: null },
            { id: 9, semantic_code: 'ng' },
        ],
        target_value: 0,
        min_value: 0,
        max_value: 2.5,
        unit: 'bar',
        configuration: { enabled: true, thresholds: [0, 2.5] },
    };
    const existing = [
        source,
        { id: 43, name: 'Kondisi Pompa (salinan)' },
        { id: 44, name: 'Kondisi Pompa (salinan 2)' },
    ];

    const duplicate = duplicateCandidateStandard(source, existing);

    assert.equal(duplicate.name, 'Kondisi Pompa (salinan 3)');
    assert.equal('id' in duplicate, false);
    assert.match(duplicate.draftKey, /^draft-/);
    assert.notEqual(duplicate.draftKey, source.draftKey);
    assert.notEqual(duplicate.action_members, source.action_members);
    assert.notEqual(duplicate.action_members[0], source.action_members[0]);
    assert.notEqual(duplicate.configuration, source.configuration);
    assert.notEqual(duplicate.configuration.thresholds, source.configuration.thresholds);
    assert.deepEqual(duplicate.action_members, [
        { id: 8, semantic_code: 'ok' },
        { id: 3, semantic_code: null },
        { id: 9, semantic_code: 'ng' },
    ]);
    assert.deepEqual(duplicate.configuration, { enabled: true, thresholds: [0, 2.5] });
    assert.equal(duplicate.target_value, 0);
    assert.equal(duplicate.min_value, 0);
    assert.equal(duplicate.max_value, 2.5);
    assert.equal(duplicate.unit, 'bar');

    duplicate.action_members[0].semantic_code = 'ng';
    duplicate.configuration.thresholds[0] = 5;
    duplicate.target_value = 4;
    assert.equal(source.action_members[0].semantic_code, 'ok');
    assert.equal(source.configuration.thresholds[0], 0);
    assert.equal(source.target_value, 0);
});

test('duplicate Standard starts the salinan sequence for a source already named as a copy', () => {
    const duplicate = duplicateCandidateStandard(
        { id: 7, name: 'Tekanan (salinan)' },
        [{ id: 7, name: 'Tekanan (salinan)' }, { name: 'Tekanan (salinan)' }],
    );

    assert.equal(duplicate.name, 'Tekanan (salinan 2)');
});

test('Preset copy keeps order and category semantics while skipping unusable members', () => {
    const catalog = [
        { id: 1, action_label: 'STABIL', category: 'condition', is_active: true },
        { id: 2, action_label: 'LUBRIKASI', category: 'maintenance', is_active: true },
        { id: 3, action_label: 'BERGETAR', category: 'condition', is_active: true },
        { id: 4, action_label: 'NONAKTIF', category: 'maintenance', is_active: false },
        { id: 5, action_label: 'LEGACY', category: 'legacy_unclassified', is_active: true },
    ];
    const preset = { id: 9, actions: [
        { id: 3, semantic_code: 'ng' },
        { id: 2, semantic_code: 'ok' },
        { id: 1, semantic_code: 'ok' },
        { id: 4, semantic_code: null },
        { id: 5, semantic_code: null },
        { id: 99, semantic_code: 'ok' },
    ] };

    const members = presetMembersForDraft(preset, catalog);

    assert.deepEqual(members, [
        { id: 3, semantic_code: 'ng' },
        { id: 2, semantic_code: null },
        { id: 1, semantic_code: 'ok' },
    ]);
    assert.notEqual(members, preset.actions);
    members[0].semantic_code = 'ok';
    assert.equal(preset.actions[0].semantic_code, 'ng');
});

test('Preset copy skips Condition members without a valid assessment', () => {
    const catalog = [
        { id: 1, category: 'condition', is_active: true },
        { id: 2, action_label: 'STABIL', category: 'condition', is_active: true },
    ];

    assert.deepEqual(presetMembersForDraft({ actions: [
        { id: 1, semantic_code: null },
        { id: 2, semantic_code: 'ok' },
    ] }, catalog), [{ id: 2, semantic_code: 'ok' }]);
    assert.deepEqual(presetMembersForDraft(null, catalog), []);
});
test('Standard draft keys remain stable through row removal and reordering', async () => {
    const { withCandidateStandardDraftKeys } = await import('../../resources/js/pages/Master/Checksheet/candidate-apply-request.js');
    const firstKey = `draft-${crypto.randomUUID()}`;
    const rows = withCandidateStandardDraftKeys({ part: [
        { id: 15, name: 'Tersimpan', draftKey: 'standard-15' },
        { name: 'Draft satu', draftKey: firstKey },
        { name: 'Draft dua' },
    ] });
    const keysBefore = rows.part.map((row) => row.draftKey);
    const reordered = withCandidateStandardDraftKeys({ part: [rows.part[2], rows.part[0]] });

    assert.deepEqual(keysBefore.slice(0, 2), ['standard-15', firstKey]);
    assert.match(keysBefore[2], /^draft-/);
    assert.notEqual(keysBefore[2], firstKey);
    assert.deepEqual(reordered.part.map((row) => row.draftKey), [keysBefore[2], 'standard-15']);
});

test('serialized Standard payload excludes frontend draft identity', async () => {
    const { serializeCandidateStandards } = await import('../../resources/js/pages/Master/Checksheet/candidate-apply-request.js');

    assert.deepEqual(serializeCandidateStandards({ part: [
        { id: 15, draftKey: 'standard-15', name: 'Kondisi', input_type: 'action', selection_mode: 'contextual', action_members: [{ id: 3, semantic_code: 'ok' }] },
        { draftKey: 'draft-new', name: 'Range', input_type: 'range', min_value: 0, max_value: 1 },
    ] }), { part: [
        { id: 15, name: 'Kondisi', input_type: 'action', selection_mode: 'contextual', action_members: [{ id: 3, semantic_code: 'ok' }] },
        { name: 'Range', input_type: 'range', min_value: 0, max_value: 1 },
    ] });
});

test('duplicate Part clears persisted identities and keeps independent Standard configuration', () => {
    const sourcePart = { id: '12-1', name: 'Pompa', description: 'Area basah' };
    const standards = [
        {
            id: 77,
            draftKey: 'standard-77',
            name: 'Tekanan',
            input_type: 'range',
            min_value: 1.5,
            max_value: 3,
            unit: 'bar',
            action_members: [{ id: 4, semantic_code: 'ok', position: 1 }],
        },
        { name: 'Tekanan', input_type: 'number', target_value: 2, unit: 'bar' },
    ];
    const existingParts = [sourcePart, { id: '12-2', name: 'Pompa (salinan)' }];

    const copy = duplicateCandidatePart(sourcePart, standards, existingParts, '12-new');

    assert.equal(copy.part.id, '12-new');
    assert.equal(copy.part.name, 'Pompa (salinan 2)');
    assert.equal(copy.part.description, 'Area basah');
    assert.equal(copy.standards.length, 2);
    assert.equal('id' in copy.standards[0], false);
    assert.match(copy.standards[0].draftKey, /^draft-/);
    assert.notEqual(copy.standards[0].draftKey, 'standard-77');
    assert.equal(copy.standards[0].name, 'Tekanan');
    assert.equal(copy.standards[1].name, 'Tekanan');
    assert.deepEqual(copy.standards[0].action_members, [{ id: 4, semantic_code: 'ok', position: 1 }]);
    assert.equal(copy.standards[0].min_value, 1.5);
    assert.equal(copy.standards[0].max_value, 3);
    assert.equal(copy.standards[0].unit, 'bar');
    assert.notEqual(copy.standards[0].action_members, standards[0].action_members);

    copy.standards[0].action_members[0].semantic_code = 'ng';
    copy.standards[0].max_value = 9;
    assert.equal(standards[0].action_members[0].semantic_code, 'ok');
    assert.equal(standards[0].max_value, 3);
});

test('range guidance explains complete bounds and omits unusable values', () => {
    assert.equal(candidateRangeGuidance({ min_value: 2, max_value: 5, unit: 'bar' }), 'Nilai 2–5 bar memenuhi standard.');
    assert.equal(candidateRangeGuidance({ min_value: '2.5', max_value: '2.5', unit: ' mm ' }), 'Nilai 2.5–2.5 mm memenuhi standard.');
    assert.equal(candidateRangeGuidance({ min_value: 0, max_value: 10 }), 'Nilai 0–10 memenuhi standard.');
    assert.equal(candidateRangeGuidance({ min_value: 5, max_value: 2, unit: 'bar' }), '');
    assert.equal(candidateRangeGuidance({ min_value: 'abc', max_value: 2, unit: 'bar' }), '');
    assert.equal(candidateRangeGuidance({ min_value: null, max_value: 2 }), '');
    assert.equal(candidateRangeGuidance({ min_value: ' ', max_value: 2 }), '');
    assert.equal(candidateRangeGuidance({ min_value: 1 }), '');
});

test('Standard review separates condition assessments from maintenance labels', () => {
    const standard = {
        input_type: 'action',
        action_members: [
            { id: 4, semantic_code: 'ok' },
            { id: 5, semantic_code: 'ng' },
            { id: 8, semantic_code: null },
        ],
    };
    const catalog = [
        { id: 4, action_label: 'STABIL', category: 'condition' },
        { id: 5, action_label: 'BERGETAR', category: 'condition' },
        { id: 8, action_label: 'Tambah Oli', category: 'maintenance' },
    ];

    assert.deepEqual(groupStandardActions(standard, catalog), {
        condition: ['STABIL — Memenuhi', 'BERGETAR — Tidak memenuhi'],
        conditionEntries: [
            { label: 'STABIL', assessment: 'Memenuhi' },
            { label: 'BERGETAR', assessment: 'Tidak memenuhi' },
        ],
        maintenance: ['Tambah Oli'],
    });
});

test('Condition label containing the display separator keeps its assessment', () => {
    assert.deepEqual(groupStandardActions({
        input_type: 'action',
        action_members: [{ id: 6, semantic_code: 'ok' }],
    }, [{ id: 6, action_label: 'SUHU — STABIL', category: 'condition' }]).conditionEntries, [
        { label: 'SUHU — STABIL', assessment: 'Memenuhi' },
    ]);
});
test('Standard review uses safe fallback labels and keeps legacy choices', () => {
    assert.deepEqual(groupStandardActions({
        input_type: 'action',
        action_members: [{ id: 99, semantic_code: 'ok' }],
        action_ids: [99, 100],
        action_options: ['Repair'],
    }, []), {
        condition: ['Pilihan tidak tersedia — Memenuhi'],
        conditionEntries: [{ label: 'Pilihan tidak tersedia', assessment: 'Memenuhi' }],
        maintenance: ['Pilihan tidak tersedia', 'Repair'],
    });
});


test('server validation errors reopen the related wizard step', () => {
    assert.equal(candidateErrorStep({ checksheet_name: 'required' }), 1);
    assert.equal(candidateErrorStep({ 'wizard_payload.parts': 'invalid' }), 3);
    assert.equal(candidateErrorStep({ 'wizard_payload.standards.part-1.0.name': 'required' }), 4);
    assert.equal(candidateErrorStep({ 'wizard_payload.schedule.weekly_days': 'required' }), 5);
    assert.equal(candidateErrorStep({ selected_machine_ids: 'required' }), 2);
    assert.equal(candidateErrorStep({ wizard_payload: 'invalid' }), 2);
    assert.equal(candidateErrorStep({ unrelated: 'message' }), 0);
});

test('numeric Standard summaries preserve range endpoints and units', () => {
    assert.equal(candidateStandardSummary({ input_type: 'range', min_value: 2, max_value: 5, unit: 'bar' }, []), 'Rentang 2–5 bar');
    assert.equal(candidateStandardSummary({ input_type: 'number', target_value: 1450, unit: 'rpm' }, []), 'Target 1450 rpm');
});

test('action Standard summaries group semantic assessments and maintenance choices', () => {
    const standard = {
        input_type: 'action',
        action_members: [{ id: 4, semantic_code: 'ok' }, { id: 5, semantic_code: 'ng' }, { id: 8, semantic_code: null }],
    };
    const catalog = [
        { id: 4, action_label: 'STABIL', category: 'condition' },
        { id: 5, action_label: 'BERGETAR', category: 'condition' },
        { id: 8, action_label: 'Tambah Oli', category: 'maintenance' },
    ];

    assert.equal(candidateStandardSummary(standard, catalog), 'Kondisi: STABIL — Memenuhi, BERGETAR — Tidak memenuhi · Tindakan: Tambah Oli');
});

test('Motor Servo copy preserves six Standard configurations without shared identities', () => {
    const standardsFor = (offset) => [
        { id: offset + 1, name: 'Pelumasan', input_type: 'action', action_members: [{ id: 8, semantic_code: null }] },
        { id: offset + 2, name: 'Putaran', input_type: 'number', target_value: 1450, unit: 'rpm' },
        { id: offset + 3, name: 'Karat', input_type: 'action', action_members: [{ id: 4, semantic_code: 'ok' }, { id: 5, semantic_code: 'ng' }] },
    ];
    const gearbox = duplicateCandidatePart({ id: 'X-1', name: 'Gearbox X' }, standardsFor(10), [], 'Y-1');
    const shaft = duplicateCandidatePart({ id: 'X-2', name: 'Shaft Take Up X Atas' }, standardsFor(20), [gearbox.part], 'Y-2');
    const copies = [gearbox, shaft];
    const keys = copies.flatMap((copy) => copy.standards.map((standard) => standard.draftKey));

    assert.deepEqual(copies.map((copy) => copy.standards.length), [3, 3]);
    assert.deepEqual(copies.map((copy) => copy.part.name), ['Gearbox X (salinan)', 'Shaft Take Up X Atas (salinan)']);
    assert.equal(new Set(keys).size, 6);
    assert.equal(copies.some((copy) => copy.standards.some((standard) => 'id' in standard)), false);
    assert.equal(copies[0].standards[1].target_value, 1450);
    assert.deepEqual(copies[1].standards[2].action_members, [{ id: 4, semantic_code: 'ok' }, { id: 5, semantic_code: 'ng' }]);

    copies[0].standards[2].action_members[1].semantic_code = 'ok';
    assert.equal(copies[1].standards[2].action_members[1].semantic_code, 'ng');
});
