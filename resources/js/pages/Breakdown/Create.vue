<script setup lang="ts">
import { computed, shallowRef } from 'vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import OperatorLayout from '../../layouts/OperatorLayout.vue';
import MachineIdentityCard from '../../components/MachineIdentityCard.vue';
import type { AuthProps } from '../../types';

/**
 * Props Input Breakdown dideklarasikan lokal agar kontrak halaman Breakdown
 * tetap milik Jalur A. Controller tetap otoritas validasi, media, dan
 * persistensi; halaman ini hanya memanggil endpoint Breakdown existing.
 */
const props = defineProps<{
    machine: { code: string; name: string; location: string; isActive: boolean };
    parts: { id: number; name: string }[];
    tempMedia: { id: string; file_name: string; file_type: string; file_size: number }[];
    storeUrl: string;
    uploadUrl: string;
    backUrl: string;
    flash: { success: string | null; error: string | null };
}>();

const page = usePage();
const auth = computed<AuthProps>(() => (page.props as { auth?: AuthProps }).auth ?? { name: null, role: null });
const serverErrors = computed<Record<string, string>>(() => (page.props as { errors?: Record<string, string> }).errors ?? {});

const partOptions = computed(() => props.parts.map((part) => ({
    title: part.name,
    value: String(part.id),
})));

/** Part "Lainnya" memakai nilai literal `other` sesuai kontrak service existing. */
const partItems = computed(() => [...partOptions.value, { title: 'Lainnya', value: 'other' }]);

const form = useForm({
    part_selection: '',
    custom_part_name: '',
    problem: '',
    breakdown_at: new Date().toLocaleString('sv-SE', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' }).replace(' ', 'T'),
    open_note: '',
    temp_media_ids: props.tempMedia.map((media) => media.id),
});

const isOtherPart = computed(() => form.part_selection === 'other');
const isBusy = computed(() => form.processing || isUploading.value);

/** Error media berdiri sendiri karena upload temp berjalan di luar useForm submit. */
const uploadError = shallowRef<string | null>(null);
const isUploading = shallowRef(false);
const mediaInput = shallowRef<HTMLInputElement | null>(null);

function fieldError(key: 'part_selection' | 'custom_part_name' | 'problem' | 'breakdown_at' | 'open_note' | 'temp_media_ids'): string | undefined {
    return serverErrors.value[key];
}

function resetMediaPicker(): void {
    if (mediaInput.value) {
        mediaInput.value.value = '';
    }
}

/**
 * Upload media temp memakai endpoint existing agar penyimpanan sementara,
 * nama file, dan pembersihan session media tetap ditangani controller.
 */
async function uploadMedia(file: File): Promise<void> {
    uploadError.value = null;
    isUploading.value = true;

    const payload = new FormData();
    payload.append('media_file', file);
    payload.append('machine_code', props.machine.code);

    try {
        const response = await fetch(props.uploadUrl, {
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '',
                'X-Requested-With': 'XMLHttpRequest',
                Accept: 'application/json',
            },
            body: payload,
        });

        const body = (await response.json().catch(() => null)) as { media?: { id: string }; message?: string; errors?: Record<string, string[]> } | null;

        if (!response.ok) {
            throw new Error(body?.errors?.media_file?.[0] ?? body?.message ?? 'Upload media gagal. Silakan coba lagi.');
        }

        if (body?.media?.id) {
            form.temp_media_ids.push(body.media.id);
        }
    } catch (error) {
        uploadError.value = error instanceof Error ? error.message : 'Upload media gagal. Silakan coba lagi.';
    } finally {
        isUploading.value = false;
        resetMediaPicker();
    }
}

async function onMediaChange(event: Event): Promise<void> {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];

    if (file) {
        await uploadMedia(file);
    }
}

function openMediaPicker(): void {
    if (isBusy.value) {
        return;
    }

    mediaInput.value?.click();
}

function removeTempMedia(mediaId: string): void {
    uploadError.value = null;
    form.temp_media_ids = form.temp_media_ids.filter((id) => id !== mediaId);
}

function submit(): void {
    if (form.processing) {
        return;
    }

    form.post(props.storeUrl, { preserveScroll: true });
}
</script>

