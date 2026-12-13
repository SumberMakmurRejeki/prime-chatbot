<script setup lang="ts">
import { computed, shallowRef } from 'vue';
import { presetMembersForDraft } from './candidate-apply-request.js';
import type { ChecksheetActionMember, ChecksheetCandidateAction, ChecksheetCandidatePreset, MasterActionCategory, MasterActionConditionCode } from '../../../types';

/**
 * Editor anggota Action contextual untuk satu Standard. Parent tetap pemilik
 * draft; komponen ini hanya mengirim perubahan anggota lewat event.
 *
 * Standard dapat berisi Condition, Maintenance, atau keduanya. Kategori selalu
 * dibaca dari katalog Action yang berasal dari server, bukan dari payload klien.
 */
const props = defineProps<{
    members: ChecksheetActionMember[];
    catalog: ChecksheetCandidateAction[];
    presets: ChecksheetCandidatePreset[];
    presetsLoading: boolean;
    actionStoreUrl: string;
    disabled: boolean;
}>();

const emit = defineEmits<{
    'update:members': [members: ChecksheetActionMember[]];
    'action-created': [action: ChecksheetCandidateAction];
}>();

const presetPickerOpen = shallowRef(false);
const selectedPresetId = shallowRef<number | null>(null);
const createOpen = shallowRef(false);
const createLabel = shallowRef('');
const createCategory = shallowRef<Exclude<MasterActionCategory, 'legacy_unclassified'>>('maintenance');
const createBusy = shallowRef(false);
const createError = shallowRef('');

const memberIds = computed(() => props.members.map((member) => Number(member.id)));
const activeCatalog = computed(() => props.catalog.filter((action) => action.is_active));
const conditionCatalog = computed(() => activeCatalog.value.filter((action) => action.category === 'condition'));
const maintenanceCatalog = computed(() => activeCatalog.value.filter((action) => action.category === 'maintenance'));

/** Anggota tersimpan yang Action-nya sudah nonaktif tidak boleh ditambah sebagai anggota baru. */
function isInactiveMember(actionId: number): boolean {
    const action = props.catalog.find((candidate) => candidate.id === Number(actionId));

    return action !== undefined && ! action.is_active;
}

function actionCategory(actionId: number): MasterActionCategory | null {
    return props.catalog.find((candidate) => candidate.id === Number(actionId))?.category ?? null;
}

function actionLabel(actionId: number): string {
    return props.catalog.find((action) => action.id === Number(actionId))?.action_label ?? 'Pilihan tidak tersedia';
}

/** Anggota tanpa record katalog dianggap Condition bila penilaiannya ada, agar tidak hilang dari UI. */
function isConditionMember(member: ChecksheetActionMember): boolean {
    const category = actionCategory(Number(member.id));

    return category === null ? member.semantic_code !== null : category === 'condition';
}

const conditionRows = computed(() => props.members
    .map((member, index) => ({ member, index }))
    .filter((row) => isConditionMember(row.member)));
const maintenanceRows = computed(() => props.members
    .map((member, index) => ({ member, index }))
    .filter((row) => ! isConditionMember(row.member)));

const hasConditionMembers = computed(() => conditionRows.value.length > 0);
// Kelengkapan dinilai dari Action aktif; anggota nonaktif yang dipertahankan
// tidak boleh menyumbang OK/NG.
const hasOk = computed(() => conditionRows.value.some((row) => row.member.semantic_code === 'ok' && ! isInactiveMember(Number(row.member.id))));
const hasNg = computed(() => conditionRows.value.some((row) => row.member.semantic_code === 'ng' && ! isInactiveMember(Number(row.member.id))));

const availableConditionActions = computed(() => conditionCatalog.value.filter((action) => ! memberIds.value.includes(action.id)));
const availableMaintenanceActions = computed(() => maintenanceCatalog.value.filter((action) => ! memberIds.value.includes(action.id)));

const outcomeItems = [
    { title: 'Memenuhi (OK)', value: 'ok' as MasterActionConditionCode },
    { title: 'Tidak memenuhi (NG)', value: 'ng' as MasterActionConditionCode },
];

