<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, reactive, shallowRef } from 'vue';
import { Head, router, useHttp, usePage } from '@inertiajs/vue3';
import OperatorLayout from '../../../layouts/OperatorLayout.vue';
import StandardCard from './StandardCard.vue';
import {
    allStandards,
    buildExecutorPayload,
    createExecutorForm,
    executorProgress,
    isStandardComplete,
    pendingMaintenanceStandards,
} from './executor-form';
import type { ExecutorFormState, ExecutorPayload } from './executor-form';
import type { AuthProps, ExecutorMedia, ExecutorPart, ExecutorProps, ExecutorStandard } from '../../../types';

const props = defineProps<ExecutorProps>();

const page = usePage();
const auth = computed<AuthProps>(() => {
    const shared = (page.props as { auth?: AuthProps }).auth;

    return shared ?? { name: null, role: null };
});

const mode = props.mode;
const machine = props.machine;
const execution = props.execution;
const checksheet = props.checksheet;
const scheduledDate = props.scheduledDate;

/**
 * Tanggal jadwal datang sebagai ISO dari server. Operator membaca format
 * Indonesia, bukan string mentah 2026-12-01.
 */
const formatDate = (value: string | null | undefined): string => {
    if (value === null || value === undefined || value === '') {
        return '—';
    }
    const parsed = new Date(`${value}T00:00:00`);

    return Number.isNaN(parsed.getTime())
        ? value
        : parsed.toLocaleDateString('id-ID', { day: '2-digit', month: 'short', year: 'numeric' });
};

// Status teknis backend tidak ditampilkan mentah kepada Operator.
const statusLabel = computed<string | null>(() => {
    const status = execution?.status;
    if (!status) {
        return null;
    }

    return {
        in_progress: 'Sedang dikerjakan',
        waiting_review: 'Menunggu Review',
        approved: 'Disetujui',
        draft: 'Draft',
    }[status] ?? 'Sedang dikerjakan';
});
const expectedOccurrenceId = props.expectedOccurrenceId;
const startUrl = props.startUrl;
const draftUrl = props.draftUrl;
const submitUrl = props.submitUrl;
const uploadUrl = props.uploadUrl;
const mediaDeleteUrlTemplate = props.mediaDeleteUrlTemplate;
const returnUrl = props.returnUrl;
const showUrl = props.showUrl;

// Halaman preview hanya membawa ringkasan Part; form dibangun saat execution
// beku sudah tersedia agar tidak ada input yang menargetkan Standard master.
const parts = computed(() => (mode === 'execution' ? (props.parts as ExecutorPart[]) : []));
const standards = computed(() => allStandards(parts.value));
const form = reactive<ExecutorFormState>(createExecutorForm(parts.value));

// Media dokumentasi V2 disimpan sebagai state lokal per item agar unggah/hapus
// tidak memicu reload Inertia yang dapat membuang isian form yang belum disimpan.
const mediaByItem = reactive<Record<string, ExecutorMedia[]>>({});
const historicalByPart = reactive<Record<string, ExecutorMedia[]>>({});
const unassignedMedia = reactive<(ExecutorMedia & { partNameSnapshot: string | null })[]>([
    ...(props.unassignedMedia ?? []),
]);
const mediaErrors = reactive<Record<string, string>>({});
const mediaBusyKey = shallowRef<string | null>(null);

for (const part of parts.value) {
    historicalByPart[part.key] = [...(part.historicalMedia ?? [])];
    for (const standard of part.standards) {
        mediaByItem[String(standard.id)] = [...(standard.media ?? [])];
    }
}
const activePartKey = shallowRef(parts.value[0]?.key ?? '');
const activePart = computed(() => parts.value.find((part) => part.key === activePartKey.value) ?? parts.value[0]);
const partIndex = computed(() => Math.max(0, parts.value.findIndex((part) => part.key === activePart.value?.key)));
const hasMultipleParts = computed(() => parts.value.length > 1);
const isLastPart = computed(() => partIndex.value >= parts.value.length - 1);

