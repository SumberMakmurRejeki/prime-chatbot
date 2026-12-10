<script setup lang="ts">
import { computed, onUnmounted, ref, watch } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import OperatorLayout from '../../layouts/OperatorLayout.vue';
import MachineIdentityCard from '../../components/MachineIdentityCard.vue';
import PrimePagination from '../../components/PrimePagination.vue';
import { createPickerRequestLifecycle } from './machine-picker-request';
import type { AuthProps } from '../../types';

interface MachineRow {
    id: number;
    code: string;
    name: string;
    location: string;
    locationId: number;
    isActive: boolean;
    openCount: number;
    inputUrl: string;
}

interface MachinesPagination {
    current_page: number;
    last_page: number;
    per_page: number;
    from: number | null;
    to: number | null;
    total: number;
}

/**
 * Server tetap pemilik data, urutan, filter, dan halaman; pencarian/filter/
 * halaman dikirim sebagai parameter GET Inertia agar browser Back/Forward
 * memulihkan keadaan halaman yang sama.
 */
const props = defineProps<{
    machines: MachineRow[];
    machinesPagination: MachinesPagination;
    locations: { id: number; name: string }[];
    loadError: boolean;
    loadErrorMessage: string | null;
    flash: { success: string | null; error: string | null };
}>();

const inertiaPage = usePage();
const auth = computed<AuthProps>(() => (inertiaPage.props as { auth?: AuthProps }).auth ?? { name: null, role: null });

// Base path tanpa query; Inertia memicu GET pada URL ini dengan parameter filter.
const basePath = computed(() => String(inertiaPage.url).split('?')[0]);

// Backend tidak mengirim ulang filter sebagai prop; baca query URL aktif agar
// state lokal selalu selaras dengan URL (termasuk navigasi Back/Forward).
function currentQuery(): URLSearchParams {
    return new URLSearchParams(String(inertiaPage.url).split('?')[1] ?? '');
}

const search = ref(currentQuery().get('q') ?? '');
const locationId = ref(Number(currentQuery().get('location_id') ?? 0));
const statusBreakdown = ref<'' | 'none' | 'open'>((currentQuery().get('status') ?? '') as '' | 'none' | 'open');

const statusItems = [
    { title: 'Semua Status', value: '' },
    { title: 'Tidak Ada Breakdown', value: 'none' },
    { title: 'Ada Breakdown OPEN', value: 'open' },
];

const locationItems = computed(() => [
    { title: 'Semua Lokasi', value: 0 },
    ...props.locations.map((location) => ({ title: location.name, value: location.id })),
]);

const hasFilters = computed(() => search.value.trim() !== '' || locationId.value > 0 || statusBreakdown.value !== '');
const rowsEmpty = computed(() => props.machines.length === 0);

const emptyMessage = computed(() => (hasFilters.value
    ? 'Tidak ada mesin yang sesuai filter.'
    : 'Belum ada data mesin. Tambahkan mesin terlebih dahulu.'));

/** Susun query hanya dari filter aktif; page=1 tidak dikirim agar URL tetap bersih. */
function buildQuery(page = 1): Record<string, string | number> {
    const query: Record<string, string | number> = {};
    if (page !== 1) { query.page = page; }
    const term = search.value.trim();
    if (term !== '') { query.q = term; }
    if (locationId.value > 0) { query.location_id = locationId.value; }
    if (statusBreakdown.value !== '') { query.status = statusBreakdown.value; }
    return query;
}

// Siklus request picker: sebuah request aktif pada satu waktu; pembatalannya
// lewat token Inertia memegang callback yang tinggal diabaikan bila sudah lama.
const lifecycle = createPickerRequestLifecycle();
const loading = lifecycle.loading;

let searchTimer: ReturnType<typeof setTimeout> | undefined;
const lastSentSearch = ref(search.value);

function clearSearchTimer(): void {
    if (searchTimer !== undefined) {
        clearTimeout(searchTimer);
        searchTimer = undefined;
    }
}

