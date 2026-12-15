<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, shallowRef, watch } from 'vue';
import { useDisplay } from 'vuetify';
import { Head, router, usePage } from '@inertiajs/vue3';
import AppShell from '../../../layouts/AppShell.vue';
import PageHeader from '../../../components/PageHeader.vue';
import PrimePagination from '../../../components/PrimePagination.vue';
import ActivityLogDetailDialog from '../../../components/settings/activity-logs/ActivityLogDetailDialog.vue';
import {
    actorIdentityLabel,
    buildActivityQuery,
    buildModuleFilterOptions,
    buildUserFilterOptions,
    countActiveAdvancedFilters,
    DEFAULT_ACTIVITY_FILTERS,
    formatOccurredAt,
    hasActiveActivityFilters,
    isCompleteCustomRange,
    normalizeActivityFilters,
    outcomeMeta,
    OUTCOME_OPTIONS,
    parseActivityDetail,
    PERIOD_OPTIONS,
} from '../../../components/settings/activity-logs/activityLog';
import type {
    ActivityDetail,
    ActivityFilters,
    ActivityLogsProps,
    ActivityPeriod,
    ActivitySummary,
    AuthProps,
    FlashProps,
    NotificationEndpoints,
    OldInputProps,
} from '../../../types';

// Halaman ini hanya untuk Admin. Authorization list/detail tetap ditegakkan
// backend; guard khusus manage_ai tidak dipakai karena Admin tanpa manage_ai
// tetap berhak membuka riwayat aktivitas. Flash tetap opsional di sini
// karena middleware shared tidak menyediakannya untuk route aktivitas ini.
type ActivityLogsPageProps = ActivityLogsProps & {
    auth: AuthProps;
    actorName: string | null;
    role: string | null;
    flash?: FlashProps;
    old: OldInputProps;
    manageAi?: boolean;
    notificationEndpoints?: NotificationEndpoints | null;
};

const props = defineProps<ActivityLogsPageProps>();
const page = usePage();
const { width } = useDisplay();

const basePath = computed(() => String(page.url).split('?')[0] || '/settings/activity-logs');
const useCards = computed(() => width.value < 768);

// Zona waktu bisnis berasal dari backend (prop activityTimeZone wajib),
// sehingga tampilan tidak pernah mengikuti zona browser Admin.

// Filter lanjutan mobile (Pengguna/Modul/Hasil) dibungkus satu instance DOM
// yang sama untuk semua viewport: di bawah md region disembunyikan sampai
// dibuka, sedangkan di md ke atas selalu terlihat tanpa panel terpisah.
// Satu instance menjaga fokus keyboard tidak berpindah antar salinan.
const advancedFiltersOpen = shallowRef(false);

// State filter lokal per field mengikuti pola halaman Manajemen Pengguna:
// props server adalah sumber kebenaran setelah visit, sedangkan nilai lokal
// hanya menyimpan isian yang sedang diketik Admin. Watcher di bawah
// menyelaraskan keduanya tanpa menimpa ketikan yang belum terkirim.
const initialFilters = normalizeActivityFilters(props.filters);
const periodFilter = shallowRef<ActivityPeriod>(initialFilters.period);
const dateFrom = shallowRef(initialFilters.date_from);
const dateTo = shallowRef(initialFilters.date_to);
const userFilter = shallowRef(initialFilters.user_id);
const moduleFilter = shallowRef(initialFilters.module);
const outcomeFilter = shallowRef(initialFilters.outcome);
const search = shallowRef(initialFilters.search);

const currentFilters = computed<ActivityFilters>(() => ({
    period: periodFilter.value,
    date_from: dateFrom.value,
    date_to: dateTo.value,
    user_id: userFilter.value,
    module: moduleFilter.value,
    outcome: outcomeFilter.value,
    search: search.value,
}));