<template>
    <Head title="Input Breakdown" />
    <OperatorLayout :auth="auth" :context="machine.code">
        <div class="breakdown-page">
            <header class="breakdown-page__header">
                <VBtn :href="backUrl" icon="mdi-arrow-left" variant="text" aria-label="Kembali ke profil mesin" class="breakdown-touch" />
                <div class="breakdown-page__title">
                    <h1>Input Breakdown</h1>
                    <p>Catat kerusakan mesin untuk dilaporkan ke teknisi.</p>
                </div>
            </header>

            <VAlert
                v-if="props.flash.success"
                type="success"
                variant="tonal"
                role="status"
                class="breakdown-alert"
            >{{ props.flash.success }}</VAlert>
            <VAlert
                v-else-if="props.flash.error"
                type="error"
                variant="tonal"
                role="alert"
                class="breakdown-alert"
            >{{ props.flash.error }}</VAlert>

            <MachineIdentityCard
                :name="machine.name"
                :code="machine.code"
                :location="machine.location"
                :is-active="machine.isActive"
            />

            <form class="breakdown-form" novalidate @submit.prevent="submit">
                <div class="breakdown-field">
                    <label class="breakdown-field__label" for="part-selection">Part mesin <span class="breakdown-required" aria-hidden="true">*</span></label>
                    <VSelect
                        id="part-selection"
                        v-model="form.part_selection"
                        :items="partItems"
                        item-title="title"
                        item-value="value"
                        label="Pilih bagian mesin"
                        placeholder="Pilih bagian mesin..."
                        :error-messages="fieldError('part_selection')"
                        hide-details="auto"
                        required
                        class="breakdown-field__control"
                    />
                </div>

                <div v-if="isOtherPart" class="breakdown-field">
                    <label class="breakdown-field__label" for="custom-part-name">Nama part lainnya <span class="breakdown-required" aria-hidden="true">*</span></label>
                    <VTextField
                        id="custom-part-name"
                        v-model="form.custom_part_name"
                        label="Tuliskan nama part"
                        placeholder="Tuliskan nama part..."
                        maxlength="100"
                        :error-messages="fieldError('custom_part_name')"
                        hide-details="auto"
                        class="breakdown-field__control"
                    />
                </div>

                <div class="breakdown-field">
                    <label class="breakdown-field__label" for="breakdown-problem">Problem <span class="breakdown-required" aria-hidden="true">*</span></label>
                    <VTextarea
                        id="breakdown-problem"
                        v-model="form.problem"
                        label="Jelaskan problem yang terjadi"
                        placeholder="Jelaskan problem yang terjadi..."
                        rows="3"
                        :error-messages="fieldError('problem')"
                        hide-details="auto"
                        required
                        class="breakdown-field__control"
                    />
                </div>

                <div class="breakdown-field">
                    <label class="breakdown-field__label" for="breakdown-at">Tanggal &amp; jam kejadian <span class="breakdown-required" aria-hidden="true">*</span></label>
                    <VTextField
                        id="breakdown-at"
                        v-model="form.breakdown_at"
                        type="datetime-local"
                        label="Waktu kejadian breakdown"
                        :error-messages="fieldError('breakdown_at')"
                        hide-details="auto"
                        required
                        class="breakdown-field__control"
                    />
                </div>

                <div class="breakdown-field">
                    <label class="breakdown-field__label" for="breakdown-note">Catatan <span class="breakdown-optional">(opsional)</span></label>
                    <VTextarea
                        id="breakdown-note"
                        v-model="form.open_note"
                        label="Tambahkan catatan jika diperlukan"
                        placeholder="Tambahkan catatan jika diperlukan..."
                        rows="2"
                        :error-messages="fieldError('open_note')"
                        hide-details="auto"
                        class="breakdown-field__control"
                    />
                </div>

                <div class="breakdown-field">
                    <p class="breakdown-field__label">Upload foto atau video <span class="breakdown-optional">(opsional)</span></p>

                    <input
                        ref="mediaInput"
                        type="file"
                        accept="image/*,video/*"
                        class="breakdown-media-input"
                        aria-label="Pilih foto atau video breakdown"
                        @change="onMediaChange"
                    />

                    <button
                        type="button"
                        class="breakdown-upload"
                        :disabled="isBusy"
                        :aria-busy="isUploading ? 'true' : 'false'"
                        @click="openMediaPicker"
                    >
                        <span v-if="isUploading">
                            <VIcon icon="mdi-loading" class="breakdown-upload__spin" aria-hidden="true" />
                            Mengunggah...
                        </span>
                        <span v-else>
                            <VIcon icon="mdi-tray-arrow-down" aria-hidden="true" />
                            Upload foto atau video
                        </span>
                    </button>

                    <p v-if="uploadError || fieldError('temp_media_ids')" class="breakdown-field__error" role="alert">
                        {{ uploadError ?? fieldError('temp_media_ids') }}
                    </p>

                    <ul v-if="props.tempMedia.length > 0" class="breakdown-media-list">
                        <li v-for="media in props.tempMedia" :key="media.id" class="breakdown-media-item">
                            <div class="breakdown-media-item__info">
                                <p class="breakdown-media-item__name">{{ media.file_name }}</p>
                                <p class="breakdown-media-item__meta">
                                    {{ media.file_type.toUpperCase() }} · {{ (media.file_size / 1024 / 1024).toFixed(2) }} MB
                                </p>
                            </div>
                            <VBtn
                                variant="text"
                                size="small"
                                color="error"
                                :disabled="isBusy"
                                @click="removeTempMedia(media.id)"
                            >Hapus</VBtn>
                        </li>
                    </ul>
                </div>

                <div class="breakdown-actions">
                    <VBtn
                        :href="backUrl"
                        variant="outlined"
                        color="primary"
                        size="large"
                        class="breakdown-touch"
                    >Batal</VBtn>
                    <VBtn
                        type="submit"
                        color="primary"
                        size="large"
                        :loading="form.processing"
                        :disabled="isBusy"
                        class="breakdown-touch"
                    >Submit Breakdown</VBtn>
                </div>
            </form>
        </div>
    </OperatorLayout>