const busy = shallowRef(false);
const stale = shallowRef(false);
const errorMessage = shallowRef(props.flash.error ?? '');
const statusMessage = shallowRef(props.flash.success ?? '');
const draftSavedAt = shallowRef<string | null>(null);
const revision = shallowRef(props.execution?.revision ?? 0);
const confirmingSubmit = shallowRef(false);
const dirty = shallowRef(false);
const http = useHttp({});

const mediaMutationActive = computed(() => mediaBusyKey.value !== null);
const mediaDisabled = computed(() => busy.value || stale.value || mediaMutationActive.value || execution === null);
const activeHistoricalMedia = computed(() => historicalByPart[activePart.value?.key ?? ''] ?? []);
const mediaErrorFor = (standard: ExecutorStandard): string | null => mediaErrors[String(standard.id)] ?? null;

const completedCount = computed(() => standards.value.filter((standard) => isStandardComplete(standard, form)).length);
const requiredCount = computed(() => standards.value.filter((standard) => standard.required).length);
const requiredCompleted = computed(() => standards.value.filter((standard) => standard.required && isStandardComplete(standard, form)).length);
const progress = computed(() => executorProgress(requiredCount.value, requiredCompleted.value));

// useHttp menganggap argumen kedua sebagai opsi request, bukan body; payload
// dikirim lewat transform supaya kontrak JSON/multipart tetap terbentuk.
async function postJson(url: string, payload: ExecutorPayload | Record<string, unknown>): Promise<unknown> {
    http.clearErrors();
    http.transform(() => payload);
    try {
        return await http.post(url);
    } finally {
        http.transform((data) => data);
    }
}


function errorFor(standard: ExecutorStandard): string | null {
    const errors = http.errors as Record<string, string>;
    return errors[`execution_number.${standard.id}`]
        ?? errors[`execution_contextual.${standard.id}`]
        ?? errors[`execution_contextual.${standard.id}.condition_action_id`]
        ?? errors[`execution_contextual.${standard.id}.maintenance`]
        ?? errors[`execution_action.${standard.id}`]
        ?? errors[`standard_notes.${standard.id}`]
        ?? null;
}

/** useHttp menandai 422 lewat hasErrors, bukan exception; return true saat gagal. */
function consumeValidationErrors(): boolean {
    if (! http.hasErrors) {
        return false;
    }
    const keys = Object.keys(http.errors as Record<string, string>);
    const first = keys[0];
    errorMessage.value = first ? (http.errors as Record<string, string>)[first] : 'Data PM belum lengkap.';
    focusFirstError(first);
    return true;
}

// Validasi gagal harus membawa Operator ke Part dan Standard yang bermasalah,
// bukan hanya menampilkan pesan global di bagian atas.
function focusFirstError(field: string | undefined): void {
    if (field === undefined) {
        return;
    }
    const standardId = field.match(/\.(\d+)(?:\.|$)/)?.[1];
    if (standardId === undefined) {
        return;
    }
    const part = parts.value.find((candidate) => candidate.standards.some((standard) => String(standard.id) === standardId));
    if (part !== undefined) {
        activePartKey.value = part.key;
    }
    void nextTick(() => {
        (document.getElementById(`standard-${standardId}-input`) ?? document.getElementById(`standard-${standardId}-card`))?.focus();
    });
}

function markDirty(): void {
    dirty.value = true;
}

function updateNumber(key: string, value: string): void {
    if (stale.value) { return; }
    form.numbers[key] = value;
    markDirty();
}

function updateContextual(key: string, value: NonNullable<ExecutorFormState['contextual'][string]>): void {
    if (stale.value) { return; }
    form.contextual[key] = value;
    markDirty();
}

function updateAction(key: string, value: string | string[]): void {
    if (stale.value) { return; }
    form.actions[key] = value;
    if (Array.isArray(value) && value.length === 0) {
        form.cleared[key] = true;
    } else {
        delete form.cleared[key];
    }
    markDirty();
}

