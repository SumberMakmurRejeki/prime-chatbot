<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, shallowRef } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import AppShell from '../../../layouts/AppShell.vue';
import PageHeader from '../../../components/PageHeader.vue';
import ReviewMediaDialog from './ReviewMediaDialog.vue';
import ReviewMediaGrid from './ReviewMediaGrid.vue';
import {
    buildEditPayload,
    createEditBaseline,
    createEditDraft,
    formatMeasure,
    formatReviewDate,
    hasSparseChanges,
    isLegacyMultiple,
    isMixedContextual,
    isNumericClearable,
    partNoteId,
    partNoteLocked,
    reviewStatusLabel,
    toggleMaintenanceSelection,
    validateEditDraft,
} from './review-contract';
import type {
    ReviewContextualEdit,
    ReviewContextualResult,
    ReviewEditDraft,
    ReviewEditProps,
    ReviewLegacyActionResult,
    ReviewMedia,
    ReviewNumericResult,
    ReviewPart,
    ReviewStandard,
} from './review-contract';

const page = usePage<ReviewEditProps>();
const props = computed(() => page.props as ReviewEditProps);
const execution = props.value.execution;
const parts = props.value.parts;
const updateUrl = props.value.updateUrl;
const showUrl = props.value.showUrl;

const secondaryLinkClass = 'inline-flex min-h-11 items-center justify-center rounded-lg border border-prime-border bg-prime-surface px-4 text-sm font-medium text-prime-ink hover:bg-prime-soft';

// Baseline dibekukan sekali. Stale revision tidak boleh mengganti revision
// atau memuat ulang nilai secara diam-diam; Admin harus meninjau data terbaru.
const notesContract = execution.notesContract ?? 'previous';
const baseline = createEditBaseline(parts, props.value.submittedAtInput, execution.reviewNote, notesContract);
const draft = reactive<ReviewEditDraft>(createEditDraft(baseline));

const form = useForm({
    expected_revision: execution.revision,
    change_note: '',
});

const attempted = shallowRef(false);
const allowNavigation = shallowRef(false);
const noChangeError = shallowRef('');
const openPanels = shallowRef<string[]>(parts.length > 0 ? [parts[0].key] : []);
// State dokumentasi hanya untuk presentasi dialog media. State ini sengaja
// berada di luar draft/baseline agar membuka atau menutup dokumentasi tidak
// mengubah hasil koreksi, dirty state, atau payload update.
const mediaDialogOpen = shallowRef(false);
const activeMedia = shallowRef<ReviewMedia | null>(null);
const mediaTrigger = shallowRef<HTMLElement | null>(null);

const sharedErrors = (page.props as { errors?: Record<string, string> }).errors ?? {};
const staleMessage = computed(() => form.errors.expected_revision ?? sharedErrors.expected_revision ?? '');
const hasStale = computed(() => staleMessage.value !== '');

const generalError = computed(() => {
    const errors = form.errors as Record<string, string>;

    return errors.execution
        ?? errors.error
        ?? errors.message
        ?? errors.items
        ?? errors.execution_contextual
        ?? errors.standard_notes
        ?? '';
});

const clientErrors = computed<Record<string, string>>(() => (
    attempted.value ? validateEditDraft(draft, baseline, form.change_note) : {}
));

const payload = computed(() => buildEditPayload(
    draft,
    baseline,
    form.expected_revision,
    form.change_note,
));

const hasChanges = computed(() => hasSparseChanges(payload.value));

const dirty = computed(() => hasChanges.value || form.change_note.trim() !== '');

function displayError(path: string): string | undefined {
    return clientErrors.value[path] ?? (form.errors as Record<string, string>)[path];
}

function standardError(paths: string[]): string | undefined {
    for (const path of paths) {
        const message = displayError(path);
        if (message !== undefined && message !== '') {
            return message;
        }
    }

    return undefined;
}

function maintenanceError(standard: ReviewStandard): string | undefined {
    return standardError([
        `execution_contextual.${standard.id}.maintenance.state`,
        `execution_contextual.${standard.id}.maintenance.action_ids`,
        `execution_contextual.${standard.id}.maintenance`,
        `execution_contextual.${standard.id}`,
    ]);
}

