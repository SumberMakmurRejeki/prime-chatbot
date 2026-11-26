<script setup lang="ts">
import { computed, onBeforeUnmount, shallowRef, watch } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import AppShell from '../../../layouts/AppShell.vue';
import MachineDialog from '../../../components/MachineDialog.vue';
import PageHeader from '../../../components/PageHeader.vue';
import type { MasterAction, MasterActionPreset, MasterActionPresetPage, MasterActionProps, PresetActionChoice } from '../../../types';

const page = usePage<MasterActionProps>();
const props = computed(() => page.props as MasterActionProps);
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
const presetForm = useForm({ preset_name: '', description: '', actions: [] as { id: number; category: 'condition' | 'maintenance' }[] });
const selectedActionIds = shallowRef<number[]>([]);
const statusDialog = shallowRef(false);
const pendingStatusUrl = shallowRef<string | null>(null);
const pendingStatusLabel = shallowRef('');
const pendingStatusActive = shallowRef(true);
let presetSearchTimer: ReturnType<typeof setTimeout> | undefined;

const showForm = shallowRef(false);
const selected = shallowRef<MasterAction | null>(null);
const formMode = shallowRef<'create' | 'edit'>('create');
const form = useForm({ action_label: '', category: 'legacy_unclassified' as MasterAction['category'], semantic_code: null as MasterAction['semantic_code'] });
const formTitle = computed(() => formMode.value === 'edit' ? 'Edit Master Action' : 'Tambah Master Action');
const commaGuidance = computed(() => form.action_label.includes(','));
const selectedPresetActions = computed(() => selectedActionIds.value.map((id) => props.value.presetActions.find((action) => action.id === id)).filter((action): action is PresetActionChoice => Boolean(action)));
const conditionPresetActions = computed(() => selectedPresetActions.value.filter((action) => action.category === 'condition'));
const maintenancePresetActions = computed(() => selectedPresetActions.value.filter((action) => action.category === 'maintenance'));
const presetFormTitle = computed(() => selectedPreset.value ? 'Edit Preset Action' : 'Tambah Preset Action');
let searchTimer: ReturnType<typeof setTimeout> | undefined;
let pendingSearch: string | null = null;

function changeStatus(value: unknown): void {
    clearTimeout(searchTimer);
    pendingSearch = null;
    status.value = String(value) as MasterActionProps['filters']['status'];
    visit({ status: status.value, search: search.value }, true);
}

function changeCategory(value: string): void {
    category.value = value as MasterActionProps['filters']['category'];
    visit({ category: category.value }, true);
}