</template>

<style scoped>
.breakdown-page {
    max-width: 42rem;
    margin: 0 auto;
    padding: 16px 16px 40px;
}

.breakdown-page__header {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    margin-bottom: 16px;
}

.breakdown-page__title {
    min-width: 0;
    flex: 1 1 auto;
}

.breakdown-page__title h1 {
    margin: 0;
    font-size: 1.35rem;
    line-height: 1.25;
    font-weight: 650;
    overflow-wrap: anywhere;
}

.breakdown-page__title p {
    margin: 4px 0 0;
    color: rgb(var(--v-theme-navigation-text));
    font-size: 0.925rem;
}

.breakdown-touch {
    min-width: 44px;
    min-height: 44px;
}

.breakdown-alert {
    margin-bottom: 12px;
}

.breakdown-form {
    display: flex;
    flex-direction: column;
    gap: 16px;
    margin-top: 16px;
}

.breakdown-field {
    display: flex;
    flex-direction: column;
    gap: 6px;
    min-width: 0;
}

.breakdown-field__label {
    margin: 0;
    font-size: 0.9rem;
    font-weight: 600;
}

.breakdown-field__control {
    width: 100%;
}

.breakdown-required {
    color: rgb(var(--v-theme-error));
}

.breakdown-optional {
    color: rgb(var(--v-theme-navigation-text));
    font-weight: 500;
}

.breakdown-media-input {
    position: absolute;
    width: 1px;
    height: 1px;
    padding: 0;
    margin: -1px;
    overflow: hidden;
    clip: rect(0, 0, 0, 0);
    white-space: nowrap;
    border: 0;
}

.breakdown-upload {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    width: 100%;
    min-height: 52px;
    padding: 12px 16px;
    border: 1px dashed rgb(var(--v-theme-divider));
    border-radius: 12px;
    background: rgb(var(--v-theme-background));
    color: rgb(var(--v-theme-navigation-text));
    font-size: 0.9rem;
    font-weight: 600;
    cursor: pointer;
    transition: border-color 0.15s ease, background-color 0.15s ease;
}

.breakdown-upload:hover:not(:disabled) {
    border-color: rgb(var(--v-theme-primary));
    background: rgb(var(--v-theme-selected-surface));
}

.breakdown-upload:disabled {
    opacity: 0.6;
    cursor: not-allowed;
}

.breakdown-upload__spin {
    animation: breakdown-upload-spin 0.9s linear infinite;
}

@keyframes breakdown-upload-spin {
    to {
        transform: rotate(360deg);
    }
}

.breakdown-field__error {
    margin: 0;
    color: rgb(var(--v-theme-error));
    font-size: 0.825rem;
}

.breakdown-media-list {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin: 8px 0 0;
    padding: 0;
    list-style: none;
}

.breakdown-media-item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 10px 12px;
    border: 1px solid rgb(var(--v-theme-divider));
    border-radius: 12px;
    background: rgb(var(--v-theme-surface));
}

.breakdown-media-item__info {
    min-width: 0;
}

.breakdown-media-item__name {
    margin: 0;
    font-size: 0.875rem;
    font-weight: 600;
    overflow-wrap: anywhere;
}

.breakdown-media-item__meta {
    margin: 2px 0 0;
    color: rgb(var(--v-theme-navigation-text));
    font-size: 0.75rem;
}

.breakdown-actions {
    position: sticky;
    bottom: 0;
    z-index: 2;
    display: grid;
    grid-template-columns: 1fr;
    gap: 12px;
    padding: 16px 0 4px;
    background: linear-gradient(180deg, rgba(244, 244, 246, 0) 0%, rgb(var(--v-theme-background)) 28%);
}

@media (min-width: 720px) {
    .breakdown-page {
        padding: 24px 24px 48px;
    }

    .breakdown-actions {
        grid-template-columns: 1fr 1fr;
    }
}
</style>