// Filter yang benar-benar sudah diterapkan server. Rentang kustom yang
// belum lengkap hanya berupa draf lokal: tabel tetap menampilkan hasil
// terapan terakhir dan tidak ada visit yang membawa rentang tidak lengkap.
const appliedFilters = shallowRef<ActivityFilters>({ ...initialFilters });
const customRangeIncomplete = computed(
    () => periodFilter.value === 'custom' && !isCompleteCustomRange(currentFilters.value),
);
const customRangeError = computed<string | null>(() => {
    if (periodFilter.value !== 'custom') {
        return null;
    }
    if (dateFrom.value === '' || dateTo.value === '') {
        return 'Lengkapi kedua tanggal untuk menerapkan periode kustom.';
    }
    if (!isCompleteCustomRange(currentFilters.value)) {
        return 'Tanggal mulai tidak boleh setelah tanggal selesai.';
    }
    return null;
});

const userOptions = computed(() => buildUserFilterOptions(props.filterOptions?.users));
const moduleOptions = computed(() => buildModuleFilterOptions(props.filterOptions?.modules));

const navigating = shallowRef(false);
let searchTimer: ReturnType<typeof setTimeout> | undefined;
let pendingSearch: string | null = null;
let unsubscribeRouter: (() => void) | null = null;

// Detail dimuat satu per satu saat dialog dibuka. Sequence dan AbortController
// menjaga respons terlambat atau yang sudah ditinggalkan tidak menimpa dialog.
const detailOpen = shallowRef(false);
const detail = shallowRef<ActivityDetail | null>(null);
const detailLoading = shallowRef(false);
const detailError = shallowRef<string | null>(null);
const detailTrigger = shallowRef<HTMLElement | null>(null);
const detailTriggerId = shallowRef<number | null>(null);
let detailRequestSeq = 0;
let detailController: AbortController | null = null;

const headers = [
    { title: 'Waktu', key: 'occurred_at', sortable: false },
    { title: 'Pengguna', key: 'actor_name', sortable: false },
    { title: 'Modul', key: 'module_label', sortable: false },
    { title: 'Aktivitas', key: 'action_label', sortable: false },
    { title: 'Hasil', key: 'outcome', sortable: false },
    { title: 'Detail', key: 'detail', sortable: false, align: 'end' as const },
];

const activities = computed(() => props.activities?.data ?? []);
const isFilterActive = computed(() => hasActiveActivityFilters(appliedFilters.value));
const activeAdvancedFilterCount = computed(() => countActiveAdvancedFilters(currentFilters.value));
const emptyText = computed(() => (isFilterActive.value
    ? 'Tidak ada aktivitas yang sesuai dengan filter yang dipilih.'
    : 'Tidak ada aktivitas pada periode ini.'));

