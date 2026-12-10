<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import AppShell from '../../../layouts/AppShell.vue';
import PageHeader from '../../../components/PageHeader.vue';
import { formatDateOnly, formatSchedulePattern } from './checksheet-format.js';
import type { ChecksheetDetailMachine, ChecksheetDetailProps } from '../../../types';

const props = defineProps<ChecksheetDetailProps>();
const selectedMachineId = ref<number | null>(props.machines[0]?.id ?? null);
const selectedMachine = computed(() => props.machines.find((machine) => machine.id === selectedMachineId.value) ?? props.machines[0] ?? null);
const showMachineSelector = computed(() => props.machines.length > 1);
const selectedSchedules = computed(() => selectedMachine.value?.schedules ?? []);
const reconcileConfirmed = ref(false);
const reconcileLoading = ref(false);
const reconcileError = ref('');
const confirmDelete = ref(false);
const flashMessage = computed(() => props.flash.error ?? props.flash.success);
const flashType = computed(() => props.flash.error ? 'error' : 'success');

// Teks status mengikuti state rekonsiliasi dari backend sehingga Admin
// melihat hasil pemeriksaan yang sama dengan kontrak server.
const reconcileStateText = computed(() => {
    if (! props.reconcile) {
        return '';
    }

    if (props.reconcile.state === 'conflict') {
        return props.reconcile.message;
    }

    switch (props.reconcile.state) {
    case 'inactive':
        return 'Checksheet ini nonaktif.';
    case 'empty':
        return 'Belum ada jadwal PM.';
    case 'unresolved':
        return 'Tanggal mulai PM belum ditentukan.';
    case 'unchanged':
        return 'Jadwal PM sudah sesuai.';
    case 'ready':
        return 'Jadwal PM perlu diperbarui.';
    default:
        return props.reconcile.message;
    }
});
const reconcileHint = computed(() => props.reconcile?.state === 'unresolved'
    ? 'Atur tanggal mulai PM pada pengaturan jadwal.'
    : '');

const machineItems = computed(() => props.machines.map((machine) => ({
    title: `${machine.code ?? 'Kode tidak tersedia'} · ${machine.name ?? 'Mesin tidak tersedia'}`,
    value: machine.id,
})));

function formatValue(value: string | number | null): string {
    return value === null || value === '' ? 'Belum diatur' : String(value);
}

function standardTypeLabel(type: string): string {
    return ({ action: 'Pemeriksaan dan tindakan', number: 'Pengukuran target', range: 'Rentang pengukuran' } as Record<string, string>)[type] ?? 'Tipe tidak dikenali';
}

function actionColor(semanticCode: string | null): string | undefined {
    if (semanticCode === 'ok') return 'success';
    if (semanticCode === 'ng') return 'error';

    return undefined;
}

function machineScheduleLabel(machine: ChecksheetDetailMachine): string {
    const schedule = machine.schedules[0];
    if (!schedule) return 'Belum ada jadwal PM.';

    return formatSchedulePattern(schedule);
}

/** Rekonsiliasi dimuat atas permintaan agar Detail tidak menghitung jadwal saat dibuka. */
function checkSchedule(): void {
    if (reconcileLoading.value) return;
    reconcileError.value = '';
    reconcileLoading.value = true;
    router.reload({
        only: ['reconcile'],
        onError: () => { reconcileError.value = 'Jadwal belum bisa diperiksa. Coba lagi.'; },
        onFinish: () => { reconcileLoading.value = false; },
    });
}

function applyReconciliation(): void {
    if (!reconcileConfirmed.value || !props.reconcile?.can_apply) return;

    router.post(props.urls.reconcile, { confirmed: 1 });
}

function deleteChecksheet(): void {
    router.delete(props.urls.delete, { onFinish: () => { confirmDelete.value = false; } });
}
</script>

