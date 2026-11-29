<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, shallowRef, watch } from 'vue';
import { useDisplay } from 'vuetify';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import AppShell from '../../../layouts/AppShell.vue';
import PageHeader from '../../../components/PageHeader.vue';
import type {
    MasterAction,
    MasterActionCategory,
    MasterActionConditionCode,
    MasterActionPreset,
    MasterActionPresetPage,
    MasterActionProps,
    PresetActionCatalogItem,
    PresetActionCategory,
    PresetActionMember,
} from '../../../types';
import {
    actionCategoryItems,
    buildPresetActionPayload,
    createActionFormState,
    createPresetCreateState,
    createPresetEditState,
    mergePresetChoices,
    validatePresetMembers,
    type PresetMemberRow,
} from './preset-contract';

const page = usePage<MasterActionProps>();
const props = computed(() => page.props as MasterActionProps);
const { width } = useDisplay();
// Card dipakai selama lebar tabel belum cukup untuk menampilkan seluruh kolom.
const useActionCards = computed(() => width.value < 768);
const basePath = computed(() => String(page.url).split('?')[0]);
const search = shallowRef(props.value.filters.search);
const status = shallowRef(props.value.filters.status);
const category = shallowRef(props.value.filters.category);
const activeTab = shallowRef<'actions' | 'presets'>('actions');

const presets = shallowRef<MasterActionPreset[]>([]);
const presetSearch = shallowRef('');
const presetPage = shallowRef(1);
const presetLastPage = shallowRef(1);
const presetLoading = shallowRef(false);
const presetError = shallowRef<string | null>(null);
const presetDialog = shallowRef(false);
const selectedPreset = shallowRef<MasterActionPreset | null>(null);
const presetForm = useForm({ preset_name: '', description: '', actions: [] as { id: number; semantic_code: MasterActionConditionCode | null }[] });
const selectedActionIds = shallowRef<number[]>([]);

const showForm = shallowRef(false);
const selected = shallowRef<MasterAction | null>(null);
const formMode = shallowRef<'create' | 'edit'>('create');
const form = useForm(createActionFormState());

const statusDialog = shallowRef(false);
const statusProcessing = shallowRef(false);
const statusError = shallowRef<string | null>(null);
const pendingStatusUrl = shallowRef<string | null>(null);
const pendingStatusLabel = shallowRef('');
const pendingStatusActive = shallowRef(true);
const pendingStatusTarget = shallowRef<'Action' | 'Preset'>('Action');

const snackbarOpen = shallowRef(false);
const snackbarMessage = shallowRef('');

let searchTimer: ReturnType<typeof setTimeout> | undefined;
let presetSearchTimer: ReturnType<typeof setTimeout> | undefined;
let presetRequestController: AbortController | null = null;
let pendingSearch: string | null = null;

const addActionTrigger = ref<HTMLElement | null>(null);
const addPresetTrigger = ref<HTMLElement | null>(null);
const statusTrigger = ref<HTMLElement | null>(null);

function notify(message: string): void {
    snackbarMessage.value = message;
    snackbarOpen.value = true;
}

async function restoreFocus(trigger: HTMLElement | null): Promise<void> {
    await nextTick();
    trigger?.focus();
}

const categoryLabels: Record<MasterActionCategory, string> = {
    condition: 'Kondisi',
    maintenance: 'Maintenance',
    legacy_unclassified: 'Belum diklasifikasikan',
};

const hasActionFilter = computed(() => Boolean(
    props.value.filters.search
    || props.value.filters.status !== 'all'
    || props.value.filters.category !== 'all',
));
const actionEmptyText = computed(() => (hasActionFilter.value ? 'Tidak ada Action yang sesuai.' : 'Belum ada Action.'));
const presetEmptyText = computed(() => (presetSearch.value.trim() ? 'Tidak ada preset yang sesuai.' : 'Belum ada preset.'));

const formTitle = computed(() => (formMode.value === 'edit' ? 'Edit Action' : 'Tambah Action'));

const presetFormTitle = computed(() => (selectedPreset.value ? 'Edit Preset' : 'Tambah Preset'));

const createCategoryItems = [
    { title: 'Kondisi', value: 'condition' as PresetActionCategory },
    { title: 'Maintenance', value: 'maintenance' as PresetActionCategory },
];

const conditionAssessmentItems = [
    { title: 'Memenuhi standar', value: 'ok' as MasterActionConditionCode },
    { title: 'Tidak memenuhi standar', value: 'ng' as MasterActionConditionCode },
];

