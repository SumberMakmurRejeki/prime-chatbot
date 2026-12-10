<script setup lang="ts">
import { computed, shallowRef } from 'vue';
import { assessNumericWarning, isValidDecimal } from './executor-form';
import type { ContextualInput, ExecutorFormState } from './executor-form';
import type { ExecutorMedia, ExecutorStandard } from '../../../types';

const props = withDefaults(defineProps<{
    standard: ExecutorStandard;
    state: ExecutorFormState;
    busy: boolean;
    error: string | null;
    media: ExecutorMedia[];
    mediaBusy: boolean;
    mediaDisabled: boolean;
    mediaError: string | null;
    // Editor catatan dan dokumentasi Standard hanya disembunyikan pemanggil
    // pada execution part_v1; default true mempertahankan kontrak previous.
    showNoteEditor?: boolean;
    showMediaEditor?: boolean;
}>(), {
    showNoteEditor: true,
    showMediaEditor: true,
});

const emit = defineEmits<{
    'update:action': [value: string | string[]];
    'update:number': [value: string];
    'update:note': [value: string];
    'update:contextual': [value: ContextualInput];
    'upload-media': [file: File];
    'delete-media': [mediaId: number];
}>();

const key = computed(() => String(props.standard.id));
const labelId = computed(() => `standard-${key.value}-label`);
const isNumeric = computed(() => props.standard.inputType === 'number' || props.standard.inputType === 'range');
const isContextual = computed(() => props.standard.selectionMode === 'contextual' && props.standard.contextual !== null);
const conditionActions = computed(() => (isContextual.value ? props.standard.contextual?.condition_actions ?? [] : []));
const maintenanceActions = computed(() => (isContextual.value ? props.standard.contextual?.maintenance_actions ?? [] : []));

// Mixed memakai konversi implisit dari backend; Tanpa Tindakan eksplisit
// hanya ditampilkan untuk Standard Maintenance-only.
const isMixed = computed(() => conditionActions.value.length > 0 && maintenanceActions.value.length > 0);
const unitSuffix = computed(() => (props.standard.unit ? ` ${props.standard.unit}` : ''));

// Nol desimal yang tidak diperlukan dihilangkan, tetapi nilai pecahan tetap utuh.
// Pemisah koma dipakai karena Operator membaca satuan Indonesia, bukan format mesin.
function formatMeasure(value: string | number | null): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }
    const numeric = Number(value);
    return Number.isFinite(numeric) ? String(numeric).replace('.', ',') : String(value);
}

const boundText = computed(() => {
    if (props.standard.inputType === 'number') {
        return props.standard.targetValue === null
            ? 'Tanpa target'
            : `Target ${formatMeasure(props.standard.targetValue)}${unitSuffix.value}`;
    }
    if (props.standard.inputType === 'range') {
        return `Rentang ${formatMeasure(props.standard.minValue)} sampai ${formatMeasure(props.standard.maxValue)}${unitSuffix.value}`;
    }
    return '';
});

const numberValue = computed({
    get: () => props.state.numbers[key.value] ?? '',
    set: (value: string) => emit('update:number', value),
});
const noteValue = computed({
    get: () => props.state.standardNotes[key.value] ?? '',
    set: (value: string) => emit('update:note', value),
});
const numberInvalid = computed(() => !isValidDecimal(numberValue.value));
const numericWarning = computed(() => assessNumericWarning(props.standard, numberValue.value));
const warningText = computed(() => (props.standard.inputType === 'range'
    ? 'Hasil pengukuran berada di luar rentang.'
    : 'Hasil pengukuran berbeda dari target.'));
const singleValue = computed<string | null>({
    get: () => (Array.isArray(props.state.actions[key.value]) ? null : (props.state.actions[key.value] as string | undefined) ?? null),
    set: (value: string | null) => emit('update:action', value ?? ''),
});
const multipleValue = computed<string[]>({
    get: () => {
        const value = props.state.actions[key.value];
        return Array.isArray(value) ? value : [];
    },
    set: (value: string[]) => emit('update:action', value),
});
const actionOptions = computed(() => props.standard.actionOptions.map((option) => (typeof option === 'string' ? option : option.label)));
const contextual = computed(() => props.state.contextual[key.value] ?? {});
const selectedConditionId = computed(() => contextual.value.condition_action_id ?? null);
const selectedConditionWarning = computed(() => conditionActions.value.some(
    (option) => option.action_id === selectedConditionId.value && option.semantic_code === 'ng',
));
const maintenanceSelection = computed(() => (contextual.value.maintenance?.state === 'performed' ? contextual.value.maintenance.action_ids : []));
const maintenanceNone = computed(() => contextual.value.maintenance?.state === 'none');
const maintenanceWithoutCondition = computed(() => conditionActions.value.length > 0
    && maintenanceActions.value.length > 0
    && contextual.value.condition_action_id == null
    && contextual.value.maintenance != null);

