<script setup lang="ts">
import { computed } from 'vue';
import { Head, usePage } from '@inertiajs/vue3';
import OperatorLayout from '../../layouts/OperatorLayout.vue';
import type { AuthProps } from '../../types';

/**
 * Props Profil Mesin Operator; dideklarasikan lokal agar types.ts bersama
 * tetap bebas dari perubahan Jalur A. Keputusan PM sepenuhnya dari server.
 */
const props = defineProps<{
    machine: { code: string; name: string; location: string; isActive: boolean };
    currentPm: { type?: string; scheduledDate: string | null; status: string } | null;
    lastPm: { submittedDate: string | null; status: string; statusLabel: string } | null;
    nextPm: { scheduledDate: string | null; status: string } | null;
    pmAction: { type: 'continue' | 'start' | 'unavailable'; url: string | null; reason: string | null };
    backUrl: string;
    breakdown: {
        openCount: number;
        inputUrl: string;
        enabled: boolean;
        items: { id: number; code: string; partName: string; problem: string; time: string | null; pic: string; closeUrl: string }[];
    };
    flash: { success: string | null; error: string | null; info: string | null };
}>();

const page = usePage();
const auth = computed<AuthProps>(() => (page.props as { auth?: AuthProps }).auth ?? { name: null, role: null });

const statusLabel = (status: string): string => ({
    scheduled: 'Terjadwal',
    overdue: 'Terlambat',
    in_progress: 'Sedang dikerjakan',
    waiting_review: 'Menunggu Review',
    approved: 'Disetujui',
    missed: 'Terlewat',
}[status] ?? status.replace(/_/g, ' '));

const statusColor = (status: string): 'primary' | 'warning' | 'success' | 'error' => ({
    scheduled: 'primary' as const,
    in_progress: 'primary' as const,
    waiting_review: 'primary' as const,
    approved: 'success' as const,
    overdue: 'warning' as const,
    missed: 'error' as const,
}[status] ?? 'primary');

// Tanggal dari server sudah ISO; format lokal agar Operator membaca hari dan bulan.
const formatDate = (value: string | null): string => {
    if (value === null || value === '') {
        return '—';
    }
    const parsed = new Date(`${value}T00:00:00`);
    return Number.isNaN(parsed.getTime())
        ? value
        : parsed.toLocaleDateString('id-ID', { day: '2-digit', month: 'short', year: 'numeric' });
};

const pmTitle = computed(() => ({
    continue: 'Lanjutkan PM',
    start: 'Mulai PM',
    unavailable: 'PM belum tersedia',
}[props.pmAction.type]));

const pmDescription = computed(() => {
    if (props.pmAction.type === 'continue') {
        return 'Pemeriksaan PM untuk mesin ini sedang berjalan. Lanjutkan dari titik terakhir.';
    }
    if (props.pmAction.type === 'start') {
        return 'Jadwal PM siap dikerjakan. Buka Executor untuk memulai pemeriksaan.';
    }
    return props.pmAction.reason ?? 'Pekerjaan PM belum tersedia untuk mesin ini.';
});

const currentPmNote = computed(() => {
    const current = props.currentPm;
    if (current === null) {
        return null;
    }
    if (current.type === 'continue') {
        return `Pemeriksaan ${formatDate(current.scheduledDate)} sedang berjalan.`;
    }
    return `Jadwal ${formatDate(current.scheduledDate)} siap dikerjakan.`;
});
</script>

