import assert from 'node:assert/strict';
import { registerHooks } from 'node:module';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import ts from 'typescript';

// Komponen memakai `ref` Vue; stub resolusi untuk menyisipkan implementasi ringan
// agar helper request lifecycle bisa diuji tanpa runtime Vue atau Inertia.
registerHooks({
    resolve(specifier, context, next) {
        if (specifier === 'vue') {
            return {
                url: 'data:text/javascript,export function ref(initial){return { value: initial };};',
                shortCircuit: true,
            };
        }
        return next(specifier, context);
    },
});

const source = await readFile(new URL('../../resources/js/pages/Breakdown/machine-picker-request.ts', import.meta.url), 'utf8');
const compiled = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.ESNext, target: ts.ScriptTarget.ES2022 },
}).outputText;
const { createPickerRequestLifecycle } = await import(`data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`);

/**
 * Sinyal request palsu: token cancel dan onFinish dipasangkan seperti perilaku
 * Inertia nyata saat request di-abort (cancel memanggil onFinish request).
 */
function makeFakeRequest() {
    let fired = false;
    let finishHook = null;
    return {
        token: { cancel: () => { fired = true; finishHook?.(); }, fired: () => fired },
        finish: () => finishHook?.(),
        wire: (callbacks) => {
            finishHook = callbacks.onFinish;
            callbacks.onCancelToken({
                cancel: () => {
                    fired = true;
                    callbacks.onFinish();
                },
            });
        },
    };
}

test('request baru membatalkan request picker sebelumnya lewat token Inertia', () => {
    const lifecycle = createPickerRequestLifecycle();
    const oldRequest = makeFakeRequest();
    const currentRequest = makeFakeRequest();

    lifecycle.run(oldRequest.wire);
    assert.equal(lifecycle.loading.value, true);
    assert.equal(oldRequest.token.fired(), false);

    // Request baru menggerakkan lifecycle; request lama dibatalkan lewat token-nya.
    lifecycle.run(currentRequest.wire);
    assert.equal(oldRequest.token.fired(), true);
    assert.equal(currentRequest.token.fired(), false);
    assert.equal(lifecycle.loading.value, true);
});

test('callback request lama tidak menimpa loading request terbaru', () => {
    const lifecycle = createPickerRequestLifecycle();
    const oldRequest = makeFakeRequest();
    const currentRequest = makeFakeRequest();

    lifecycle.run(oldRequest.wire);
    lifecycle.run(currentRequest.wire);

    // onFinish request yang sudah kedaluwarsa diabaikan; hanya request aktif boleh menulis.
    oldRequest.finish();
    assert.equal(lifecycle.loading.value, true);

    currentRequest.finish();
    assert.equal(lifecycle.loading.value, false);
});

test('dispose membatalkan request aktif dan membersihkan loading', () => {
    const lifecycle = createPickerRequestLifecycle();
    const activeRequest = makeFakeRequest();

    lifecycle.run(activeRequest.wire);
    lifecycle.dispose();

    assert.equal(activeRequest.token.fired(), true);
    assert.equal(lifecycle.loading.value, false);
});

test('loading kembali ke false saat request aktif selesai', () => {
    const lifecycle = createPickerRequestLifecycle();
    const request = makeFakeRequest();

    lifecycle.run(request.wire);
    assert.equal(lifecycle.loading.value, true);

    request.finish();
    assert.equal(lifecycle.loading.value, false);
});