// Catatan existing langsung terlihat; tombol Tambah catatan hanya muncul ketika kosong.
const noteOpen = shallowRef((props.state.standardNotes[key.value] ?? '').trim() !== '');

// Warna kondisi memakai semantic_code snapshot, bukan label Action yang bebas berubah.
function conditionColor(semanticCode: string | null): 'success' | 'error' | 'primary' {
    if (semanticCode === 'ok') {
        return 'success';
    }
    if (semanticCode === 'ng') {
        return 'error';
    }
    return 'primary';
}

function isConditionSelected(actionId: number): boolean {
    return selectedConditionId.value === actionId;
}

function updateContextual(patch: Partial<ContextualInput>): void {
    emit('update:contextual', { ...contextual.value, ...patch });
}

function setCondition(actionId: number): void {
    updateContextual({ condition_action_id: actionId });
}

function clearCondition(): void {
    updateContextual({ condition_action_id: null });
}

function toggleMaintenance(actionId: number, checked: unknown): void {
    const selected = new Set(maintenanceSelection.value);
    if (Boolean(checked)) {
        selected.add(actionId);
    } else {
        selected.delete(actionId);
    }
    updateContextual({ maintenance: selected.size > 0 ? { state: 'performed', action_ids: [...selected] } : null });
}

function clearMaintenance(): void {
    updateContextual({ maintenance: null });
}

function toggleMaintenanceNone(checked: unknown): void {
    updateContextual({ maintenance: Boolean(checked) ? { state: 'none' } : null });
}

function toggleMultiple(option: string, checked: unknown): void {
    multipleValue.value = Boolean(checked) ? [...multipleValue.value, option] : multipleValue.value.filter((value) => value !== option);
}

function openNote(): void {
    noteOpen.value = true;
}

function removeNote(): void {
    noteValue.value = '';
    noteOpen.value = false;
}

const docsOpen = shallowRef(false);
const pendingFile = shallowRef<File | null>(null);

function toggleDocs(): void {
    docsOpen.value = !docsOpen.value;
}

// Input dikosongkan setelah dipilih agar file yang sama bisa dipilih ulang.
function onFileSelected(value: File | File[] | null): void {
    const file = Array.isArray(value) ? (value[0] ?? null) : value;
    pendingFile.value = null;
    if (file !== null && !props.mediaDisabled) {
        emit('upload-media', file);
    }
}

function removeMedia(mediaId: number): void {
    emit('delete-media', mediaId);
}

function mediaIcon(fileType: ExecutorMedia['fileType']): string {
    return fileType === 'video' ? 'mdi-video-outline' : 'mdi-image-outline';
}

function formatFileSize(bytes: number): string {
    if (!Number.isFinite(bytes) || bytes <= 0) {
        return '—';
    }
    if (bytes >= 1024 * 1024) {
        return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
    }

    return `${Math.max(1, Math.round(bytes / 1024))} KB`;
}
</script>