/**
 * Penilaian per anggota Preset; hanya nilai pivot yang dikirim ke backend.
 * Memakai `ref` karena VSelect mengubah nilai per-ID secara in-place.
 */
const presetAssessments = ref<Record<number, MasterActionConditionCode | null>>({});

/**
 * Anggota Preset yang sudah tidak ada di katalog tetap terlihat agar dapat
 * dihapus secara eksplisit; penilaiannya hanya berasal dari pivot Preset.
 */
const selectedPresetActions = computed<PresetMemberRow[]>(() => selectedActionIds.value.map((id) => {
    const catalogItem = props.value.presetActions.find((action) => action.id === id);
    const existingMember = selectedPreset.value?.actions.find((action) => action.id === id);
    const member = catalogItem ?? existingMember;
    if (! member) return null;

    return {
        ...member,
        semantic_code: member.category === 'maintenance' ? null : (presetAssessments.value[id] ?? null),
    };
}));
const resolvedPresetActions = computed(() => selectedPresetActions.value.filter((action): action is PresetActionMember => action !== null));
const conditionPresetActions = computed(() => resolvedPresetActions.value.filter((action) => action.category === 'condition'));
const maintenancePresetActions = computed(() => resolvedPresetActions.value.filter((action) => action.category === 'maintenance'));
const legacyPresetMembers = computed(() => resolvedPresetActions.value.filter((action) => action.category === 'legacy_unclassified'));
/** Anggota yang tidak memenuhi syarat dipisahkan dari Condition belum dinilai. */
const presetValidation = computed(() => validatePresetMembers(selectedPresetActions.value));
const unassessedConditionMembers = computed(() => presetValidation.value.unassessedConditionIds);
const showIncompleteConditionGroup = computed(() => presetValidation.value.showIncompleteConditionGroup);
const presetSaveDisabled = computed(() => (
    presetForm.processing
    || ! presetForm.preset_name.trim()
    || selectedActionIds.value.length === 0
    || presetValidation.value.hasIneligibleMembers
    || unassessedConditionMembers.value.length > 0
    || showIncompleteConditionGroup.value
));
const presetChoices = computed<PresetActionCatalogItem[]>(() => mergePresetChoices(
    props.value.presetActions,
    selectedPreset.value?.actions ?? [],
));

watch(selectedActionIds, (ids) => {
    const next: Record<number, MasterActionConditionCode | null> = {};
    for (const id of ids) next[id] = presetAssessments.value[id] ?? null;
    presetAssessments.value = next;
}, { deep: true });

const categoryItems = computed(() => formMode.value === 'create'
    ? createCategoryItems
    : actionCategoryItems(selected.value?.category ?? null));

const assessmentLabels: Record<MasterActionConditionCode, string> = {
    ok: 'Memenuhi standar',
    ng: 'Tidak memenuhi standar',
};

function presetMembersByCategory(preset: MasterActionPreset, target: MasterActionCategory): PresetActionMember[] {
    return preset.actions.filter((action) => action.category === target);
}

function memberNote(action: PresetActionMember): string {
    const notes: string[] = [];
    if (action.is_active === false) notes.push('Nonaktif');
    if (action.category === 'legacy_unclassified') notes.push('Belum diklasifikasikan');

    return notes.length > 0 ? ` · ${notes.join(' · ')}` : '';
}

function conditionAssessmentText(action: PresetActionMember): string {
    return action.semantic_code ? assessmentLabels[action.semantic_code] : 'Belum dinilai';
}

function changeStatus(value: unknown): void {
    clearTimeout(searchTimer);
    pendingSearch = null;
    status.value = String(value) as MasterActionProps['filters']['status'];
    visit({ status: status.value, search: search.value }, true);
}

function changeCategory(value: string): void {
    clearTimeout(searchTimer);
    pendingSearch = null;
    category.value = value as MasterActionProps['filters']['category'];
    visit({ category: category.value, search: search.value }, true);
}

watch(() => props.value.filters.category, (value) => {
    category.value = value;
});

watch(() => props.value.filters.status, (value) => {
    status.value = value;
});

watch(() => props.value.filters.search, (value) => {
    if (value === pendingSearch) {
        pendingSearch = null;
        return;
    }

    clearTimeout(searchTimer);
    pendingSearch = null;
    search.value = value;
});

watch(search, (value) => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => {
        if (value !== props.value.filters.search) {
            pendingSearch = value;
            visit({ search: value }, true);
        }
    }, 300);
});

