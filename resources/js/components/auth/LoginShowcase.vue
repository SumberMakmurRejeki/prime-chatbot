<script setup lang="ts">
import AssistantPreview from './AssistantPreview.vue';
import MaintenancePreview from './MaintenancePreview.vue';

/**
 * Showcase produk pada area kiri halaman login.
 *
 * Komposisi berlapis menempatkan dashboard maintenance sebagai lapisan
 * belakang dan PRIME Assistant sebagai lapisan utama di depan. Seluruh
 * isi berasal dari komponen lokal statis tanpa koneksi ke data
 * operasional, bukan screenshot atau gambar generatif, dan tidak
 * mengakses backend apa pun.
 */
</script>

<template>
    <div class="login-showcase">
        <div class="login-showcase__wash" aria-hidden="true" />
        <img :src="'/images/prime-logo.png'" alt="PRIME" class="login-showcase__logo">
        <p class="login-showcase__eyebrow">Preventive Intelligence Maintenance</p>
        <h1 class="login-showcase__headline">Maintenance lebih cerdas dengan AI.</h1>
        <p class="login-showcase__subheadline">
            Kelola preventive maintenance, pantau breakdown, dan pahami data mesin dengan PRIME Assistant.
        </p>

        <div class="login-showcase__composition">
            <MaintenancePreview class="login-showcase__maintenance" />
            <AssistantPreview class="login-showcase__assistant" />
        </div>
    </div>
</template>

<style scoped>
/* Showcase mengisi panel gradient secara penuh; tinggi panel dikunci
   oleh inset shell AuthLayout, sehingga showcase tidak lagi membawa
   min-height turunan yang menumpuk padding dan melewati viewport. */
.login-showcase {
    box-sizing: border-box;
    position: relative;
    display: flex;
    flex: 1;
    flex-direction: column;
    justify-content: center;
    gap: clamp(14px, 1.8vh, 24px);
    width: 100%;
    min-height: 0;
    padding: clamp(24px, 2.5vw, 40px);
    overflow: hidden;
    isolation: isolate;
}

.login-showcase__logo {
    flex: none;
    display: block;
    width: 11rem;
    height: auto;
}

.login-showcase__wash {
    position: absolute;
    inset: 0;
    z-index: -1;
    background: var(--gradient-horizon-wash);
    opacity: 0.55;
}

.login-showcase__eyebrow {
    margin: 0;
    font-size: 0.78rem;
    font-weight: 700;
    letter-spacing: 0.18em;
    text-transform: uppercase;
    color: rgb(var(--v-theme-secondary-text));
}

.login-showcase__headline {
    max-width: 12em;
    margin: 0;
    font-size: clamp(2rem, 3vw, 3rem);
    font-weight: 600;
    line-height: 1.12;
    letter-spacing: -0.02em;
}

.login-showcase__subheadline {
    max-width: 34rem;
    margin: 0;
    font-size: 1.05rem;
    line-height: 1.65;
    color: rgb(var(--v-theme-secondary-text));
}

.login-showcase__composition {
    position: relative;
    width: 100%;
    max-width: 38rem;
}

.login-showcase__maintenance {
    position: relative;
    z-index: 0;
}

/* Tinggi chart dashboard dikompresi dari sini karena komponen preview
   bersifat read-only; svg memakai preserveAspectRatio="none" sehingga
   grafik meregang proporsional mengikuti tinggi baru. */
.login-showcase :deep(.maintenance-preview__chart) {
    height: 4.75rem;
}

.login-showcase__assistant {
    position: relative;
    z-index: 1;
    width: min(92%, 30rem);
    margin: -3.75rem 0 0 auto;
}

/* Pemadatan dasar Assistant agar skenario breakdown (paling tinggi)
   tetap berada di dalam panel pada desktop tinggi seperti 1920x1080.
   Aturan :deep dipakai karena komponen preview bersifat read-only;
   media query desktop pendek di bawah menimpanya dengan nilai yang
   lebih kompak lewat urutan cascade yang sama. */
.login-showcase :deep(.assistant-preview) {
    padding: 1.15rem;
}

.login-showcase :deep(.assistant-conversation) {
    gap: 0.65rem;
}

.login-showcase :deep(.assistant-preview__header) {
    margin-bottom: 0.85rem;
}

.login-showcase :deep(.assistant-preview__footer) {
    margin-top: 1.05rem;
}

.login-showcase :deep(.assistant-preview__bars) {
    gap: 0.55rem;
}

/* Desktop pendek (termasuk 1280x800): kompakkan seluruh komposisi agar
   logo, headline, dashboard, Assistant, dan form muat tanpa scroll.
   Dimensi preview dipadatkan lewat :deep karena kedua komponen preview
   bersifat read-only. */
@media (min-width: 1024px) and (max-height: 850px) {
    .login-showcase {
        padding: 12px 24px;
        gap: 10px;
    }

    .login-showcase__logo {
        width: 8rem;
    }

    .login-showcase__headline {
        font-size: clamp(1.6rem, 2vw, 2rem);
    }

    .login-showcase__subheadline {
        font-size: 0.98rem;
        line-height: 1.5;
    }

    .login-showcase :deep(.maintenance-preview) {
        padding: 1rem;
    }

    .login-showcase :deep(.maintenance-preview__header) {
        margin-bottom: 0.75rem;
    }

    .login-showcase :deep(.maintenance-preview__stats) {
        margin-bottom: 0.9rem;
    }

    .login-showcase :deep(.maintenance-preview__chart) {
        height: 2rem;
    }

    .login-showcase :deep(.assistant-preview) {
        min-height: 15.5rem;
        padding: 0.85rem;
    }

    .login-showcase__assistant {
        margin-top: -5rem;
    }

    /* Skenario breakdown adalah skenario tertinggi; bars dipadatkan
       agar Assistant tetap berada di dalam panel pada desktop pendek. */
    .login-showcase :deep(.assistant-preview__bars) {
        gap: 0.45rem;
    }

    .login-showcase :deep(.assistant-conversation) {
        gap: 0.55rem;
    }

    .login-showcase :deep(.assistant-preview__header) {
        margin-bottom: 0.75rem;
    }

    .login-showcase :deep(.assistant-preview__footer) {
        margin-top: 0.75rem;
    }

    .login-showcase :deep(.assistant-preview__bar-track) {
        height: 0.45rem;
    }

    .login-showcase :deep(.assistant-preview__bar-row) {
        font-size: 0.8rem;
    }

    .login-showcase :deep(.assistant-question) {
        padding: 0.5rem 0.8rem;
    }

    .login-showcase :deep(.assistant-answer) {
        padding: 0.6rem 0.8rem;
    }
}

@media (max-width: 959px) {
    .login-showcase {
        min-height: auto;
        padding: 2rem 1.25rem 1.5rem;
    }

    .login-showcase__headline {
        font-size: 1.85rem;
    }

    .login-showcase__subheadline {
        margin-bottom: 1.5rem;
        font-size: 0.98rem;
    }

    .login-showcase__composition {
        padding-bottom: 2.5rem;
    }
}
</style>