<template>
    <article :id="`standard-${key}-card`" class="standard-card" :aria-labelledby="labelId" tabindex="-1">
        <header class="standard-card__header">
            <div>
                <h3 :id="labelId" class="standard-card__title">{{ standard.name }}</h3>
                <p v-if="standard.description" class="standard-card__description">{{ standard.description }}</p>
            </div>
            <div class="standard-card__chips">
                <VChip v-if="standard.required" size="small" color="primary" variant="tonal">Wajib</VChip>
                <VChip v-else size="small" variant="tonal">Opsional</VChip>
            </div>
        </header>

        <VAlert v-if="error" type="error" variant="tonal" density="compact" class="mb-3" role="alert">{{ error }}</VAlert>

        <div v-if="isNumeric" class="standard-card__field">
            <p class="standard-card__hint">{{ boundText }}</p>
            <VTextField
                :id="`standard-${key}-input`"
                v-model="numberValue"
                label="Hasil pengukuran"
                inputmode="decimal"
                :suffix="standard.unit ?? undefined"
                :error="numberInvalid"
                :error-messages="numberInvalid ? ['Gunakan angka dengan maksimal dua desimal, koma atau titik.'] : []"
                :disabled="busy"
                hide-details="auto"
                autocomplete="off"
            />
            <VAlert v-if="numericWarning" type="warning" variant="tonal" density="compact" class="standard-card__warning" role="status">
                {{ warningText }}
            </VAlert>
        </div>

        <div v-else-if="isContextual" class="standard-card__field">
            <div v-if="conditionActions.length" class="standard-card__group">
                <p class="standard-card__legend">Pemeriksaan Kondisi</p>
                <div class="condition-grid">
                    <VBtn
                        v-for="option in conditionActions"
                        :key="option.action_id"
                        variant="flat"
                        :color="conditionColor(option.semantic_code)"
                        block
                        class="condition-option"
                        :class="{ 'condition-option--selected': isConditionSelected(option.action_id) }"
                        :aria-pressed="isConditionSelected(option.action_id) ? 'true' : 'false'"
                        :disabled="busy"
                        @click="setCondition(option.action_id)"
                    >
                        <VIcon v-if="isConditionSelected(option.action_id)" icon="mdi-check-circle" class="condition-option__check" aria-hidden="true" />
                        <span>{{ option.label }}</span>
                    </VBtn>
                </div>
                <VBtn v-if="selectedConditionId !== null" variant="text" size="small" class="standard-card__tap" :disabled="busy" @click="clearCondition">Hapus pilihan kondisi</VBtn>
                <VAlert v-if="selectedConditionWarning" type="warning" variant="tonal" density="compact" role="status">
                    Kondisi NG memerlukan perhatian.
                </VAlert>
            </div>

            <div v-if="maintenanceActions.length" class="standard-card__group">
                <p class="standard-card__legend">Tindakan Perawatan</p>
                <p v-if="isMixed" class="standard-card__hint">Centang tindakan yang benar-benar dilakukan.</p>
                <VCheckbox
                    v-for="option in maintenanceActions"
                    :key="option.action_id"
                    :model-value="maintenanceSelection.includes(option.action_id)"
                    :label="option.label"
                    :disabled="busy || (!isMixed && maintenanceNone)"
                    hide-details
                    class="standard-card__touch"
                    @update:model-value="(checked) => toggleMaintenance(option.action_id, checked)"
                />
                <VCheckbox
                    v-if="!isMixed"
                    :model-value="maintenanceNone"
                    label="Tanpa Tindakan"
                    :disabled="busy"
                    hide-details
                    class="standard-card__touch"
                    @update:model-value="toggleMaintenanceNone"
                />
                <VBtn v-if="maintenanceSelection.length > 0" variant="text" size="small" color="error" class="standard-card__tap" :disabled="busy" @click="clearMaintenance">
                    Batalkan pilihan perawatan
                </VBtn>
                <VAlert v-if="maintenanceWithoutCondition" type="warning" variant="tonal" density="compact" class="mt-2" role="alert">
                    Pilih kondisi pemeriksaan terlebih dahulu.
                </VAlert>
            </div>
        </div>

        <div v-else-if="actionOptions.length" class="standard-card__group">
            <p class="standard-card__legend">{{ standard.selectionMode === 'multiple' ? 'Pilihan (jamak)' : 'Pilihan' }}</p>
            <VRadioGroup v-if="standard.selectionMode !== 'multiple'" v-model="singleValue" :disabled="busy" hide-details>
                <VRadio v-for="option in actionOptions" :key="option" :value="option" :label="option" class="standard-card__touch" />
            </VRadioGroup>
            <template v-else>
                <VCheckbox
                    v-for="option in actionOptions"
                    :key="option"
                    :model-value="multipleValue.includes(option)"
                    :label="option"
                    :disabled="busy"
                    hide-details
                    class="standard-card__touch"
                    @update:model-value="(checked) => toggleMultiple(option, checked)"
                />
            </template>
        </div>

        <div v-if="showNoteEditor" class="standard-card__note">
            <VBtn v-if="!noteOpen" variant="text" size="small" prepend-icon="mdi-note-plus-outline" class="standard-card__tap" :disabled="busy" @click="openNote">
                Tambah catatan
            </VBtn>
            <template v-else>
                <VTextarea v-model="noteValue" label="Catatan Standard (opsional)" rows="2" auto-grow :disabled="busy" hide-details="auto" />
                <VBtn variant="text" size="small" color="error" prepend-icon="mdi-note-remove-outline" class="standard-card__tap" :disabled="busy" @click="removeNote">
                    Hapus catatan
                </VBtn>
            </template>
        </div>

        <div v-if="showMediaEditor" class="standard-card__docs">
            <VBtn
                variant="text"
                size="small"
                prepend-icon="mdi-paperclip"
                class="standard-card__tap"
                :aria-expanded="docsOpen ? 'true' : 'false'"
                :aria-controls="`standard-${key}-docs`"
                :disabled="mediaDisabled"
                @click="toggleDocs"
            >
                <span>Dokumentasi (opsional)</span>
                <VChip v-if="!docsOpen && media.length > 0" size="x-small" variant="tonal" class="standard-card__docs-count">{{ media.length }}</VChip>
            </VBtn>

            <div v-if="docsOpen" :id="`standard-${key}-docs`" class="standard-card__docs-body">
                <VFileInput
                    :model-value="pendingFile"
                    label="Tambah foto atau video"
                    accept=".jpg,.jpeg,.png,.webp,.mp4,.webm,.mov"
                    prepend-icon="mdi-camera"
                    :disabled="mediaDisabled"
                    hide-details="auto"
                    @update:model-value="onFileSelected"
                />
                <p v-if="mediaBusy" class="standard-card__docs-status" role="status">Memproses media…</p>
                <VAlert v-if="mediaError" type="error" variant="tonal" density="compact" role="alert" class="standard-card__docs-error">{{ mediaError }}</VAlert>
                <p v-if="media.length === 0 && !mediaBusy" class="standard-card__docs-empty">Belum ada dokumentasi untuk Standard ini.</p>
                <ul v-if="media.length > 0" class="standard-card__docs-list">
                    <li v-for="item in media" :key="item.id" class="standard-card__docs-item">
                        <VIcon :icon="mediaIcon(item.fileType)" size="18" aria-hidden="true" />
                        <a :href="item.url" target="_blank" rel="noreferrer" class="standard-card__docs-link" :title="item.fileName">{{ item.fileName }}</a>
                        <span class="standard-card__docs-size">{{ formatFileSize(item.fileSize) }}</span>
                        <VBtn
                            icon="mdi-delete-outline"
                            variant="text"
                            size="small"
                            color="error"
                            class="standard-card__docs-delete"
                            :disabled="mediaDisabled"
                            :aria-label="`Hapus ${item.fileName}`"
                            @click="removeMedia(item.id)"
                        />
                    </li>
                </ul>
            </div>
        </div>
    </article>