function buildQuery(changes: Record<string, string | number | undefined>, resetPage: boolean): Record<string, string | number> {
    const merged: Record<string, string | number | undefined> = {
        search: props.value.filters.search,
        status: status.value,
        category: category.value,
        ...changes,
    };
    if (resetPage) merged.page = 1;

    return Object.fromEntries(Object.entries(merged).filter((entry): entry is [string, string | number] => entry[1] !== undefined && entry[1] !== ''));
}

function visit(changes: Record<string, string | number | undefined>, resetPage = false): void {
    router.get(basePath.value, buildQuery(changes, resetPage), { preserveState: true, preserveScroll: true });
}

async function loadPresets(): Promise<void> {
    presetRequestController?.abort();
    const controller = new AbortController();
    presetRequestController = controller;
    presetLoading.value = true;
    presetError.value = null;
    try {
        const query = new URLSearchParams({ search: String(presetSearch.value ?? ''), page: String(presetPage.value) });
        const response = await fetch(`${props.value.presetIndexUrl}?${query}`, { headers: { Accept: 'application/json' }, signal: controller.signal });
        if (! response.ok) throw new Error('Daftar preset tidak dapat dimuat.');
        const result = await response.json() as MasterActionPresetPage;
        if (controller.signal.aborted || presetRequestController !== controller) return;
        presets.value = result.data;
        presetPage.value = result.current_page;
        presetLastPage.value = result.last_page;
    } catch {
        if (!controller.signal.aborted && presetRequestController === controller) presetError.value = 'Daftar preset tidak dapat dimuat.';
    } finally {
        if (presetRequestController === controller) {
            presetLoading.value = false;
            presetRequestController = null;
        }
    }
}

function changePresetPage(page: number): void {
    presetPage.value = page;
    void loadPresets();
}

function startPresetCreate(event?: Event): void {
    addPresetTrigger.value = event?.currentTarget instanceof HTMLElement ? event.currentTarget : null;
    selectedPreset.value = null;
    const state = createPresetCreateState();
    presetForm.preset_name = state.preset_name;
    presetForm.description = state.description;
    presetForm.actions = state.actions;
    presetForm.clearErrors();
    selectedActionIds.value = state.selectedActionIds;
    presetAssessments.value = state.assessments;
    presetDialog.value = true;
}

function startPresetEdit(preset: MasterActionPreset, event?: Event): void {
    addPresetTrigger.value = event?.currentTarget instanceof HTMLElement ? event.currentTarget : null;
    selectedPreset.value = preset;
    const state = createPresetEditState(preset);
    presetForm.preset_name = state.preset_name;
    presetForm.description = state.description;
    presetForm.actions = state.actions;
    presetAssessments.value = state.assessments;
    selectedActionIds.value = state.selectedActionIds;
    presetForm.clearErrors();
    presetDialog.value = true;
}

function syncPresetActions(): void {
    // Anggota legacy/nonaktif harus terlihat dan memblokir Simpan; jangan pernah
    // mengirim daftar yang sudah dipangkas diam-diam karena itu berarti menghapus
    // keanggotaan tersimpan tanpa persetujuan Admin.
    if (presetValidation.value.hasIneligibleMembers) return;
    presetForm.actions = buildPresetActionPayload(resolvedPresetActions.value);
}

/**
 * Memindahkan anggota hanya di dalam grup kategori yang terlihat supaya
 * posisi yang dikirim tetap sesuai urutan tampilan tiap grup.
 */
function movePresetAction(id: number, offset: number): void {
    const action = resolvedPresetActions.value.find((item) => item.id === id);
    if (! action) return;
    const groupIds = selectedActionIds.value.filter((memberId) => resolvedPresetActions.value.find((item) => item.id === memberId)?.category === action.category);
    const index = groupIds.indexOf(id);
    const target = index + offset;
    if (index < 0 || target < 0 || target >= groupIds.length) return;
    [groupIds[index], groupIds[target]] = [groupIds[target] as number, groupIds[index] as number];
    let cursor = 0;
    selectedActionIds.value = selectedActionIds.value.map((memberId) => (groupIds.includes(memberId) ? groupIds[cursor++] as number : memberId));
    syncPresetActions();
}

function closePresetDialog(): void {
    if (presetForm.processing) return;
    presetDialog.value = false;
    void restoreFocus(addPresetTrigger.value);
}

function submitPreset(): void {
    if (presetSaveDisabled.value) return;
    syncPresetActions();
    if (presetValidation.value.hasIneligibleMembers) {
        presetForm.setError('actions', 'Hapus Action nonaktif atau belum diklasifikasikan.');
        return;
    }

    const options = {
        preserveScroll: true,
        onSuccess: () => {
            presetDialog.value = false;
            notify('Preset berhasil disimpan.');
            void loadPresets();
            void restoreFocus(addPresetTrigger.value);
        },
    };
    if (selectedPreset.value) {
        presetForm.put(props.value.presetUpdateUrlTemplate.replace('__ID__', String(selectedPreset.value.id)), options);
        return;
    }

    presetForm.post(props.value.presetStoreUrl, options);
}

