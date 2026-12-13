import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { compileScript, parse } from 'vue/compiler-sfc';
import ts from 'typescript';
import { compile, createSSRApp, h } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { partNoteId, partNoteLocked } from '../../resources/js/pages/PM/Review/review-contract.ts';

/**
 * Regresi catatan historis: blok "Catatan sebelumnya" hanya boleh tampil saat
 * nilainya berisi, dan renderer Standard memakai predikat bersama
 * `supportsStandardNote`. Keduanya diperiksa dari hasil compile SFC asli supaya
 * template yang mengembalikan fallback kosong (`|| '—'`) tertangkap.
 */
async function loadScript(pagePath) {
    const url = new URL(`../../resources/js/pages/${pagePath}`, import.meta.url);
    // pathname Windows berupa /C:/... ; rapikan agar readFile menerima path biasa.
    const filename = decodeURIComponent(url.pathname).replace(/^\/([A-Za-z]:)/, '$1');
    const { descriptor } = parse(await readFile(filename, 'utf8'), { filename });
    const { content } = compileScript(descriptor, { id: pagePath, inlineTemplate: true });

    return content;
}

test('Show Operator memakai supportsStandardNote untuk memilih renderer', async () => {
    const content = await loadScript('PM/Executor/Show.vue');

    assert.match(content, /_unref\(supportsStandardNote\)\(standard\)/, 'gate renderer harus memakai predikat bersama');
    assert.match(content, /_createBlock\(LegacyStandardCard/, 'renderer legacy tetap tersedia untuk Standard tanpa note');
});

test('Show Operator menyembunyikan catatan historis kosong', async () => {
    const source = await readFile(new URL('../../resources/js/pages/PM/Executor/Show.vue', import.meta.url), 'utf8');

    assert.ok(
        source.includes('v-if="partNoteLocked(activePart, notesContract) && hasHistoricalNote(activePart.note)"'),
        'catatan historis hanya tampil bila berisi dan memakai kontrak catatan',
    );
    assert.equal(source.includes('activePart.note || "—"'), false, 'tidak boleh ada fallback strip untuk catatan kosong');
});

test('Show Operator memakai placeholder non-editable untuk Part terkunci tanpa catatan', async () => {
    const content = await loadScript('PM/Executor/Show.vue');

    // Placeholder div memastikan Part terkunci kosong tidak jatuh ke textarea.
    assert.match(content, /part-note__empty/, 'placeholder div untuk Part terkunci tanpa catatan');
});

test('Review Edit menyembunyikan catatan Part kosong pada Part terkunci', async () => {
    const source = await readFile(new URL('../../resources/js/pages/PM/Review/Edit.vue', import.meta.url), 'utf8');

    assert.ok(
        source.includes("v-if=\"partNoteIdentity(part) !== null && partNoteLocked(part, notesContract) && (part.partNote ?? '').trim() !== ''\""),
        'read-only note hanya tampil saat berisi teks dan beridentity kontraktual',
    );
    assert.equal(source.includes('part.partNote || "—"'), false, 'tidak boleh ada fallback strip kosong');
});

test('Review Edit menampilkan catatan Part sesuai identitas, isi, dan jenis Standard', async () => {
    const source = await readFile(new URL('../../resources/js/pages/PM/Review/Edit.vue', import.meta.url), 'utf8');
    const block = source.match(/<p\s+v-if="partNoteIdentity\(part\) !== null [\s\S]*?<\/p>\s*<VTextarea[\s\S]*?\/>/);
    assert.ok(block, 'blok catatan Part harus tersedia');
    const render = compile(`<div>${block[0]}</div>`);
    const contextual = { result: { kind: 'contextual' } };
    const legacy = { result: { kind: 'legacyAction' } };

    for (const scenario of [
        { partId: 1, executionPartId: null, notesContract: 'previous', partNote: '', standards: [contextual], history: false, editor: false, draftKey: 1 },
        { partId: 1, executionPartId: null, notesContract: 'previous', partNote: '   ', standards: [contextual], history: false, editor: false, draftKey: 1 },
        { partId: 1, executionPartId: null, notesContract: 'previous', partNote: 'Catatan lama', standards: [contextual], history: true, editor: false, draftKey: 1 },
        { partId: 1, executionPartId: null, notesContract: 'previous', partNote: '', standards: [contextual, legacy], history: false, editor: false, draftKey: 1 },
        { partId: 1, executionPartId: null, notesContract: 'previous', partNote: 'Catatan lama', standards: [contextual, legacy], history: true, editor: false, draftKey: 1 },
        { partId: 1, executionPartId: null, notesContract: 'previous', partNote: 'Catatan lama', standards: [legacy], history: false, editor: true, draftKey: 1 },
        { partId: null, executionPartId: null, notesContract: 'previous', partNote: 'Catatan lama', standards: [legacy], history: false, editor: false, draftKey: 1 },
        { partId: 7, executionPartId: 501, notesContract: 'part_v1', partNote: 'Catatan bagian', standards: [contextual], history: false, editor: true, draftKey: 501 },
        { partId: 7, executionPartId: null, notesContract: 'part_v1', partNote: 'Catatan bagian', standards: [legacy], history: false, editor: false, draftKey: 501 },
    ]) {
        const part = { partId: scenario.partId, executionPartId: scenario.executionPartId, partNote: scenario.partNote, standards: scenario.standards };
        const draft = { partNotes: { [scenario.draftKey]: scenario.partNote } };
        const partNoteIdentity = (candidate) => partNoteId(candidate, scenario.notesContract);
        const app = createSSRApp({
            setup: () => ({ part, partNoteIdentity, notesContract: scenario.notesContract, partNoteLocked, draft, displayError: () => [] }),
            render,
        });
        app.component('VTextarea', {
            props: ['modelValue'],
            setup(props, { emit }) {
                emit('update:modelValue', 'Catatan baru');
                return () => h('textarea', { value: props.modelValue });
            },
        });

        const html = await renderToString(app);
        assert.equal(html.includes('Catatan sebelumnya'), scenario.history, JSON.stringify(scenario));
        assert.equal(html.includes('<textarea'), scenario.editor, JSON.stringify(scenario));
        if (scenario.history) {
            assert.match(html, /Catatan lama/);
        }
        if (scenario.editor) {
            assert.equal(draft.partNotes[scenario.draftKey], 'Catatan baru');
        }
    }
});

test('helper hasHistoricalNote mengabaikan whitespace', async () => {
    const content = await loadScript('PM/Executor/Show.vue');
    const match = content.match(/function hasHistoricalNote\([\s\S]*?\n\}/);
    assert.ok(match, 'helper hasHistoricalNote harus ada');

    const compiled = ts.transpileModule(`${match[0]}\nexport { hasHistoricalNote };`, {
        compilerOptions: { module: ts.ModuleKind.ESNext, target: ts.ScriptTarget.ES2022 },
    }).outputText;
    const { hasHistoricalNote } = await import(`data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`);

    assert.equal(hasHistoricalNote(null), false);
    assert.equal(hasHistoricalNote(undefined), false);
    assert.equal(hasHistoricalNote(''), false);
    assert.equal(hasHistoricalNote('   '), false);
    assert.equal(hasHistoricalNote(' Ganti bearing '), true);
});