<template>
    <Head :title="`Mesin ${machine.code}`" />
    <OperatorLayout :auth="auth" :context="machine.code">
        <div class="machine-page">
            <header class="machine-header">
                <VBtn :href="backUrl" icon="mdi-arrow-left" variant="text" aria-label="Kembali" />
                <div class="machine-header__copy">
                    <p class="machine-eyebrow">{{ machine.location }}</p>
                    <h1>{{ machine.name }}</h1>
                    <p class="machine-code">Kode {{ machine.code }}</p>
                </div>
                <VChip :color="machine.isActive ? 'success' : 'warning'" variant="tonal" size="small">
                    {{ machine.isActive ? 'Aktif' : 'Nonaktif' }}
                </VChip>
            </header>

            <VAlert v-if="props.flash.success" type="success" variant="tonal" role="status" class="machine-alert">{{ props.flash.success }}</VAlert>
            <VAlert v-else-if="props.flash.error" type="error" variant="tonal" role="alert" class="machine-alert">{{ props.flash.error }}</VAlert>
            <VAlert v-else-if="props.flash.info" type="info" variant="tonal" role="status" class="machine-alert">{{ props.flash.info }}</VAlert>

            <!-- Pekerjaan PM adalah prioritas pertama halaman ini. -->
            <VCard variant="flat" class="pm-card">
                <div class="pm-card__head">
                    <div>
                        <p class="machine-eyebrow">Pekerjaan PM</p>
                        <h2>{{ pmTitle }}</h2>
                    </div>
                    <VChip v-if="props.currentPm" :color="statusColor(props.currentPm.status)" variant="tonal" size="small">
                        {{ statusLabel(props.currentPm.status) }}
                    </VChip>
                </div>
                <p class="pm-card__description">{{ pmDescription }}</p>
                <p v-if="currentPmNote" class="pm-card__note">{{ currentPmNote }}</p>

                <VBtn
                    v-if="props.pmAction.type !== 'unavailable' && props.pmAction.url"
                    :href="props.pmAction.url"
                    color="primary"
                    size="large"
                    block
                    class="pm-card__action"
                >
                    {{ props.pmAction.type === 'continue' ? 'Lanjutkan PM' : 'Mulai PM' }}
                    <VIcon end icon="mdi-arrow-right" aria-hidden="true" />
                </VBtn>
                <p v-else class="pm-card__unavailable" role="note">{{ props.pmAction.reason }}</p>
            </VCard>

            <div class="summary-grid">
                <VCard variant="flat" class="summary-card">
                    <p class="machine-eyebrow">Terakhir Melakukan PM</p>
                    <p class="summary-card__value">{{ formatDate(props.lastPm?.submittedDate ?? null) }}</p>
                    <VChip v-if="props.lastPm" :color="statusColor(props.lastPm.status)" variant="tonal" size="small">
                        {{ props.lastPm.statusLabel }}
                    </VChip>
                    <VChip v-else variant="tonal" size="small">Belum ada data</VChip>
                </VCard>

                <VCard variant="flat" class="summary-card">
                    <p class="machine-eyebrow">Jadwal PM Selanjutnya</p>
                    <p class="summary-card__value">{{ formatDate(props.nextPm?.scheduledDate ?? null) }}</p>
                    <VChip v-if="props.nextPm" :color="statusColor(props.nextPm.status)" variant="tonal" size="small">
                        {{ statusLabel(props.nextPm.status) }}
                    </VChip>
                    <VChip v-else variant="tonal" size="small">Tidak ada jadwal</VChip>
                </VCard>
            </div>

            <section class="breakdown-section" aria-labelledby="breakdown-heading">
                <div class="breakdown-section__head">
                    <h2 id="breakdown-heading">Breakdown</h2>
                    <span class="machine-eyebrow">{{ props.breakdown.openCount }} laporan terbuka</span>
                </div>

                <div v-if="props.breakdown.items.length === 0" class="breakdown-empty">
                    Tidak ada laporan breakdown.
                </div>
                <div v-else class="breakdown-list">
                    <VCard v-for="item in props.breakdown.items" :key="item.id" variant="flat" class="breakdown-card">
                        <div class="breakdown-card__head">
                            <div>
                                <p class="breakdown-card__part">{{ item.partName }}</p>
                                <p class="breakdown-card__meta">{{ item.code }} · {{ item.time ?? '—' }} · PIC {{ item.pic }}</p>
                            </div>
                            <!-- Target Close Breakdown masih Blade; navigasi dokumen biasa. -->
                            <VBtn
                                v-if="props.breakdown.enabled"
                                :href="item.closeUrl"
                                variant="tonal"
                                size="small"
                            >Close Breakdown</VBtn>
                        </div>
                        <p class="breakdown-card__problem">{{ item.problem }}</p>
                    </VCard>
                </div>

                <!-- Input Breakdown belum dimigrasikan; jangan memaksa Inertia ke endpoint Blade. -->
                <VBtn
                    v-if="props.breakdown.enabled"
                    :href="props.breakdown.inputUrl"
                    variant="outlined"
                    block
                    size="large"
                    prepend-icon="mdi-wrench-outline"
                >Input Breakdown</VBtn>
                <p v-else class="breakdown-disabled">Mesin nonaktif. Breakdown baru tidak dapat dibuat.</p>
            </section>
        </div>
    </OperatorLayout>
