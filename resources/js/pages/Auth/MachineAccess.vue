<script setup lang="ts">
import { computed, shallowRef } from 'vue';
import { Head, usePage } from '@inertiajs/vue3';
import OperatorLayout from '../../layouts/OperatorLayout.vue';
import { useMachineQrScanner, type ScannerVideo } from './useMachineQrScanner';
import type { AuthProps } from '../../types';

/**
 * Props Akses Mesin dideklarasikan lokal agar types.ts bersama tidak menjadi
 * write scope bersama antara Jalur A dan Jalur B.
 */
const props = defineProps<{
    actorName: string | null;
    role: string | null;
    flash: { success: string | null; error: string | null };
}>();

const page = usePage();
const auth = computed<AuthProps>(() => (page.props as { auth?: AuthProps }).auth ?? { name: props.actorName, role: props.role });
const csrfToken = computed(() => document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '');
const serverErrors = computed<Record<string, string>>(() => (page.props as { errors?: Record<string, string> }).errors ?? {});

const formError = computed(() => serverErrors.value.machine_code ?? null);
const flashError = computed(() => props.flash.error?.trim() || null);
const flashSuccess = computed(() => props.flash.success?.trim() || null);

// Error kode mesin harus tampil di dekat field, jadi tab Kode Mesin dibuka
// otomatis ketika server mengembalikan validasi. Fallback manual selalu tersedia.
const activeTab = shallowRef<'scan' | 'code'>(formError.value !== null ? 'code' : 'scan');
const machineCode = shallowRef('');
const video = shallowRef<ScannerVideo | null>(null);

const { scanning, starting, status, start, reset } = useMachineQrScanner({
    video,
    onDecoded: (targetUrl) => {
        window.location.assign(targetUrl);
    },
});

const scanActive = computed(() => scanning.value || starting.value);

function openScannerTab(): void {
    activeTab.value = 'scan';
}

function openCodeTab(): void {
    reset();
    activeTab.value = 'code';
}

// Satu tombol mengelola siklus kamera; reset membatalkan izin yang masih
// tertunda tanpa menyalakan stream setelahnya.
function toggleScan(): void {
    if (scanActive.value) {
        reset();
        return;
    }
    void start();
}
</script>

<template>
    <Head title="Akses Mesin" />
    <OperatorLayout :auth="auth" context="Akses Mesin">
        <div class="access-page">
            <header class="access-intro">
                <h1>Akses Mesin</h1>
                <p>Scan QR Code atau masukkan kode mesin untuk memulai sesi operator.</p>
            </header>

            <VAlert v-if="flashSuccess" type="success" variant="tonal" role="status" class="access-alert">{{ flashSuccess }}</VAlert>
            <VAlert v-else-if="flashError" type="error" variant="tonal" role="alert" class="access-alert">{{ flashError }}</VAlert>

            <VTabs v-model="activeTab" class="access-tabs">
                <VTab value="scan" @click="openScannerTab">
                    <VIcon icon="mdi-qrcode-scan" start aria-hidden="true" />Scan QR
                </VTab>
                <VTab value="code" @click="openCodeTab">
                    <VIcon icon="mdi-pound" start aria-hidden="true" />Kode Mesin
                </VTab>
            </VTabs>

            <VWindow v-model="activeTab" class="access-window">
                <VWindowItem value="scan">
                    <VCard variant="flat" class="access-card">
                        <div class="scanner-frame">
                            <video
                                ref="video"
                                class="scanner-video"
                                :class="{ 'scanner-video--idle': !scanning }"
                                autoplay
                                muted
                                playsinline
                                aria-label="Pratinjau kamera pemindai QR"
                            ></video>
                            <div v-if="!scanning" class="scanner-placeholder" aria-hidden="true">
                                <VIcon icon="mdi-qrcode" size="64" />
                            </div>
                            <p class="scanner-hint">{{ scanActive ? 'Arahkan QR code ke area kamera' : 'Pratinjau kamera' }}</p>
                        </div>

                        <VBtn color="primary" size="large" block class="scanner-button" @click="toggleScan">
                            {{ scanActive ? 'Hentikan Scan' : 'Mulai Scan' }}
                        </VBtn>
                        <p class="scanner-status" role="status">{{ status }}</p>
                    </VCard>
                </VWindowItem>

                <VWindowItem value="code">
                    <VCard variant="flat" class="access-card">
                        <!-- Form POST biasa + CSRF mempertahankan kontrak server; bukan API baru. -->
                        <form action="/machine-access" method="POST" class="code-form" novalidate>
                            <input type="hidden" name="_token" :value="csrfToken">
                            <VTextField
                                id="machine_code"
                                v-model="machineCode"
                                name="machine_code"
                                label="Kode Mesin"
                                hint="Contoh: UC-001"
                                autocomplete="off"
                                autocapitalize="characters"
                                :error="formError !== null"
                                :error-messages="formError !== null ? [formError] : []"
                                hide-details="auto"
                                class="code-field"
                            />
                            <VBtn type="submit" color="primary" size="large" block>Buka Mesin</VBtn>
                        </form>
                        <p class="scanner-status">Kode mesin dapat dibaca pada label panel mesin.</p>
                    </VCard>
                </VWindowItem>
            </VWindow>
        </div>
    </OperatorLayout>
