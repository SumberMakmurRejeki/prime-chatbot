import { ref } from 'vue';
import type { Ref } from 'vue';

/**
 * Token Inertia untuk satu request; pemilik fungsi cancel boleh memanggilnya
 * untuk menghentikan request yang masih menggantung.
 */
export interface PickerCancelToken {
    cancel: () => void;
}

/**
 * Callback siklus request picker yang dipakai Inertia. `onCancelToken`
 * mendaftarkan fungsi cancel request aktif, `onFinish` menyatakan request selesai.
 */
export interface PickerVisitCallbacks {
    onCancelToken: (token: PickerCancelToken) => void;
    onFinish: () => void;
}

export interface PickerRequestLifecycle {
    /** State loading yang hanya respons request picker aktif. */
    loading: Ref<boolean>;
    /** Jalankan request picker baru; request picker sebelumnya dibatalkan. */
    run: (visit: (callbacks: PickerVisitCallbacks) => void) => void;
    /** Batalkan request aktif dan bersihkan timer saat komponen dilepas. */
    dispose: () => void;
}

/**
 * Kelola satu request picker pada satu waktu: pembatalan lewat token Inertia
 * milik request itu sendiri (bukan `router.cancelAll()` global), dan callback
 * request lama tidak boleh menimpa loading request terbaru.
 */
export function createPickerRequestLifecycle(): PickerRequestLifecycle {
    const loading = ref(false);
    let cancelActive: (() => void) | null = null;
    let sequence = 0;
    let activeSequence = 0;

    function run(visit: (callbacks: PickerVisitCallbacks) => void): void {
        cancelActive?.();
        const startSequence = ++sequence;
        activeSequence = startSequence;
        loading.value = true;
        visit({
            onCancelToken: (token) => {
                // Adopsi cancel hanya bila request ini masih yang terbaru.
                if (activeSequence === startSequence) {
                    cancelActive = token.cancel;
                }
            },
            onFinish: () => {
                // Respons request yang sudah kedaluwarsa tidak mengubah loading.
                if (activeSequence === startSequence) {
                    loading.value = false;
                }
            },
        });
    }

    function dispose(): void {
        // Request yang dibatalkan belum tentu memicu onFinish; selesaikan loading.
        loading.value = false;
        cancelActive?.();
        cancelActive = null;
    }

    return { loading, run, dispose };
}