function requestStatusChange(url: string, label: string, isActive: boolean, target: 'Action' | 'Preset', event?: Event): void {
    statusTrigger.value = event?.currentTarget instanceof HTMLElement ? event.currentTarget : null;
    pendingStatusUrl.value = url;
    pendingStatusLabel.value = label;
    pendingStatusActive.value = isActive;
    pendingStatusTarget.value = target;
    statusError.value = null;
    statusDialog.value = true;
}

function closeStatusDialog(): void {
    if (statusProcessing.value) return;
    statusDialog.value = false;
    void restoreFocus(statusTrigger.value);
}

function confirmStatusChange(): void {
    if (statusProcessing.value || ! pendingStatusUrl.value) return;
    statusProcessing.value = true;
    statusError.value = null;
    router.patch(pendingStatusUrl.value, {}, {
        preserveScroll: true,
        onSuccess: () => {
            statusDialog.value = false;
            notify('Status berhasil diperbarui.');
            void loadPresets();
            void restoreFocus(statusTrigger.value);
        },
        onError: (errors) => {
            const message = errors.action ?? errors.error ?? errors.message;
            const text = Array.isArray(message) ? message.join(' ') : String(message ?? 'Perubahan status ditolak. Muat ulang lalu coba lagi.');
            statusError.value = ! pendingStatusActive.value && text.toLowerCase().includes('preset aktif')
                ? 'Action masih digunakan oleh preset aktif.'
                : text;
        },
        onFinish: () => { statusProcessing.value = false; },
    });
}

watch(presetSearch, () => {
    presetRequestController?.abort();
    presetRequestController = null;
    presetLoading.value = false;
    presetError.value = null;
    clearTimeout(presetSearchTimer);
    presetSearchTimer = setTimeout(() => { presetPage.value = 1; void loadPresets(); }, 300);
});

watch(activeTab, (value) => {
    if (value === 'presets') void loadPresets();
});

onBeforeUnmount(() => {
    clearTimeout(searchTimer);
    clearTimeout(presetSearchTimer);
    presetRequestController?.abort();
});

function resetSearch(): void {
    clearTimeout(searchTimer);
    pendingSearch = '';
    search.value = '';
    visit({ search: undefined }, true);
}

function startCreate(event?: Event): void {
    addActionTrigger.value = event?.currentTarget instanceof HTMLElement ? event.currentTarget : null;
    selected.value = null;
    formMode.value = 'create';
    Object.assign(form, createActionFormState());
    form.clearErrors();
    showForm.value = true;
}

function startEdit(action: MasterAction, event?: Event): void {
    addActionTrigger.value = event?.currentTarget instanceof HTMLElement ? event.currentTarget : null;
    selected.value = action;
    formMode.value = 'edit';
    form.clearErrors();
    form.action_label = action.action_label;
    form.category = action.category;
    showForm.value = true;
}

function closeActionDialog(): void {
    if (form.processing) return;
    showForm.value = false;
    void restoreFocus(addActionTrigger.value);
}

function pageLinkText(link: { label: string }): string {
    if (link.label.includes('Previous')) return '‹';
    if (link.label.includes('Next')) return '›';

    return link.label;
}

function pageLinkAriaLabel(link: { label: string }): string {
    if (link.label.includes('Previous')) return 'Halaman sebelumnya';
    if (link.label.includes('Next')) return 'Halaman berikutnya';
    if (link.label === '...') return 'Halaman lainnya';

    return `Halaman ${link.label}`;
}

function submitAction(): void {
    if (form.processing || !form.action_label.trim() || !form.category) return;
    const options = {
        preserveScroll: true,
        onSuccess: () => {
            showForm.value = false;
            notify('Action berhasil disimpan.');
            void restoreFocus(addActionTrigger.value);
        },
    };
    if (formMode.value === 'edit' && selected.value) {
        form.patch(selected.value.update_url, options);
        return;
    }
    form.post(props.value.storeUrl, options);
}

function goPage(url: string | null): void {
    if (url) router.get(url, {}, { preserveState: true, preserveScroll: true });
}

function toggleStatus(action: MasterAction, event?: Event): void {
    requestStatusChange(action.is_active ? action.deactivate_url : action.activate_url, action.action_label, action.is_active, 'Action', event);
}

