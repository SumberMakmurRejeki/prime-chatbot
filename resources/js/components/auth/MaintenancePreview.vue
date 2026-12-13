<script setup lang="ts">
/**
 * Ringkasan dashboard maintenance dengan data statis lokal.
 *
 * Komponen ini murni presentasional: tidak memanggil API, database,
 * Gemini, atau dokumen operasional. Angka dan grafik tidak
 * merepresentasikan kondisi mesin aktual.
 */
interface MaintenanceStat {
    label: string;
    value: string;
}

const stats: readonly MaintenanceStat[] = [
    { label: 'Total Mesin', value: '48' },
    { label: 'PM Selesai', value: '92%' },
    { label: 'Breakdown', value: '12' },
];
</script>

<template>
    <section class="maintenance-preview" aria-label="Maintenance Overview">
        <header class="maintenance-preview__header">
            <span class="maintenance-preview__title">Maintenance Overview</span>
            <span class="maintenance-preview__badge">Maintenance &amp; AI Assistant</span>
        </header>

        <div class="maintenance-preview__stats">
            <div v-for="stat in stats" :key="stat.label" class="maintenance-preview__stat">
                <span class="maintenance-preview__stat-value">{{ stat.value }}</span>
                <span class="maintenance-preview__stat-label">{{ stat.label }}</span>
            </div>
        </div>

        <svg
            class="maintenance-preview__chart"
            viewBox="0 0 320 120"
            role="img"
            aria-label="Grafik tren maintenance yang cenderung meningkat"
            preserveAspectRatio="none"
        >
            <path
                class="maintenance-preview__chart-area"
                d="M0 96 L40 84 L80 88 L120 64 L160 70 L200 46 L240 52 L280 30 L320 36 L320 120 L0 120 Z"
            />
            <polyline
                class="maintenance-preview__chart-line"
                points="0,96 40,84 80,88 120,64 160,70 200,46 240,52 280,30 320,36"
                fill="none"
            />
        </svg>
    </section>
</template>

<style scoped>
.maintenance-preview {
    padding: 1.25rem;
    border-radius: 1.5rem;
    background: rgb(var(--v-theme-charcoal-panel), 0.96);
    color: #fff;
    /* Shadow tipis sesuai elevation design system (subtle-2), bukan shadow tebal. */
    box-shadow: 0 1px 3px 0 rgba(0, 0, 0, 0.1), 0 1px 2px -1px rgba(0, 0, 0, 0.1);
}

.maintenance-preview__header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    margin-bottom: 1rem;
}

.maintenance-preview__title {
    font-weight: 600;
    letter-spacing: 0.01em;
}

.maintenance-preview__badge {
    padding: 0.2rem 0.6rem;
    border-radius: 9999px;
    background: rgba(255, 255, 255, 0.14);
    font-size: 0.72rem;
    font-weight: 600;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    white-space: nowrap;
}

.maintenance-preview__stats {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 0.75rem;
    margin-bottom: 1.25rem;
}

.maintenance-preview__stat {
    display: flex;
    flex-direction: column;
    gap: 0.15rem;
    min-width: 0;
}

.maintenance-preview__stat-value {
    font-size: 1.45rem;
    font-weight: 700;
    line-height: 1.1;
}

.maintenance-preview__stat-label {
    font-size: 0.8rem;
    color: rgba(255, 255, 255, 0.72);
}

.maintenance-preview__chart {
    display: block;
    width: 100%;
    height: 7.5rem;
}

.maintenance-preview__chart-area {
    fill: rgba(142, 192, 255, 0.22);
}

.maintenance-preview__chart-line {
    stroke: rgb(var(--v-theme-sky-edge, 142 192 255));
    stroke-width: 3;
    stroke-linecap: round;
    stroke-linejoin: round;
}
</style>
