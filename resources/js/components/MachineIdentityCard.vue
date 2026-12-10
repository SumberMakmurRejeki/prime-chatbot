<script setup lang="ts">
import { useId } from 'vue';

/**
 * Presentational machine identity card shared by the operator pages.
 *
 * The card never fetches data or performs a navigation action. Callers keep
 * responsibility for authorization, business state and the button or link
 * target, so the same component can be used on Machine Profile and Input
 * Breakdown without coupling either page to the other.
 */
defineProps<{
    name: string;
    code: string;
    location: string;
    isActive: boolean;
}>();

// useId menjaga id elemen kode tetap unik saat kartu dirender lebih dari satu kali.
const codeId = useId();
</script>

<template>
    <section class="machine-identity" :aria-labelledby="codeId">
        <div class="machine-identity__head">
            <p class="machine-identity__eyebrow">Kode Mesin</p>
            <p :id="codeId" class="machine-identity__code">{{ code }}</p>
        </div>

        <div class="machine-identity__body">
            <p class="machine-identity__eyebrow">Nama Mesin</p>
            <p class="machine-identity__name">{{ name }}</p>
        </div>

        <div class="machine-identity__grid">
            <div class="machine-identity__cell">
                <p class="machine-identity__eyebrow">Status Mesin</p>
                <p class="machine-identity__status">
                    <span
                        class="machine-identity__dot"
                        :class="isActive ? 'machine-identity__dot--active' : 'machine-identity__dot--inactive'"
                        aria-hidden="true"
                    ></span>
                    <span>{{ isActive ? 'Aktif' : 'Nonaktif' }}</span>
                </p>
            </div>

            <div class="machine-identity__cell">
                <p class="machine-identity__eyebrow">Lokasi</p>
                <p class="machine-identity__location">{{ location }}</p>
            </div>
        </div>
    </section>
</template>

<style scoped>
.machine-identity {
    display: flex;
    flex-direction: column;
    gap: 18px;
    padding: 20px;
    border-radius: 20px;
    color: rgb(var(--v-theme-on-surface));
    background: rgb(var(--v-theme-surface));
    border: 1px solid rgb(var(--v-theme-divider));
}

.machine-identity__head {
    min-width: 0;
}

.machine-identity__code {
    margin: 6px 0 0;
    font-size: 1.4rem;
    font-weight: 700;
    letter-spacing: -0.01em;
    overflow-wrap: anywhere;
    color: rgb(var(--v-theme-primary));
}

.machine-identity__body {
    min-width: 0;
}

.machine-identity__name {
    margin: 6px 0 0;
    font-size: 1.25rem;
    line-height: 1.3;
    font-weight: 650;
    overflow-wrap: anywhere;
}

.machine-identity__grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
}

.machine-identity__cell {
    min-width: 0;
    padding: 12px;
    border-radius: 14px;
    background: rgb(var(--v-theme-background));
}

.machine-identity__location {
    margin: 6px 0 0;
    font-weight: 650;
    overflow-wrap: anywhere;
}

.machine-identity__status {
    display: flex;
    align-items: center;
    gap: 8px;
    margin: 6px 0 0;
    font-weight: 650;
}

.machine-identity__dot {
    flex: 0 0 auto;
    width: 12px;
    height: 12px;
    border-radius: 999px;
}

.machine-identity__dot--active {
    background: rgb(var(--v-theme-success));
}

.machine-identity__dot--inactive {
    background: rgb(var(--v-theme-warning));
}

@media (max-width: 480px) {
    .machine-identity__grid {
        grid-template-columns: 1fr;
    }
}
</style>