/** Satu tombol header melayani dua tab; fokus dikembalikan ke tombol yang dipakai. */
function startPrimaryCreate(event?: Event): void {
    if (activeTab.value === 'presets') {
        startPresetCreate(event);
        return;
    }

    startCreate(event);
}
</script>

<template>
    <AppShell :auth="props.auth" :manage-ai="props.manageAi" :notification-endpoints="props.notificationEndpoints">
        <Head title="Master Action PRIME" />
        <section class="mx-auto max-w-[1440px] space-y-6 text-sm" aria-labelledby="action-title">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                <PageHeader id="action-title" title="Master Action" eyebrow="PM Management / Master PM Checksheet" />
                <VBtn color="primary" prepend-icon="mdi-plus" @click="startPrimaryCreate($event)">
                    {{ activeTab === 'presets' ? 'Tambah Preset' : 'Tambah Action' }}
                </VBtn>
            </div>
            <VAlert v-if="props.flash.error" type="error" variant="tonal" role="alert" :text="props.flash.error" />
            <VTabs v-model="activeTab" color="primary" aria-label="Master Action">
                <VTab value="actions">Daftar Action</VTab>
                <VTab value="presets">Preset Action</VTab>
            </VTabs>
            <VWindow v-model="activeTab">
                <VWindowItem value="actions">
                    <section class="space-y-4 pt-3" aria-label="Daftar Master Action">
                        <div class="grid gap-3 md:grid-cols-3">
                            <VTextField v-model="search" label="Cari Action" placeholder="Kata kunci" persistent-placeholder variant="outlined" density="comfortable" bg-color="surface" clearable @click:clear="resetSearch" />
                            <VSelect :model-value="status" :items="[{ title: 'Semua status', value: 'all' }, { title: 'Aktif', value: 'active' }, { title: 'Nonaktif', value: 'inactive' }]" label="Status" variant="outlined" density="comfortable" bg-color="surface" @update:model-value="changeStatus" />
                            <VSelect :model-value="category" :items="[{ title: 'Semua kategori', value: 'all' }, { title: 'Belum diklasifikasikan', value: 'legacy_unclassified' }, { title: 'Kondisi', value: 'condition' }, { title: 'Maintenance', value: 'maintenance' }]" label="Kategori" variant="outlined" density="comfortable" bg-color="surface" @update:model-value="changeCategory" />
                        </div>
                        <template v-if="useActionCards">
                            <div v-if="props.actions.data.length === 0" class="rounded-card border border-prime-border bg-prime-surface px-6 py-12 text-center text-prime-muted">
                                {{ actionEmptyText }}
                            </div>
                            <div v-else class="space-y-3">
                                <VCard v-for="action in props.actions.data" :key="action.id" color="surface" variant="flat" border class="rounded-card">
                                    <VCardText class="space-y-3">
                                        <h2 class="break-words text-base font-semibold text-prime-ink">{{ action.action_label }}</h2>
                                        <div class="flex flex-wrap gap-2">
                                            <VChip size="small" :color="action.category === 'legacy_unclassified' ? 'warning' : 'primary'">{{ categoryLabels[action.category] }}</VChip>
                                            <VChip size="small" :color="action.is_active ? 'success' : undefined">{{ action.is_active ? 'Aktif' : 'Nonaktif' }}</VChip>
                                        </div>
                                    </VCardText>
                                    <VCardActions class="flex-wrap justify-end">
                                        <VBtn size="small" variant="text" color="primary" @click="startEdit(action, $event)">Edit</VBtn>
                                        <VBtn size="small" variant="text" :color="action.is_active ? 'warning' : 'success'" @click="toggleStatus(action, $event)">{{ action.is_active ? 'Nonaktifkan' : 'Aktifkan' }}</VBtn>
                                    </VCardActions>
                                </VCard>
                            </div>
                        </template>
                        <VDataTableServer
                            v-else
                            :headers="[{ title: 'Label Action', key: 'action_label', sortable: false }, { title: 'Kategori', key: 'category', sortable: false }, { title: 'Status', key: 'is_active', sortable: false }, { title: 'Aksi', key: 'actions', sortable: false }]"
                            :items="props.actions.data"
                            :items-length="props.actions.total"
                            :items-per-page="props.actions.per_page"
                            item-value="id"
                            hide-default-footer
                            class="rounded-card border"
                            :no-data-text="actionEmptyText"
                        >
                            <template #item.category="{ item }">
                                <VChip size="small" :color="item.category === 'legacy_unclassified' ? 'warning' : 'primary'">{{ categoryLabels[item.category] }}</VChip>
                            </template>
                            <template #item.is_active="{ item }">
                                <VChip size="small" :color="item.is_active ? 'success' : undefined">{{ item.is_active ? 'Aktif' : 'Nonaktif' }}</VChip>
                            </template>
                            <template #item.actions="{ item }">
                                <div class="flex flex-wrap gap-1">
                                    <VBtn size="small" variant="text" color="primary" @click="startEdit(item, $event)">Edit</VBtn>
                                    <VBtn size="small" variant="text" :color="item.is_active ? 'warning' : 'success'" @click="toggleStatus(item, $event)">{{ item.is_active ? 'Nonaktifkan' : 'Aktifkan' }}</VBtn>
                                </div>
                            </template>
                        </VDataTableServer>
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <span class="text-sm text-prime-muted">Menampilkan {{ props.actions.from ?? 0 }}-{{ props.actions.to ?? 0 }} dari {{ props.actions.total }} data</span>
                            <div class="flex flex-wrap gap-1" aria-label="Navigasi halaman Master Action">
                                <VBtn v-for="link in props.actions.links" :key="`${link.label}-${link.url}`" size="small" variant="text" :disabled="!link.url || link.active || link.label === '...'" :aria-current="link.active ? 'page' : undefined" :aria-label="pageLinkAriaLabel(link)" @click="goPage(link.url)">{{ pageLinkText(link) }}</VBtn>
                            </div>
                        </div>
                    </section>
                </VWindowItem>
                <VWindowItem value="presets">
                    <section class="space-y-4 pt-3" aria-label="Preset Action">
                        <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                            <VTextField v-model="presetSearch" label="Cari Preset" placeholder="Kata kunci" persistent-placeholder variant="outlined" density="comfortable" bg-color="surface" clearable class="sm:max-w-md" />
                        </div>
                        <VAlert v-if="presetError" type="error" variant="tonal" role="alert" :text="presetError" />
                        <div v-if="presetLoading" class="py-8 text-center text-prime-muted" role="status">Memuat preset…</div>
                        <div v-else-if="!presetError && presets.length === 0" class="rounded-card border border-prime-border bg-prime-surface px-6 py-12 text-center text-prime-muted">{{ presetEmptyText }}</div>
                        <div v-else class="grid gap-4 lg:grid-cols-2">
                            <VCard v-for="preset in presets" :key="preset.id" color="surface" variant="flat" border class="h-full">
                                <VCardText class="space-y-3">
                                    <div class="flex min-w-0 flex-wrap items-start justify-between gap-3">
                                        <div class="min-w-0 flex-1">
                                            <h2 class="break-words text-base font-semibold text-prime-ink">{{ preset.preset_name }}</h2>
                                            <p v-if="preset.description" class="mt-1 break-words text-sm text-prime-muted">{{ preset.description }}</p>
                                        </div>
                                        <VChip size="small" :color="preset.is_active ? 'success' : undefined">{{ preset.is_active ? 'Aktif' : 'Nonaktif' }}</VChip>
                                    </div>
                                    <div v-if="presetMembersByCategory(preset, 'condition').length > 0">
                                        <h3 class="mb-1 text-sm font-semibold">Kondisi</h3>
                                        <ul class="space-y-1 text-sm">
                                            <li v-for="action in presetMembersByCategory(preset, 'condition')" :key="action.id">
                                                <span class="break-words">{{ action.action_label }} — {{ conditionAssessmentText(action) }}{{ memberNote(action) }}</span>
                                            </li>
                                        </ul>
                                    </div>
                                    <div v-if="presetMembersByCategory(preset, 'maintenance').length > 0">
                                        <h3 class="mb-1 text-sm font-semibold">Maintenance</h3>
                                        <ul class="space-y-1 text-sm">
                                            <li v-for="action in presetMembersByCategory(preset, 'maintenance')" :key="action.id">
                                                <span class="break-words">{{ action.action_label }}{{ memberNote(action) }}</span>
                                            </li>
                                        </ul>
                                    </div>
                                    <p v-if="presetMembersByCategory(preset, 'legacy_unclassified').length > 0" class="break-words text-sm text-prime-muted">
                                        Belum diklasifikasikan: {{ presetMembersByCategory(preset, 'legacy_unclassified').map((action) => action.action_label).join(', ') }}
                                    </p>
                                </VCardText>
                                <VCardActions class="flex-wrap justify-end">
                                    <VBtn size="small" variant="text" color="primary" @click="startPresetEdit(preset, $event)">Edit</VBtn>
                                    <VBtn size="small" variant="text" :color="preset.is_active ? 'warning' : 'success'" @click="requestStatusChange(props.presetToggleUrlTemplate.replace('__ID__', String(preset.id)), preset.preset_name, preset.is_active, 'Preset', $event)">{{ preset.is_active ? 'Nonaktifkan' : 'Aktifkan' }}</VBtn>
                                </VCardActions>
                            </VCard>
                        </div>
                        <div v-if="presetLastPage > 1" class="flex items-center justify-between gap-3" aria-label="Navigasi halaman Preset Action">
                            <VBtn variant="text" :disabled="presetPage <= 1 || presetLoading" aria-label="Halaman preset sebelumnya" @click="changePresetPage(presetPage - 1)">Sebelumnya</VBtn>
                            <span class="text-sm text-prime-muted">Halaman {{ presetPage }} dari {{ presetLastPage }}</span>
                            <VBtn variant="text" :disabled="presetPage >= presetLastPage || presetLoading" aria-label="Halaman preset berikutnya" @click="changePresetPage(presetPage + 1)">Berikutnya</VBtn>
                        </div>
                    </section>
                </VWindowItem>
            </VWindow>
        </section>
        <VDialog v-model="showForm" max-width="640" :persistent="form.processing" aria-labelledby="master-action-dialog-title" @click:outside="closeActionDialog" @after-leave="restoreFocus(addActionTrigger)">
            <VCard>
                <VCardTitle id="master-action-dialog-title">{{ formTitle }}</VCardTitle>
                <VForm @submit.prevent="submitAction">
                    <VCardText class="space-y-3">
                        <VTextField v-model="form.action_label" label="Nama Action" maxlength="50" variant="outlined" density="comfortable" :error-messages="form.errors.action_label" autofocus />
                        <VSelect v-model="form.category" :items="categoryItems" label="Kategori" placeholder="Pilih kategori" variant="outlined" density="comfortable" :error-messages="form.errors.category" />
                    </VCardText>
                    <VCardActions>
                        <VSpacer />
                        <VBtn variant="text" :disabled="form.processing" @click="closeActionDialog">Batal</VBtn>
                        <VBtn type="submit" color="primary" variant="flat" :loading="form.processing" :disabled="form.processing || !form.action_label.trim() || !form.category">Simpan</VBtn>
                    </VCardActions>
                </VForm>
            </VCard>
        </VDialog>
        <VDialog v-model="presetDialog" max-width="720" max-height="90vh" scrollable :persistent="presetForm.processing" aria-labelledby="master-preset-dialog-title" @click:outside="closePresetDialog" @after-leave="restoreFocus(addPresetTrigger)">
            <VCard>
                <VCardTitle id="master-preset-dialog-title">{{ presetFormTitle }}</VCardTitle>
                <VForm @submit.prevent="submitPreset" class="d-flex flex-column min-h-0">
                    <VCardText class="space-y-3 overflow-y-auto">
                        <VTextField v-model="presetForm.preset_name" label="Nama Preset" maxlength="100" variant="outlined" density="comfortable" :error-messages="presetForm.errors.preset_name" />
                        <VTextarea v-model="presetForm.description" label="Deskripsi" rows="2" auto-grow max-rows="4" variant="outlined" density="comfortable" :error-messages="presetForm.errors.description" />
                        <VAutocomplete v-model="selectedActionIds" :items="presetChoices" item-title="action_label" item-value="id" label="Action" variant="outlined" density="comfortable" multiple chips closable-chips :menu-props="{ zIndex: 2500 }" :error-messages="presetForm.errors.actions" />
                        <p v-if="selectedActionIds.length === 0" class="text-sm text-prime-muted">Pilih minimal satu Action.</p>
                        <p v-else class="text-sm text-prime-muted">{{ selectedActionIds.length }} Action dipilih.</p>
                        <VAlert v-if="presetValidation.hasIneligibleMembers" type="warning" variant="tonal" role="alert" text="Hapus Action nonaktif atau belum diklasifikasikan." />
                        <VAlert v-if="unassessedConditionMembers.length > 0" type="warning" variant="tonal" role="alert" text="Tentukan penilaian setiap kondisi." />
                        <VAlert v-if="showIncompleteConditionGroup" type="warning" variant="tonal" role="alert" text="Sertakan kondisi yang memenuhi dan tidak memenuhi standar." />
                        <section aria-labelledby="preset-condition-group">
                            <h3 id="preset-condition-group" class="mb-2 font-semibold">Kondisi</h3>
                            <p v-if="conditionPresetActions.length === 0" class="text-sm text-prime-muted">Belum ada anggota.</p>
                            <div v-else class="space-y-2">
                                <div v-for="(action, index) in conditionPresetActions" :key="action.id" class="flex flex-col gap-2 rounded border border-prime-border p-3 sm:flex-row sm:items-center sm:justify-between">
                                    <div class="min-w-0"><span class="text-sm font-medium">{{ action.action_label }}</span><span v-if="memberNote(action)" class="text-sm text-prime-muted">{{ memberNote(action) }}</span></div>
                                    <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                                        <VSelect v-model="presetAssessments[action.id]" :items="conditionAssessmentItems" label="Penilaian" placeholder="Belum dinilai" variant="outlined" density="compact" hide-details :aria-label="`Penilaian ${action.action_label}`" class="sm:min-w-56" />
                                        <div class="flex gap-1">
                                            <VBtn icon="mdi-arrow-up" size="x-small" :disabled="index === 0" :aria-label="`Naikkan ${action.action_label}`" @click="movePresetAction(action.id, -1)" />
                                            <VBtn icon="mdi-arrow-down" size="x-small" :disabled="index === conditionPresetActions.length - 1" :aria-label="`Turunkan ${action.action_label}`" @click="movePresetAction(action.id, 1)" />
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </section>
                        <section aria-labelledby="preset-maintenance-group">
                            <h3 id="preset-maintenance-group" class="mb-2 font-semibold">Maintenance</h3>
                            <p v-if="maintenancePresetActions.length === 0" class="text-sm text-prime-muted">Belum ada anggota.</p>
                            <div v-else class="space-y-2">
                                <div v-for="(action, index) in maintenancePresetActions" :key="action.id" class="flex flex-col gap-2 rounded border border-prime-border p-3 sm:flex-row sm:items-center sm:justify-between">
                                    <div class="min-w-0"><span class="text-sm font-medium">{{ action.action_label }}</span><span v-if="memberNote(action)" class="text-sm text-prime-muted">{{ memberNote(action) }}</span></div>
                                    <div class="flex gap-1">
                                        <VBtn icon="mdi-arrow-up" size="x-small" :disabled="index === 0" :aria-label="`Naikkan ${action.action_label}`" @click="movePresetAction(action.id, -1)" />
                                        <VBtn icon="mdi-arrow-down" size="x-small" :disabled="index === maintenancePresetActions.length - 1" :aria-label="`Turunkan ${action.action_label}`" @click="movePresetAction(action.id, 1)" />
                                    </div>
                                </div>
                            </div>
                            <p v-if="legacyPresetMembers.length > 0" class="text-sm text-prime-muted">
                                Belum diklasifikasikan: {{ legacyPresetMembers.map((action) => action.action_label).join(', ') }}
                            </p>
                        </section>
                    </VCardText>
                    <VCardActions class="flex-none">
                        <VSpacer />
                        <VBtn variant="text" :disabled="presetForm.processing" @click="closePresetDialog">Batal</VBtn>
                        <VBtn type="submit" color="primary" variant="flat" :loading="presetForm.processing" :disabled="presetSaveDisabled">Simpan</VBtn>
                    </VCardActions>
                </VForm>
            </VCard>
        </VDialog>
        <VDialog v-model="statusDialog" max-width="480" :persistent="statusProcessing" aria-labelledby="master-status-dialog-title" @click:outside="closeStatusDialog" @after-leave="restoreFocus(statusTrigger)">
            <VCard>
                <VCardTitle id="master-status-dialog-title">{{ pendingStatusActive ? 'Nonaktifkan' : 'Aktifkan' }} {{ pendingStatusTarget }} ini?</VCardTitle>
                <VForm @submit.prevent="confirmStatusChange">
                    <VCardText>
                        <p>Konfirmasi perubahan status untuk <strong>{{ pendingStatusLabel }}</strong>.</p>
                        <VAlert v-if="statusError" type="error" variant="tonal" role="alert" :text="statusError" class="mt-4" />
                    </VCardText>
                    <VCardActions>
                        <VSpacer />
                        <VBtn variant="text" :disabled="statusProcessing" @click="closeStatusDialog">Batal</VBtn>
                        <VBtn type="submit" color="primary" :loading="statusProcessing" :disabled="statusProcessing">{{ pendingStatusActive ? 'Nonaktifkan' : 'Aktifkan' }}</VBtn>
                    </VCardActions>
                </VForm>
            </VCard>
        </VDialog>
        <VSnackbar v-model="snackbarOpen" :text="snackbarMessage" color="success" location="bottom" timeout="3000" />
    </AppShell>
</template>
