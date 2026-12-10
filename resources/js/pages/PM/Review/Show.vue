<script setup lang="ts">
import { computed, nextTick, ref, shallowRef, watch } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AppShell from '../../../layouts/AppShell.vue';
import PageHeader from '../../../components/PageHeader.vue';
import ReviewMediaDialog from './ReviewMediaDialog.vue';
import ReviewMediaGrid from './ReviewMediaGrid.vue';
import {
    formatMeasure,
    formatReviewDate,
    formatReviewDateTime,
    isLegacyMultiple,
    reviewStatusLabel,
} from './review-contract';
import type {
    ReviewContextualResult,
    ReviewLegacyActionResult,
    ReviewMedia,
    ReviewNumericResult,
    ReviewPart,
    ReviewShowProps,
    ReviewStandard,
} from './review-contract';

const page = usePage<ReviewShowProps>();
const props = computed(() => page.props as ReviewShowProps);

const secondaryLinkClass = 'inline-flex min-h-11 items-center justify-center rounded-lg border border-prime-border bg-prime-surface px-4 text-sm font-medium text-prime-ink hover:bg-prime-soft';

const execution = computed(() => props.value.execution);
const actions = computed(() => props.value.actions);
const summary = computed(() => props.value.summary);
const machineName = computed(() => execution.value.identity?.machineName ?? 'Data historis tidak tersedia (legacy)');

// Pada part_v1 media Part adalah dokumentasi canonical per Part; label
// historis hanya berlaku untuk kontrak previous.
const usesPartDocumentation = computed(() => execution.value.notesContract === 'part_v1');
const checksheetText = computed(() => (
    execution.value.checksheet === null
        ? 'Checksheet historis tidak tersedia'
        : `${execution.value.checksheet.code} · ${execution.value.checksheet.name}`
));

const warningOnly = shallowRef(false);
const openPanels = shallowRef<string[]>(initialOpenKeys());

const visibleParts = computed<ReviewPart[]>(() => {
    if (! warningOnly.value) {
        return props.value.parts;
    }

    return props.value.parts
        .map((part) => ({
            ...part,
            standards: part.standards.filter((standard) => standard.warning.active),
        }))
        .filter((part) => part.standards.length > 0);
});

const visibleStandardCount = computed(() => (
    visibleParts.value.reduce((total, part) => total + part.standards.length, 0)
));

const warningOnlyEmpty = computed(() => warningOnly.value && visibleParts.value.length === 0);

const partsEmpty = computed(() => props.value.parts.length === 0);

const mediaDialogOpen = shallowRef(false);
const activeMedia = shallowRef<ReviewMedia | null>(null);
const mediaTrigger = ref<HTMLElement | null>(null);

const approvalOpen = shallowRef(false);
const approvalNote = shallowRef('');
const approvalProcessing = shallowRef(false);
const approvalErrors = shallowRef<Record<string, string>>({});
const approvalTrigger = ref<HTMLElement | null>(null);
const approvalBlocked = shallowRef(
    (page.props as { errors?: Record<string, string> }).errors?.expected_revision !== undefined,
);
// Revision dibekukan saat halaman dimuat; stale tidak boleh diganti diam-diam.
const approvalRevision = execution.value.revision;

const deleteOpen = shallowRef(false);
const deleteConfirmed = shallowRef(false);
const deleteProcessing = shallowRef(false);
const deleteErrors = shallowRef<Record<string, string>>({});
const deleteTrigger = ref<HTMLElement | null>(null);

const approvalError = computed(() => (
    Object.keys(approvalErrors.value).length === 0
        ? ''
        : firstErrorText(approvalErrors.value, 'Persetujuan ditolak. Periksa hasil terbaru lalu coba lagi.')
));
const approvalStale = computed(() => approvalBlocked.value || approvalErrors.value.expected_revision !== undefined);
const deleteError = computed(() => (
    Object.keys(deleteErrors.value).length === 0
        ? ''
        : firstErrorText(deleteErrors.value, 'Hasil PM tidak dapat dihapus.')
));