<template>
    <AppShell :auth="props.auth" :manage-ai="props.manageAi" :notification-endpoints="props.notificationEndpoints">
        <Head :title="`Detail ${props.checksheet.name}`" />
        <section class="mx-auto max-w-7xl space-y-6" aria-labelledby="checksheet-detail-title">
            <header class="flex flex-wrap items-start justify-between gap-4">
                <PageHeader id="checksheet-detail-title" title="Detail Checksheet" :description="props.checksheet.name" eyebrow="PM Management / Master" />
                <div class="flex flex-wrap gap-2">
                    <VBtn :href="props.urls.index" variant="outlined" class="bg-prime-surface border-prime-border detail-secondary">Kembali</VBtn>
                    <VBtn :href="props.urls.edit" color="primary" variant="flat" prepend-icon="mdi-pencil-outline">Edit</VBtn>
                    <VBtn color="error" variant="outlined" @click="confirmDelete = true">Hapus</VBtn>
                </div>
            </header>

            <VAlert v-if="flashMessage" :type="flashType" variant="tonal" role="status">{{ flashMessage }}</VAlert>

            <VCard>
                <VCardTitle class="detail-section-title whitespace-normal break-words">{{ props.checksheet.name }}</VCardTitle>
                <VCardText class="space-y-4">
                    <p v-if="props.checksheet.description" class="detail-description whitespace-pre-wrap break-words">{{ props.checksheet.description }}</p>
                    <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <div><dt class="detail-meta-label">Kode checksheet</dt><dd class="break-words font-medium">{{ props.checksheet.code }}</dd></div>
                        <div><dt class="detail-meta-label">Status</dt><dd><VChip size="small" :color="props.checksheet.is_active ? 'success' : 'warning'" variant="tonal">{{ props.checksheet.is_active ? 'Aktif' : 'Nonaktif' }}</VChip></dd></div>
                        <div><dt class="detail-meta-label">Frekuensi PM</dt><dd class="font-medium">{{ selectedSchedules[0] ? formatSchedulePattern(selectedSchedules[0]) : 'Belum ada jadwal PM.' }}</dd></div>
                        <div><dt class="detail-meta-label">Mesin</dt><dd class="font-medium">{{ props.checksheet.machine_count }} mesin</dd></div>
                    </dl>
                </VCardText>
            </VCard>

            <VCard>
                <VCardTitle class="detail-section-title">Pemeriksaan mesin</VCardTitle>
                <VCardText class="space-y-4">
                    <VAutocomplete
                        v-if="showMachineSelector"
                        v-model="selectedMachineId"
                        :items="machineItems"
                        label="Pilih mesin"
                        item-title="title"
                        item-value="value"
                        hide-details
                    />

                    <VAlert v-if="!selectedMachine" type="info" variant="tonal">Belum ada mesin yang terhubung ke checksheet ini.</VAlert>
                    <template v-else>
                        <div class="rounded-lg border border-prime-border p-4">
                            <h2 class="detail-machine-name break-words">{{ selectedMachine.name ?? 'Nama mesin tidak tersedia' }}</h2>
                            <p class="detail-meta-label break-words">{{ selectedMachine.code ?? 'Kode mesin tidak tersedia' }}<span v-if="selectedMachine.location"> · {{ selectedMachine.location }}</span></p>
                            <p class="mt-2 text-sm">{{ machineScheduleLabel(selectedMachine) }}</p>
                        </div>

                        <VAlert v-if="selectedMachine.parts.length === 0" type="info" variant="tonal">Belum ada Part untuk mesin ini.</VAlert>
                        <VExpansionPanels v-else multiple flat>
                            <VExpansionPanel v-for="part in selectedMachine.parts" :key="part.id" :value="part.id" rounded="lg" class="border border-prime-border">
                                <VExpansionPanelTitle class="detail-part-name whitespace-normal break-words">{{ part.name }}<span v-if="!part.is_active"> · Nonaktif</span></VExpansionPanelTitle>
                                <VExpansionPanelText>
                                    <p v-if="part.description" class="detail-description mb-3 whitespace-pre-wrap break-words">{{ part.description }}</p>
                                    <VAlert v-if="part.standards.length === 0" type="info" variant="tonal">Belum ada Standard pada Part ini.</VAlert>
                                    <div v-else class="space-y-3">
                                        <VCard v-for="standard in part.standards" :key="standard.id" variant="outlined" :elevation="0" rounded="lg">
                                            <VCardTitle class="detail-standard-name flex flex-wrap items-center gap-2 whitespace-normal break-words">
                                                {{ standard.name }}
                                                <VChip size="x-small" variant="tonal">{{ standardTypeLabel(standard.input_type) }}</VChip>
                                                <VChip v-if="!standard.is_active" size="x-small" color="warning" variant="tonal">Nonaktif</VChip>
                                                <VChip v-if="standard.is_required" size="x-small" color="primary" variant="tonal">Wajib</VChip>
                                            </VCardTitle>
                                            <VCardText class="space-y-3 text-sm">
                                                <p v-if="standard.description" class="detail-description whitespace-pre-wrap break-words">{{ standard.description }}</p>
                                                <p v-if="standard.input_type === 'number'" class="font-medium">Target: {{ formatValue(standard.target_value) }}<span v-if="standard.unit"> {{ standard.unit }}</span></p>
                                                <p v-else-if="standard.input_type === 'range'" class="font-medium">Rentang normal: {{ formatValue(standard.min_value) }}–{{ formatValue(standard.max_value) }}<span v-if="standard.unit"> {{ standard.unit }}</span></p>

                                                <template v-else-if="standard.input_type === 'action'">
                                                    <section aria-label="Pilihan Condition">
                                                        <h3 class="detail-label mb-1">Condition</h3>
                                                        <VChipGroup v-if="standard.condition_options.length" class="flex flex-wrap">
                                                            <VChip v-for="option in standard.condition_options" :key="option.id" :color="actionColor(option.semantic_code)" variant="tonal">
                                                                {{ option.label }}<span v-if="option.semantic_code"> · {{ option.semantic_code === 'ok' ? 'Memenuhi (OK)' : 'Tidak memenuhi (NG)' }}</span>
                                                            </VChip>
                                                        </VChipGroup>
                                                        <VAlert v-else type="info" variant="tonal" density="compact">Condition legacy tidak tersedia atau belum dikonfigurasi.</VAlert>
                                                    </section>
                                                    <section aria-label="Pilihan Maintenance">
                                                        <h3 class="detail-label mb-1">Maintenance</h3>
                                                        <VList v-if="standard.maintenance_options.length" density="compact" class="rounded-lg border border-prime-border">
                                                            <VListItem v-for="option in standard.maintenance_options" :key="option.id" :title="option.label" />
                                                        </VList>
                                                        <p v-else class="text-prime-muted">Tidak ada tindakan Maintenance yang dikonfigurasi.</p>
                                                    </section>
                                                    <section v-if="standard.legacy_options.length" aria-label="Opsi legacy">
                                                        <h3 class="detail-label mb-1">Opsi legacy</h3>
                                                        <VChipGroup class="flex flex-wrap"><VChip v-for="(option, index) in standard.legacy_options" :key="`${index}-${option}`" variant="outlined">{{ option }}</VChip></VChipGroup>
                                                    </section>
                                                </template>
                                                <VAlert v-else type="warning" variant="tonal" density="compact">Tipe Standard tidak dikenali. Konfigurasi tersimpan tidak dapat diringkas dengan aman.</VAlert>
                                            </VCardText>
                                        </VCard>
                                    </div>
                                </VExpansionPanelText>
                            </VExpansionPanel>
                        </VExpansionPanels>
                    </template>
                </VCardText>
            </VCard>

            <VCard>
                <VCardTitle class="detail-section-title">Ringkasan jadwal PM</VCardTitle>
                <VCardText class="space-y-4">
                    <VAlert v-if="selectedSchedules.length === 0" type="info" variant="tonal">Belum ada jadwal PM.</VAlert>
                    <dl v-for="schedule in selectedSchedules" :key="schedule.id" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div><dt class="detail-meta-label">Pola</dt><dd class="font-medium">{{ formatSchedulePattern(schedule) }}</dd></div>
                        <div><dt class="detail-meta-label">Mulai operasional</dt><dd>{{ schedule.operational_from ? formatDateOnly(schedule.operational_from) : 'Tanggal operasional belum ditentukan (data legacy).' }}</dd></div>
                        <div><dt class="detail-meta-label">Jadwal mulai</dt><dd>{{ schedule.start_date ? formatDateOnly(schedule.start_date) : 'Belum tersedia' }}</dd></div>
                        <div><dt class="detail-meta-label">Jadwal sampai</dt><dd>{{ schedule.generate_until ? formatDateOnly(schedule.generate_until) : 'Belum ditentukan' }}</dd></div>
                    </dl>
                </VCardText>
            </VCard>

            <VCard>
                <VCardTitle class="detail-section-title">Sinkronisasi jadwal PM</VCardTitle>
                <VCardText class="space-y-4">
                    <p class="text-sm">Pemeriksaan tidak mengubah data. Jadwal yang memiliki execution atau status terlindungi tidak dihapus.</p>
                    <VAlert v-if="reconcileError" type="warning" variant="tonal" role="alert">{{ reconcileError }}</VAlert>
                    <div v-if="!props.reconcile" class="space-y-3">
                        <p class="text-sm text-prime-muted">Periksa jadwal untuk melihat dampak sinkronisasi.</p>
                        <VBtn variant="tonal" prepend-icon="mdi-calendar-check" :loading="reconcileLoading" :disabled="reconcileLoading" @click="checkSchedule">{{ reconcileLoading ? 'Memeriksa jadwal...' : 'Periksa jadwal' }}</VBtn>
                    </div>
                    <template v-else>
                        <VAlert :type="props.reconcile.message_type" variant="tonal">
                            {{ reconcileStateText }}
                            <template v-if="reconcileHint">
                                <br>{{ reconcileHint }}
                            </template>
                        </VAlert>
                        <p v-if="props.reconcile.totals.removed > 0" class="text-sm font-medium">{{ props.reconcile.totals.removed }} jadwal lama akan dibatalkan.</p>
                        <VBtn variant="text" prepend-icon="mdi-refresh" :loading="reconcileLoading" :disabled="reconcileLoading" @click="checkSchedule">Periksa ulang</VBtn>
                        <template v-if="props.reconcile.can_apply">
                            <VCheckbox v-model="reconcileConfirmed" label="Saya telah meninjau hasil pemeriksaan dan memahami perubahan jadwal." hide-details />
                            <VBtn color="primary" variant="flat" :disabled="!reconcileConfirmed" @click="applyReconciliation">Perbarui jadwal</VBtn>
                        </template>
                    </template>
                    <VAlert v-if="props.dormantAssignments.length" type="warning" variant="tonal" title="Mesin tidak lagi mengikuti jadwal PM ini">
                        <ul class="list-disc space-y-1 pl-5">
                            <li v-for="assignment in props.dormantAssignments" :key="assignment.assignment_id">
                                {{ assignment.machine_code ?? 'Kode mesin tidak tersedia' }}<span v-if="assignment.machine_name"> — {{ assignment.machine_name }}</span>: {{ assignment.reason }} {{ assignment.instruction }}
                            </li>
                        </ul>
                    </VAlert>
                </VCardText>
            </VCard>
        </section>

        <VDialog v-model="confirmDelete" max-width="440">
            <VCard>
                <VCardTitle>Hapus checksheet?</VCardTitle>
                <VCardText>Penghapusan permanen tidak dapat dibatalkan. Checksheet yang memiliki histori atau assignment terlindungi akan ditolak server.</VCardText>
                <VCardActions>
                    <VSpacer />
                    <VBtn variant="text" @click="confirmDelete = false">Batal</VBtn>
                    <VBtn color="error" variant="flat" @click="deleteChecksheet">Hapus permanen</VBtn>
                </VCardActions>
            </VCard>
        </VDialog>
    </AppShell>
