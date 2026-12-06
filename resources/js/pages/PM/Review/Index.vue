<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, shallowRef, watch } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { useDisplay } from 'vuetify';
import AppShell from '../../../layouts/AppShell.vue';
import PageHeader from '../../../components/PageHeader.vue';
import {
    buildIndexQuery,
    createIndexLocationState,
    formatReviewDate,
    formatReviewDateTime,
    reviewStatusLabel,
    selectIndexLocation,
} from './review-contract';
import type {
    ReviewIndexLocationState,
    ReviewIndexProps,
    ReviewListRow,
} from './review-contract';

const page = usePage<ReviewIndexProps>();
const props = computed(() => page.props as ReviewIndexProps);
const { width, smAndDown } = useDisplay();
const filtersOpen = shallowRef(false);

// Tabel sepuluh kolom hanya nyaman pada lebar desktop; di bawah itu kartu
// memakai DTO yang sama agar tidak ada horizontal scroll tingkat halaman.
const useCards = computed(() => width.value < 960);

// Di layar kecil filter dilipat agar daftar tetap ringkas; di desktop
// seluruh filter selalu terlihat untuk mempercepat triage Admin.
watch(smAndDown, (mobile) => { filtersOpen.value = !mobile; }, { immediate: true });

const LEGACY_LOCATION_VALUE = '__legacy_location__';

const search = shallowRef(props.value.filters.search);
const status = shallowRef(props.value.filters.status);
const startDate = shallowRef(props.value.filters.start_date);
const endDate = shallowRef(props.value.filters.end_date);
const sort = shallowRef(props.value.filters.sort);
const direction = shallowRef<'asc' | 'desc'>(props.value.filters.direction);
const locationState = shallowRef<ReviewIndexLocationState>(createIndexLocationState(props.value.filters));
const loading = shallowRef(false);
const failedQuery = shallowRef<Record<string, string | number> | null>(null);
const lastSentSearch = shallowRef(props.value.filters.search);

let searchTimer: ReturnType<typeof setTimeout> | undefined;
let optionsReady = false;

const headers = [
    { title: 'No.', key: 'no', sortable: false, width: '56px' },
    { title: 'Tanggal PM', key: 'scheduled_date', sortable: true },
    { title: 'Kode mesin', key: 'machine_code', sortable: true },
    { title: 'Nama mesin', key: 'machine_name', sortable: true },
    { title: 'Lokasi', key: 'location_name', sortable: false },
    { title: 'Operator', key: 'operator', sortable: true },
    { title: 'Status PM', key: 'status', sortable: false },
    { title: 'Warning', key: 'warning', sortable: false, align: 'end' as const },
    { title: 'Tanggal Submit', key: 'submitted_at', sortable: true },
    { title: 'Aksi', key: 'actions', sortable: false, align: 'end' as const },
];

const sortItems = [
    { title: 'Urutan default', value: '' },
    { title: 'Tanggal PM', value: 'scheduled_date' },
    { title: 'Kode mesin', value: 'machine_code' },
    { title: 'Nama mesin', value: 'machine_name' },
    { title: 'Operator', value: 'operator' },
    { title: 'Tanggal Submit', value: 'submitted_at' },
];

const statusItems = [
    { title: 'Semua status', value: '' },
    { title: 'Menunggu Review', value: 'waiting_review' },
    { title: 'Disetujui', value: 'approved' },
];

const tableSortBy = computed(() => (
    sort.value === '' ? [] : [{ key: sort.value, order: direction.value }]
));

const selectedLocationValue = computed<string>(() => {
    const state = locationState.value;
    if (state.mode === 'all') {
        return '';
    }
    if (state.mode === 'opaque') {
        return state.location;
    }
    const legacyId = state.locationId;
    const matched = props.value.locations.find((location) => location.legacyId === legacyId);

    return matched?.id ?? LEGACY_LOCATION_VALUE;
});

const locationItems = computed(() => {
    const items = [
        { title: 'Semua lokasi', value: '' },
        ...props.value.locations.map((location) => ({
            title: location.name,
            value: location.id,
        })),
    ];
    if (selectedLocationValue.value === LEGACY_LOCATION_VALUE) {
        const state = locationState.value;
        items.push({
            title: `Lokasi filter lama (#${state.mode === 'legacy' ? state.locationId : ''})`,
            value: LEGACY_LOCATION_VALUE,
        });
    }

    return items;
});