// Satu identity catatan per Part dipakai gate, model, dan error mapping agar
// ketiganya tidak pernah memakai identitas yang berbeda.
function partNoteIdentity(part: ReviewPart): number | null {
    return partNoteId(part, notesContract);
}

function openMedia(media: ReviewMedia, event: MouseEvent): void {
    mediaTrigger.value =
        event.currentTarget instanceof HTMLElement
            ? event.currentTarget
            : null;
    activeMedia.value = media;
    mediaDialogOpen.value = true;
}

async function handleMediaClosed(): Promise<void> {
    const trigger = mediaTrigger.value;

    activeMedia.value = null;
    mediaTrigger.value = null;

    await nextTick();

    if (trigger?.isConnected) {
        trigger.focus();
    }
}

function contextualResult(standard: ReviewStandard): ReviewContextualResult | null {
    return standard.result.kind === 'contextual' ? standard.result : null;
}

function legacyResult(standard: ReviewStandard): ReviewLegacyActionResult | null {
    return standard.result.kind === 'legacyAction' ? standard.result : null;
}

function numericResult(standard: ReviewStandard): ReviewNumericResult | null {
    return standard.result.kind === 'numeric' ? standard.result : null;
}

function conditionOptions(standard: ReviewStandard): { id: number; label: string }[] {
    const result = contextualResult(standard);

    return result === null
        ? []
        : result.condition_actions
            .filter((option) => option.action_id !== null)
            .map((option) => ({ id: option.action_id as number, label: option.label }));
}

function maintenanceOptions(standard: ReviewStandard): { id: number; label: string }[] {
    const result = contextualResult(standard);

    return result === null
        ? []
        : result.maintenance_actions
            .filter((option) => option.action_id !== null)
            .map((option) => ({ id: option.action_id as number, label: option.label }));
}

function contextualInput(standardId: number): ReviewContextualEdit {
    return draft.contextual[standardId] ?? { condition_action_id: null, maintenance: null };
}

function singleValue(standardId: number): string {
    const value = draft.actions[standardId];

    return typeof value === 'string' ? value : '';
}

function setSingle(standardId: number, value: unknown): void {
    draft.actions[standardId] = String(value ?? '');
}

function multipleSelection(standardId: number): string[] {
    const value = draft.actions[standardId];

    return Array.isArray(value) ? value : [];
}

function toggleLegacy(standardId: number, option: string, checked: unknown): void {
    const next = new Set(multipleSelection(standardId));
    if (Boolean(checked)) {
        next.add(option);
    } else {
        next.delete(option);
    }
    draft.actions[standardId] = [...next];
    if (next.size > 0) {
        delete draft.legacyClear[standardId];
    }
}

function clearLegacy(standardId: number): void {
    draft.actions[standardId] = [];
    draft.legacyClear[standardId] = true;
}

function setCondition(standardId: number, value: unknown): void {
    const input = draft.contextual[standardId];
    if (input === undefined) {
        return;
    }
    input.condition_action_id = typeof value === 'number' ? value : null;
}

function maintenanceNone(standardId: number): boolean {
    return contextualInput(standardId).maintenance?.state === 'none';
}

function maintenanceChecked(standardId: number, actionId: number): boolean {
    const maintenance = contextualInput(standardId).maintenance;

    return maintenance?.state === 'performed' && maintenance.action_ids.includes(actionId);
}

function setMaintenanceNone(standardId: number, checked: unknown): void {
    const input = draft.contextual[standardId];
    if (input === undefined) {
        return;
    }
    input.maintenance = Boolean(checked) ? { state: 'none', action_ids: [] } : null;
}

function toggleMaintenance(standard: ReviewStandard, actionId: number, checked: unknown): void {
    const input = draft.contextual[standard.id];
    if (input === undefined) {
        return;
    }
    input.maintenance = toggleMaintenanceSelection(
        input.maintenance,
        actionId,
        Boolean(checked),
        isMixedContextual(standard),
    );
}


