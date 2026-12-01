<script setup lang="ts">
import { computed, shallowRef, watch } from 'vue';
import { useDisplay } from 'vuetify';
import { Head, router } from '@inertiajs/vue3';
import AppShell from '../../../layouts/AppShell.vue';
import PageHeader from '../../../components/PageHeader.vue';
import type { ChecksheetIndexProps } from '../../../types';

const props = defineProps<ChecksheetIndexProps>();
const { width } = useDisplay();
const search = shallowRef(props.filters.search);
const status = shallowRef(props.filters.status);
const locationId = shallowRef<number | null>(props.filters.location_id);
const machineId = shallowRef<number | null>(props.filters.machine_id);
const confirmStatus = shallowRef<{ url: string; label: string } | null>(null);
const confirmDelete = shallowRef<string | null>(null);
const page = computed(() => props.checksheets.current_page);
// Navigasi halaman ringkas di layar sempit agar kontrol tidak meluber.
const visiblePages = computed(() => width.value < 960 ? 3 : 5);
const headers = [
    { title: 'Checksheet', key: 'identity', sortable: false },
    { title: 'Mesin', key: 'machine_count', sortable: false },
    { title: 'Jadwal', key: 'schedule_label', sortable: false },
    { title: 'Status', key: 'is_active', sortable: false },
    { title: 'Aksi', key: 'actions', sortable: false, align: 'end' as const },
];
const shownFrom = computed(() => props.checksheets.total === 0 ? 0 : ((page.value - 1) * props.checksheets.per_page) + 1);
const shownTo = computed(() => Math.min(page.value * props.checksheets.per_page, props.checksheets.total));

function frequencyLabel(value: string | null): string {
    if (!value) return 'Belum dijadwalkan';

    return { daily: 'Harian', weekly: 'Mingguan', monthly: 'Bulanan' }[value] ?? value;
}

function visitIndex(nextPage = 1): void {
    router.get(props.urls.index, {
        search: search.value || undefined,
        status: status.value || undefined,
        location_id: locationId.value || undefined,
        machine_id: machineId.value || undefined,
        page: nextPage,
    }, { preserveState: true, preserveScroll: true, replace: true });
}

function resetFilters(): void {
    search.value = '';
    status.value = '';
    locationId.value = null;
    machineId.value = null;
    visitIndex();
}
function clearSearch(): void {
    search.value = '';
    visitIndex();
}

function updateStatus(): void {
    if (!confirmStatus.value) return;
    router.patch(confirmStatus.value.url, {}, { preserveScroll: true, onFinish: () => { confirmStatus.value = null; } });
}

function deleteChecksheet(): void {
    if (!confirmDelete.value) return;
    router.delete(confirmDelete.value, { preserveScroll: true, onFinish: () => { confirmDelete.value = null; } });
}

watch(() => [props.filters.search, props.filters.status, props.filters.location_id, props.filters.machine_id], () => {
    search.value = props.filters.search;
    status.value = props.filters.status;
    locationId.value = props.filters.location_id;
    machineId.value = props.filters.machine_id;
});
</script>