</template>

<style scoped>
/*
 * Varian outlined bawaan Vuetify memakai `border: thin solid currentColor`,
 * sehingga teks gelap menghasilkan border hitam pada tombol sekunder dan
 * kartu Standard. Gaya scoped berada di luar layer CSS Vuetify, jadi border
 * dapat memakai Divider Ash dari tema tanpa override CSS global.
 * Hierarki typography Detail Checksheet: judul halaman 28px semibold dari
 * PageHeader, judul section 20px semibold, nama mesin dan Part 16px semibold,
 * nama Standard 14px semibold, label kondisi 14px medium, serta metadata dan
 * deskripsi 13px regular. Default Vuetify 4 (v-card-title 22px regular dan
 * v-expansion-panel-title 14px regular) dinormalisasi agar hierarki konsisten.
 */
.detail-section-title {
    font-size: 1.25rem;
    font-weight: 600;
    line-height: 1.625rem;
}

.detail-machine-name,
.detail-part-name {
    font-size: 1rem;
    font-weight: 600;
    line-height: 1.5rem;
}

.detail-standard-name {
    font-size: 0.875rem;
    font-weight: 600;
    line-height: 1.375rem;
}

.detail-label {
    font-size: 0.875rem;
    font-weight: 500;
    line-height: 1.375rem;
}

.detail-meta-label {
    font-size: 0.8125rem;
    font-weight: 400;
    line-height: 1.125rem;
    color: rgb(var(--v-theme-secondary-text));
}

.detail-description {
    font-size: 0.8125rem;
    font-weight: 400;
    line-height: 1.25rem;
}

.detail-secondary.v-btn {
    background-color: rgb(var(--v-theme-surface));
    border-color: rgb(var(--v-theme-divider));
}

:deep(.v-card--variant-outlined),
:deep(.v-chip--variant-outlined) {
    border-color: rgb(var(--v-theme-divider));
}
</style>