function visit(nextFilters: ActivityFilters, nextPage: number): void {
    // Ukuran halaman dan urutan tetap milik server; frontend hanya mengirim
    // filter existing dan nomor halaman tujuan.
    router.get(basePath.value, buildActivityQuery(nextFilters, nextPage), {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}

function applyCurrentFilters(): void {
    // Setiap perubahan filter selalu kembali ke halaman pertama. Rentang
    // kustom yang belum lengkap tidak pernah dikirim; perubahan lain juga
    // menunggu sampai draf periode dapat diterapkan secara utuh.
    if (customRangeIncomplete.value) {
        return;
    }

    clearTimeout(searchTimer);
    pendingSearch = null;
    appliedFilters.value = { ...currentFilters.value };
    visit(appliedFilters.value, 1);
}

function changePeriod(value: unknown): void {
    periodFilter.value = value === 'custom' ? 'custom' : 'today';
    if (periodFilter.value === 'today') {
        // Tanggal kustom yang lama tidak dikirim pada periode Hari ini.
        dateFrom.value = '';
        dateTo.value = '';
    }
    // Memilih Kustom hanya membuka draf lokal; visit terjadi setelah kedua
    // tanggal valid melalui changeDate.
    applyCurrentFilters();
}

function changeDate(field: 'date_from' | 'date_to', value: unknown): void {
    const next = value === null || value === undefined ? '' : String(value);
    if (field === 'date_from') {
        dateFrom.value = next;
    } else {
        dateTo.value = next;
    }
    applyCurrentFilters();
}

function changeUser(value: unknown): void {
    userFilter.value = value === null || value === undefined ? '' : String(value);
    applyCurrentFilters();
}

function changeModule(value: unknown): void {
    moduleFilter.value = value === null || value === undefined ? '' : String(value);
    applyCurrentFilters();
}

function changeOutcome(value: unknown): void {
    outcomeFilter.value = value === null || value === undefined ? '' : String(value);
    applyCurrentFilters();
}

function clearSearch(): void {
    clearTimeout(searchTimer);
    pendingSearch = '';
    search.value = '';
    if (customRangeIncomplete.value) {
        return;
    }
    appliedFilters.value = { ...currentFilters.value, search: '' };
    visit(appliedFilters.value, 1);
}

function toggleAdvancedFilters(): void {
    advancedFiltersOpen.value = !advancedFiltersOpen.value;
}

function resetFilters(): void {
    clearTimeout(searchTimer);
    pendingSearch = DEFAULT_ACTIVITY_FILTERS.search;
    advancedFiltersOpen.value = false;
    periodFilter.value = DEFAULT_ACTIVITY_FILTERS.period;
    dateFrom.value = DEFAULT_ACTIVITY_FILTERS.date_from;
    dateTo.value = DEFAULT_ACTIVITY_FILTERS.date_to;
    userFilter.value = DEFAULT_ACTIVITY_FILTERS.user_id;
    moduleFilter.value = DEFAULT_ACTIVITY_FILTERS.module;
    outcomeFilter.value = DEFAULT_ACTIVITY_FILTERS.outcome;
    search.value = DEFAULT_ACTIVITY_FILTERS.search;
    appliedFilters.value = { ...DEFAULT_ACTIVITY_FILTERS };
    visit({ ...DEFAULT_ACTIVITY_FILTERS }, 1);
}

watch(() => props.filters?.search, (value) => {
    if (value === pendingSearch) {
        pendingSearch = null;
        return;
    }

    clearTimeout(searchTimer);
    pendingSearch = null;
    search.value = value ?? '';
});

watch(() => props.filters, (value) => {
    const normalized = normalizeActivityFilters(value);
    appliedFilters.value = { ...normalized };
    // Draf kustom yang belum lengkap tidak ditimpa oleh echo server:
    // hanya selaraskan field lokal ketika periode yang diterapkan server
    // memang periode yang sedang ditampilkan.
    if (!customRangeIncomplete.value) {
        periodFilter.value = normalized.period;
        dateFrom.value = normalized.date_from;
        dateTo.value = normalized.date_to;
        userFilter.value = normalized.user_id;
        moduleFilter.value = normalized.module;
        outcomeFilter.value = normalized.outcome;
    }
    // Search tidak diselaraskan di sini: watcher pencarian di atas yang
    // memutuskan, agar ketikan yang debounce-nya belum berjalan tidak hilang.
});

// Debounce 300 ms: server tetap satu-satunya otoritas pencarian dan paging,
// dan request yang sama tidak dikirim dua kali untuk nilai yang belum berubah.
watch(search, (value) => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => {
        if (customRangeIncomplete.value) {
            return;
        }
        if (value !== props.filters?.search) {
            pendingSearch = value;
            appliedFilters.value = { ...currentFilters.value };
            visit(appliedFilters.value, 1);
        }
    }, 300);
});

function handleTableOptions(options: { page: number }): void {
    // Footer tabel disembunyikan dan seluruh header sortable:false, jadi
    // satu-satunya perubahan options yang sah adalah perpindahan halaman.
    // Selama draf kustom belum lengkap, handler berhenti total: tidak ada
    // perpindahan halaman dari tabel yang membonceng filter terapan lama
    // sementara kontrol lain sudah dinonaktifkan untuk keadaan yang sama.
    if (customRangeIncomplete.value) {
        return;
    }
    if (options.page !== (props.activities?.current_page ?? 1)) {
        visit(appliedFilters.value, options.page);
    }
}

function invalidateDetailRequest(): void {
    detailRequestSeq += 1;
    detailController?.abort();
    detailController = null;
}

