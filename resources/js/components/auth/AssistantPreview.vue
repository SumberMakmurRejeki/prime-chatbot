<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, shallowRef } from 'vue';

/**
 * PRIME Assistant dengan skenario contoh statis lokal.
 *
 * Skenario hanya visualisasi kemampuan produk tanpa koneksi ke data
 * operasional: komponen ini bukan chatbot yang dapat digunakan sebelum
 * login dan tidak memiliki akses API, database, Gemini, atau dokumen
 * operasional. Pergantian skenario otomatis berhenti saat pengguna
 * menekan pause, saat prefers-reduced-motion aktif, dan timer selalu
 * dibersihkan ketika komponen dilepas.
 */
interface BreakdownItem {
    label: string;
    count: number;
}

interface AssistantScenario {
    question: string;
    answer: string;
    kind: 'breakdown' | 'progress' | 'reference';
    breakdown?: readonly BreakdownItem[];
    reference?: string;
}

const scenarios: readonly AssistantScenario[] = [
    {
        question: 'Mesin mana yang paling sering breakdown?',
        answer: 'Analisis frekuensi breakdown berdasarkan mesin.',
        kind: 'breakdown',
        breakdown: [
            { label: 'Mesin A', count: 12 },
            { label: 'Mesin B', count: 8 },
            { label: 'Mesin C', count: 4 },
        ],
        reference: 'Report Breakdown',
    },
    {
        question: 'Bagaimana pencapaian preventive maintenance?',
        answer: 'Pantau pencapaian preventive maintenance dari ringkasan jadwal PM.',
        kind: 'progress',
    },
    {
        question: 'Bagaimana cara memeriksa mesin ini?',
        answer: 'Temukan informasi pemeriksaan mesin dari SOP.',
        kind: 'reference',
        reference: 'Dokumen SOP',
    },
];

const activeIndex = shallowRef(0);
const isPaused = shallowRef(false);
let timer: ReturnType<typeof setInterval> | null = null;

const activeScenario = computed(() => scenarios[activeIndex.value] ?? scenarios[0]);

function maxBreakdownCount(): number {
    const items = activeScenario.value.breakdown ?? [];
    return items.reduce((max, item) => Math.max(max, item.count), 0) || 1;
}

function barWidth(count: number): string {
    return `${Math.round((count / maxBreakdownCount()) * 100)}%`;
}

function stopAutoplay(): void {
    if (timer !== null) {
        clearInterval(timer);
        timer = null;
    }
}

function togglePause(): void {
    isPaused.value = !isPaused.value;

    if (isPaused.value) {
        stopAutoplay();
    } else {
        startAutoplay();
    }
}

function startAutoplay(): void {
    stopAutoplay();

    if (isPaused.value || typeof window === 'undefined') {
        return;
    }

    // Pengguna yang meminta reduced motion tidak menerima pergantian otomatis:
    // skenario pertama tetap ditampilkan tanpa animasi berulang.
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        return;
    }

    timer = setInterval(() => {
        activeIndex.value = (activeIndex.value + 1) % scenarios.length;
    }, 4500);
}

onMounted(startAutoplay);
onBeforeUnmount(stopAutoplay);
</script>