const activeFilterCount = computed(() => (
    (search.value.trim() !== '' ? 1 : 0)
    + (status.value !== '' ? 1 : 0)
    + (startDate.value !== '' ? 1 : 0)
    + (endDate.value !== '' ? 1 : 0)
    + (locationState.value.mode !== 'all' ? 1 : 0)
));

const hasFilter = computed(() => activeFilterCount.value > 0);

const rowsEmpty = computed(() => props.value.executions.data.length === 0);

const pageOutOfRange = computed(() => (
    props.value.executions.total > 0
    && props.value.executions.currentPage > props.value.executions.lastPage
));

const emptyText = computed(() => {
    if (pageOutOfRange.value) {
        return 'Halaman ini tidak memiliki data. Kembali ke halaman pertama.';
    }

    return hasFilter.value
        ? 'Tidak ada eksekusi PM yang sesuai filter.'
        : 'Belum ada eksekusi PM untuk direview.';
});

const dateError = computed(() => (
    startDate.value !== ''
    && endDate.value !== ''
    && endDate.value < startDate.value
        ? 'Tanggal akhir tidak boleh sebelum tanggal awal.'
        : ''
));

const firstRowNumber = computed(() => (
    (props.value.executions.currentPage - 1) * props.value.executions.perPage
));

const fromRow = computed(() => (
    props.value.executions.total === 0 || pageOutOfRange.value
        ? 0
        : (props.value.executions.currentPage - 1) * props.value.executions.perPage + 1
));

const toRow = computed(() => (
    props.value.executions.total === 0 || pageOutOfRange.value
        ? 0
        : Math.min(
            props.value.executions.currentPage * props.value.executions.perPage,
            props.value.executions.total,
        )
));