function updateStandardNote(key: string, value: string): void {
    if (stale.value) { return; }
    form.standardNotes[key] = value;
    markDirty();
}

async function saveDraft(): Promise<void> {
    if (busy.value || mediaMutationActive.value || stale.value || draftUrl === null || execution === null) { return; }
    busy.value = true;
    errorMessage.value = '';
    try {
        const response = await postJson(draftUrl, buildExecutorPayload(parts.value, form, execution.id, revision.value));
        if (consumeValidationErrors()) { return; }
        const nextRevision = readRevision(response);
        if (nextRevision === null) {
            stale.value = true;
            errorMessage.value = 'Respons Draft tidak valid. Muat ulang halaman sebelum melanjutkan.';
            return;
        }
        revision.value = nextRevision;
        draftSavedAt.value = new Date().toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });
        dirty.value = false;
        statusMessage.value = 'Draft tersimpan.';
    } catch (error) {
        handleFailure(error);
    } finally {
        busy.value = false;
    }
}

function readRevision(response: unknown): number | null {
    const payload = response as { execution?: { revision?: unknown } } | null;
    return typeof payload?.execution?.revision === 'number' && Number.isInteger(payload.execution.revision) ? payload.execution.revision : null;
}

function handleFailure(error: unknown): void {
    const response = (error as { response?: { status?: number } }).response;
    if (response?.status === 409) {
        stale.value = true;
        errorMessage.value = 'Data PM telah berubah. Muat ulang halaman sebelum melanjutkan.';
        dirty.value = true;
        return;
    }
    errorMessage.value = 'Permintaan gagal diproses. Periksa koneksi lalu coba lagi.';
}

const pendingMaintenance = computed(() => pendingMaintenanceStandards(parts.value, form.contextual));
async function requestSubmit(): Promise<void> {
    if (mediaMutationActive.value) { return; }
    if (pendingMaintenance.value.length > 0) { confirmingSubmit.value = true; return; }
    await performSubmit(false);
}

async function performSubmit(confirmMaintenanceNone: boolean): Promise<void> {
    if (busy.value || mediaMutationActive.value || stale.value || submitUrl === null || execution === null) { return; }
    busy.value = true;
    errorMessage.value = '';
    try {
        const response = await postJson(submitUrl, { ...buildExecutorPayload(parts.value, form, execution.id, revision.value), confirm_maintenance_none: confirmMaintenanceNone });
        if (consumeValidationErrors()) { confirmingSubmit.value = false; return; }
        if (readRevision(response) === null) {
            stale.value = true;
            errorMessage.value = 'Respons Submit tidak valid. Muat ulang halaman sebelum melanjutkan.';
            return;
        }
        dirty.value = false;
        window.location.assign(returnUrl);
    } catch (error) {
        handleFailure(error);
    } finally {
        busy.value = false;
    }
}

async function startExecution(): Promise<void> {
    if (busy.value || stale.value || startUrl === null) { return; }
    busy.value = true;
    errorMessage.value = '';
    try {
        const response = await postJson(startUrl, { expected_occurrence_id: expectedOccurrenceId });
        if (consumeValidationErrors()) { return; }
        if (readRevision(response) === null) { errorMessage.value = 'Respons Mulai PM tidak valid.'; return; }
        router.get(showUrl);
    } catch (error) {
        handleFailure(error);
    } finally {
        busy.value = false;
    }
}

/** Pesan error media melekat pada item; error form jawaban tidak boleh tercampur. */
function mediaFailureMessage(payload: Record<string, unknown>, fallback: string): string {
    const errors = payload.errors;
    if (errors !== null && typeof errors === 'object') {
        for (const key of ['execution_item_id', 'media_file', 'media_files', 'media', 'execution_id', 'part_id', 'machine']) {
            const value = (errors as Record<string, unknown>)[key];
            const message = Array.isArray(value) ? value[0] : value;
            if (typeof message === 'string' && message !== '') {
                return message;
            }
        }
        return fallback;
    }

    return typeof payload.message === 'string' && payload.message !== '' ? payload.message : fallback;
}