<template>
    <section class="assistant-preview" aria-label="PRIME Assistant">
        <header class="assistant-preview__header">
            <div class="assistant-preview__identity">
                <span class="assistant-preview__avatar" aria-hidden="true">
                    <VIcon icon="mdi-robot-outline" size="20" />
                </span>
                <div>
                    <h3 class="assistant-preview__title">PRIME Assistant</h3>
                    <p class="assistant-preview__description">Maintenance Intelligence</p>
                </div>
            </div>
            <button
                type="button"
                class="assistant-preview__pause"
                :aria-pressed="isPaused"
                :aria-label="isPaused ? 'Lanjutkan pergantian skenario otomatis' : 'Jeda pergantian skenario otomatis'"
                @click="togglePause"
            >
                <span aria-hidden="true">{{ isPaused ? '▶' : '❚❚' }}</span>
            </button>
        </header>

        <div :key="activeIndex" class="assistant-preview__body assistant-conversation" aria-live="off">
            <div class="assistant-question">
                {{ activeScenario.question }}
            </div>

            <div class="assistant-answer">
                <span class="assistant-preview__avatar assistant-preview__avatar--small" aria-hidden="true">
                    <VIcon icon="mdi-robot-outline" size="16" />
                </span>

                <div class="assistant-answer-content">
                    {{ activeScenario.answer }}
                </div>
            </div>

            <div v-if="activeScenario.kind === 'breakdown' && activeScenario.breakdown" class="assistant-preview__bars">
                <div v-for="item in activeScenario.breakdown" :key="item.label" class="assistant-preview__bar-row">
                    <span class="assistant-preview__bar-label">{{ item.label }}</span>
                    <span class="assistant-preview__bar-track" aria-hidden="true">
                        <span class="assistant-preview__bar-fill" :style="{ width: barWidth(item.count) }" />
                    </span>
                    <span class="assistant-preview__bar-count">{{ item.count }}×</span>
                </div>
            </div>

            <div v-else-if="activeScenario.kind === 'progress'" class="assistant-preview__progress">
                <div class="assistant-preview__progress-track" role="img" aria-label="Progress preventive maintenance 92 persen">
                    <span class="assistant-preview__progress-fill" />
                </div>
                <span class="assistant-preview__progress-value">92%</span>
            </div>

            <p v-if="activeScenario.reference" class="assistant-preview__reference">
                <span aria-hidden="true">▤</span>
                {{ activeScenario.reference }}
            </p>
        </div>

        <footer class="assistant-preview__footer">
            <span>Maintenance &amp; AI Assistant</span>
            <span class="assistant-preview__dots" aria-hidden="true">
                <span
                    v-for="(_, index) in scenarios"
                    :key="index"
                    class="assistant-preview__dot"
                    :class="{ 'assistant-preview__dot--active': index === activeIndex }"
                />
            </span>
        </footer>
    </section>
</template>

<style scoped>
.assistant-preview {
    display: flex;
    flex-direction: column;
    min-height: 19rem;
    padding: 1.25rem;
    border: 1px solid rgb(var(--v-theme-divider));
    border-radius: 1rem;
    background: rgb(var(--v-theme-surface));
    color: rgb(var(--v-theme-on-surface));
    /* Shadow tipis sesuai elevation design system (subtle-2). */
    box-shadow: 0 1px 3px 0 rgba(0, 0, 0, 0.1), 0 1px 2px -1px rgba(0, 0, 0, 0.1);
}

.assistant-preview__header {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 1rem;
    margin-bottom: 1rem;
}

/* Identitas Assistant di header: avatar ikon + nama dan konteks kemampuan. */
.assistant-preview__identity {
    display: flex;
    align-items: center;
    gap: 0.65rem;
    min-width: 0;
}

.assistant-preview__avatar {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 2.25rem;
    height: 2.25rem;
    flex: none;
    border-radius: 9999px;
    background: rgb(var(--v-theme-primary));
    color: #fff;
}

.assistant-preview__avatar--small {
    width: 1.75rem;
    height: 1.75rem;
    margin-top: 0.1rem;
}

.assistant-preview__title {
    margin: 0;
    font-size: 1.05rem;
    font-weight: 600;
}

.assistant-preview__description {
    margin: 0.15rem 0 0;
    color: rgb(var(--v-theme-secondary-text));
    font-size: 0.85rem;
}

.assistant-preview__pause {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 2.25rem;
    height: 2.25rem;
    flex: none;
    border: 1px solid rgb(var(--v-theme-divider));
    border-radius: 9999px;
    background: transparent;
    color: rgb(var(--v-theme-secondary-text));
    cursor: pointer;
    font-size: 0.72rem;
}