</template>

<style scoped>
.machine-page {
    max-width: 42rem;
    margin: 0 auto;
    padding: 16px 16px 40px;
}

.machine-header {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    padding-bottom: 16px;
}

.machine-header__copy {
    min-width: 0;
    flex: 1 1 auto;
}

.machine-header__copy h1 {
    margin: 2px 0 0;
    font-size: 1.35rem;
    line-height: 1.25;
    font-weight: 650;
    overflow-wrap: anywhere;
}

.machine-code {
    margin: 4px 0 0;
    color: rgb(var(--v-theme-navigation-text));
    font-size: 0.85rem;
}

.machine-eyebrow {
    margin: 0;
    color: rgb(var(--v-theme-navigation-text));
    font-size: 0.75rem;
    font-weight: 600;
    letter-spacing: 0.035em;
    text-transform: uppercase;
}

.machine-alert {
    margin-bottom: 12px;
}

.pm-card {
    padding: 16px;
    border-radius: 16px;
}

.pm-card__head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 8px;
}

.pm-card__head h2 {
    margin: 2px 0 0;
    font-size: 1.2rem;
    font-weight: 650;
}

.pm-card__description {
    margin: 10px 0 0;
    color: rgb(var(--v-theme-navigation-text));
    font-size: 0.925rem;
    line-height: 1.5;
}

.pm-card__note {
    margin: 6px 0 0;
    color: rgb(var(--v-theme-secondary-text));
    font-size: 0.85rem;
}

.pm-card__action {
    margin-top: 14px;
}

.pm-card__unavailable {
    margin: 14px 0 0;
    padding: 10px 12px;
    border-radius: 8px;
    background: rgb(var(--v-theme-background));
    color: rgb(var(--v-theme-navigation-text));
    font-size: 0.875rem;
}

.summary-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr));
    gap: 12px;
    margin-top: 12px;
}

.summary-card {
    display: flex;
    min-height: 7.5rem;
    flex-direction: column;
    gap: 6px;
    padding: 14px;
    border-radius: 14px;
}

.summary-card__value {
    margin: 4px 0 0;
    font-size: 1.05rem;
    font-weight: 650;
    font-variant-numeric: tabular-nums;
}

.summary-card :deep(.v-chip) {
    align-self: flex-start;
}

.breakdown-section {
    margin-top: 20px;
}

.breakdown-section__head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 8px;
    margin-bottom: 10px;
}

.breakdown-section__head h2 {
    margin: 0;
    font-size: 1.15rem;
    font-weight: 650;
}

.breakdown-empty {
    padding: 18px;
    border: 1px dashed rgb(var(--v-theme-divider));
    border-radius: 12px;
    color: rgb(var(--v-theme-navigation-text));
    font-size: 0.9rem;
    text-align: center;
}

.breakdown-list {
    display: grid;
    gap: 10px;
    margin-bottom: 12px;
}

.breakdown-card {
    padding: 14px;
    border-radius: 14px;
}

.breakdown-card__head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 10px;
}

.breakdown-card__part {
    margin: 0;
    font-size: 1rem;
    font-weight: 650;
}

.breakdown-card__meta {
    margin: 2px 0 0;
    color: rgb(var(--v-theme-navigation-text));
    font-size: 0.8rem;
}

.breakdown-card__problem {
    margin: 10px 0 0;
    font-size: 0.925rem;
    line-height: 1.55;
}

.breakdown-disabled {
    margin: 0;
    color: rgb(var(--v-theme-navigation-text));
    font-size: 0.875rem;
    text-align: center;
}

@media (min-width: 720px) {
    .machine-page {
        padding: 24px 24px 48px;
    }

    .pm-card {
        padding: 20px;
    }
}
</style>