function csrfToken(): string {
    const meta = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]');
    if (meta?.content) {
        return meta.content;
    }
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

function mediaHeaders(contentType?: string): Record<string, string> {
    const headers: Record<string, string> = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    };
    const token = csrfToken();
    if (token !== '') {
        headers['X-CSRF-TOKEN'] = token;
    }
    if (contentType !== undefined) {
        headers['Content-Type'] = contentType;
    }

    return headers;
}

async function readJson(response: Response): Promise<Record<string, unknown>> {
    try {
        const payload: unknown = await response.json();

        return payload !== null && typeof payload === 'object' ? payload as Record<string, unknown> : {};
    } catch {
        return {};
    }
}

function isExecutorMedia(value: unknown): value is ExecutorMedia {
    if (value === null || typeof value !== 'object') {
        return false;
    }
    const media = value as Partial<ExecutorMedia>;

    return typeof media.id === 'number'
        && typeof media.fileName === 'string'
        && (media.fileType === 'photo' || media.fileType === 'video')
        && typeof media.fileSize === 'number'
        && typeof media.url === 'string';
}

/**
 * Satu mutasi media pada satu waktu. Identitas respons wajib cocok dengan item
 * yang meminta agar media tidak pernah masuk ke daftar Standard lain.
 */
async function uploadStandardMedia(standard: ExecutorStandard, file: File): Promise<void> {
    const itemKey = String(standard.id);
    if (mediaBusyKey.value !== null || busy.value || stale.value || execution === null) {
        return;
    }

    mediaBusyKey.value = itemKey;
    delete mediaErrors[itemKey];
    try {
        const body = new FormData();
        body.append('execution_id', String(execution.id));
        body.append('execution_item_id', itemKey);
        body.append('media_file', file);

        const response = await fetch(uploadUrl, {
            method: 'POST',
            headers: mediaHeaders(),
            body,
        });
        const payload = await readJson(response);

        if (!response.ok) {
            mediaErrors[itemKey] = mediaFailureMessage(payload, 'Media gagal diunggah. Coba lagi.');
            return;
        }

        const media = payload.media;
        if (payload.executionId !== execution.id || payload.executionItemId !== standard.id || !isExecutorMedia(media)) {
            mediaErrors[itemKey] = 'Respons unggah media tidak valid. Muat ulang halaman sebelum melanjutkan.';
            return;
        }

        mediaByItem[itemKey] = [media, ...(mediaByItem[itemKey] ?? [])];
    } catch {
        mediaErrors[itemKey] = 'Media gagal diunggah. Periksa koneksi lalu coba lagi.';
    } finally {
        if (mediaBusyKey.value === itemKey) {
            mediaBusyKey.value = null;
        }
    }
}

async function deleteStandardMedia(standard: ExecutorStandard, mediaId: number): Promise<void> {
    const itemKey = String(standard.id);
    if (mediaBusyKey.value !== null || busy.value || stale.value || execution === null) {
        return;
    }

    mediaBusyKey.value = itemKey;
    delete mediaErrors[itemKey];
    try {
        const response = await fetch(mediaDeleteUrlTemplate.replace('__MEDIA_ID__', String(mediaId)), {
            method: 'DELETE',
            headers: mediaHeaders('application/json'),
            body: JSON.stringify({ execution_id: execution.id }),
        });

        if (!response.ok) {
            const payload = await readJson(response);
            mediaErrors[itemKey] = mediaFailureMessage(payload, 'Media gagal dihapus. Coba lagi.');
            return;
        }

        mediaByItem[itemKey] = (mediaByItem[itemKey] ?? []).filter((media) => media.id !== mediaId);
    } catch {
        mediaErrors[itemKey] = 'Media gagal dihapus. Periksa koneksi lalu coba lagi.';
    } finally {
        if (mediaBusyKey.value === itemKey) {
            mediaBusyKey.value = null;
        }
    }
}



