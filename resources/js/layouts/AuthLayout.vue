<script setup lang="ts">
import { computed, useSlots } from 'vue';

/**
 * Layout autentikasi minimal tanpa sidebar atau menu bisnis.
 *
 * Halaman ganti password wajib dapat dibuka oleh akun temporary yang belum
 * memiliki akses bisnis, sehingga shell aplikasi normal tidak boleh dipakai.
 * Layout ini menyediakan landmark `main` dan brand PRIME. Apabila slot
 * `showcase` diisi (halaman login), area utama berubah menjadi split layout:
 * showcase di kiri dan form di kanan pada desktop, satu kolom dengan form
 * sebagai prioritas pada layar kecil. Pada mode split, logo PRIME
 * dirender di dalam konten showcase agar menyatu dengan panel gradient;
 * tanpa slot showcase, perilaku lama (konten terpusat satu panel)
 * dipertahankan persis untuk ChangePassword.
 */
const slots = useSlots();
const hasShowcase = computed(() => typeof slots.showcase === 'function');
</script>

<template>
    <div class="auth-shell" :class="{ 'auth-shell--split': hasShowcase }">
        <header v-if="!hasShowcase" class="auth-header">
            <img :src="'/images/prime-logo.png'" alt="PRIME" class="auth-logo">
        </header>

        <main id="auth-main" class="auth-main" :class="{ 'auth-main--split': hasShowcase }">
            <template v-if="hasShowcase">
                <section class="auth-showcase" aria-label="Tentang PRIME">
                    <slot name="showcase" />
                </section>
                <section class="auth-panel">
                    <slot />
                </section>
            </template>
            <slot v-else />
        </main>
    </div>
</template>

<style scoped>
.auth-shell {
    min-height: 100vh;
    min-height: 100dvh;
    background: var(--color-prime-warm-white, #faf9f7);
    color: var(--color-prime-ink, #16181d);
}

.auth-header {
    display: flex;
    align-items: center;
    min-height: 4rem;
    padding: 0 1.25rem;
    border-bottom: 1px solid var(--color-prime-border, #e5e0d8);
}

.auth-logo {
    display: block;
    width: 7.5rem;
    height: auto;
}

.auth-main {
    display: flex;
    justify-content: center;
    padding: 2.5rem 1rem 3rem;
}

/* Split hanya aktif pada login: satu container inset mengatur tinggi
   viewport dan pembagian kolom agar margin luar 24px terpusat di shell,
   bukan bertumpuk dari padding turunan. Showcase memakai radius panel
   24px dari design system dan overflow hidden hanya untuk membentuk
   batas visual gradient. */
.auth-shell--split {
    background: rgb(var(--v-theme-surface, 255 255 255));
}

.auth-main--split {
    box-sizing: border-box;
    min-height: 100vh;
    min-height: 100dvh;
    display: grid;
    grid-template-columns: 1fr;
    gap: 24px;
    padding: 24px;
}

.auth-showcase {
    display: none;
}

.auth-panel {
    box-sizing: border-box;
    min-width: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 0;
    padding: 2.5rem 1.25rem;
    background: rgb(var(--v-theme-surface, 255 255 255));
}

@media (min-width: 1024px) {
    .auth-main--split {
        grid-template-columns: minmax(0, 55fr) minmax(0, 45fr);
    }

    /* Panel gradient menjadi satu kartu membulat di dalam inset shell.
       min-height: 0 meniadakan tumpukan 100vh turunan yang sebelumnya
       membuat tinggi panel melebihi viewport. */
    .auth-showcase {
        box-sizing: border-box;
        display: flex;
        flex-direction: column;
        min-width: 0;
        min-height: 0;
        border-radius: 24px;
        overflow: hidden;
    }

    .auth-panel {
        min-height: 0;
        padding: 3rem clamp(1.5rem, 4vw, 4rem);
    }
}

/* Desktop pendek (termasuk 1280x800): margin luar dikompresi ke 16px
   agar seluruh komposisi tetap muat satu layar. */
@media (min-width: 1024px) and (max-height: 850px) {
    .auth-main--split {
        padding: 16px;
    }
}
</style>