function initialOpenKeys(): string[] {
    const keys = new Set<string>();
    const first = props.value.parts[0];
    if (first !== undefined) {
        keys.add(first.key);
    }
    for (const part of props.value.parts) {
        if (part.standards.some((standard) => standard.warning.active)) {
            keys.add(part.key);
        }
    }

    return [...keys];
}

watch(warningOnly, (value) => {
    openPanels.value = value
        ? visibleParts.value.map((part) => part.key)
        : initialOpenKeys();
});

function firstErrorText(errors: Record<string, string>, fallback: string): string {
    if (errors.expected_revision !== undefined && errors.expected_revision !== '') {
        return `${errors.expected_revision} Data terbaru tidak dimuat otomatis; muat ulang halaman.`;
    }
    const first = Object.values(errors).find((value) => typeof value === 'string' && value !== '');

    return first ?? fallback;
}

function statusColor(value: string): 'warning' | 'success' | undefined {
    if (value === 'waiting_review') {
        return 'warning';
    }
    if (value === 'approved') {
        return 'success';
    }

    return undefined;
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

function conditionInfo(standard: ReviewStandard): { label: string; semantic: string | null } {
    const result = contextualResult(standard);
    if (result === null) {
        return { label: '—', semantic: null };
    }
    const selected = result.condition_actions.find(
        (option) => option.action_id === result.result.condition_action_id,
    );

    return {
        label: selected?.label ?? 'Belum dijawab',
        semantic: result.result.condition_semantic_code,
    };
}

function conditionChipColor(semantic: string | null): 'success' | 'error' | undefined {
    if (semantic === 'ok') {
        return 'success';
    }
    if (semantic === 'ng') {
        return 'error';
    }

    return undefined;
}

function maintenanceState(standard: ReviewStandard): 'none' | 'performed' | null {
    return contextualResult(standard)?.result.maintenance_state ?? null;
}

function maintenanceLabels(standard: ReviewStandard): string[] {
    const result = contextualResult(standard);
    if (result === null || result.result.maintenance_state !== 'performed') {
        return [];
    }

    return result.result.maintenance_action_ids.map((actionId) => (
        result.maintenance_actions.find((option) => option.action_id === actionId)?.label
        ?? `#${actionId}`
    ));
}

function legacyLabels(standard: ReviewStandard): string[] {
    const result = legacyResult(standard);
    if (result === null) {
        return [];
    }
    if (isLegacyMultiple(standard)) {
        return result.selected;
    }

    return result.scalar !== null && result.scalar !== '' ? [result.scalar] : [];
}

function legacyScalarFallback(standard: ReviewStandard): string | null {
    const result = legacyResult(standard);
    if (result === null || ! isLegacyMultiple(standard) || result.selected.length > 0) {
        return null;
    }

    return result.scalar !== null && result.scalar !== '' ? result.scalar : null;
}

function actualText(standard: ReviewStandard): string {
    const result = numericResult(standard);
    if (result === null) {
        return '—';
    }
    const unit = result.unit === null || result.unit === '' ? '' : ` ${result.unit}`;

    return `${formatMeasure(result.actual)}${unit}`;
}

function boundLabel(standard: ReviewStandard): string {
    const result = numericResult(standard);

    return result !== null && result.target !== null && result.target !== '' ? 'Target' : 'Rentang';
}

function conditionSemanticLabel(semantic: string | null): string {
    if (semantic === 'ok') {
        return 'OK';
    }
    if (semantic === 'ng') {
        return 'NG';
    }

    return (semantic ?? '').toUpperCase();
}

function boundText(standard: ReviewStandard): string {
    const result = numericResult(standard);
    if (result === null) {
        return '—';
    }
    const unit = result.unit === null || result.unit === '' ? '' : ` ${result.unit}`;
    if (result.target !== null && result.target !== '') {
        return `${formatMeasure(result.target)}${unit}`;
    }
    if (result.min === null && result.max === null) {
        return '—';
    }

    return `${formatMeasure(result.min)} – ${formatMeasure(result.max)}${unit}`;
}

function partWarningCount(part: ReviewPart): number {
    return part.standards.filter((standard) => standard.warning.active).length;
}

function openMedia(media: ReviewMedia, event: MouseEvent): void {
    mediaTrigger.value = event.currentTarget instanceof HTMLElement ? event.currentTarget : null;
    activeMedia.value = media;
    mediaDialogOpen.value = true;
}

async function handleMediaClosed(): Promise<void> {
    await nextTick();
    activeMedia.value = null;
    mediaTrigger.value?.focus();
}

function openApproval(event: MouseEvent): void {
    if (actions.value.approveUrl === null || approvalBlocked.value) {
        return;
    }
    approvalTrigger.value = event.currentTarget instanceof HTMLElement ? event.currentTarget : null;
    approvalNote.value = execution.value.reviewNote ?? '';
    approvalErrors.value = {};
    approvalOpen.value = true;
}

function closeApproval(): void {
    if (approvalProcessing.value) {
        return;
    }
    approvalOpen.value = false;
}

async function restoreApprovalFocus(): Promise<void> {
    await nextTick();
    approvalTrigger.value?.focus();
}

function confirmApproval(): void {
    const url = actions.value.approveUrl;
    if (url === null || approvalProcessing.value || approvalStale.value) {
        return;
    }
    approvalProcessing.value = true;
    approvalErrors.value = {};
    const reviewNote = approvalNote.value.trim();
    router.patch(url, {
        expected_revision: approvalRevision,
        ...(reviewNote === (execution.value.reviewNote ?? '') ? {} : { review_note: reviewNote }),
    }, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => { approvalOpen.value = false; },
        onError: (errors) => {
            approvalErrors.value = errors;
            if (errors.expected_revision !== undefined) {
                approvalBlocked.value = true;
            }
        },
        onFinish: () => { approvalProcessing.value = false; },
    });
}