<template>
    <AppShell :auth="props.auth" :manage-ai="props.manageAi" :notification-endpoints="props.notificationEndpoints">
        <Head title="Master PM Checksheet" />
        <section class="mx-auto max-w-7xl space-y-6" aria-labelledby="checksheet-index-title">
            <header class="flex flex-wrap items-start justify-between gap-4">
                <PageHeader id="checksheet-index-title" title="Master PM Checksheet" description="Kelola konfigurasi pemeriksaan dan jadwal Preventive Maintenance." eyebrow="PM Management / Master" />
                <div class="flex flex-wrap gap-2">
                    <VBtn :href="props.urls.actions" variant="outlined" class="bg-surface" prepend-icon="mdi-clipboard-list-outline">Master Action</VBtn>
                    <VBtn :href="props.urls.create" color="primary" variant="flat" prepend-icon="mdi-plus">Buat checksheet</VBtn>
                </div>
            </header>

            <VAlert v-if="props.flash.success" type="success" variant="tonal" closable>{{ props.flash.success }}</VAlert>
            <VAlert v-if="props.flash.error" type="error" variant="tonal" closable>{{ props.flash.error }}</VAlert>

            <VCard>
                <div class="flex flex-wrap items-center gap-3 border-b border-prime-border p-4">
                    <VTextField v-model="search" class="w-full min-w-0 sm:min-w-64 sm:flex-1" label="Cari nama atau kode" prepend-inner-icon="mdi-magnify" clearable hide-details @keyup.enter="visitIndex()" @click:clear="clearSearch" />
                    <VSelect v-model="status" class="w-full sm:w-40" :items="[{ title: 'Semua status', value: '' }, { title: 'Aktif', value: 'active' }, { title: 'Nonaktif', value: 'inactive' }]" label="Status" hide-details @update:model-value="visitIndex()" />
                    <VAutocomplete v-model="locationId" class="w-full sm:w-44" :items="props.locations" item-title="name" item-value="id" label="Lokasi" clearable hide-details @update:model-value="visitIndex()" />
                    <VAutocomplete v-model="machineId" class="w-full sm:w-56" :items="props.machines" :item-title="(item: { code: string; name: string }) => `${item.code} · ${item.name}`" item-value="id" label="Mesin" clearable hide-details @update:model-value="visitIndex()" />
                    <div class="flex flex-wrap items-center gap-2 sm:ml-auto">
                        <VBtn color="primary" variant="flat" prepend-icon="mdi-magnify" @click="visitIndex()">Terapkan</VBtn>
                        <VBtn variant="outlined" prepend-icon="mdi-refresh" @click="resetFilters">Atur ulang</VBtn>
                    </div>
                </div>

                <div class="hidden md:block">
                <VDataTableServer
                    :headers="headers"
                    :items="props.checksheets.data"
                    :items-length="props.checksheets.total"
                    :page="page"
                    :items-per-page="props.checksheets.per_page"
                    item-value="id"
                    hide-default-footer
                    no-data-text="Belum ada checksheet yang cocok dengan filter."
                    @update:options="(options: { page: number }) => options.page !== page && visitIndex(options.page)"
                >
                    <template #item.identity="{ item }">
                        <div class="min-w-0">
                            <p class="truncate font-semibold text-prime-ink">{{ item.name }}</p>
                            <p class="text-sm text-prime-muted">{{ item.code }}</p>
                        </div>
                    </template>
                    <template #item.machine_count="{ item }">
                        <span>{{ item.machine_count }} mesin</span>
                    </template>
                    <template #item.schedule_label="{ item }">
                        {{ frequencyLabel(item.schedule_label) }}
                    </template>
                    <template #item.is_active="{ item }">
                        <VChip size="small" :color="item.is_active ? 'success' : 'warning'" variant="tonal">{{ item.is_active ? 'Aktif' : 'Nonaktif' }}</VChip>
                    </template>
                    <template #item.actions="{ item }">
                        <div class="flex justify-end gap-1">
                            <VBtn :href="item.edit_url" size="small" variant="text" prepend-icon="mdi-pencil-outline">Ubah</VBtn>
                            <VMenu>
                                <template #activator="{ props: menuProps }">
                                    <VBtn v-bind="menuProps" icon="mdi-dots-vertical" size="small" variant="text" aria-label="Aksi lainnya" />
                                </template>
                                <VList>
                                    <VListItem :href="item.show_url" prepend-icon="mdi-eye-outline" title="Lihat checksheet" />
                                    <VListItem
                                        :title="item.is_active ? 'Nonaktifkan' : 'Aktifkan'"
                                        :prepend-icon="item.is_active ? 'mdi-toggle-switch-off-outline' : 'mdi-toggle-switch-outline'"
                                        @click="confirmStatus = { url: item.status_url, label: item.is_active ? 'Nonaktifkan checksheet ini?' : 'Aktifkan checksheet ini?' }"
                                    />
                                    <VDivider class="my-1" />
                                    <VListItem title="Hapus permanen" prepend-icon="mdi-delete-outline" class="text-error" @click="confirmDelete = item.delete_url" />
                                </VList>
                            </VMenu>
                        </div>
                    </template>
                </VDataTableServer>
                </div>

                <div class="space-y-3 p-4 md:hidden">
                    <VCard v-for="item in props.checksheets.data" :key="item.id" variant="outlined">
                        <VCardText class="space-y-2">
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <p class="font-semibold text-prime-ink">{{ item.name }}</p>
                                    <p class="text-sm text-prime-muted">{{ item.code }}</p>
                                </div>
                                <VChip size="small" :color="item.is_active ? 'success' : 'warning'" variant="tonal">{{ item.is_active ? 'Aktif' : 'Nonaktif' }}</VChip>
                            </div>
                            <p class="text-sm">{{ item.machine_count }} mesin · {{ frequencyLabel(item.schedule_label) }}</p>
                            <div class="flex flex-wrap gap-2">
                                <VBtn :href="item.edit_url" size="small" variant="text" prepend-icon="mdi-pencil-outline">Ubah</VBtn>
                                <VMenu>
                                    <template #activator="{ props: menuProps }"><VBtn v-bind="menuProps" size="small" variant="text" prepend-icon="mdi-dots-vertical">Aksi</VBtn></template>
                                    <VList>
                                        <VListItem :href="item.show_url" prepend-icon="mdi-eye-outline" title="Lihat checksheet" />
                                        <VListItem
                                            :title="item.is_active ? 'Nonaktifkan' : 'Aktifkan'"
                                            :prepend-icon="item.is_active ? 'mdi-toggle-switch-off-outline' : 'mdi-toggle-switch-outline'"
                                            @click="confirmStatus = { url: item.status_url, label: item.is_active ? 'Nonaktifkan checksheet ini?' : 'Aktifkan checksheet ini?' }"
                                        />
                                        <VDivider class="my-1" />
                                        <VListItem title="Hapus permanen" prepend-icon="mdi-delete-outline" class="text-error" @click="confirmDelete = item.delete_url" />
                                    </VList>
                                </VMenu>
                            </div>
                        </VCardText>
                    </VCard>
                    <VAlert v-if="!props.checksheets.data.length" type="info" variant="tonal">Belum ada checksheet yang cocok dengan filter.</VAlert>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-prime-border px-4 py-3 text-sm text-prime-muted">
                    <span>Menampilkan {{ shownFrom }}–{{ shownTo }} dari {{ props.checksheets.total }} checksheet</span>
                    <VPagination
                        v-if="props.checksheets.last_page > 1"
                        :model-value="page"
                        :length="props.checksheets.last_page"
                        :total-visible="visiblePages"
                        aria-label="Navigasi halaman checksheet"
                        @update:model-value="visitIndex"
                    />
                </div>
            </VCard>
        </section>

        <VDialog :model-value="Boolean(confirmStatus)" max-width="440" @update:model-value="!$event && (confirmStatus = null)">
            <VCard>
                <VCardTitle>Konfirmasi status</VCardTitle>
                <VCardText>{{ confirmStatus?.label }}</VCardText>
                <VCardActions><VSpacer /><VBtn variant="text" @click="confirmStatus = null">Batal</VBtn><VBtn color="primary" @click="updateStatus">Lanjutkan</VBtn></VCardActions>
            </VCard>
        </VDialog>
        <VDialog :model-value="Boolean(confirmDelete)" max-width="440" @update:model-value="!$event && (confirmDelete = null)">
            <VCard>
                <VCardTitle>Hapus checksheet?</VCardTitle>
                <VCardText>Penghapusan permanen tidak dapat dibatalkan. Checksheet yang memiliki riwayat atau assignment aktif akan ditolak server.</VCardText>
                <VCardActions><VSpacer /><VBtn variant="text" @click="confirmDelete = null">Batal</VBtn><VBtn color="error" @click="deleteChecksheet">Hapus permanen</VBtn></VCardActions>
            </VCard>
        </VDialog>
    </AppShell>
</template>