function unitSuffix(standard: ReviewStandard): string {
    const result = numericResult(standard);
    if (result === null || result.unit === null || result.unit === '') {
        return '';
    }

    return ` (${result.unit})`;
}

function numericBoundText(standard: ReviewStandard): string {
    const result = numericResult(standard);
    if (result === null) {
        return '';
    }
    const unit = result.unit === null || result.unit === '' ? '' : ` ${result.unit}`;
    if (result.target !== null && result.target !== '') {
        return `Target ${formatMeasure(result.target)}${unit}`;
    }
    if (result.min === null && result.max === null) {
        return 'Tanpa target atau rentang beku.';
    }

    return `Rentang ${formatMeasure(result.min)} – ${formatMeasure(result.max)}${unit}`;
}

function partWarningCount(part: ReviewPart): number {
    return part.standards.filter((standard) => standard.warning.active).length;
}

function focusFirstError(errors: Record<string, string>): void {
    const firstKey = Object.keys(errors)[0];
    if (firstKey === undefined) {
        return;
    }
    const standardMatch = firstKey.match(/^(?:items|execution_contextual|standard_notes)\.(\d+)/);
    const standardId = standardMatch !== null ? Number(standardMatch[1]) : null;
    if (standardId !== null) {
        const part = parts.find((candidate) => candidate.standards.some((standard) => standard.id === standardId));
        if (part !== undefined) {
            openPanels.value = [...new Set([...openPanels.value, part.key])];
        }
    }

    const partMatch = firstKey.match(/^part_notes\.(\d+)/);
    const partId = partMatch !== null ? Number(partMatch[1]) : null;
    if (partId !== null) {
        const part = parts.find((candidate) => partNoteIdentity(candidate) === partId);
        if (part !== undefined) {
            openPanels.value = [...new Set([...openPanels.value, part.key])];
        }
    }

    void nextTick(() => {
        let targetId: string | null = null;
        if (firstKey === 'change_note') {
            targetId = 'pm-review-change-note';
        } else if (firstKey === 'submitted_at') {
            targetId = 'pm-review-submitted-at';
        } else if (firstKey === 'review_note') {
            targetId = 'pm-review-review-note';
        } else if (standardId !== null) {
            targetId = `pm-review-standard-${standardId}-field`;
        } else if (partId !== null) {
            targetId = `pm-review-part-${partId}-note`;
        }
        if (targetId === null) {
            return;
        }
        const field = document.getElementById(targetId)
            ?? (standardId !== null ? document.getElementById(`pm-review-standard-${standardId}-group`) : null);
        field?.focus();
    });
}

function submit(): void {
    if (hasStale.value) {
        return;
    }
    attempted.value = true;
    noChangeError.value = '';
    const errors = validateEditDraft(draft, baseline, form.change_note);
    if (Object.keys(errors).length > 0) {
        focusFirstError(errors);
        return;
    }
    if (! hasChanges.value) {
        noChangeError.value = 'Tidak ada perubahan hasil atau catatan untuk disimpan.';
        return;
    }

    let succeeded = false;
    allowNavigation.value = true;
    form.transform(() => buildEditPayload(draft, baseline, form.expected_revision, form.change_note));
    form.put(updateUrl, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            succeeded = true;
            allowNavigation.value = true;
        },
        onError: (errors) => {
            succeeded = false;
            allowNavigation.value = false;
            focusFirstError(errors);
        },
        onFinish: () => {
            // Request batal/network error tidak boleh meninggalkan bypass
            // konfirmasi navigasi dalam keadaan aktif.
            if (! succeeded) {
                allowNavigation.value = false;
            }
        },
    });
}

/** Reset hanya atas pilihan Admin melalui tombol, bukan otomatis saat stale. */
function reloadLatest(): void {
    allowNavigation.value = true;
    if (typeof window !== 'undefined') {
        router.visit(window.location.href, {
            preserveState: false,
            preserveScroll: false,
        });
    }
}