.assistant-preview__pause:focus-visible {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: 2px;
}

.assistant-preview__body {
    flex: 1;
    animation: assistant-preview-fade 0.45s ease both;
}

/* Percakapan: pertanyaan sebagai bubble kanan Blue Mist, jawaban di kiri
   dengan avatar Assistant pada permukaan putih. */
.assistant-conversation {
    display: flex;
    flex-direction: column;
    gap: 0.75rem;
}

.assistant-question {
    align-self: flex-end;
    max-width: 85%;
    padding: 0.6rem 0.9rem;
    border-radius: 1rem 1rem 0.25rem 1rem;
    background: #eaf0ff;
    color: rgb(var(--v-theme-on-surface));
    font-weight: 600;
    line-height: 1.4;
}

.assistant-answer {
    display: flex;
    align-items: flex-start;
    gap: 0.6rem;
    max-width: 92%;
    padding: 0.7rem 0.9rem;
    border: 1px solid rgb(var(--v-theme-divider));
    border-radius: 0.25rem 1rem 1rem 1rem;
    background: #fff;
    align-self: flex-start;
}

.assistant-answer-content {
    color: rgb(var(--v-theme-secondary-text));
    line-height: 1.55;
}

.assistant-preview__bars {
    display: flex;
    flex-direction: column;
    gap: 0.6rem;
    margin-left: 2.35rem;
}

.assistant-preview__progress {
    margin-left: 2.35rem;
}

.assistant-preview__reference {
    margin-left: 2.35rem;
}

.assistant-preview__bar-row {
    display: grid;
    grid-template-columns: 4.25rem minmax(0, 1fr) 5.25rem;
    align-items: center;
    gap: 0.65rem;
    font-size: 0.85rem;
}

.assistant-preview__bar-label {
    font-weight: 600;
}

.assistant-preview__bar-track,
.assistant-preview__progress-track {
    display: block;
    overflow: hidden;
    border-radius: 9999px;
    background: rgb(var(--v-theme-divider));
}

.assistant-preview__bar-track {
    height: 0.55rem;
}

.assistant-preview__bar-fill {
    display: block;
    height: 100%;
    border-radius: inherit;
    background: rgb(var(--v-theme-primary));
}

.assistant-preview__bar-count {
    color: rgb(var(--v-theme-secondary-text));
    text-align: right;
    white-space: nowrap;
}

.assistant-preview__progress {
    display: flex;
    align-items: center;
    gap: 0.85rem;
}

.assistant-preview__progress-track {
    flex: 1;
    height: 0.7rem;
}

.assistant-preview__progress-fill {
    display: block;
    width: 92%;
    height: 100%;
    border-radius: inherit;
    background: rgb(var(--v-theme-success));
}

.assistant-preview__progress-value {
    font-weight: 700;
}

.assistant-preview__reference {
    display: inline-flex;
    align-items: center;
    gap: 0.45rem;
    margin: 0;
    padding: 0.5rem 0.75rem;
    border-radius: 0.6rem;
    background: rgb(var(--v-theme-selected-surface));
    color: rgb(var(--v-theme-primary));
    font-size: 0.88rem;
    font-weight: 600;
}

.assistant-preview__footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    margin-top: 1.25rem;
    color: rgb(var(--v-theme-navigation-text));
    font-size: 0.8rem;
}

.assistant-preview__dots {
    display: inline-flex;
    gap: 0.35rem;
}

.assistant-preview__dot {
    width: 0.5rem;
    height: 0.5rem;
    border-radius: 9999px;
    background: rgb(var(--v-theme-divider));
}

.assistant-preview__dot--active {
    background: rgb(var(--v-theme-primary));
}

@keyframes assistant-preview-fade {
    from {
        opacity: 0;
    }

    to {
        opacity: 1;
    }
}

@media (prefers-reduced-motion: reduce) {
    .assistant-preview__body {
        animation: none;
    }
}
</style>
