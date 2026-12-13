import assert from 'node:assert/strict';
import test from 'node:test';
import { readFile } from 'node:fs/promises';
import jsQR from 'jsqr';
import ts from 'typescript';

/**
 * Composable pemindai bergantung pada Vue dan jsQR. Test ini mengganti kedua
 * import tersebut dengan stub minimal supaya lifecycle dan guard attempt bisa
 * diuji langsung di Node tanpa browser.
 */
const source = await readFile(new URL('../../resources/js/pages/Auth/useMachineQrScanner.ts', import.meta.url), 'utf8');
const withoutImports = source
    .replace(/^import .*from 'vue';$/m, '')
    .replace(/^import jsQR from 'jsqr';$/m, '');
const compiled = ts.transpileModule(
    `const onBeforeUnmount = () => {};\nconst shallowRef = (value) => ({ value });\nconst jsQR = () => null;\n${withoutImports}`,
    { compilerOptions: { module: ts.ModuleKind.ESNext, target: ts.ScriptTarget.ES2022 } },
).outputText;
const { toMachineRedirectUrl, useMachineQrScanner } = await import(
    `data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`
);

// Node tidak punya window; frame loop dihentikan cepat lewat stub ini.
globalThis.window ??= {
    requestAnimationFrame: () => 1,
    cancelAnimationFrame: () => {},
    // Origin PRIME dipakai allowlist redirect; test tidak butuh DOM penuh.
    location: { origin: 'https://prime-google.test', href: 'https://prime-google.test/machine-access' },
};

const createVideo = () => ({
    videoWidth: 640,
    videoHeight: 480,
    srcObject: null,
    play: async () => {},
    pause: () => {},
});

const createDeferred = () => {
    let resolve;
    const promise = new Promise((done) => {
        resolve = done;
    });

    return { promise, resolve };
};

const createStream = () => {
    const tracks = [{ stopped: false, stop() { this.stopped = true; } }];

    return { getTracks: () => tracks, tracks };
};

test('toMachineRedirectUrl mempertahankan format legacy PRIME', () => {
    assert.equal(toMachineRedirectUrl('  https://prime-google.test/qr/ABC  '), 'https://prime-google.test/qr/ABC');
    assert.equal(toMachineRedirectUrl('/qr/ABC'), '/qr/ABC');
    assert.equal(toMachineRedirectUrl('MCH 001'), '/qr/MCH%20001');
    assert.equal(toMachineRedirectUrl('   '), '');
});

test('toMachineRedirectUrl menolak tujuan yang tidak dipercaya', () => {
    // Origin eksternal, host mirip, protocol-relative, credential, dan path luar kontrak QR.
    for (const raw of [
        'https://evil.test/qr/ABC',
        'https://prime-google.test.evil.test/qr/ABC',
        'https://user:pass@prime-google.test/qr/ABC',
        '//evil.test/qr/ABC',
        'javascript:alert(1)',
        'https://prime-google.test/machines/ABC',
        '/machines/ABC',
        '/qr/a/b',
    ]) {
        assert.equal(toMachineRedirectUrl(raw), '', `QR ${raw} harus ditolak`);
    }
});

test('izin kamera yang selesai setelah pindah ke input manual tidak menyalakan kamera', async () => {
    const video = { value: createVideo() };
    const deferred = createDeferred();
    const stream = createStream();
    const scanner = useMachineQrScanner({
        video,
        onDecoded: () => {},
        requestStream: () => deferred.promise,
    });

    const pending = scanner.start();
    assert.equal(scanner.starting.value, true);
    assert.equal(scanner.status.value, 'Meminta izin kamera...');

    // Operator beralih ke tab Kode Mesin sebelum izin kamera dijawab.
    scanner.stop();
    deferred.resolve(stream);
    await pending;

    assert.equal(stream.tracks[0].stopped, true, 'stream terlambat harus langsung dihentikan');
    assert.equal(video.value.srcObject, null, 'kamera tidak boleh terpasang setelah dibatalkan');
    assert.equal(scanner.scanning.value, false);
    assert.equal(scanner.starting.value, false);
    assert.equal(scanner.status.value, 'Meminta izin kamera...', 'status pembatalan tidak menimpa pesan sukses/gagal');
});

test('reset mengembalikan petunjuk idle saat beralih ke input manual', async () => {
    const video = { value: createVideo() };
    const deferred = createDeferred();
    const scanner = useMachineQrScanner({ video, onDecoded: () => {}, requestStream: () => deferred.promise });

    const pending = scanner.start();
    scanner.reset();
    deferred.resolve(createStream());
    await pending;

    assert.equal(scanner.status.value, 'Arahkan kamera ke QR Code yang tertempel pada panel mesin.');
    assert.equal(scanner.scanning.value, false);
    assert.equal(video.value.srcObject, null);
});