const presetItems = computed(() => props.presets.map((preset) => ({ title: preset.preset_name, value: preset.id })));
const selectedPreset = computed(() => props.presets.find((preset) => preset.id === selectedPresetId.value) ?? null);
const selectedPresetSummary = computed(() => {
    const preset = selectedPreset.value;
    if (! preset) return '';
    const counts = { condition: 0, maintenance: 0, unknown: 0 };
    for (const action of preset.actions) {
        const category = actionCategory(Number(action.id));
        if (category === 'condition') counts.condition++;
        else if (category === 'maintenance') counts.maintenance++;
        else counts.unknown++;
    }

    return `${counts.condition} pilihan kondisi · ${counts.maintenance} pilihan tindakan${counts.unknown ? ` · ${counts.unknown} tidak dikenal` : ''}`;
});

function emitMembers(members: ChecksheetActionMember[]): void {
    emit('update:members', members.map((member, index) => ({ id: Number(member.id), semantic_code: member.semantic_code, position: index + 1 })));
}

function addMember(category: 'condition' | 'maintenance', actionId: unknown): void {
    if (props.disabled) return;
    const candidates = category === 'condition' ? availableConditionActions.value : availableMaintenanceActions.value;
    const candidate = candidates.find((action) => action.id === Number(actionId));
    if (! candidate) return;
    // Maintenance selalu tanpa penilaian; Condition memakai penilaian yang
    // melengkapi kelompok aktif dan tetap dapat diubah Admin.
    const semantic = category === 'condition' ? (hasOk.value ? 'ng' : 'ok') : null;
    emitMembers([...props.members, { id: candidate.id, semantic_code: semantic }]);
}

/** Salin anggota Preset berurutan tanpa menyimpan relasi ke Preset asal. */
function copyPreset(): void {
    const preset = selectedPreset.value;
    if (! preset || props.disabled) return;
    emitMembers(presetMembersForDraft(preset, props.catalog));
    presetPickerOpen.value = false;
    selectedPresetId.value = null;
}

function removeMember(index: number): void {
    if (props.disabled) return;
    emitMembers(props.members.filter((_, position) => position !== index));
}

/**
 * Urutan ditukar pada posisi global agar urutan kelompok Condition dan
 * Maintenance tetap konsisten dengan pivot yang disimpan.
 */
function moveMember(category: 'condition' | 'maintenance', groupIndex: number, offset: number): void {
    if (props.disabled) return;
    const rows = category === 'condition' ? conditionRows.value : maintenanceRows.value;
    const current = rows[groupIndex];
    const target = rows[groupIndex + offset];
    if (! current || ! target) return;
    const members = [...props.members];
    [members[current.index], members[target.index]] = [members[target.index], members[current.index]];
    emitMembers(members);
}

function setSemantic(index: number, semantic: unknown): void {
    if (props.disabled) return;
    const member = props.members[index];
    // Penilaian anggota nonaktif tidak boleh diubah; hapus anggota bila perlu.
    if (! member || isInactiveMember(Number(member.id))) return;
    const code = semantic === 'ok' || semantic === 'ng' ? semantic : null;
    emitMembers(props.members.map((item, position) => position === index ? { ...item, semantic_code: code } : item));
}

function csrf(): string {
    return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
}

/** Membuat Master Action baru tanpa meninggalkan wizard; draft Standard tidak berubah. */
async function submitAction(): Promise<void> {
    const label = createLabel.value.trim();
    if (createBusy.value) return;
    if (label === '') {
        createError.value = 'Nama pilihan wajib diisi.';

        return;
    }

    createBusy.value = true;
    createError.value = '';
    try {
        const response = await fetch(props.actionStoreUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrf(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify({ action_label: label, category: createCategory.value }),
        });
        const result = (response.headers.get('content-type') ?? '').includes('application/json')
            ? await response.json() as Record<string, unknown>
            : null;

        if (! response.ok) {
            const errors = result?.errors as Record<string, unknown> | undefined;
            const firstError = errors ? Object.values(errors).flat().find((message): message is string => typeof message === 'string') : undefined;
            createError.value = firstError ?? 'Tindakan belum dapat dibuat.';
            return;
        }

        const id = Number(result?.id);
        if (! Number.isInteger(id) || id <= 0 || typeof result?.action_label !== 'string' || typeof result?.category !== 'string') {
            createError.value = 'Tindakan baru tidak dapat dibaca dari respons server.';
            return;
        }

        emit('action-created', {
            id,
            action_label: result.action_label,
            category: result.category as MasterActionCategory,
            is_active: result.is_active !== false,
        });
        createOpen.value = false;
        createLabel.value = '';
    } catch {
        createError.value = 'Tindakan belum dapat dibuat. Coba lagi.';
    } finally {
        createBusy.value = false;
    }
}