function handleBeforeUnload(event: BeforeUnloadEvent): void {
    if (! dirty.value) {
        return;
    }
    event.preventDefault();
    event.returnValue = '';
}

function handleInertiaBefore(event: Event): boolean | void {
    if (! dirty.value || allowNavigation.value || form.processing) {
        return;
    }
    const leave = typeof window === 'undefined'
        ? true
        : window.confirm('Perubahan belum disimpan. Tinggalkan halaman ini?');
    if (leave) {
        return;
    }
    event.preventDefault();

    return false;
}

let removeBeforeListener: (() => void) | null = null;

onMounted(() => {
    window.addEventListener('beforeunload', handleBeforeUnload);
    removeBeforeListener = router.on('before', handleInertiaBefore);
});

onBeforeUnmount(() => {
    window.removeEventListener('beforeunload', handleBeforeUnload);
    removeBeforeListener?.();
});
</script>

<template>
    <AppShell :auth="props.auth" :manage-ai="props.manageAi" :notification-endpoints="props.notificationEndpoints">
        <Head :title="`Koreksi PM — ${execution.identity?.machineName ?? 'Data historis'}`" />
        <section class="mx-auto min-w-0 max-w-[1200px] space-y-6 text-sm" aria-labelledby="pm-review-edit-title">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div class="min-w-0 space-y-2">
                    <PageHeader
                        id="pm-review-edit-title"
                        title="Koreksi hasil PM"
                        eyebrow="PM Review / Edit"
                        :description="execution.identity === null ? 'Data historis tidak tersedia (legacy).' : `${execution.identity.machineCode} · ${execution.identity.machineName}`"
                    />
                    <div class="flex flex-wrap items-center gap-2">
                        <VChip size="small" variant="tonal" color="warning">{{ reviewStatusLabel(execution.status) }}</VChip>
                        <span class="text-xs text-prime-muted">Revisi {{ execution.revision }}</span>
                        <span class="text-xs text-prime-muted">Tanggal PM {{ formatReviewDate(execution.scheduledDate) }}</span>
                    </div>
                </div>
                <Link :href="showUrl" :class="secondaryLinkClass">Kembali ke detail</Link>
            </div>

            <VAlert v-if="props.flash.error !== null && ! hasStale" type="error" variant="tonal" role="alert" :text="props.flash.error" />
            <VAlert v-if="hasStale" type="error" variant="tonal" role="alert">
                {{ staleMessage }}
                Hasil terbaru tidak dimuat otomatis. Muat ulang halaman lalu tinjau kembali sebelum menyimpan.
                <div class="mt-2">
                    <VBtn size="small" variant="text" @click="reloadLatest">Muat ulang data terbaru</VBtn>
                </div>
            </VAlert>
            <VAlert v-if="generalError !== ''" type="error" variant="tonal" role="alert" :text="generalError" />
            <VAlert v-if="noChangeError !== '' && ! hasChanges" type="info" variant="tonal" role="status" :text="noChangeError" />

            <VForm @submit.prevent="submit" class="space-y-6">
                <section aria-labelledby="pm-review-edit-meta-title" class="rounded-card border border-prime-border bg-prime-surface p-4">
                    <h2 id="pm-review-edit-meta-title" class="mb-3 text-base font-semibold">Informasi koreksi</h2>
                    <div class="grid gap-4 lg:grid-cols-2">
                        <VTextField
                            id="pm-review-submitted-at"
                            v-model="draft.submittedAt"
                            type="datetime-local"
                            label="Tanggal Submit PM"
                            :error-messages="displayError('submitted_at')"
                            hint="Waktu Asia/Jakarta (WIB). Biarkan tidak berubah bila tidak perlu dikoreksi."
                            persistent-hint
                        />
                        <VTextarea
                            id="pm-review-review-note"
                            v-model="draft.reviewNote"
                            label="Catatan review (opsional)"
                            rows="2"
                            auto-grow
                            maxlength="2000"
                            :error-messages="displayError('review_note')"
                            hint="Kosongkan untuk menghapus catatan review."
                            persistent-hint
                        />
                    </div>
                    <VTextarea
                        id="pm-review-change-note"
                        v-model="form.change_note"
                        label="Alasan perubahan"
                        rows="2"
                        auto-grow
                        maxlength="1000"
                        :counter="1000"
                        :error-messages="displayError('change_note')"
                        class="mt-4"
                    />
                </section>

                <VExpansionPanels v-model="openPanels" multiple>
                    <VExpansionPanel v-for="part in parts" :key="part.key" :value="part.key" class="mb-2 rounded-lg border border-prime-border">
                        <template #title>
                            <div class="flex min-w-0 flex-wrap items-center gap-2">
                                <span class="break-words font-semibold text-prime-ink">{{ part.name }}</span>
                                <VChip v-if="partWarningCount(part) > 0" size="small" color="warning" variant="tonal" prepend-icon="mdi-alert-outline">
                                    {{ partWarningCount(part) }} Warning
                                </VChip>
                            </div>
                        </template>
                        <template #text>
                            <div class="space-y-4">
                                <p v-if="part.description" class="break-words text-sm text-prime-muted">{{ part.description }}</p>

                                <p
                                    v-if="partNoteIdentity(part) !== null && partNoteLocked(part, notesContract) && (part.partNote ?? '').trim() !== ''"
                                    class="part-note__readonly text-sm text-prime-muted"
                                >
                                    <span class="block text-xs font-semibold uppercase tracking-wide text-prime-primary">Catatan sebelumnya</span>
                                    <span>{{ part.partNote }}</span>
                                </p>
                                <VTextarea
                                    v-else-if="partNoteIdentity(part) !== null && !partNoteLocked(part, notesContract)"
                                    :id="`pm-review-part-${partNoteIdentity(part)}-note`"
                                    :model-value="draft.partNotes[partNoteIdentity(part) ?? 0] ?? ''"
                                    label="Catatan bagian (opsional)"
                                    rows="2"
                                    auto-grow
                                    :error-messages="displayError(`part_notes.${partNoteIdentity(part)}`)"
                                    hint="Kosongkan untuk menghapus catatan Part."
                                    persistent-hint
                                    @update:model-value="draft.partNotes[partNoteIdentity(part) ?? 0] = String($event ?? '')"
                                />

                                <div class="divide-y divide-prime-border">
                                    <article
                                        v-for="standard in part.standards"
                                        :id="`pm-review-standard-${standard.id}-group`"
                                        :key="standard.id"
                                        class="space-y-3 py-4"
                                        tabindex="-1"
                                        :aria-labelledby="`pm-review-standard-${standard.id}-title`"
                                    >
                                        <header class="flex flex-wrap items-start justify-between gap-2">
                                            <div class="min-w-0">
                                                <h3 :id="`pm-review-standard-${standard.id}-title`" class="break-words font-semibold">{{ standard.name }}</h3>
                                                <p v-if="standard.description" class="break-words text-sm text-prime-muted">{{ standard.description }}</p>
                                            </div>
                                            <div class="flex flex-wrap gap-1">
                                                <VChip v-if="standard.required" size="small" variant="outlined">Wajib</VChip>
                                                <VChip v-if="standard.warning.active" size="small" color="warning" variant="tonal" prepend-icon="mdi-alert-outline">Warning</VChip>
                                            </div>
                                        </header>
                                        <VAlert v-if="standard.warning.active" type="warning" variant="tonal" density="compact" role="status">
                                            {{ standard.warning.message ?? 'Hasil ini memiliki Warning.' }}
                                        </VAlert>

                                        <template v-if="numericResult(standard) !== null">
                                            <p class="text-sm text-prime-muted">{{ numericBoundText(standard) }} · batas berasal dari snapshot beku.</p>
                                            <VTextField
                                                :id="`pm-review-standard-${standard.id}-field`"
                                                v-model="draft.numbers[standard.id]"
                                                type="text"
                                                inputmode="decimal"
                                                :label="`Aktual${unitSuffix(standard)}`"
                                                :error-messages="standardError([`items.${standard.id}.number_value`, `items.${standard.id}`])"
                                                :hint="isNumericClearable(standard) ? 'Boleh dikosongkan untuk menghapus hasil Optional V2.' : (standard.definitionVersion === 'legacy' ? 'Numeric legacy wajib memiliki nilai.' : 'Nilai wajib diisi.')"
                                                persistent-hint
                                                class="max-w-sm"
                                            />
                                        </template>

                                        <template v-else-if="legacyResult(standard) !== null">
                                            <template v-if="isLegacyMultiple(standard)">
                                                <fieldset class="space-y-2">
                                                    <legend class="text-sm font-medium">Pilihan Maintenance (jamak)</legend>
                                                    <VCheckbox
                                                        v-for="option in legacyResult(standard)?.options ?? []"
                                                        :key="option"
                                                        :model-value="multipleSelection(standard.id).includes(option)"
                                                        :label="option"
                                                        density="compact"
                                                        hide-details
                                                        @update:model-value="toggleLegacy(standard.id, option, $event)"
                                                    />
                                                    <VBtn
                                                        v-if="(legacyResult(standard)?.selected ?? []).length > 0 || (legacyResult(standard)?.scalar ?? '') !== ''"
                                                        size="small"
                                                        variant="text"
                                                        @click="clearLegacy(standard.id)"
                                                    >
                                                        Kosongkan hasil
                                                    </VBtn>
                                                    <p v-if="(legacyResult(standard)?.selected ?? []).length === 0 && legacyResult(standard)?.scalar" class="text-xs text-prime-muted">
                                                        Nilai lama: {{ legacyResult(standard)?.scalar }}. Pilih opsi untuk menggantinya; biarkan kosong untuk mempertahankan.
                                                    </p>
                                                    <p
                                                        v-if="standardError([`items.${standard.id}.action_value`, `items.${standard.id}`, `execution_clear.${standard.id}`]) !== undefined"
                                                        class="text-sm text-prime-danger"
                                                        role="alert"
                                                    >
                                                        {{ standardError([`items.${standard.id}.action_value`, `items.${standard.id}`, `execution_clear.${standard.id}`]) }}
                                                    </p>
                                                </fieldset>
                                            </template>
                                            <template v-else>
                                                <fieldset class="space-y-2">
                                                    <legend class="text-sm font-medium">Hasil pemeriksaan</legend>
                                                    <VRadioGroup
                                                        :model-value="singleValue(standard.id)"
                                                        :error-messages="standardError([`items.${standard.id}.action_value`, `items.${standard.id}`])"
                                                        @update:model-value="setSingle(standard.id, $event)"
                                                    >
                                                        <VRadio
                                                            v-for="option in legacyResult(standard)?.options ?? []"
                                                            :key="option"
                                                            :value="option"
                                                            :label="option"
                                                            density="compact"
                                                        />
                                                    </VRadioGroup>
                                                    <p v-if="(legacyResult(standard)?.options ?? []).length === 0" class="text-xs text-prime-muted">
                                                        Opsi tidak tersedia pada snapshot; hasil tidak dapat diubah.
                                                    </p>
                                                </fieldset>
                                            </template>
                                        </template>

                                        <template v-else>
                                            <section v-if="conditionOptions(standard).length > 0" :aria-labelledby="`pm-review-condition-label-${standard.id}`" class="space-y-2">
                                                <h4 :id="`pm-review-condition-label-${standard.id}`" class="text-sm font-medium">Condition (pilih satu)</h4>
                                                <VRadioGroup
                                                    :model-value="contextualInput(standard.id).condition_action_id"
                                                    :error-messages="standardError([`execution_contextual.${standard.id}.condition_action_id`, `execution_contextual.${standard.id}`])"
                                                    @update:model-value="setCondition(standard.id, $event)"
                                                >
                                                    <VRadio
                                                        v-for="option in conditionOptions(standard)"
                                                        :key="option.id"
                                                        :value="option.id"
                                                        :label="option.label"
                                                        density="compact"
                                                    />
                                                </VRadioGroup>
                                                <VBtn
                                                    v-if="! standard.required"
                                                    size="small"
                                                    variant="text"
                                                    @click="setCondition(standard.id, null)"
                                                >
                                                    Kosongkan pilihan Condition
                                                </VBtn>
                                            </section>

                                            <section v-if="maintenanceOptions(standard).length > 0" :aria-labelledby="`pm-review-maintenance-label-${standard.id}`" class="space-y-2">
                                                <h4 :id="`pm-review-maintenance-label-${standard.id}`" class="text-sm font-medium">Maintenance</h4>
                                                <VCheckbox
                                                    v-for="option in maintenanceOptions(standard)"
                                                    :key="option.id"
                                                    :model-value="maintenanceChecked(standard.id, option.id)"
                                                    :label="option.label"
                                                    :disabled="! isMixedContextual(standard) && maintenanceNone(standard.id)"
                                                    density="compact"
                                                    hide-details
                                                    @update:model-value="toggleMaintenance(standard, option.id, $event)"
                                                />
                                                <VCheckbox
                                                    v-if="! isMixedContextual(standard)"
                                                    :model-value="maintenanceNone(standard.id)"
                                                    label="Tanpa Tindakan"
                                                    density="compact"
                                                    hide-details
                                                    @update:model-value="setMaintenanceNone(standard.id, $event)"
                                                />
                                                <p v-if="isMixedContextual(standard)" class="text-xs text-prime-muted">
                                                    Mengosongkan semua tindakan dicatat sebagai Tanpa Tindakan.
                                                </p>
                                                <p v-else class="text-xs text-prime-muted">Tanpa Tindakan harus dipilih eksplisit dan berbeda dari belum dijawab.</p>
                                                <p
                                                    v-if="maintenanceError(standard) !== undefined"
                                                    class="text-sm text-prime-danger"
                                                    role="alert"
                                                >
                                                    {{ maintenanceError(standard) }}
                                                </p>
                                            </section>
                                        </template>

                                        <VTextarea
                                            v-if="notesContract === 'previous' && standard.definitionVersion === 'v2' && standard.canManageStandardNotes !== false"
                                            :model-value="draft.standardNotes[standard.id] ?? ''"
                                            label="Catatan Standard"
                                            rows="2"
                                            auto-grow
                                            :error-messages="standardError([`standard_notes.${standard.id}`])"
                                            hint="Kosongkan untuk menghapus catatan Standard ini."
                                            persistent-hint
                                            @update:model-value="draft.standardNotes[standard.id] = String($event ?? '')"
                                        />
                                        <p
                                            v-else-if="standard.standardNote !== null && standard.standardNote.trim() !== ''"
                                            class="text-xs text-prime-muted"
                                        >
                                            Catatan Standard historis: {{ standard.standardNote }} (tidak dapat diubah).
                                        </p>
                                    </article>
                                </div>

                                <div
                                    v-if="notesContract === 'part_v1' && (part.historicalMedia ?? []).length > 0"
                                    class="space-y-2 border-t border-prime-border pt-4"
                                >
                                    <h4 class="text-sm font-semibold text-prime-ink">
                                        Dokumentasi bagian
                                    </h4>
                                    <ReviewMediaGrid
                                        :media="part.historicalMedia ?? []"
                                        :label="`Dokumentasi ${part.name}`"
                                        @open="openMedia"
                                    />
                                </div>
                            </div>
                        </template>
                    </VExpansionPanel>
                </VExpansionPanels>

                <div class="flex flex-col gap-2 sm:flex-row sm:justify-end">
                    <Link :href="showUrl" :class="secondaryLinkClass">Batal tanpa simpan</Link>
                    <VBtn type="submit" color="primary" :loading="form.processing" :disabled="form.processing || hasStale">
                        Simpan koreksi
                    </VBtn>
                </div>
            </VForm>
        </section>
        <ReviewMediaDialog
            v-model="mediaDialogOpen"
            :media="activeMedia"
            @closed="handleMediaClosed"
        />
    </AppShell>
</template>