test('start berikutnya tetap berjalan setelah percobaan sebelumnya dibatalkan', async () => {
    const video = { value: createVideo() };
    const first = createDeferred();
    const second = createDeferred();
    const attempts = [first.promise, second.promise];
    const scanner = useMachineQrScanner({
        video,
        onDecoded: () => {},
        requestStream: () => attempts.shift(),
    });

    const cancelled = scanner.start();
    scanner.stop();
    first.resolve(createStream());
    await cancelled;

    const active = scanner.start();
    const activeStream = createStream();
    second.resolve(activeStream);
    await active;

    assert.equal(video.value.srcObject, activeStream);
    assert.equal(activeStream.tracks[0].stopped, false);
    assert.equal(scanner.scanning.value, true);
});

test('stop saat video.play() masih pending tidak menyalakan frame loop milik percobaan lama', async () => {
    const video = { value: createVideo() };
    const permission = createDeferred();
    const playing = createDeferred();
    const stream = createStream();
    video.value.play = () => playing.promise;
    const scanner = useMachineQrScanner({ video, onDecoded: () => {}, requestStream: () => permission.promise });

    const pending = scanner.start();
    permission.resolve(stream);
    await Promise.resolve();
    await Promise.resolve();

    // play() belum selesai; operator beralih ke tab Kode Mesin.
    scanner.stop();
    assert.equal(stream.tracks[0].stopped, true);
    assert.equal(video.value.srcObject, null);

    playing.resolve();
    await pending;

    assert.equal(video.value.srcObject, null, 'srcObject percobaan lama tidak boleh terpasang kembali');
    assert.equal(scanner.scanning.value, false);
    assert.equal(scanner.starting.value, false);
});

test('percobaan lama yang gagal setelah percobaan baru aktif tidak menghentikan kamera baru', async () => {
    const video = { value: createVideo() };
    const firstPermission = createDeferred();
    const secondPermission = createDeferred();
    const attempts = [firstPermission.promise, secondPermission.promise];
    const scanner = useMachineQrScanner({ video, onDecoded: () => {}, requestStream: () => attempts.shift() });

    const cancelled = scanner.start();
    scanner.stop();
    firstPermission.resolve(createStream());
    await cancelled;

    const active = scanner.start();
    const activeStream = createStream();
    secondPermission.resolve(activeStream);
    await active;

    // Percobaan A gagal setelah B aktif: status dan stream B tidak boleh berubah.
    await scanner.start();
    assert.equal(video.value.srcObject, activeStream);
    assert.equal(activeStream.tracks[0].stopped, false);
    assert.equal(scanner.scanning.value, true);
});

test('jsQR 1.4.0 mendekode matriks QR PRIME nyata', async () => {
    // Matriks 0/1 dihasilkan sekali dari encoder QR yang sama dengan aplikasi
    // (bacon/bacon-qr-code, 25 modul), lalu diperbesar di sini. Dengan begitu
    // test menjalankan decoder jsQR asli tanpa dependency rasterisasi baru.
    const text = await readFile(new URL('../fixtures/machine-qr.txt', import.meta.url), 'utf8');
    const rows = text.trim().split(/\r?\n/);
    const quiet = 4;
    const scale = 4;
    const size = (rows.length + quiet * 2) * scale;
    const raster = new Uint8ClampedArray(size * size * 4);

    for (let y = 0; y < size; y += 1) {
        const my = Math.floor(y / scale) - quiet;
        for (let x = 0; x < size; x += 1) {
            const mx = Math.floor(x / scale) - quiet;
            const dark = my >= 0 && mx >= 0 && my < rows.length && mx < rows[my].length && rows[my][mx] === '1';
            const offset = (y * size + x) * 4;
            const value = dark ? 0 : 255;
            raster[offset] = value;
            raster[offset + 1] = value;
            raster[offset + 2] = value;
            raster[offset + 3] = 255;
        }
    }

    const decoded = jsQR(raster, size, size, { inversionAttempts: 'attemptBoth' });

    assert.equal(decoded?.data, 'qr-01k9z6r8m3v5c7x2t4b6n8q0sd');
    assert.equal(toMachineRedirectUrl(decoded.data), '/qr/qr-01k9z6r8m3v5c7x2t4b6n8q0sd');
});