async function restoreDetailFocus(): Promise<void> {
    await nextTick();
    const trigger = detailTrigger.value;
    if (trigger?.isConnected) {
        trigger.focus();
        return;
    }

    const triggerId = detailTriggerId.value;
    const fallback = triggerId === null
        ? null
        : document.querySelector<HTMLElement>(`[data-activity-detail-id="${triggerId}"]`);
    if (fallback) {
        fallback.focus();
    }
}

async function loadDetail(activityId: number): Promise<void> {
    invalidateDetailRequest();
    const seq = detailRequestSeq;
    const controller = new AbortController();
    detailController = controller;
    detailLoading.value = true;
    detailError.value = null;

    try {
        const response = await fetch(`${basePath.value}/${activityId}`, {
            credentials: 'same-origin',
            cache: 'no-store',
            signal: controller.signal,
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        });

        if (seq !== detailRequestSeq) {
            return;
        }

        if (!response.ok) {
            // Response error backend bersifat generik; frontend tidak
            // menampilkan isi response sebagai data detail.
            detail.value = null;
            detailError.value = 'Detail aktivitas tidak dapat dimuat. Silakan coba lagi.';
            return;
        }

        const parsed = parseActivityDetail(await response.json().catch(() => null));
        if (seq !== detailRequestSeq) {
            return;
        }

        if (parsed === null) {
            detail.value = null;
            detailError.value = 'Detail aktivitas tidak dapat dimuat. Silakan coba lagi.';
            return;
        }

        detail.value = parsed;
    } catch {
        if (seq === detailRequestSeq) {
            detail.value = null;
            detailError.value = 'Detail aktivitas tidak dapat dimuat. Silakan coba lagi.';
        }
    } finally {
        if (seq === detailRequestSeq) {
            detailLoading.value = false;
        }
    }
}

function openDetail(activity: ActivitySummary, event?: Event): void {
    detailTrigger.value = event?.currentTarget instanceof HTMLElement ? event.currentTarget : null;
    detailTriggerId.value = activity.id;
    detail.value = null;
    detailError.value = null;
    detailOpen.value = true;
    void loadDetail(activity.id);
}

function handleDetailModelUpdate(value: boolean): void {
    detailOpen.value = value;
    if (!value) {
        invalidateDetailRequest();
        detailLoading.value = false;
        void restoreDetailFocus();
    }
}

function retryDetail(): void {
    if (detailTriggerId.value !== null) {
        void loadDetail(detailTriggerId.value);
    }
}

function handlePageHide(): void {
    // Halaman ditinggalkan di tengah request: batalkan detail yang berjalan
    // agar tidak ada state yang tertinggal pada halaman lama.
    invalidateDetailRequest();
    clearTimeout(searchTimer);
}

onMounted(() => {
    window.addEventListener('pagehide', handlePageHide);
    unsubscribeRouter = router.on('start', () => {
        navigating.value = true;
    });
    const finish = router.on('finish', () => {
        navigating.value = false;
    });
    const cancel = router.on('cancel', () => {
        navigating.value = false;
    });
    const previous = unsubscribeRouter;
    unsubscribeRouter = () => {
        previous?.();
        finish();
        cancel();
    };
});

onBeforeUnmount(() => {
    clearTimeout(searchTimer);
    window.removeEventListener('pagehide', handlePageHide);
    invalidateDetailRequest();
    unsubscribeRouter?.();
});
</script>