</template>

<style scoped>
.standard-card {
    background: #ffffff;
    border: 1px solid rgb(var(--v-theme-divider));
    border-radius: 12px;
    padding: 16px;
}

.standard-card__header {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: flex-start;
    justify-content: space-between;
    margin-bottom: 12px;
}

.standard-card__title {
    font-size: 1rem;
    font-weight: 600;
    line-height: 1.4;
    margin: 0;
}

.standard-card__description {
    margin: 4px 0 0;
    color: rgb(var(--v-theme-secondary-text));
    font-size: 0.875rem;
}

.standard-card__chips {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}

.standard-card__field {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.standard-card__group {
    display: flex;
    flex-direction: column;
    gap: 4px;
    padding: 12px 0;
    border-top: 1px solid rgb(var(--v-theme-divider));
}

.standard-card__legend {
    font-size: 0.875rem;
    font-weight: 600;
    margin: 0 0 4px;
}

.standard-card__hint {
    font-size: 0.875rem;
    color: rgb(var(--v-theme-secondary-text));
    margin: 0;
}

.standard-card__touch {
    min-height: 44px;
}

.standard-card__tap {
    min-width: 44px;
    min-height: 44px;
}

.standard-card__warning {
    margin-top: 2px;
}

.condition-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(9rem, 1fr));
    gap: 8px;
}

/* Kedua pilihan selalu solid; pilihan aktif dibedakan oleh cincin, bukan warna. */
.condition-option {
    min-height: 52px;
    font-weight: 600;
    letter-spacing: 0.01em;
}

.condition-option--selected {
    box-shadow: 0 0 0 3px rgb(var(--v-theme-selected-surface)), inset 0 0 0 2px rgb(255 255 255 / 85%);
}

.condition-option__check {
    margin-inline-end: 6px;
}

.standard-card__note {
    display: flex;
    flex-direction: column;
    gap: 6px;
    margin-top: 8px;
}

.standard-card__docs {
    min-width: 0;
    margin-top: 8px;
    padding-top: 4px;
    border-top: 1px solid rgb(var(--v-theme-divider));
}

.standard-card__docs-count { margin-inline-start: 6px; }
.standard-card__docs-body { display: flex; flex-direction: column; gap: 8px; min-width: 0; }
.standard-card__docs-list { display: grid; gap: 4px; min-width: 0; margin: 0; padding: 0; list-style: none; }
.standard-card__docs-item { display: flex; align-items: center; gap: 6px; min-width: 0; min-height: 44px; }
.standard-card__docs-link { display: inline-flex; flex: 1 1 auto; min-width: 0; min-height: 44px; align-items: center; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: rgb(var(--v-theme-primary)); }
.standard-card__docs-size { flex: 0 0 auto; color: rgb(var(--v-theme-secondary-text)); font-size: 0.75rem; }
.standard-card__docs-delete { min-width: 44px; min-height: 44px; }
.standard-card__docs-empty, .standard-card__docs-status { margin: 0; color: rgb(var(--v-theme-secondary-text)); font-size: 0.8rem; }
.standard-card__docs-error { margin: 0; }

@media (min-width: 720px) {
    .standard-card {
        padding: 20px;
    }
}
</style>