function openDelete(event: MouseEvent): void {
    if (actions.value.deleteUrl === null) {
        return;
    }
    deleteTrigger.value = event.currentTarget instanceof HTMLElement ? event.currentTarget : null;
    deleteConfirmed.value = false;
    deleteErrors.value = {};
    deleteOpen.value = true;
}

function closeDelete(): void {
    if (deleteProcessing.value) {
        return;
    }
    deleteOpen.value = false;
}

async function restoreDeleteFocus(): Promise<void> {
    await nextTick();
    deleteTrigger.value?.focus();
}

function confirmDelete(): void {
    const url = actions.value.deleteUrl;
    if (url === null || ! deleteConfirmed.value || deleteProcessing.value) {
        return;
    }
    deleteProcessing.value = true;
    deleteErrors.value = {};
    router.delete(url, {
        preserveScroll: true,
        onSuccess: () => { deleteOpen.value = false; },
        onError: (errors) => { deleteErrors.value = errors; },
        onFinish: () => { deleteProcessing.value = false; },
    });
}

/** Admin memilih memuat ulang; revision tidak pernah diganti otomatis. */
function reloadLatest(): void {
    if (typeof window !== 'undefined') {
        router.visit(window.location.href, {
            preserveState: false,
            preserveScroll: false,
        });
    }
}
</script>