// Part berikutnya adalah aksi utama agar Operator tidak perlu memilih Submit
// ketika pemeriksaan masih berlanjut; Submit hanya muncul di Part terakhir.
function goToNextPart(): void {
    activePartKey.value = parts.value[partIndex.value + 1]?.key ?? activePart.value?.key ?? '';
}

function goToPreviousPart(): void {
    activePartKey.value = parts.value[partIndex.value - 1]?.key ?? activePart.value?.key ?? '';
}

function confirmUnsavedChanges(event: BeforeUnloadEvent): void {
    if (!dirty.value) { return; }
    event.preventDefault();
    event.returnValue = '';
}

window.addEventListener('beforeunload', confirmUnsavedChanges);
onBeforeUnmount(() => window.removeEventListener('beforeunload', confirmUnsavedChanges));
</script>

<template>
    <Head :title="`PM Executor — ${machine.code}`" />
    <OperatorLayout :auth="auth" :context="machine.code">
        <div class="executor-page">
            <header class="executor-header">
                <div class="executor-header__identity">
                    <VBtn :href="returnUrl" icon="mdi-arrow-left" variant="text" aria-label="Kembali ke profil mesin" class="executor-back" />
                    <div class="executor-header__copy">
                        <p class="executor-eyebrow">{{ machine.name }}</p>
                        <h1>{{ checksheet.name }}</h1>
                        <p class="executor-meta">
                            <span>{{ machine.location }}</span>
                            <span aria-hidden="true">·</span>
                            <span>Jadwal {{ formatDate(scheduledDate) }}</span>
                        </p>
                    </div>
                </div>
                <VChip v-if="mode === 'execution' && statusLabel" color="primary" variant="tonal">
                    {{ statusLabel }}
                </VChip>
            </header>

            <VAlert v-if="errorMessage" type="error" variant="tonal" class="executor-alert" role="alert">{{ errorMessage }}</VAlert>
            <VAlert v-else-if="statusMessage" type="success" variant="tonal" class="executor-alert" role="status">{{ statusMessage }}</VAlert>

            <section v-if="mode === 'preview'" class="preview-card">
                <VIcon icon="mdi-clipboard-check-outline" color="primary" size="36" aria-hidden="true" />
                <div>
                    <p class="executor-eyebrow">Pemeriksaan terjadwal</p>
                    <h2>{{ checksheet.code }} siap diperiksa</h2>
                    <p class="preview-card__text">
                        {{ props.parts.length }} Part menunggu pemeriksaan. Daftar Standard akan tampil setelah PM dimulai.
                    </p>
                </div>
                <VBtn color="primary" size="large" :loading="busy" :disabled="busy" @click="startExecution">Mulai PM</VBtn>
            </section>

            <template v-else>
                <section class="progress-card" aria-label="Progress pemeriksaan">
                    <div class="progress-card__row">
                        <div>
                            <p class="executor-eyebrow">Progress Standard wajib</p>
                            <strong v-if="progress.hasRequired">{{ progress.label }}%</strong>
                            <strong v-else>Tanpa Standard wajib</strong>
                        </div>
                        <p v-if="progress.hasRequired">{{ requiredCompleted }} dari {{ requiredCount }} wajib selesai</p>
                        <p v-else>Isi pemeriksaan sesuai kebutuhan.</p>
                    </div>
                    <VProgressLinear
                        :model-value="progress.fill"
                        color="primary"
                        bg-color="divider"
                        :bg-opacity="1"
                        height="8"
                        rounded
                        :aria-label="progress.hasRequired ? `Progress Standard wajib ${progress.label}%` : 'Progress Standard wajib'"
                    />
                    <p class="progress-card__status">{{ dirty ? 'Perubahan belum disimpan' : draftSavedAt ? `Draft tersimpan ${draftSavedAt}` : `${completedCount} dari ${standards.length} Standard terisi` }}</p>
                </section>

                <div class="executor-workspace" :class="{ 'executor-workspace--single': !hasMultipleParts }">
                    <nav v-if="hasMultipleParts" class="part-nav" aria-label="Navigasi Part">
                        <p class="executor-eyebrow">Part pemeriksaan</p>
                        <VBtn
                            v-for="part in parts"
                            :key="part.key"
                            :variant="part.key === activePart?.key ? 'tonal' : 'text'"
                            :color="part.key === activePart?.key ? 'primary' : undefined"
                            class="part-nav__button"
                            @click="activePartKey = part.key"
                        >
                            <span>{{ part.name }}</span>
                            <VChip size="x-small" variant="tonal">{{ part.standards.filter((standard) => isStandardComplete(standard, form)).length }}/{{ part.standards.length }}</VChip>
                        </VBtn>
                    </nav>

                    <section v-if="activePart" class="part-content" :aria-label="`Pemeriksaan ${activePart.name}`">
                        <header class="part-content__header">
                            <div>
                                <p class="executor-eyebrow">Part {{ partIndex + 1 }} dari {{ parts.length }}</p>
                                <h2>{{ activePart.name }}</h2>
                                <p v-if="activePart.description" class="part-content__description">{{ activePart.description }}</p>
                            </div>
                        </header>

                        <!-- Seluruh Standard pada Part aktif ditampilkan sekaligus; tidak ada card bersarang. -->
                        <div class="standard-list">
                            <StandardCard
                                v-for="standard in activePart.standards"
                                :key="standard.id"
                                :standard="standard"
                                :state="form"
                                :busy="busy || stale"
                                :error="errorFor(standard)"
                                :media="mediaByItem[String(standard.id)] ?? []"
                                :media-busy="mediaBusyKey === String(standard.id)"
                                :media-disabled="mediaDisabled"
                                :media-error="mediaErrorFor(standard)"
                                @upload-media="(file) => uploadStandardMedia(standard, file)"
                                @delete-media="(mediaId) => deleteStandardMedia(standard, mediaId)"
                                @update:number="(value) => updateNumber(String(standard.id), value)"
                                @update:action="(value) => updateAction(String(standard.id), value)"
                                @update:contextual="(value) => updateContextual(String(standard.id), value)"
                                @update:note="(value) => updateStandardNote(String(standard.id), value)"
                            />
                        </div>

                        <section v-if="activeHistoricalMedia.length" class="media-section" aria-labelledby="historical-media-heading">
                            <h3 id="historical-media-heading">Dokumentasi Part sebelumnya</h3>
                            <div class="media-list">
                                <div v-for="media in activeHistoricalMedia" :key="`historical-${media.id}`" class="media-list__item">
                                    <a :href="media.url" target="_blank" rel="noreferrer" :title="media.fileName">{{ media.fileName }}</a>
                                </div>
                            </div>
                        </section>
                        <div v-if="hasMultipleParts" class="part-controls">
                            <VBtn
                                variant="outlined"
                                :disabled="partIndex === 0"
                                @click="goToPreviousPart"
                            >Part sebelumnya</VBtn>
                            <VBtn
                                color="primary"
                                :disabled="isLastPart"
                                @click="goToNextPart"
                            >Part berikutnya</VBtn>
                        </div>
                    </section>
                </div>

                <section v-if="unassignedMedia.length" class="executor-history" aria-labelledby="unassigned-media-heading">
                    <h3 id="unassigned-media-heading">Dokumentasi tanpa Part</h3>
                    <div class="media-list">
                        <div v-for="media in unassignedMedia" :key="`unassigned-${media.id}`" class="media-list__item">
                            <a :href="media.url" target="_blank" rel="noreferrer" :title="media.fileName">{{ media.fileName }}</a>
                            <VChip size="x-small" variant="tonal">{{ media.partNameSnapshot ?? 'Tanpa Part' }}</VChip>
                        </div>
                    </div>
                </section>

                <footer class="action-bar">
                    <span class="action-bar__state">{{ stale ? 'Data berubah — muat ulang halaman' : mediaMutationActive ? 'Memproses media…' : busy ? 'Menyimpan…' : dirty ? 'Perubahan belum disimpan' : draftSavedAt ? `Draft tersimpan ${draftSavedAt}` : 'Belum ada perubahan tersimpan' }}</span>
                    <VBtn variant="outlined" :disabled="busy || mediaMutationActive || stale || !dirty" @click="saveDraft">Simpan Draft</VBtn>
                    <VBtn v-if="!isLastPart" color="primary" :disabled="busy || stale" @click="goToNextPart">Part berikutnya</VBtn>
                    <VBtn v-else color="primary" :disabled="busy || mediaMutationActive || stale" @click="requestSubmit">Kirim Hasil PM</VBtn>
                </footer>
            </template>

            <VDialog v-model="confirmingSubmit" max-width="480">
                <VCard>
                    <VCardTitle>Konfirmasi Hasil Pemeriksaan</VCardTitle>
                    <VCardText>Beberapa pemeriksaan belum memiliki tindakan perawatan. Jika dilanjutkan, hasilnya akan dicatat sebagai Tanpa Tindakan.
                        <p>{{ pendingMaintenance.length }} pemeriksaan terdampak:</p>
                        <ul><li v-for="item in pendingMaintenance" :key="item.id">{{ item.partName }} — {{ item.standardName }}</li></ul>
                    </VCardText>
                    <VCardActions>
                        <VSpacer />
                        <VBtn variant="text" @click="confirmingSubmit = false">Kembali Periksa</VBtn>
                        <VBtn color="primary" :loading="busy" :disabled="mediaMutationActive" @click="performSubmit(true)">Konfirmasi &amp; Kirim</VBtn>
                    </VCardActions>
                </VCard>
            </VDialog>
        </div>
    </OperatorLayout>