watch(() => form.category, (value) => {
    if (value !== 'condition') {
        form.semantic_code = null;
    }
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

onBeforeUnmount(() => clearTimeout(searchTimer));

function buildQuery(changes: Record<string, string | number | undefined>, resetPage: boolean): Record<string, string | number> {
    const merged: Record<string, string | number | undefined> = {
        search: props.value.filters.search,
        status: status.value,
        category: category.value,
        ...changes,
    };
    if (resetPage) {
        merged.page = 1;
    }
    return Object.fromEntries(Object.entries(merged).filter((entry): entry is [string, string | number] => entry[1] !== undefined && entry[1] !== ''));
}

function visit(changes: Record<string, string | number | undefined>, resetPage = false): void {
    router.get(basePath.value, buildQuery(changes, resetPage), { preserveState: true, preserveScroll: true });
}

async function loadPresets(): Promise<void> {
    presetLoading.value = true;
    presetError.value = null;
    try {
        const query = new URLSearchParams({ search: presetSearch.value, page: String(presetPage.value) });
        const response = await fetch(`${props.value.presetIndexUrl}?${query}`, { headers: { Accept: 'application/json' } });
        if (!response.ok) {
            throw new Error('Daftar preset tidak dapat dimuat.');
        }
        const result = await response.json() as MasterActionPresetPage;
        presets.value = result.data;
        presetPage.value = result.current_page;
        presetLastPage.value = result.last_page;
    } catch {
        presetError.value = 'Daftar preset tidak dapat dimuat.';
    } finally {
        presetLoading.value = false;
    }
}

function changePresetPage(page: number): void {
    presetPage.value = page;
    void loadPresets();
}

function startPresetCreate(): void {
    selectedPreset.value = null;
    presetForm.reset();
    presetForm.clearErrors();
    selectedActionIds.value = [];
    presetDialog.value = true;
}

function startPresetEdit(preset: MasterActionPreset): void {
    selectedPreset.value = preset;
    presetForm.preset_name = preset.preset_name;
    presetForm.description = preset.description ?? '';
    selectedActionIds.value = preset.actions.map((action) => action.id);
    presetForm.clearErrors();
    presetDialog.value = true;
}

function syncPresetActions(): void {
    presetForm.actions = selectedPresetActions.value.map((action) => ({ id: action.id, category: action.category }));
}

function movePresetAction(id: number, offset: number): void {
    const index = selectedActionIds.value.indexOf(id);
    const target = index + offset;
    if (index < 0 || target < 0 || target >= selectedActionIds.value.length) return;
    const next = [...selectedActionIds.value];
    [next[index], next[target]] = [next[target], next[index]];
    selectedActionIds.value = next;
    syncPresetActions();
}

function submitPreset(): void {
    syncPresetActions();
    const options = { preserveScroll: true, onSuccess: () => { presetDialog.value = false; loadPresets(); } };
    if (selectedPreset.value) {
        presetForm.put(props.value.presetUpdateUrlTemplate.replace('__ID__', String(selectedPreset.value.id)), options);
    } else {
        presetForm.post(props.value.presetStoreUrl, options);
    }
}

function requestStatusChange(url: string, label: string, isActive: boolean): void {
    pendingStatusUrl.value = url;
    pendingStatusLabel.value = label;
    pendingStatusActive.value = isActive;
    statusDialog.value = true;
}

function confirmStatusChange(): void {
    if (!pendingStatusUrl.value) return;
    router.patch(pendingStatusUrl.value, {}, { preserveScroll: true, onSuccess: () => { statusDialog.value = false; loadPresets(); } });
}

watch(presetSearch, () => {
    clearTimeout(presetSearchTimer);
    presetSearchTimer = setTimeout(() => { presetPage.value = 1; void loadPresets(); }, 300);
});

watch(activeTab, (value) => {
    if (value === 'presets') void loadPresets();
});

onBeforeUnmount(() => clearTimeout(presetSearchTimer));

function resetSearch(): void {
    clearTimeout(searchTimer);
    pendingSearch = '';
    search.value = '';
    visit({ search: undefined }, true);
}

function startCreate(): void
{
    selected.value = null;
    formMode.value = 'create';
    form.action_label = '';
    form.category = 'legacy_unclassified';
    form.semantic_code = null;
    form.clearErrors();
    showForm.value = true;
}

function startEdit(action: MasterAction): void
{
    selected.value = action;
    formMode.value = 'edit';
    form.clearErrors();
    form.action_label = action.action_label;
    form.category = action.category;
    form.semantic_code = action.semantic_code;
    showForm.value = true;
}

function pageLinkText(link: { label: string }): string {
    if (link.label.includes('Previous')) {
        return '‹';
    }
    if (link.label.includes('Next')) {
        return '›';
    }

    return link.label;
}

function pageLinkAriaLabel(link: { label: string }): string {
    if (link.label.includes('Previous')) {
        return 'Halaman sebelumnya';
    }
    if (link.label.includes('Next')) {
        return 'Halaman berikutnya';
    }
    if (link.label === '...') {
        return 'Halaman lainnya';
    }

    return `Halaman ${link.label}`;
}

function submitAction(): void {
    const options = {
        preserveScroll: true,
        onSuccess: () => {
            if (formMode.value === 'create') {
                form.action_label = '';
                form.clearErrors();
            }
            showForm.value = false;
        },
    };

    if (formMode.value === 'edit' && selected.value) {
        form.patch(selected.value.update_url, options);
        return;
    }

    form.post(props.value.storeUrl, options);
}

function goPage(url: string | null): void {
    if (url) {
        router.get(url, {}, { preserveState: true, preserveScroll: true });
    }
}

function toggleStatus(action: MasterAction): void {
    requestStatusChange(action.is_active ? action.deactivate_url : action.activate_url, action.action_label, action.is_active);
}
</script>

<template>
    <AppShell :auth="props.auth" :manage-ai="props.manageAi" :notification-endpoints="props.notificationEndpoints">
        <Head title="Master Action PRIME" />
        <section class="mx-auto max-w-[1440px] space-y-6 text-sm" aria-labelledby="action-title">
            <header class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                <div class="action-page-header"><PageHeader id="action-title" title="Master Action" description="Kelola Action dan Preset Action reusable untuk standard pengecekan PM." eyebrow="PM Management / Master PM Checksheet" /></div>
                <VBtn color="primary" prepend-icon="mdi-plus" @click="activeTab === 'actions' ? startCreate() : startPresetCreate()">{{ activeTab === 'actions' ? 'Tambah Action' : 'Tambah Preset' }}</VBtn>
            </header>
            <VAlert v-if="props.flash.success" type="success" variant="tonal" role="status" :text="props.flash.success" />
            <VAlert v-else-if="props.flash.error" type="error" variant="tonal" role="alert" :text="props.flash.error" />
            <VTabs v-model="activeTab" color="primary" aria-label="Master Action"><VTab value="actions">Daftar Action</VTab><VTab value="presets">Preset Action</VTab></VTabs>
            <VWindow v-model="activeTab">
                <VWindowItem value="actions">
                    <section class="space-y-4" aria-label="Daftar Master Action">
                        <div class="grid gap-3 md:grid-cols-3">
                            <VTextField v-model="search" label="Cari label action" placeholder="Cari label action..." variant="outlined" density="comfortable" clearable @click:clear="resetSearch" />
                            <VSelect :model-value="status" :items="[{ title: 'Semua status', value: 'all' }, { title: 'Aktif', value: 'active' }, { title: 'Nonaktif', value: 'inactive' }]" label="Status" variant="outlined" density="comfortable" @update:model-value="changeStatus" />
                            <VSelect :model-value="category" :items="[{ title: 'Semua kategori', value: 'all' }, { title: 'Belum diklasifikasikan', value: 'legacy_unclassified' }, { title: 'Condition', value: 'condition' }, { title: 'Maintenance', value: 'maintenance' }]" label="Kategori" variant="outlined" density="comfortable" @update:model-value="changeCategory" />
                        </div>
                        <VDataTableServer :headers="[{ title: 'Label Action', key: 'action_label' }, { title: 'Kategori', key: 'category' }, { title: 'Kode', key: 'semantic_code' }, { title: 'Status', key: 'is_active' }, { title: 'Aksi', key: 'actions', sortable: false }]" :items="props.actions.data" :items-length="props.actions.total" :items-per-page="props.actions.per_page" item-value="id" hide-default-footer class="rounded-card border" no-data-text="Belum ada Action yang sesuai.">
                            <template #item.category="{ item }"><VChip size="small" :color="item.category === 'legacy_unclassified' ? 'warning' : 'primary'">{{ item.category === 'legacy_unclassified' ? 'Belum diklasifikasikan' : item.category }}</VChip></template>
                            <template #item.semantic_code="{ item }">{{ item.semantic_code?.toUpperCase() ?? '—' }}</template>
                            <template #item.is_active="{ item }"><VChip size="small" :color="item.is_active ? 'success' : undefined">{{ item.is_active ? 'Aktif' : 'Nonaktif' }}</VChip></template>
                            <template #item.actions="{ item }"><div class="flex flex-wrap gap-1"><VBtn size="small" variant="text" color="primary" @click="startEdit(item)">Edit</VBtn><VBtn size="small" variant="text" :color="item.is_active ? 'warning' : 'success'" @click="toggleStatus(item)">{{ item.is_active ? 'Nonaktifkan' : 'Aktifkan' }}</VBtn></div></template>
                        </VDataTableServer>
                        <div class="flex flex-wrap items-center justify-between gap-3"><span class="text-sm text-prime-muted">Menampilkan {{ props.actions.from ?? 0 }}-{{ props.actions.to ?? 0 }} dari {{ props.actions.total }} data</span><div class="flex flex-wrap gap-1" aria-label="Navigasi halaman Master Action"><VBtn v-for="link in props.actions.links" :key="`${link.label}-${link.url}`" size="small" variant="text" :disabled="!link.url || link.active || link.label === '...'" :aria-current="link.active ? 'page' : undefined" :aria-label="pageLinkAriaLabel(link)" @click="goPage(link.url)">{{ pageLinkText(link) }}</VBtn></div></div>
                    </section>
                </VWindowItem>
                <VWindowItem value="presets">
                    <section class="space-y-4" aria-label="Preset Action">
                        <div class="flex flex-col gap-3 sm:flex-row sm:items-center"><VTextField v-model="presetSearch" label="Cari preset" placeholder="Cari nama preset..." variant="outlined" density="comfortable" clearable class="sm:max-w-md" /><VBtn variant="outlined" color="primary" prepend-icon="mdi-plus" @click="startPresetCreate">Tambah Preset</VBtn></div>
                        <VAlert v-if="presetError" type="error" variant="tonal" :text="presetError" />
                        <div v-if="presetLoading" class="py-8 text-center text-prime-muted" role="status">Memuat preset…</div>
                        <div v-else-if="presets.length === 0" class="rounded-card border border-prime-border bg-white px-6 py-12 text-center text-prime-muted">Belum ada Preset Action.</div>
                        <div v-else class="grid gap-4 lg:grid-cols-2"><article v-for="preset in presets" :key="preset.id" class="rounded-card border border-prime-border bg-white p-4"><div class="flex items-start justify-between gap-3"><div><h2 class="font-semibold text-prime-ink">{{ preset.preset_name }}</h2><p class="mt-1 text-sm text-prime-muted">{{ preset.description || 'Tanpa deskripsi' }}</p></div><VChip size="small" :color="preset.is_active ? 'success' : undefined">{{ preset.is_active ? 'Aktif' : 'Nonaktif' }}</VChip></div><div class="mt-3 flex flex-wrap gap-2"><VChip v-for="action in preset.actions" :key="action.id" size="small" variant="outlined">{{ action.action_label }}</VChip></div><div class="mt-4 flex flex-wrap justify-end gap-2 border-t border-prime-border pt-3"><VBtn size="small" variant="text" color="primary" @click="startPresetEdit(preset)">Edit</VBtn><VBtn size="small" variant="text" :color="preset.is_active ? 'warning' : 'success'" @click="requestStatusChange(props.presetToggleUrlTemplate.replace('__ID__', String(preset.id)), preset.preset_name, preset.is_active)">{{ preset.is_active ? 'Nonaktifkan' : 'Aktifkan' }}</VBtn></div></article></div>
                        <div v-if="presetLastPage > 1" class="flex items-center justify-between gap-3" aria-label="Navigasi halaman Preset Action"><VBtn variant="text" :disabled="presetPage <= 1 || presetLoading" aria-label="Halaman preset sebelumnya" @click="changePresetPage(presetPage - 1)">Sebelumnya</VBtn><span class="text-sm text-prime-muted">Halaman {{ presetPage }} dari {{ presetLastPage }}</span><VBtn variant="text" :disabled="presetPage >= presetLastPage || presetLoading" aria-label="Halaman preset berikutnya" @click="changePresetPage(presetPage + 1)">Berikutnya</VBtn></div>
                    </section>
                </VWindowItem>
            </VWindow>
        </section>
        <MachineDialog v-model="showForm" :title="formTitle"><VForm @submit.prevent="submitAction"><div class="space-y-4"><VTextField v-model="form.action_label" label="Label Action" maxlength="50" :error-messages="form.errors.action_label" autofocus /><VSelect v-model="form.category" :items="[{ title: 'Belum diklasifikasikan', value: 'legacy_unclassified' }, { title: 'Condition', value: 'condition' }, { title: 'Maintenance', value: 'maintenance' }]" label="Kategori" :error-messages="form.errors.category" /><VSelect v-if="form.category === 'condition'" v-model="form.semantic_code" :items="[{ title: 'OK', value: 'ok' }, { title: 'NG', value: 'ng' }]" label="Kode semantic" :error-messages="form.errors.semantic_code" /><VAlert v-if="commaGuidance" type="warning" variant="tonal" text="Buat setiap pilihan sebagai Master Action terpisah." /><div class="flex justify-end gap-2"><VBtn variant="text" :disabled="form.processing" @click="showForm = false">Batal</VBtn><VBtn type="submit" color="primary" :loading="form.processing">Simpan</VBtn></div></div></VForm></MachineDialog>
        <VDialog v-model="presetDialog" max-width="640" persistent><VCard><VCardTitle>{{ presetFormTitle }}</VCardTitle><VCardText><VForm @submit.prevent="submitPreset"><div class="space-y-4"><VTextField v-model="presetForm.preset_name" label="Nama preset" :error-messages="presetForm.errors.preset_name" /><VTextarea v-model="presetForm.description" label="Deskripsi" :error-messages="presetForm.errors.description" /><VAutocomplete v-model="selectedActionIds" :items="props.presetActions" item-title="action_label" item-value="id" label="Pilih Action aktif" multiple chips closable-chips :error-messages="presetForm.errors.actions" /><div class="grid gap-4 sm:grid-cols-2"><div><h3 class="mb-2 font-semibold">Condition</h3><div v-for="action in conditionPresetActions" :key="action.id" class="mb-2 flex items-center justify-between rounded border p-2"><VChip size="small">{{ action.semantic_code?.toUpperCase() }} · {{ action.action_label }}</VChip><span><VBtn icon="mdi-arrow-up" size="x-small" :aria-label="`Naikkan ${action.action_label}`" @click="movePresetAction(action.id, -1)" /><VBtn icon="mdi-arrow-down" size="x-small" :aria-label="`Turunkan ${action.action_label}`" @click="movePresetAction(action.id, 1)" /></span></div></div><div><h3 class="mb-2 font-semibold">Maintenance</h3><div v-for="action in maintenancePresetActions" :key="action.id" class="mb-2 flex items-center justify-between rounded border p-2"><VChip size="small">{{ action.action_label }}</VChip><span><VBtn icon="mdi-arrow-up" size="x-small" :aria-label="`Naikkan ${action.action_label}`" @click="movePresetAction(action.id, -1)" /><VBtn icon="mdi-arrow-down" size="x-small" :aria-label="`Turunkan ${action.action_label}`" @click="movePresetAction(action.id, 1)" /></span></div></div></div><div class="flex justify-end gap-2"><VBtn variant="text" :disabled="presetForm.processing" @click="presetDialog = false">Batal</VBtn><VBtn type="submit" color="primary" :loading="presetForm.processing">Simpan preset</VBtn></div></div></VForm></VCardText></VCard></VDialog>
        <VDialog v-model="statusDialog" max-width="480" persistent><VCard><VCardTitle>{{ pendingStatusActive ? 'Nonaktifkan item?' : 'Aktifkan item?' }}</VCardTitle><VCardText>Konfirmasi perubahan status untuk <strong>{{ pendingStatusLabel }}</strong>.</VCardText><VCardActions><VSpacer /><VBtn variant="text" @click="statusDialog = false">Batal</VBtn><VBtn color="primary" @click="confirmStatusChange">Konfirmasi</VBtn></VCardActions></VCard></VDialog>
    </AppShell>
</template>

<style scoped>
.action-page-header :deep(h1) {
    font-size: 1.75rem;
    font-weight: 600;
    line-height: 1.25;
    letter-spacing: normal;
}
.action-page-header :deep(header > p:first-child) {
    font-size: 0.6875rem;
    letter-spacing: 0.14em;
}
.action-page-header :deep(header > p:last-child) {
    font-size: 0.875rem;
    line-height: 1.5rem;
}
@media (min-width: 640px) {
    .action-page-header :deep(h1) {
        font-size: 2rem;
    }
}
.action-input {
    min-height: 2.75rem;
    width: 100%;
    border: 1px solid var(--color-prime-border);
    border-radius: var(--radius-micro);
    background: #ffffff;
    padding: 0.5rem 0.75rem;
    font-size: 0.875rem;
    color: var(--color-prime-text);
}
.action-input:focus {
    border-color: var(--color-prime-primary);
    outline: 2px solid var(--color-prime-primary);
    outline-offset: 1px;
}
.action-input[aria-invalid='true'] {
    border-color: var(--color-prime-danger);
}
</style>