<template>
    <AppShell :auth="props.auth" :manage-ai="props.manageAi" :notification-endpoints="props.notificationEndpoints">
        <Head :title="`PM Review — ${machineName}`" />
        <section class="mx-auto min-w-0 max-w-[1440px] space-y-6 text-sm" aria-labelledby="pm-review-detail-title">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                <div class="min-w-0 space-y-2">
                    <PageHeader id="pm-review-detail-title" :title="machineName" eyebrow="PM Review / Detail" :description="checksheetText" />
                    <div class="flex flex-wrap items-center gap-2">
                        <VChip size="small" variant="tonal" :color="statusColor(execution.status)">
                            {{ reviewStatusLabel(execution.status) }}
                        </VChip>
                        <span class="text-xs text-prime-muted">Revisi {{ execution.revision }}</span>
                    </div>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Link :href="actions.indexUrl" :class="secondaryLinkClass">Kembali</Link>
                    <Link v-if="actions.editUrl !== null" :href="actions.editUrl" :class="secondaryLinkClass">Edit Hasil</Link>
                    <VBtn v-if="actions.approveUrl !== null" color="primary" prepend-icon="mdi-check" :disabled="approvalBlocked" @click="openApproval">
                        Setujui PM
                    </VBtn>
                    <VBtn v-if="actions.deleteUrl !== null" color="error" variant="text" prepend-icon="mdi-delete-outline" @click="openDelete">
                        Hapus
                    </VBtn>
                </div>
            </div>

            <VAlert v-if="props.flash.success" type="success" variant="tonal" role="status" :text="props.flash.success" />
            <VAlert v-if="props.flash.error" type="error" variant="tonal" role="alert" :text="props.flash.error" />
            <VAlert v-if="approvalBlocked && ! approvalOpen" type="error" variant="tonal" role="alert">
                Data PM berubah saat approval. Muat ulang halaman dan tinjau hasil terbaru sebelum menyetujui kembali.
                <div class="mt-2">
                    <VBtn size="small" variant="text" @click="reloadLatest">Muat ulang data terbaru</VBtn>
                </div>
            </VAlert>

            <section aria-label="Identitas eksekusi PM" class="rounded-card border border-prime-border bg-prime-surface p-4">
                <dl class="grid grid-cols-1 gap-x-6 gap-y-3 sm:grid-cols-2 xl:grid-cols-4">
                    <div class="min-w-0">
                        <dt class="text-xs text-prime-muted">Mesin</dt>
                        <dd v-if="execution.identity !== null" class="break-words">
                            <span class="font-mono">{{ execution.identity.machineCode }}</span>
                            <span class="block">{{ execution.identity.machineName }}</span>
                        </dd>
                        <dd v-else class="break-words text-prime-muted">Data historis tidak tersedia (legacy)</dd>
                    </div>
                    <div class="min-w-0">
                        <dt class="text-xs text-prime-muted">Lokasi</dt>
                        <dd v-if="execution.identity !== null" class="break-words">
                            <span class="font-mono">{{ execution.identity.locationCode }}</span>
                            <span class="block">{{ execution.identity.locationName }}</span>
                        </dd>
                        <dd v-else class="text-prime-muted">—</dd>
                    </div>
                    <div class="min-w-0">
                        <dt class="text-xs text-prime-muted">Checksheet</dt>
                        <dd class="break-words">{{ checksheetText }}</dd>
                    </div>
                    <div class="min-w-0">
                        <dt class="text-xs text-prime-muted">Tanggal PM</dt>
                        <dd>{{ formatReviewDate(execution.scheduledDate) }}</dd>
                    </div>
                    <div class="min-w-0">
                        <dt class="text-xs text-prime-muted">Operator</dt>
                        <dd class="break-words">{{ execution.operatorName ?? '—' }}</dd>
                    </div>
                    <div class="min-w-0">
                        <dt class="text-xs text-prime-muted">Tanggal Submit</dt>
                        <dd>{{ formatReviewDateTime(execution.submittedAt) }}</dd>
                    </div>
                    <div v-if="execution.approvedAt !== null" class="min-w-0 sm:col-span-2">
                        <dt class="text-xs text-prime-muted">Disetujui</dt>
                        <dd class="break-words">
                            {{ formatReviewDateTime(execution.approvedAt) }}
                            <span v-if="execution.approvedByName !== null"> · {{ execution.approvedByName }}</span>
                        </dd>
                    </div>
                </dl>
                <VAlert v-if="execution.reviewNote !== null && execution.reviewNote.trim() !== ''" type="info" variant="tonal" class="mt-4" role="status">
                    Catatan review: {{ execution.reviewNote }}
                </VAlert>
            </section>

            <section aria-labelledby="pm-review-summary-title">
                <h2 id="pm-review-summary-title" class="sr-only">Ringkasan hasil PM</h2>
                <dl class="grid grid-cols-2 overflow-hidden rounded-card border border-prime-border bg-prime-surface sm:grid-cols-5">
                    <div class="border-b border-prime-border p-4 sm:border-b-0 sm:border-r">
                        <dt class="text-xs text-prime-muted">Standard</dt>
                        <dd class="text-lg font-semibold tabular-nums">{{ summary.standardCount }}</dd>
                    </div>
                    <div class="border-b border-l border-prime-border p-4 sm:border-b-0 sm:border-l-0 sm:border-r">
                        <dt class="text-xs text-prime-muted">Standard berisi</dt>
                        <dd class="text-lg font-semibold tabular-nums">{{ summary.standardsWithResults }}</dd>
                    </div>
                    <div class="border-b border-prime-border p-4 sm:border-b-0 sm:border-r">
                        <dt class="text-xs text-prime-muted">Warning</dt>
                        <dd class="text-lg font-semibold tabular-nums" :class="summary.warningCount > 0 ? 'text-prime-warning' : ''">
                            {{ summary.warningCount }}
                        </dd>
                    </div>
                    <div class="border-b border-l border-prime-border p-4 sm:border-b-0 sm:border-l-0 sm:border-r">
                        <dt class="text-xs text-prime-muted">Foto</dt>
                        <dd class="text-lg font-semibold tabular-nums">{{ summary.photoCount }}</dd>
                    </div>
                    <div class="p-4">
                        <dt class="text-xs text-prime-muted">Video</dt>
                        <dd class="text-lg font-semibold tabular-nums">{{ summary.videoCount }}</dd>
                    </div>
                </dl>
            </section>

            <section aria-labelledby="pm-review-parts-title" class="space-y-3">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <h2 id="pm-review-parts-title" class="text-base font-semibold">Hasil pemeriksaan</h2>
                    <VSwitch v-model="warningOnly" label="Tampilkan Warning saja" color="warning" hide-details density="compact" />
                </div>
                <p v-if="warningOnly" class="text-xs text-prime-muted" role="status">
                    Menampilkan {{ visibleStandardCount }} Standard dengan Warning; hitungan ringkasan tetap global.
                </p>
                <p v-if="partsEmpty" class="rounded-card border border-prime-border bg-prime-surface px-6 py-10 text-center text-prime-muted" role="status">
                    Belum ada Standard pada eksekusi ini.
                </p>
                <p v-else-if="warningOnlyEmpty" class="rounded-card border border-prime-border bg-prime-surface px-6 py-10 text-center text-prime-muted" role="status">
                    Tidak ada Standard dengan Warning pada eksekusi ini.
                </p>
                <VExpansionPanels v-else v-model="openPanels" multiple>
                    <VExpansionPanel v-for="part in visibleParts" :key="part.key" :value="part.key" class="mb-2 rounded-lg border border-prime-border">
                        <template #title>
                            <div class="flex min-w-0 flex-wrap items-center gap-2">
                                <span class="break-words font-semibold text-prime-ink">{{ part.name }}</span>
                                <VChip v-if="partWarningCount(part) > 0" size="small" color="warning" variant="tonal" prepend-icon="mdi-alert-outline">
                                    {{ partWarningCount(part) }} Warning
                                </VChip>
                            </div>
                        </template>
                        <template #text>
                            <div class="space-y-3">
                                <p v-if="part.description" class="break-words text-sm text-prime-muted">{{ part.description }}</p>
                                <p v-if="part.partNote !== null && part.partNote.trim() !== ''" class="break-words text-sm">
                                    <span class="font-medium">{{ usesPartDocumentation ? 'Catatan bagian:' : 'Catatan Part:' }}</span> {{ part.partNote }}
                                </p>

                                <div class="divide-y divide-prime-border">
                                    <article
                                        v-for="standard in part.standards"
                                        :key="standard.id"
                                        class="space-y-3 py-4"
                                        :aria-labelledby="`pm-standard-${standard.id}-title`"
                                    >
                                        <header class="flex flex-wrap items-start justify-between gap-2">
                                            <div class="min-w-0">
                                                <h3 :id="`pm-standard-${standard.id}-title`" class="break-words font-semibold">{{ standard.name }}</h3>
                                                <p v-if="standard.description" class="break-words text-sm text-prime-muted">{{ standard.description }}</p>
                                            </div>
                                            <div class="flex flex-wrap gap-1">
                                                <VChip v-if="standard.required" size="small" variant="outlined">Wajib</VChip>
                                                <VChip v-if="standard.warning.active" size="small" color="warning" variant="tonal" prepend-icon="mdi-alert-outline">Warning</VChip>
                                            </div>
                                        </header>

                                        <dl class="grid gap-3 sm:grid-cols-2">
                                            <template v-if="contextualResult(standard) !== null">
                                                <div v-if="(contextualResult(standard)?.condition_actions.length ?? 0) > 0">
                                                    <dt class="text-xs text-prime-muted">Condition</dt>
                                                    <dd class="flex flex-wrap items-center gap-2">
                                                        <span class="break-words">{{ conditionInfo(standard).label }}</span>
                                                        <VChip
                                                            v-if="conditionInfo(standard).semantic !== null"
                                                            size="small"
                                                            variant="tonal"
                                                            :color="conditionChipColor(conditionInfo(standard).semantic)"
                                                        >
                                                            {{ conditionSemanticLabel(conditionInfo(standard).semantic) }}
                                                        </VChip>
                                                    </dd>
                                                </div>
                                                <div v-if="(contextualResult(standard)?.maintenance_actions.length ?? 0) > 0">
                                                    <dt class="text-xs text-prime-muted">Maintenance</dt>
                                                    <dd class="break-words">
                                                        <template v-if="maintenanceState(standard) === 'performed'">
                                                            <span v-if="maintenanceLabels(standard).length > 0">{{ maintenanceLabels(standard).join(', ') }}</span>
                                                            <span v-else class="text-prime-muted">Tidak ada tindakan</span>
                                                        </template>
                                                        <span v-else-if="maintenanceState(standard) === 'none'">Tidak ada tindakan</span>
                                                        <span v-else class="text-prime-muted">Belum dijawab</span>
                                                    </dd>
                                                </div>
                                            </template>
                                            <template v-else-if="legacyResult(standard) !== null">
                                                <div class="sm:col-span-2">
                                                    <dt class="text-xs text-prime-muted">Hasil</dt>
                                                    <dd class="space-y-1">
                                                        <div class="flex flex-wrap gap-1">
                                                            <VChip v-for="label in legacyLabels(standard)" :key="label" size="small" variant="tonal">{{ label }}</VChip>
                                                            <span v-if="legacyLabels(standard).length === 0" class="text-prime-muted">Belum ada hasil</span>
                                                        </div>
                                                        <p v-if="legacyScalarFallback(standard) !== null" class="text-xs text-prime-muted">
                                                            Nilai lama: {{ legacyScalarFallback(standard) }}
                                                        </p>
                                                    </dd>
                                                </div>
                                            </template>
                                            <template v-else>
                                                <div>
                                                    <dt class="text-xs text-prime-muted">Aktual</dt>
                                                    <dd class="tabular-nums">{{ actualText(standard) }}</dd>
                                                </div>
                                                <div>
                                                    <dt class="text-xs text-prime-muted">{{ boundLabel(standard) }}</dt>
                                                    <dd class="tabular-nums">{{ boundText(standard) }}</dd>
                                                </div>
                                            </template>
                                        </dl>

                                        <VAlert v-if="standard.warning.active" type="warning" variant="tonal" density="compact" role="status">
                                            <template #prepend>
                                                <VIcon icon="mdi-alert-outline" aria-hidden="true" />
                                            </template>
                                            {{ standard.warning.message ?? 'Hasil memerlukan perhatian.' }}
                                        </VAlert>

                                        <div v-if="standard.standardNote !== null && standard.standardNote.trim() !== ''">
                                            <h4 class="text-xs font-medium text-prime-muted">Catatan Standard</h4>
                                            <p class="whitespace-pre-line break-words">{{ standard.standardNote }}</p>
                                        </div>

                                        <div v-if="(standard.media ?? []).length > 0">
                                            <h4 class="mb-2 text-xs font-medium text-prime-muted">Dokumentasi</h4>
                                            <ReviewMediaGrid :media="standard.media ?? []" :label="`Dokumentasi ${standard.name}`" @open="openMedia" />
                                        </div>
                                    </article>
                                </div>

                                <div v-if="!warningOnly && (part.historicalMedia ?? []).length > 0">
                                    <h4 class="text-xs font-medium text-prime-muted">{{ usesPartDocumentation ? 'Dokumentasi bagian' : 'Dokumentasi historis Part' }}</h4>
                                    <p v-if="!usesPartDocumentation" class="mb-2 text-xs text-prime-muted">Lampiran lama tanpa identitas Standard yang dapat dipastikan.</p>
                                    <ReviewMediaGrid :media="part.historicalMedia ?? []" :label="`Dokumentasi ${part.name}`" @open="openMedia" />
                                </div>
                            </div>
                        </template>
                    </VExpansionPanel>
                </VExpansionPanels>
            </section>

            <section v-if="props.unassignedMedia.length > 0" aria-labelledby="pm-review-unassigned-title" class="space-y-2">
                <h2 id="pm-review-unassigned-title" class="text-base font-semibold">Dokumentasi historis tidak terpetakan</h2>
                <p class="text-xs text-prime-muted">Media tidak dapat dikaitkan dengan Part atau Standard tertentu.</p>
                <ReviewMediaGrid :media="props.unassignedMedia" label="Dokumentasi historis tidak terpetakan" @open="openMedia" />
            </section>

            <section aria-labelledby="pm-review-history-title" class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 id="pm-review-history-title" class="text-base font-semibold">Riwayat perubahan</h2>
                    <span class="text-xs text-prime-muted">{{ props.history.length }} catatan</span>
                </div>
                <p v-if="props.history.length === 0" class="rounded-card border border-prime-border bg-prime-surface px-6 py-8 text-center text-prime-muted">
                    Belum ada perubahan.
                </p>
                <div
                    v-else
                    class="min-w-0 overflow-x-auto rounded-card border border-prime-border bg-prime-surface"
                    role="region"
                    aria-label="Tabel riwayat perubahan PM Review"
                    tabindex="0"
                >
                    <table class="w-full min-w-[56rem] border-collapse text-left text-sm">
                        <caption class="sr-only">Riwayat perubahan hasil PM</caption>
                        <thead class="bg-prime-soft">
                            <tr>
                                <th scope="col" class="px-3 py-2 font-medium">Waktu</th>
                                <th scope="col" class="px-3 py-2 font-medium">Pengguna</th>
                                <th scope="col" class="px-3 py-2 font-medium">Field</th>
                                <th scope="col" class="px-3 py-2 font-medium">Nilai lama</th>
                                <th scope="col" class="px-3 py-2 font-medium">Nilai baru</th>
                                <th scope="col" class="px-3 py-2 font-medium">Alasan perubahan</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="entry in props.history" :key="entry.id" class="border-t border-prime-border align-top">
                                <td class="px-3 py-2 whitespace-nowrap">{{ formatReviewDateTime(entry.changedAt) }}</td>
                                <td class="px-3 py-2">{{ entry.actorName ?? '—' }}</td>
                                <td class="px-3 py-2 break-words">{{ entry.fieldLabel }}</td>
                                <td class="px-3 py-2 break-words">{{ entry.oldDisplay ?? '—' }}</td>
                                <td class="px-3 py-2 break-words">{{ entry.newDisplay ?? '—' }}</td>
                                <td class="px-3 py-2 break-words">{{ entry.changeNote ?? '—' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </section>

        <ReviewMediaDialog v-model="mediaDialogOpen" :media="activeMedia" @closed="handleMediaClosed" />

        <VDialog
            v-model="approvalOpen"
            max-width="560"
            :persistent="approvalProcessing"
            aria-labelledby="pm-review-approve-title"
            @click:outside="closeApproval"
            @after-leave="restoreApprovalFocus"
        >
            <VCard>
                <VCardTitle id="pm-review-approve-title">Setujui hasil PM?</VCardTitle>
                <VCardText class="space-y-3">
                    <p class="break-words font-medium">{{ machineName }}</p>
                    <p>{{ summary.standardCount }} Standard · {{ summary.warningCount }} Warning</p>
                    <VAlert v-if="summary.warningCount > 0" type="warning" variant="tonal" role="status">
                        Warning tetap tercatat setelah persetujuan dan tidak menghalangi persetujuan.
                    </VAlert>
                    <VTextarea
                        v-model="approvalNote"
                        label="Catatan review (opsional)"
                        auto-grow
                        maxlength="2000"
                        :error-messages="approvalErrors.review_note"
                    />
                    <VAlert v-if="approvalError !== ''" type="error" variant="tonal" role="alert">
                        {{ approvalError }}
                        <div v-if="approvalStale" class="mt-2">
                            <VBtn size="small" variant="text" @click="reloadLatest">Muat ulang data terbaru</VBtn>
                        </div>
                    </VAlert>
                </VCardText>
                <VCardActions>
                    <VSpacer />
                    <VBtn variant="text" :disabled="approvalProcessing" @click="closeApproval">Batal</VBtn>
                    <VBtn color="primary" :loading="approvalProcessing" :disabled="approvalProcessing || approvalStale" @click="confirmApproval">
                        Setujui PM
                    </VBtn>
                </VCardActions>
            </VCard>
        </VDialog>

        <VDialog
            v-if="actions.deleteUrl !== null"
            v-model="deleteOpen"
            max-width="520"
            :persistent="deleteProcessing"
            aria-labelledby="pm-review-delete-title"
            @click:outside="closeDelete"
            @after-leave="restoreDeleteFocus"
        >
            <VCard>
                <VCardTitle id="pm-review-delete-title">Hapus hasil PM?</VCardTitle>
                <VCardText class="space-y-3">
                    <p class="break-words">Hasil PM <strong>{{ machineName }}</strong> akan dihapus secara permanen.</p>
                    <VCheckbox v-model="deleteConfirmed" label="Saya memahami hasil PM akan dihapus permanen." />
                    <VAlert v-if="deleteError !== ''" type="error" variant="tonal" role="alert">{{ deleteError }}</VAlert>
                </VCardText>
                <VCardActions>
                    <VSpacer />
                    <VBtn variant="text" :disabled="deleteProcessing" @click="closeDelete">Batal</VBtn>
                    <VBtn
                        color="error"
                        :loading="deleteProcessing"
                        :disabled="!deleteConfirmed || deleteProcessing"
                        @click="confirmDelete"
                    >
                        Hapus
                    </VBtn>
                </VCardActions>
            </VCard>
        </VDialog>
    </AppShell>
</template>
