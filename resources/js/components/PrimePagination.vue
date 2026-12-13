<script setup lang="ts">
import { computed } from 'vue';
import { useDisplay } from 'vuetify';
import { paginationRangeText, visiblePageCount } from './pagination-format';

/**
 * Pagination bersama untuk tabel dan card grid.
 * Komponen ini presentasional: server tetap pemilik data, urutan, dan halaman aktif,
 * sementara warna halaman aktif ditegaskan di komponen ini.
 */
const props = withDefaults(defineProps<{
    page: number;
    lastPage: number;
    total: number;
    from?: number | null;
    to?: number | null;
    unit?: string;
    label?: string;
    disabled?: boolean;
}>(), {
    from: null,
    to: null,
    unit: 'data',
    label: 'Navigasi halaman',
    disabled: false,
});

const emit = defineEmits<{ 'update:page': [page: number] }>();

const { width } = useDisplay();
const visiblePages = computed(() => visiblePageCount(width.value));
const rangeText = computed(() => paginationRangeText(props.from, props.to, props.total, props.unit));
const showNavigation = computed(() => props.total > 0 && props.lastPage > 1);

/** Hanya perubahan halaman yang berbeda yang diteruskan ke pemilik state. */
function changePage(next: number): void {
    if (props.disabled || next === props.page) {
        return;
    }

    emit('update:page', next);
}
</script>
<template>
    <div class="prime-pagination flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <p class="text-sm text-prime-muted" role="status" aria-live="polite">{{ rangeText }}</p>
        <VPagination
            v-if="showNavigation"
            variant="text"
            :model-value="page"
            :length="lastPage"
            :total-visible="visiblePages"
            :disabled="disabled"
            :aria-label="label"
            @update:model-value="changePage"
        />
    </div>
</template>

<style scoped>
/*
 * Varian text membuat tombol pagination berlatar transparan. Keadaan halaman aktif
 * ditegaskan di sini karena overlay bawaan VPagination memakai currentColor pada
 * opacity var(--v-border-opacity) sehingga latar primary tertutup. Aturan ini
 * terbatas pada pagination bersama dan tidak mengubah CSS global aplikasi.
 */
.prime-pagination :deep(.v-pagination__item--is-active .v-btn) {
    background-color: rgb(var(--v-theme-primary));
    color: rgb(var(--v-theme-on-primary));
    font-weight: 500;
    box-shadow: none;
}

.prime-pagination :deep(.v-pagination__item--is-active .v-btn__overlay) {
    opacity: 0;
}

.prime-pagination :deep(.v-btn:focus-visible) {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: 2px;
}
</style>