/**
 * Batalkan request picker sebelumnya lewat token Inertia (bukan
 * `router.cancelAll()` yang juga mematikan request halaman lain); timer search
 * dihentikan agar perubahan filter tidak memicu request ganda.
 */
function visit(query: Record<string, string | number>): void {
    clearSearchTimer();
    lifecycle.run((callbacks) => {
        router.get(basePath.value, query, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onCancelToken: callbacks.onCancelToken,
            onStart: () => { loading.value = true; },
            onFinish: callbacks.onFinish,
        });
    });
}

// Bersihkan timer debounce dan batalkan request picker yang masih menggantung
// saat komponen ditinggalkan; jangan memakai `router.cancelAll()` karena
// mematikan request Inertia unrelated.
onUnmounted(() => {
    clearSearchTimer();
    lifecycle.dispose();
});
// Search debounce 300ms; setiap perubahan filter memulai dari halaman pertama.
watch(search, (value) => {
    clearSearchTimer();
    searchTimer = setTimeout(() => {
        const term = value.trim();
        if (term === lastSentSearch.value) { return; }
        lastSentSearch.value = term;
        visit(buildQuery(1));
    }, 300);
});

function changeLocation(value: unknown): void {
    locationId.value = Number(value ?? 0);
    visit(buildQuery(1));
}

function changeStatus(value: unknown): void {
    statusBreakdown.value = String(value ?? '') as '' | 'none' | 'open';
    visit(buildQuery(1));
}

function changePage(page: number): void {
    if (page === props.machinesPagination.current_page) { return; }
    visit(buildQuery(page));
}

function resetFilters(): void {
    search.value = '';
    locationId.value = 0;
    statusBreakdown.value = '';
    lastSentSearch.value = '';
    // Reset memakai jalur visit agar search tertunda tidak ikut terkirim
    // setelah daftar kembali ke kondisi awal.
    visit(buildQuery(1));
}

// Back/Forward kembali ke halaman ini memiliki URL yang mungkin berbeda dari
// seed awal; sinkronkan control dengan query aktif agar tampil konsisten.
watch(() => inertiaPage.url, (value) => {
    const url = new URLSearchParams(value.split('?')[1] ?? '');
    search.value = url.get('q') ?? '';
    locationId.value = Number(url.get('location_id') ?? 0);
    statusBreakdown.value = (url.get('status') ?? '') as '' | 'none' | 'open';
    lastSentSearch.value = search.value.trim();
});

function rowLabel(machine: MachineRow): string {
    return `Input breakdown untuk ${machine.name} (${machine.code})`;
}

function openInput(machine: MachineRow): void {
    window.location.href = machine.inputUrl;
}

const flashMessage = computed(() => props.flash.success ?? props.flash.error);
const flashType = computed(() => (props.flash.error ? 'error' : 'success'));
</script>