function rowNumber(index: number): number {
    return firstRowNumber.value + index + 1;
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

function identityValue(row: ReviewListRow, key: 'machineCode' | 'machineName' | 'locationName'): string {
    return row.identity?.[key] ?? '—';
}

function machineName(row: ReviewListRow): string {
    return row.identity?.machineName ?? 'Data historis tidak tersedia (legacy)';
}

function visit(query: Record<string, string | number>, preserveScroll = true): void {
    const handleLoadFailure = (): false => {
        failedQuery.value = query;

        return false;
    };
    lastSentSearch.value = String(query.search ?? '');
    router.get(props.value.links.index, query, {
        preserveState: true,
        preserveScroll,
        replace: true,
        onStart: () => {
            loading.value = true;
            failedQuery.value = null;
        },
        onHttpException: handleLoadFailure,
        onNetworkError: handleLoadFailure,
        onFinish: () => { loading.value = false; },
    });
}

function currentQuery(pageNumber = 1): Record<string, string | number> {
    return buildIndexQuery({
        search: search.value,
        status: status.value,
        startDate: startDate.value,
        endDate: endDate.value,
        sort: sort.value,
        direction: direction.value,
    }, locationState.value, pageNumber);
}

function updateSearch(value: unknown): void {
    search.value = String(value ?? '');
}

function applyFilters(): void {
    if (dateError.value !== '') {
        return;
    }
    clearTimeout(searchTimer);
    visit(currentQuery());
}

function changeStatus(value: unknown): void {
    status.value = String(value ?? '');
    applyFilters();
}

function changeLocation(value: unknown): void {
    const next = String(value ?? '');
    if (next === LEGACY_LOCATION_VALUE) {
        return;
    }
    locationState.value = selectIndexLocation(next);
    applyFilters();
}

function changeDate(): void {
    applyFilters();
}

function changeSort(value: unknown): void {
    sort.value = String(value ?? '');
    if (sort.value === '') {
        direction.value = 'desc';
    }
    applyFilters();
}

function toggleDirection(): void {
    if (sort.value === '') {
        return;
    }
    direction.value = direction.value === 'asc' ? 'desc' : 'asc';
    applyFilters();
}

function changePage(value: number): void {
    if (value === props.value.executions.currentPage) {
        return;
    }
    clearTimeout(searchTimer);
    visit(currentQuery(value), false);
}

/** Header tabel mengirim sortBy; abaikan emisi awal agar tidak terjadi GET ganda. */
function onTableOptions(options: unknown): void {
    if (!optionsReady) {
        return;
    }
    const sortBy = (options as { sortBy?: { key?: unknown; order?: unknown }[] }).sortBy ?? [];
    const first = sortBy[0];
    const nextSort = typeof first?.key === 'string' ? first.key : '';
    const nextDirection: 'asc' | 'desc' = first?.order === 'asc' ? 'asc' : 'desc';
    if (nextSort === sort.value && (nextSort === '' || nextDirection === direction.value)) {
        return;
    }
    sort.value = nextSort;
    direction.value = nextSort === '' ? 'desc' : nextDirection;
    applyFilters();
}

function resetFilters(): void {
    clearTimeout(searchTimer);
    search.value = '';
    lastSentSearch.value = '';
    status.value = '';
    startDate.value = '';
    endDate.value = '';
    sort.value = '';
    direction.value = 'desc';
    locationState.value = { mode: 'all' };
    visit({});
}

watch(() => props.value.filters, (filters) => {
    status.value = filters.status;
    startDate.value = filters.start_date;
    endDate.value = filters.end_date;
    sort.value = filters.sort;
    direction.value = filters.direction;
    locationState.value = createIndexLocationState(filters);
    // Hanya sinkronkan bila respons cocok dengan pencarian terakhir yang
    // dikirim dan Admin belum mengetik draft yang lebih baru.
    if (filters.search === lastSentSearch.value && search.value === lastSentSearch.value) {
        search.value = filters.search;
    }
}, { deep: true });

watch(search, (value) => {
    clearTimeout(searchTimer);
    if (value === lastSentSearch.value) {
        return;
    }
    searchTimer = setTimeout(() => {
        if (value !== lastSentSearch.value) {
            applyFilters();
        }
    }, 300);
});

onMounted(() => {
    requestAnimationFrame(() => { optionsReady = true; });
});

onBeforeUnmount(() => {
    clearTimeout(searchTimer);
});
</script>

<template>
    <AppShell :auth="props.auth" :manage-ai="props.manageAi" :notification-endpoints="props.notificationEndpoints">
        <Head title="PM Review" />
        <section class="mx-auto min-w-0 max-w-[1440px] space-y-6 text-sm" aria-labelledby="pm-review-title">
            <PageHeader id="pm-review-title" title="PM Review" eyebrow="PM Management / Review Hasil" description="Tinjau hasil PM Operator, koreksi bila perlu, lalu setujui." />

            <VAlert v-if="props.flash.success" type="success" variant="tonal" role="status" :text="props.flash.success" />
            <VAlert v-if="props.flash.error" type="error" variant="tonal" role="alert" :text="props.flash.error" />
            <VAlert v-if="failedQuery !== null" type="error" variant="tonal" role="alert">
                Daftar PM tidak dapat dimuat. Data terakhir masih ditampilkan.
                <VBtn class="ml-2" variant="text" @click="visit(failedQuery)">Coba lagi</VBtn>
            </VAlert>

            <section aria-labelledby="pm-review-filter-title" class="space-y-3">
                <h2 id="pm-review-filter-title" class="sr-only">Filter PM Review</h2>
                <div class="flex items-center justify-between gap-2 md:hidden">
                    <span class="text-xs text-prime-muted">
                        {{ activeFilterCount > 0 ? `${activeFilterCount} filter aktif` : 'Belum ada filter aktif' }}
                    </span>
                    <VBtn
                        variant="tonal"
                        size="small"
                        prepend-icon="mdi-filter-variant"
                        :aria-expanded="filtersOpen"
                        aria-controls="pm-review-filter-fields"
                        @click="filtersOpen = !filtersOpen"
                    >
                        {{ filtersOpen ? 'Tutup filter' : 'Filter' }}
                    </VBtn>
                </div>
                <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-5">
                    <VTextField
                        id="pm-review-search"
                        :model-value="search"
                        @update:model-value="updateSearch"
                        type="search"
                        autocomplete="off"
                        label="Cari mesin atau operator"
                        placeholder="Kata kunci"
                        persistent-placeholder
                        clearable
                        hide-details="auto"
                        @keydown.enter="applyFilters"
                    />
                    <div id="pm-review-filter-fields" v-show="!smAndDown || filtersOpen" class="contents">
                        <VSelect
                            id="pm-review-status"
                            :model-value="status"
                            :items="statusItems"
                            label="Status PM"
                            hide-details="auto"
                            @update:model-value="changeStatus"
                        />
                        <VSelect
                            id="pm-review-location"
                            :model-value="selectedLocationValue"
                            :items="locationItems"
                            label="Lokasi"
                            hide-details="auto"
                            @update:model-value="changeLocation"
                        />
                        <VTextField
                            id="pm-review-start-date"
                            v-model="startDate"
                            type="date"
                            label="Tanggal PM dari"
                            hide-details="auto"
                            @update:model-value="changeDate"
                        />
                        <VTextField
                            id="pm-review-end-date"
                            v-model="endDate"
                            type="date"
                            label="Tanggal PM sampai"
                            :error-messages="dateError"
                            hide-details="auto"
                            @update:model-value="changeDate"
                        />
                    </div>
                </div>
                <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                    <p class="text-xs text-prime-muted">
                        Pencarian dan filter berlaku untuk seluruh data, bukan hanya halaman ini.
                    </p>
                    <VBtn variant="text" size="small" prepend-icon="mdi-filter-off-outline" :disabled="!hasFilter && sort === ''" @click="resetFilters">
                        Reset filter
                    </VBtn>
                </div>
            </section>

            <VAlert v-if="pageOutOfRange" type="warning" variant="tonal" role="status">
                Halaman {{ props.executions.currentPage }} tidak tersedia.
                <div class="mt-2">
                    <VBtn size="small" variant="text" @click="changePage(1)">Ke halaman pertama</VBtn>
                </div>
            </VAlert>

            <template v-if="useCards">
                <div class="grid gap-3 sm:grid-cols-2">
                    <VSelect
                        :model-value="sort"
                        :items="sortItems"
                        label="Urutkan"
                        hide-details="auto"
                        @update:model-value="changeSort"
                    />
                    <VBtn
                        variant="outlined"
                        :prepend-icon="direction === 'asc' ? 'mdi-arrow-up' : 'mdi-arrow-down'"
                        :disabled="sort === ''"
                        :aria-label="direction === 'asc' ? 'Urutan menaik, ubah ke menurun' : 'Urutan menurun, ubah ke menaik'"
                        @click="toggleDirection"
                    >
                        {{ direction === 'asc' ? 'Menaik' : 'Menurun' }}
                    </VBtn>
                </div>

                <p v-if="rowsEmpty" class="rounded-card border border-prime-border bg-prime-surface px-6 py-12 text-center text-prime-muted" role="status">
                    {{ emptyText }}
                </p>
                <div v-else class="space-y-3" :aria-busy="loading">
                    <VCard v-for="(row, index) in props.executions.data" :key="row.id" color="surface" variant="flat" border class="rounded-card">
                        <VCardText class="space-y-3">
                            <div class="flex flex-wrap items-start justify-between gap-2">
                                <span class="text-xs text-prime-muted">#{{ rowNumber(index) }} · {{ formatReviewDate(row.scheduledDate) }}</span>
                                <VChip size="small" variant="tonal" :color="statusColor(row.status)">
                                    {{ reviewStatusLabel(row.status) }}
                                </VChip>
                            </div>
                            <div class="min-w-0">
                                <h2 class="break-words text-base font-semibold text-prime-ink">{{ machineName(row) }}</h2>
                                <p class="break-words font-mono text-sm text-prime-muted">{{ identityValue(row, 'machineCode') }}</p>
                            </div>
                            <dl class="grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
                                <div class="min-w-0">
                                    <dt class="text-xs text-prime-muted">Lokasi</dt>
                                    <dd class="break-words">{{ identityValue(row, 'locationName') }}</dd>
                                </div>
                                <div class="min-w-0">
                                    <dt class="text-xs text-prime-muted">Operator</dt>
                                    <dd class="break-words">{{ row.operatorName ?? '—' }}</dd>
                                </div>
                                <div class="min-w-0">
                                    <dt class="text-xs text-prime-muted">Tanggal Submit</dt>
                                    <dd class="break-words">{{ formatReviewDateTime(row.submittedAt) }}</dd>
                                </div>
                                <div class="min-w-0">
                                    <dt class="text-xs text-prime-muted">Warning</dt>
                                    <dd class="break-words">
                                        <span v-if="row.warningCount > 0" class="inline-flex items-center gap-1 text-prime-warning">
                                            <VIcon icon="mdi-alert-outline" size="16" aria-hidden="true" />
                                            {{ row.warningCount }} Warning
                                        </span>
                                        <span v-else>—</span>
                                    </dd>
                                </div>
                            </dl>
                        </VCardText>
                        <VCardActions>
                            <Link :href="row.showUrl" :aria-label="`Lihat detail ${machineName(row)}`" class="inline-flex min-h-11 items-center rounded-lg px-3 text-sm font-medium text-prime-primary hover:underline">
                                Lihat detail
                            </Link>
                        </VCardActions>
                    </VCard>
                </div>
            </template>

            <template v-else>
                <div
                    class="min-w-0 overflow-x-auto rounded-card border border-prime-border bg-prime-surface"
                    role="region"
                    aria-label="Tabel daftar PM Review"
                    tabindex="0"
                    :aria-busy="loading"
                >
                    <VDataTableServer
                        :headers="headers"
                        :items="props.executions.data"
                        :items-length="props.executions.total"
                        :items-per-page="props.executions.perPage"
                        :page="props.executions.currentPage"
                        :sort-by="tableSortBy"
                        item-value="id"
                        hide-default-footer
                        :no-data-text="emptyText"
                        :loading="loading"
                        density="compact"
                        class="min-w-[48rem]"
                        @update:options="onTableOptions"
                    >
                        <template #item.no="{ index }">
                            <span class="text-prime-muted">{{ rowNumber(index) }}</span>
                        </template>
                        <template #item.scheduled_date="{ item }">
                            {{ formatReviewDate(item.scheduledDate) }}
                        </template>
                        <template #item.machine_code="{ item }">
                            <span class="font-mono">{{ identityValue(item, 'machineCode') }}</span>
                        </template>
                        <template #item.machine_name="{ item }">
                            <span class="block max-w-[12rem] truncate" :title="machineName(item)">{{ machineName(item) }}</span>
                        </template>
                        <template #item.location_name="{ item }">
                            <span class="block max-w-[10rem] truncate" :title="identityValue(item, 'locationName')">{{ identityValue(item, 'locationName') }}</span>
                        </template>
                        <template #item.operator="{ item }">
                            <span class="block max-w-[10rem] truncate" :title="item.operatorName ?? '—'">{{ item.operatorName ?? '—' }}</span>
                        </template>
                        <template #item.status="{ item }">
                            <VChip size="small" variant="tonal" :color="statusColor(item.status)">
                                {{ reviewStatusLabel(item.status) }}
                            </VChip>
                        </template>
                        <template #item.warning="{ item }">
                            <span v-if="item.warningCount > 0" class="inline-flex items-center justify-end gap-1 text-prime-warning">
                                <VIcon icon="mdi-alert-outline" size="16" aria-hidden="true" />
                                {{ item.warningCount }}
                            </span>
                            <span v-else>—</span>
                        </template>
                        <template #item.submitted_at="{ item }">
                            {{ formatReviewDateTime(item.submittedAt) }}
                        </template>
                        <template #item.actions="{ item }">
                            <Link :href="item.showUrl" :aria-label="`Lihat detail ${machineName(item)}`" class="inline-flex min-h-11 items-center rounded-lg px-3 text-sm font-medium text-prime-primary hover:underline">
                                Lihat
                            </Link>
                        </template>
                    </VDataTableServer>
                </div>
            </template>

            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <span class="text-sm text-prime-muted" role="status" aria-live="polite">
                    Menampilkan {{ fromRow }}–{{ toRow }} dari {{ props.executions.total }} eksekusi
                </span>
                <VPagination
                    v-if="props.executions.lastPage > 1"
                    :model-value="props.executions.currentPage"
                    :length="props.executions.lastPage"
                    :total-visible="5"
                    aria-label="Navigasi halaman PM Review"
                    @update:model-value="changePage"
                />
            </div>
        </section>
    </AppShell>
</template>
