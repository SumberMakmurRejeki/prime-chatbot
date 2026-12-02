import { onBeforeUnmount, shallowRef, type Ref } from 'vue';
import jsQR from 'jsqr';

/**
 * Pemindai QR Akses Mesin.
 *
 * Composable ini memiliki siklus hidup kamera secara penuh: izin, stream,
 * frame loop, dan cleanup. Decoder memakai jsQR 1.4.0 lokal (bukan CDN).
 * Format QR tetap mengikuti kontrak legacy PRIME: nilai mentah diubah menjadi
 * /qr/<nilai>, path /qr relatif, atau URL http(s) dengan origin PRIME saja.
 * Validasi origin di sini hanyalah lapisan UX; route dan authorization tetap
 * ditegakkan backend.
 */

/** Bentuk minimal elemen video yang dipakai pemindai; test tidak butuh DOM penuh. */
export interface ScannerVideo {
    videoWidth: number;
    videoHeight: number;
    srcObject: MediaStream | null;
    play: () => Promise<void>;
    pause: () => void;
}

export interface ScannerOptions {
    video: Ref<ScannerVideo | null>;
    onDecoded: (targetUrl: string) => void;
    requestStream?: () => Promise<MediaStream>;
}

/** Normalisasi nilai QR mengikuti perilaku Blade legacy. */
const QR_PATH_PATTERN = /^\/qr\/[^/?#]+(?:[?#].*)?$/;

/** Origin PRIME yang dipercaya: origin aplikasi aktif dan target navigasi legacy. */
function trustedOrigins(): string[] {
    if (typeof window === 'undefined' || !window.location?.origin) {
        return [];
    }

    const origins = new Set<string>([window.location.origin]);
    if (typeof document !== 'undefined') {
        const form = document.querySelector<HTMLFormElement>('form[action="/machine-access"]');
        if (form !== null) {
            origins.add(new URL(form.action, window.location.href).origin);
        }
    }

    return [...origins];
}

/**
 * Terjemahkan isi QR menjadi tujuan internal yang aman.
 *
 * Nilai mentah (token QR PRIME) tetap didukung karena itu format yang benar-benar
 * dihasilkan aplikasi. URL absolut hanya diterima bila origin-nya persis salah
 * satu origin PRIME dan path berada di kontrak /qr; selain itu hasil `''` supaya
 * pemanggil menampilkan pesan QR tidak dikenali.
 */
export function toMachineRedirectUrl(rawValue: string): string {
    const value = rawValue.trim();

    if (value === '') {
        return '';
    }

    if (value.startsWith('/qr/')) {
        return QR_PATH_PATTERN.test(value) ? value : '';
    }

    // Path aplikasi selain kontrak QR tidak boleh diperlakukan sebagai token.
    if (value.startsWith('/')) {
        return '';
    }

    if (/^https?:\/\//i.test(value)) {
        let parsed: URL;
        try {
            parsed = new URL(value);
        } catch {
            return '';
        }

        if ((parsed.protocol !== 'http:' && parsed.protocol !== 'https:') || parsed.username !== '' || parsed.password !== '') {
            return '';
        }

        if (!trustedOrigins().includes(parsed.origin)) {
            return '';
        }

        return QR_PATH_PATTERN.test(`${parsed.pathname}${parsed.search}${parsed.hash}`) ? parsed.href : '';
    }

    // Protocol-relative dan skema lain (javascript:, data:, mailto:) tidak pernah
    // menjadi token mesin; hanya nilai mentah tanpa ":" yang boleh di-encode.
    if (value.startsWith('//') || /^[a-z][a-z0-9+.-]*:/i.test(value)) {
        return '';
    }

    return `/qr/${encodeURIComponent(value)}`;
}

export function useMachineQrScanner(options: ScannerOptions) {
    const scanning = shallowRef(false);
    const starting = shallowRef(false);
    const status = shallowRef('Arahkan kamera ke QR Code yang tertempel pada panel mesin.');

    let stream: MediaStream | null = null;
    let frameId: number | null = null;
    let disposed = false;
    // Inkremental setiap start/stop: hasil getUserMedia yang selesai setelah
    // pindah ke tab Kode Mesin tidak boleh menyalakan kamera kembali.
    let attempt = 0;
    let canvas: HTMLCanvasElement | null = null;
    let context: CanvasRenderingContext2D | null = null;

    function setStatus(message: string): void {
        status.value = message;
    }

    function releaseStream(target: MediaStream): void {
        target.getTracks().forEach((track) => track.stop());
    }

    function stop(): void {
        attempt += 1;

        if (frameId !== null) {
            window.cancelAnimationFrame(frameId);
            frameId = null;
        }

        if (stream !== null) {
            releaseStream(stream);
        }
        stream = null;

        const video = options.video.value;
        if (video !== null) {
            video.pause();
            video.srcObject = null;
        }

        scanning.value = false;
        starting.value = false;
    }

    // Canvas dan context dipakai ulang setiap frame agar frame loop tidak
    // mengalokasikan buffer baru terus-menerus.
    function ensureContext(video: ScannerVideo): CanvasRenderingContext2D | null {
        if (typeof document === 'undefined') {
            return null;
        }

        canvas ??= document.createElement('canvas');
        if (video.videoWidth <= 0 || video.videoHeight <= 0) {
            return null;
        }

        canvas.width = video.videoWidth;
        canvas.height = video.videoHeight;
        context ??= canvas.getContext('2d', { willReadFrequently: true });

        return context;
    }

    function scanFrame(): void {
        frameId = null;
        if (!scanning.value || disposed) {
            return;
        }

        const video = options.video.value;
        if (video !== null) {
            const drawingContext = ensureContext(video);
            if (drawingContext !== null) {
                drawingContext.drawImage(video as unknown as CanvasImageSource, 0, 0, video.videoWidth, video.videoHeight);
                const imageData = drawingContext.getImageData(0, 0, video.videoWidth, video.videoHeight);
                const qrValue = (jsQR(imageData.data, imageData.width, imageData.height, { inversionAttempts: 'attemptBoth' })?.data ?? '').trim();

                if (qrValue !== '') {
                    const targetUrl = toMachineRedirectUrl(qrValue);
                    setStatus('QR terdeteksi, membuka halaman...');
                    stop();

                    if (targetUrl !== '') {
                        options.onDecoded(targetUrl);
                    } else {
                        setStatus('QR Code tidak dikenali. Gunakan QR Code mesin PRIME.');
                    }
                    return;
                }
            }
        }

        frameId = window.requestAnimationFrame(scanFrame);
    }

    async function start(): Promise<void> {
        if (scanning.value || starting.value || disposed) {
            return;
        }

        starting.value = true;
        const currentAttempt = ++attempt;
        setStatus('Meminta izin kamera...');

        try {
            const requestStream = options.requestStream
                ?? (() => navigator.mediaDevices.getUserMedia({
                    video: { facingMode: { ideal: 'environment' } },
                    audio: false,
                }));

            const nextStream = await requestStream();

            // Halaman ditinggalkan atau Operator sudah beralih ke input manual:
            // kamera tidak pernah dinyalakan dan stream segera dilepas.
            if (disposed || currentAttempt !== attempt) {
                releaseStream(nextStream);
                return;
            }

            const video = options.video.value;
            if (video === null) {
                releaseStream(nextStream);
                return;
            }

            stream = nextStream;
            video.srcObject = nextStream;

            // play() adalah boundary async terakhir: percobaan lama yang selesai
            // setelah operator memulai percobaan baru tidak boleh menimpa stream,
            // menjalankan frame loop, atau memanggil stop() global.
            await video.play();

            if (disposed || currentAttempt !== attempt) {
                releaseStream(nextStream);
                if (video.srcObject === nextStream) {
                    video.pause();
                    video.srcObject = null;
                }
                return;
            }

            scanning.value = true;
            setStatus('Arahkan QR code ke area kamera.');
            frameId = window.requestAnimationFrame(scanFrame);
        } catch {
            // Gagal pada percobaan lama bukan urusan percobaan aktif.
            if (currentAttempt !== attempt) {
                return;
            }

            setStatus('Kamera tidak dapat diakses. Masukkan kode mesin secara manual.');
            stop();
        } finally {
            if (currentAttempt === attempt) {
                starting.value = false;
            }
        }
    }

    // Beralih ke input manual menghentikan kamera dan mengembalikan petunjuk
    // idle, supaya status pemindai tidak terbaca sebagai arahan aktif.
    function reset(): void {
        stop();
        setStatus('Arahkan kamera ke QR Code yang tertempel pada panel mesin.');
    }

    onBeforeUnmount(() => {
        // Tandai disposed lebih dulu agar stream yang selesai terlambat tetap dihentikan.
        disposed = true;
        stop();
        canvas = null;
        context = null;
    });

    return { scanning, starting, status, start, stop, reset };
}