<template>
    <Head title="Input Breakdown" />
    <OperatorLayout :auth="auth" context="Breakdown">
        <div class="picker-page">
            <header class="picker-header">
                <p class="picker-header__eyebrow">Breakdown Management</p>
                <h1>Input Breakdown</h1>
                <p>Pilih mesin yang mengalami kerusakan untuk mencatat breakdown OPEN.</p>
            </header>

            <VAlert
                v-if="flashMessage"
                :type="flashType"
                variant="tonal"
                role="status"
                class="picker-alert"
            >{{ flashMessage }}</VAlert>

            <VCard class="picker-filter" role="search" aria-label="Filter mesin">
                <div class="picker-filter__grid">
                    <VTextField
                        v-model="search"
                        label="Cari kode atau nama mesin"
                        placeholder="Cari kode atau nama mesin..."
                        prepend-inner-icon="mdi-magnify"
                        clearable
                        class="picker-filter__search"
                    />

                    <VSelect
                        :model-value="locationId"
                        :items="locationItems"
                        item-title="title"
                        item-value="value"
                        label="Lokasi"
                        class="picker-filter__control"
                        @update:model-value="changeLocation"
                    />

                    <VSelect
                        :model-value="statusBreakdown"
                        :items="statusItems"
                        item-title="title"
                        item-value="value"
                        label="Status breakdown"
                        class="picker-filter__control"
                        @update:model-value="changeStatus"
                    />

                    <VBtn
                        variant="outlined"
                        color="primary"
                        class="picker-filter__reset"
                        :disabled="!hasFilters"
                        @click="resetFilters"
                    >Reset Filter</VBtn>
                </div>
            </VCard>

            <div v-if="props.loadError" class="picker-state">
                <VAlert type="error" variant="tonal" role="alert">{{ props.loadErrorMessage ?? 'Terjadi kendala saat memuat data mesin.' }}</VAlert>
            </div>

            <div v-else-if="rowsEmpty" class="picker-state">
                <VAlert type="info" variant="tonal" role="status">{{ emptyMessage }}</VAlert>
            </div>

            <div v-else class="picker-list">
                <article
                    v-for="machine in props.machines"
                    :key="machine.id"
                    class="picker-row"
                >
                    <MachineIdentityCard
                        :name="machine.name"
                        :code="machine.code"
                        :location="machine.location"
                        :is-active="machine.isActive"
                    />

                    <div class="picker-row__foot">
                        <span class="picker-row__open">
                            {{ machine.openCount > 0 ? `${machine.openCount} OPEN` : 'Tidak ada OPEN' }}
                        </span>

                        <VBtn
                            color="primary"
                            variant="flat"
                            class="picker-row__action"
                            :disabled="!machine.isActive"
                            :title="machine.isActive ? rowLabel(machine) : 'Mesin nonaktif tidak bisa input breakdown baru.'"
                            :aria-label="rowLabel(machine)"
                            @click="openInput(machine)"
                        >Input Breakdown</VBtn>
                    </div>
                </article>
            </div>

            <div v-if="props.machinesPagination.total > 0" class="picker-pagination">
                <PrimePagination
                    :page="props.machinesPagination.current_page"
                    :last-page="props.machinesPagination.last_page"
                    :total="props.machinesPagination.total"
                    :from="props.machinesPagination.from"
                    :to="props.machinesPagination.to"
                    unit="mesin"
                    :disabled="loading"
                    @update:page="changePage"
                />
            </div>
        </div>
    </OperatorLayout>
</template>

<style scoped>
.picker-page {
    max-width: 64rem;
    margin: 0 auto;
    padding: 16px 16px 40px;
}

.picker-header {
    margin-bottom: 16px;
}

.picker-header__eyebrow {
    margin: 0;
    color: rgb(var(--v-theme-navigation-text));
    font-size: 0.75rem;
    font-weight: 600;
    letter-spacing: 0.04em;
    text-transform: uppercase;
}

.picker-header h1 {
    margin: 6px 0 0;
    font-size: 1.75rem;
    font-weight: 700;
    line-height: 1.2;
}

.picker-header p {
    margin: 6px 0 0;
    color: rgb(var(--v-theme-navigation-text));
}

.picker-alert {
    margin-bottom: 12px;
}

.picker-filter {
    margin-bottom: 16px;
    padding: 16px;
}

.picker-filter__grid {
    display: grid;
    gap: 12px;
    grid-template-columns: 1fr;
}

.picker-filter__reset {
    align-self: end;
}

.picker-state {
    margin-top: 12px;
}

.picker-list {
    display: grid;
    gap: 16px;
}

.picker-row {
    padding: 16px;
    border-radius: 20px;
}

.picker-row__foot {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-top: 14px;
}

.picker-row__open {
    color: rgb(var(--v-theme-navigation-text));
    font-size: 0.85rem;
    font-weight: 600;
}

.picker-row__action {
    min-width: 9rem;
}

@media (min-width: 720px) {
    .picker-page {
        padding: 24px 24px 48px;
    }

    .picker-filter__grid {
        grid-template-columns: 2fr 1fr 1fr auto;
    }
}
</style>