<template>
    <AppShell :auth="props.auth" :manage-ai="props.manageAi" :notification-endpoints="props.notificationEndpoints">
        <Head title="Riwayat Aktivitas" />

        <section class="mx-auto max-w-[1440px] space-y-6 text-sm" aria-labelledby="activity-logs-title">
            <PageHeader
                id="activity-logs-title"
                title="Riwayat Aktivitas"
                description="Pantau perubahan data dan aktivitas pengguna PRIME."
                eyebrow="Settings"
            />

            <VCard>
                <div class="border-b border-prime-border p-4">
                    <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-5">
                        <div class="min-w-0 space-y-3 md:col-span-2 xl:col-span-5">
                            <VSelect
                                :model-value="periodFilter"
                                :items="PERIOD_OPTIONS"
                                label="Periode"
                                hide-details
                                :disabled="navigating"
                                @update:model-value="changePeriod"
                            />
                            <div v-if="periodFilter === 'custom'" class="grid gap-3 sm:grid-cols-2">
                                <VTextField
                                    :model-value="dateFrom"
                                    type="date"
                                    label="Dari tanggal"
                                    :error-messages="customRangeError && dateFrom === '' ? [customRangeError] : []"
                                    :disabled="navigating"
                                    @update:model-value="(value: unknown) => changeDate('date_from', value)"
                                />
                                <VTextField
                                    :model-value="dateTo"
                                    type="date"
                                    label="Sampai tanggal"
                                    :error-messages="customRangeError && dateTo === '' ? [customRangeError] : []"
                                    :disabled="navigating"
                                    @update:model-value="(value: unknown) => changeDate('date_to', value)"
                                />
                            </div>
                            <VAlert
                                v-if="customRangeError && dateFrom !== '' && dateTo !== ''"
                                type="warning"
                                variant="tonal"
                                role="alert"
                                :text="customRangeError"
                            />
                        </div>

                        <VTextField
                            v-model="search"
                            label="Pencarian"
                            placeholder="Cari aktivitas atau modul..."
                            persistent-placeholder
                            prepend-inner-icon="mdi-magnify"
                            clearable
                            hide-details
                            class="min-w-0 md:col-span-2 xl:col-span-2"
                            :disabled="navigating"
                            @click:clear="clearSearch"
                        />

                        <div class="md:hidden">
                            <VBtn
                                type="button"
                                variant="outlined"
                                class="min-h-11 w-full justify-between"
                                :aria-expanded="advancedFiltersOpen"
                                aria-controls="activity-advanced-filters"
                                @click="toggleAdvancedFilters"
                            >
                                <span>Filter lanjutan</span>
                                <span
                                    v-if="activeAdvancedFilterCount > 0"
                                    class="rounded-full bg-prime-primary px-2 py-0.5 text-xs font-semibold text-white"
                                >
                                    {{ activeAdvancedFilterCount }} aktif
                                </span>
                                <VIcon :icon="advancedFiltersOpen ? 'mdi-chevron-up' : 'mdi-chevron-down'" />
                            </VBtn>
                        </div>

                        <div
                            id="activity-advanced-filters"
                            :class="['grid min-w-0 gap-3 md:col-span-2 md:grid-cols-2 xl:col-span-3 xl:grid-cols-3', advancedFiltersOpen ? '' : 'hidden md:grid']"
                        >
                            <VSelect
                                :model-value="userFilter"
                                :items="userOptions"
                                label="Pengguna"
                                hide-details
                                :disabled="navigating"
                                @update:model-value="changeUser"
                            />
                            <VSelect
                                :model-value="moduleFilter"
                                :items="moduleOptions"
                                label="Modul"
                                hide-details
                                :disabled="navigating"
                                @update:model-value="changeModule"
                            />
                            <VSelect
                                :model-value="outcomeFilter"
                                :items="OUTCOME_OPTIONS"
                                label="Hasil"
                                hide-details
                                :disabled="navigating"
                                @update:model-value="changeOutcome"
                            />
                        </div>
                    </div>
                </div>

                <div v-if="isFilterActive" class="flex flex-wrap items-center justify-between gap-3 px-4 pt-4">
                    <p class="text-sm text-medium-emphasis">Filter aktif diterapkan pada riwayat aktivitas.</p>
                    <VBtn variant="outlined" prepend-icon="mdi-refresh" :disabled="navigating" @click="resetFilters">
                        Reset Filter
                    </VBtn>
                </div>

                <template v-if="!useCards">
                    <VDataTableServer
                        :headers="headers"
                        :items="activities"
                        :items-length="props.activities?.total ?? 0"
                        :page="props.activities?.current_page ?? 1"
                        :items-per-page="props.activities?.per_page ?? 25"
                        :loading="navigating"
                        item-value="id"
                        hide-default-footer
                        :no-data-text="emptyText"
                        @update:options="handleTableOptions"
                    >
                        <template #item.occurred_at="{ item }">
                            <span class="block max-w-32 whitespace-normal break-words md:max-w-36 md:leading-tight lg:max-w-none">{{ formatOccurredAt(item.occurred_at, props.activityTimeZone) }}</span>
                        </template>
                        <template #item.actor_name="{ item }">
                            <span class="font-semibold text-on-surface">{{ item.actor.name }}</span>
                            <span class="block text-xs text-medium-emphasis">{{ actorIdentityLabel(item.actor.identity_kind, item.actor.role_label) }}</span>
                        </template>
                        <template #item.module_label="{ item }">
                            {{ item.module.label }}
                        </template>
                        <template #item.action_label="{ item }">
                            {{ item.action.label }}
                        </template>
                        <template #item.outcome="{ item }">
                            <VChip size="small" variant="tonal" :color="outcomeMeta(item.outcome).color">
                                <VIcon start :icon="outcomeMeta(item.outcome).icon" />
                                {{ outcomeMeta(item.outcome).label }}
                            </VChip>
                        </template>
                        <template #item.detail="{ item }">
                            <VBtn
                                size="small"
                                variant="text"
                                color="primary"
                                prepend-icon="mdi-eye-outline"
                                :data-activity-detail-id="item.id"
                                :aria-label="`Lihat detail aktivitas ${item.action.label} oleh ${item.actor.name}`"
                                aria-haspopup="dialog"
                                @click="openDetail(item, $event)"
                            >
                                Detail
                            </VBtn>
                        </template>
                    </VDataTableServer>
                </template>

                <div v-else class="space-y-2 p-3">
                    <VAlert v-if="activities.length === 0" type="info" variant="tonal">
                        {{ emptyText }}
                    </VAlert>
                    <VCard v-for="activity in activities" :key="activity.id" variant="outlined" class="border border-prime-border/70">
                        <VCardText class="space-y-2 py-3">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <h2 class="break-words text-sm font-semibold text-on-surface">{{ activity.action.label }}</h2>
                                    <p class="mt-0.5 text-xs text-medium-emphasis">{{ activity.module.label }}</p>
                                    <p class="mt-0.5 text-xs text-medium-emphasis">
                                        {{ activity.actor.name }} &middot; {{ actorIdentityLabel(activity.actor.identity_kind, activity.actor.role_label) }}
                                    </p>
                                    <p class="mt-0.5 text-xs text-medium-emphasis">{{ formatOccurredAt(activity.occurred_at, props.activityTimeZone) }}</p>
                                </div>
                                <VChip size="small" variant="tonal" class="shrink-0" :color="outcomeMeta(activity.outcome).color">
                                    <VIcon start :icon="outcomeMeta(activity.outcome).icon" />
                                    {{ outcomeMeta(activity.outcome).label }}
                                </VChip>
                            </div>
                        </VCardText>
                        <VCardActions class="flex-wrap justify-end">
                            <VBtn
                                size="small"
                                variant="text"
                                color="primary"
                                prepend-icon="mdi-eye-outline"
                                :data-activity-detail-id="activity.id"
                                :aria-label="`Lihat detail aktivitas ${activity.action.label} oleh ${activity.actor.name}`"
                                aria-haspopup="dialog"
                                @click="openDetail(activity, $event)"
                            >
                                Detail
                            </VBtn>
                        </VCardActions>
                    </VCard>
                </div>

                <PrimePagination
                    :page="props.activities?.current_page ?? 1"
                    :last-page="props.activities?.last_page ?? 1"
                    :from="props.activities?.from ?? null"
                    :to="props.activities?.to ?? null"
                    :total="props.activities?.total ?? 0"
                    unit="aktivitas"
                    label="Navigasi halaman riwayat aktivitas"
                    class="border-t border-prime-border px-4 py-3"
                    :disabled="navigating || customRangeIncomplete"
                    @update:page="(nextPage: number) => visit(appliedFilters, nextPage)"
                />
            </VCard>
        </section>

        <ActivityLogDetailDialog
            v-model="detailOpen"
            :detail="detail"
            :loading="detailLoading"
            :error="detailError"
            :activity-time-zone="props.activityTimeZone"
            @update:model-value="handleDetailModelUpdate"
            @retry="retryDetail"
        />
    </AppShell>
</template>