</template>

<style scoped>
.executor-page {
    padding: 16px 16px 116px;
    color: rgb(var(--v-theme-on-background));
}

.executor-header {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    max-width: 960px;
    margin: 0 auto 16px;
}

.executor-header__identity {
    display: flex;
    align-items: flex-start;
    min-width: 0;
    gap: 8px;
}

.executor-header__copy { min-width: 0; }
.executor-header__copy h1 { margin: 2px 0; font-size: 1.15rem; line-height: 1.3; font-weight: 650; overflow-wrap: anywhere; }
.executor-meta { display: flex; flex-wrap: wrap; gap: 4px; margin: 2px 0 0; color: rgb(var(--v-theme-navigation-text)); font-size: 0.85rem; }
.executor-eyebrow { margin: 0; color: rgb(var(--v-theme-navigation-text)); font-size: 0.75rem; font-weight: 600; letter-spacing: 0.035em; }
.executor-alert, .preview-card, .progress-card, .executor-workspace { max-width: 960px; margin: 0 auto 14px; }

.preview-card, .progress-card {
    padding: 16px;
    border: 1px solid rgb(var(--v-theme-divider));
    border-radius: 12px;
    background: rgb(var(--v-theme-surface));
}

.preview-card { display: grid; grid-template-columns: auto 1fr; gap: 14px; align-items: center; }
.preview-card h2, .part-content__header h2 { margin: 2px 0 4px; font-size: 1.1rem; }
.part-content__description { margin: 4px 0 0; color: rgb(var(--v-theme-navigation-text)); font-size: 0.875rem; }
.preview-card__text { margin: 0; color: rgb(var(--v-theme-navigation-text)); font-size: 0.9rem; }
.preview-card > .v-btn { grid-column: 1 / -1; min-height: 48px; }
.progress-card__row { display: flex; justify-content: space-between; align-items: end; gap: 8px; margin-bottom: 10px; }
.progress-card__row strong { display: block; margin-top: 2px; font-size: 1.5rem; }
.progress-card__row > p, .progress-card__status { margin: 0; color: rgb(var(--v-theme-navigation-text)); font-size: 0.8rem; }
.progress-card__status { margin-top: 8px; }
.executor-workspace { display: grid; gap: 14px; }
.executor-workspace--single { grid-template-columns: minmax(0, 1fr); }
.part-nav { display: flex; gap: 8px; overflow-x: auto; padding: 12px; background: rgb(var(--v-theme-surface)); border: 1px solid rgb(var(--v-theme-divider)); border-radius: 12px; }
.part-nav > .executor-eyebrow { align-self: center; flex: 0 0 auto; }
.part-nav__button { flex: 0 0 auto; min-height: 44px; justify-content: space-between; gap: 8px; }
.part-content { min-width: 0; display: flex; flex-direction: column; gap: 14px; padding: 14px 14px 132px; background: rgb(var(--v-theme-surface)); border: 1px solid rgb(var(--v-theme-divider)); border-radius: 12px; }
.part-content__header h2 { margin-bottom: 0; }
.standard-list { display: grid; gap: 12px; }
.media-section { display: grid; gap: 10px; padding-top: 12px; border-top: 1px solid rgb(var(--v-theme-divider)); }
.media-section h3 { margin: 0; font-size: 0.95rem; }
.media-list { display: grid; gap: 6px; }
.media-list__item { display: flex; align-items: center; justify-content: space-between; gap: 8px; min-width: 0; min-height: 44px; border-bottom: 1px solid rgb(var(--v-theme-divider)); }
.media-list__item a { flex: 1 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: rgb(var(--v-theme-primary)); }
.executor-history { max-width: 960px; margin: 0 auto 14px; padding: 12px 16px; background: rgb(var(--v-theme-surface)); border: 1px solid rgb(var(--v-theme-divider)); border-radius: 12px; }
.executor-history h3 { margin: 0 0 8px; font-size: 0.95rem; }
.part-controls { display: flex; justify-content: space-between; gap: 8px; }
.part-controls :deep(.v-btn) { min-height: 44px; flex: 1 1 auto; }
.action-bar { position: fixed; z-index: 10; inset: auto 0 0; display: grid; grid-template-columns: minmax(0, 1fr) auto auto; align-items: center; gap: 8px; padding: 10px 16px calc(10px + env(safe-area-inset-bottom)); background: rgb(var(--v-theme-surface)); border-top: 1px solid rgb(var(--v-theme-divider)); box-shadow: 0 -4px 16px rgb(30 34 50 / 8%); }
.action-bar :deep(.v-btn) { min-height: 44px; min-width: 0; padding-inline: 12px; white-space: normal; }
.action-bar__state { min-width: 0; overflow: hidden; text-overflow: ellipsis; color: rgb(var(--v-theme-navigation-text)); font-size: 0.75rem; }
.executor-back { min-width: 44px; min-height: 44px; }

@media (min-width: 720px) {
    .executor-page { padding: 24px 24px 112px; }
    .executor-header__copy h1 { font-size: 1.35rem; }
    .preview-card { grid-template-columns: auto 1fr auto; }
    .preview-card > .v-btn { grid-column: auto; min-width: 160px; }
    .part-content { padding: 20px 20px 132px; }
    .action-bar :deep(.v-btn) { padding-inline: 16px; }
}

@media (min-width: 1024px) {
    .executor-workspace { grid-template-columns: 220px minmax(0, 1fr); align-items: start; }
    .executor-workspace--single { grid-template-columns: minmax(0, 1fr); }
    .part-nav { position: sticky; top: 16px; display: flex; flex-direction: column; overflow: visible; }
    .part-nav__button { width: 100%; }
    .part-content { padding: 20px; }
}

/* Footer tetap dapat digulir bersama konten pada layar pendek agar field terakhir tidak tertutup. */
@media (max-height: 520px) {
    .action-bar { position: static; margin-top: 14px; }
    .part-content { padding-bottom: 24px; }
}
</style>