function openCreateDialog(): void {
    createLabel.value = '';
    createError.value = '';
    createCategory.value = 'maintenance';
    createOpen.value = true;
}
</script>

<template>
    <section class="space-y-3" aria-label="Pilihan pemeriksaan Standard">
        <header class="flex flex-wrap items-start justify-between gap-2">
            <div>
                <h4 class="text-sm font-semibold">Pemeriksaan dan tindakan</h4>
                <p class="text-xs text-prime-muted">Pilihan di sini berlaku untuk Standard ini saja.</p>
            </div>
            <span class="flex flex-wrap items-center gap-1">
                <VBtn size="small" variant="tonal" color="primary" :disabled="disabled || presetsLoading || !presets.length" @click="presetPickerOpen = true">Salin preset</VBtn>
                <VBtn size="small" color="primary" variant="tonal" :disabled="disabled" @click="openCreateDialog">Buat Action baru</VBtn>
            </span>
        </header>

        <VAlert v-if="hasConditionMembers && (!hasOk || !hasNg)" type="warning" variant="tonal" density="compact" class="text-sm" role="status">
            Pilihan kondisi aktif perlu memiliki penilaian Memenuhi dan Tidak memenuhi sebelum disimpan.
        </VAlert>

        <section class="space-y-3">
            <h4 class="text-sm font-semibold">Pilihan kondisi</h4>

            <p v-if="!conditionRows.length" class="text-sm text-prime-muted">Belum ada pilihan kondisi.</p>
            <ol v-else class="space-y-2">
                <li v-for="(row, groupIndex) in conditionRows" :key="`condition-${row.member.id}`" class="grid gap-2 rounded-micro border border-prime-border p-2 sm:grid-cols-[minmax(0,1fr)_minmax(12rem,18rem)_auto] sm:items-center">
                    <span class="col-span-full flex min-w-0 flex-wrap items-center gap-2 text-sm font-semibold sm:col-span-1">
                        <span class="min-w-0 [overflow-wrap:anywhere]">{{ actionLabel(Number(row.member.id)) }}</span>
                        <VChip v-if="isInactiveMember(Number(row.member.id))" size="x-small" color="warning" variant="tonal">Nonaktif</VChip>
                    </span>
                    <VSelect class="col-span-full sm:col-span-1" :model-value="row.member.semantic_code" :items="outcomeItems" label="Penilaian" variant="outlined" density="comfortable" hide-details :disabled="disabled || isInactiveMember(Number(row.member.id))" :menu-props="{ location: 'bottom' }" @update:model-value="setSemantic(row.index, $event)" />
                    <span class="col-span-full flex items-center justify-end gap-1 sm:col-span-1">
                        <VBtn icon="mdi-arrow-up" size="x-small" variant="text" :disabled="disabled || groupIndex === 0" aria-label="Naikkan urutan pilihan kondisi" @click="moveMember('condition', groupIndex, -1)" />
                        <VBtn icon="mdi-arrow-down" size="x-small" variant="text" :disabled="disabled || groupIndex === conditionRows.length - 1" aria-label="Turunkan urutan pilihan kondisi" @click="moveMember('condition', groupIndex, 1)" />
                        <VBtn icon="mdi-delete-outline" size="x-small" variant="text" color="error" :disabled="disabled" aria-label="Hapus pilihan kondisi" @click="removeMember(row.index)" />
                    </span>
                </li>
            </ol>

            <VAutocomplete :items="availableConditionActions" :model-value="null" item-title="action_label" item-value="id" label="Tambah pilihan kondisi" variant="outlined" density="comfortable" hide-details clearable :disabled="disabled || !availableConditionActions.length" no-data-text="Tidak ada pilihan kondisi aktif yang tersisa." @update:model-value="addMember('condition', $event)" />
        </section>

        <VDivider />

        <section class="space-y-3">
            <h4 class="text-sm font-semibold">Pilihan tindakan</h4>

            <p v-if="!maintenanceRows.length" class="text-sm text-prime-muted">Belum ada pilihan tindakan.</p>
            <ol v-else class="space-y-2">
                <li v-for="(row, groupIndex) in maintenanceRows" :key="`maintenance-${row.member.id}`" class="grid gap-2 rounded-micro border border-prime-border p-2 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-center">
                    <span class="col-span-full flex min-w-0 flex-wrap items-center gap-2 text-sm font-semibold sm:col-span-1">
                        <span class="min-w-0 [overflow-wrap:anywhere]">{{ actionLabel(Number(row.member.id)) }}</span>
                        <VChip v-if="isInactiveMember(Number(row.member.id))" size="x-small" color="warning" variant="tonal">Nonaktif</VChip>
                    </span>
                    <span class="col-span-full flex items-center justify-end gap-1 sm:col-span-1">
                        <VBtn icon="mdi-arrow-up" size="x-small" variant="text" :disabled="disabled || groupIndex === 0" aria-label="Naikkan urutan pilihan tindakan" @click="moveMember('maintenance', groupIndex, -1)" />
                        <VBtn icon="mdi-arrow-down" size="x-small" variant="text" :disabled="disabled || groupIndex === maintenanceRows.length - 1" aria-label="Turunkan urutan pilihan tindakan" @click="moveMember('maintenance', groupIndex, 1)" />
                        <VBtn icon="mdi-delete-outline" size="x-small" variant="text" color="error" :disabled="disabled" aria-label="Hapus pilihan tindakan" @click="removeMember(row.index)" />
                    </span>
                </li>
            </ol>

            <VAutocomplete :items="availableMaintenanceActions" :model-value="null" item-title="action_label" item-value="id" label="Pilih tindakan" variant="outlined" density="comfortable" hide-details clearable :disabled="disabled || !availableMaintenanceActions.length" no-data-text="Tidak ada pilihan tindakan aktif yang tersisa." @update:model-value="addMember('maintenance', $event)" />
        </section>

        <VDialog v-model="presetPickerOpen" max-width="560">
            <VCard>
                <VCardTitle class="text-base font-semibold">Salin preset</VCardTitle>
                <VCardText class="space-y-3">
                    <p class="text-sm text-prime-muted">Pilihan disalin ke draft ini tanpa mengubah Standard lain.</p>
                    <VAutocomplete v-model="selectedPresetId" :items="presetItems" label="Cari preset" variant="outlined" density="comfortable" hide-details clearable :loading="presetsLoading" />
                    <p v-if="selectedPreset" class="text-sm text-prime-muted">Isi preset: {{ selectedPresetSummary }}</p>
                    <p v-if="!presetItems.length" class="text-sm text-prime-muted">{{ presetsLoading ? 'Memuat preset…' : 'Belum ada preset aktif.' }}</p>
                </VCardText>
                <VCardActions class="flex-wrap justify-end">
                    <VBtn variant="text" @click="presetPickerOpen = false">Batal</VBtn>
                    <VBtn color="primary" variant="flat" :disabled="!selectedPresetId" @click="copyPreset">Salin preset</VBtn>
                </VCardActions>
            </VCard>
        </VDialog>

        <VDialog v-model="createOpen" max-width="520">
            <VCard>
                <VCardTitle class="text-base font-semibold">Buat Action baru</VCardTitle>
                <VCardText class="space-y-3">
                    <VTextField v-model="createLabel" label="Nama pilihan" variant="outlined" density="comfortable" hide-details maxlength="50" />
                    <VSelect v-model="createCategory" :items="[{ title: 'Kondisi', value: 'condition' }, { title: 'Tindakan', value: 'maintenance' }]" label="Kategori" variant="outlined" density="comfortable" hide-details />
                    <VAlert v-if="createError" type="error" variant="tonal" density="compact" class="text-sm" role="alert">{{ createError }}</VAlert>
                    <p class="text-xs text-prime-muted">Pilihan baru dapat digunakan pada Standard ini.</p>
                </VCardText>
                <VCardActions class="flex-wrap justify-end">
                    <VBtn variant="text" :disabled="createBusy" @click="createOpen = false">Batal</VBtn>
                    <VBtn color="primary" variant="flat" :loading="createBusy" :disabled="!createLabel.trim()" @click="submitAction">Tambah pilihan</VBtn>
                </VCardActions>
            </VCard>
        </VDialog>
    </section>
</template>