</template>

<style scoped>
.access-page {
    max-width: 30rem;
    margin: 0 auto;
    padding: 20px 16px 96px;
}

.access-intro h1 {
    margin: 0;
    font-size: 1.85rem;
    line-height: 1.15;
    font-weight: 650;
    letter-spacing: -0.02em;
}

.access-intro p {
    margin: 6px 0 0;
    color: rgb(var(--v-theme-navigation-text));
    font-size: 1rem;
    line-height: 1.5;
}

.access-alert {
    margin-top: 16px;
}

.access-tabs {
    margin-top: 20px;
}

.access-window {
    margin-top: 4px;
}

.access-card {
    padding: 16px;
    border-radius: 16px;
}

.scanner-frame {
    position: relative;
    display: flex;
    /* Rasio 4:3 dengan batas tinggi viewport menjaga tombol Mulai Scan dan
       tab Kode Mesin tetap terjangkau pada layar pendek. */
    aspect-ratio: 4 / 3;
    max-height: min(48vh, 22rem);
    align-items: center;
    justify-content: center;
    overflow: hidden;
    border: 1px solid rgb(var(--v-theme-divider));
    border-radius: 12px;
    background: rgb(var(--v-theme-background));
}

.scanner-video {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

/* Video idle tidak menutupi placeholder, sehingga area kamera tetap terbaca. */
.scanner-video--idle {
    display: none;
}

.scanner-placeholder {
    position: absolute;
    inset: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    color: rgb(var(--v-theme-navigation-text));
}

.scanner-hint {
    position: absolute;
    inset: 0 0 auto;
    margin: 0;
    padding: 10px;
    border-bottom: 1px solid rgb(var(--v-theme-divider));
    background: rgb(var(--v-theme-background));
    color: rgb(var(--v-theme-secondary-text));
    font-size: 0.8rem;
    font-weight: 500;
    text-align: center;
}

.scanner-button {
    margin-top: 16px;
}

.scanner-status {
    margin: 12px 0 0;
    color: rgb(var(--v-theme-navigation-text));
    font-size: 0.875rem;
    line-height: 1.45;
    text-align: center;
}

.code-form {
    display: flex;
    flex-direction: column;
    gap: 16px;
}

.code-field :deep(input) {
    text-transform: uppercase;
}

@media (min-width: 720px) {
    .access-page {
        padding-inline: 24px;
    }

    .access-card {
        padding: 20px;
    }
}
</style>
