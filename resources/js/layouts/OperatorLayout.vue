<script setup lang="ts">
import { computed, shallowRef } from 'vue';
import type { AuthProps } from '../types';

/**
 * Shell Operator untuk permukaan PM, Akses Mesin, dan profil mesin.
 * Hanya identitas akun dan satu landmark `main` yang dimiliki layout; state
 * kamera, form PM, dan navigasi bisnis tetap berada di halaman agar kontrak ini
 * dapat dipakai bersama Jalur A dan Jalur B tanpa coupling.
 */
const props = defineProps<{
    auth: AuthProps;
    /** Sub-judul konteks halaman, mis. kode mesin; opsional agar header tetap ringkas. */
    context?: string | null;
}>();

const accountOpen = shallowRef(false);

const displayName = computed(() => props.auth.name?.trim() || 'Operator');
// Inisial teks akan terbaca sebagai bagian nama oleh pemeriksa aksesibilitas,
// sehingga ikon dekoratif dipakai dan nama lengkap menjadi teks yang terlihat.


function csrfToken(): string {
    const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';

    return token;
}
</script>

<template>
    <div class="operator-shell">
        <header class="operator-header">
            <div class="operator-header__brand">
                <span class="operator-brand">PRIME</span>
                <span v-if="props.context" class="operator-context" aria-hidden="true">·</span>
                <span v-if="props.context" class="operator-context">{{ props.context }}</span>
            </div>

            <VMenu v-model="accountOpen" location="bottom end" :close-on-content-click="false">
                <template #activator="{ props: activatorProps }">
                    <VBtn
                        v-bind="activatorProps"
                        variant="text"
                        class="operator-account"
                        :aria-label="`Menu akun ${displayName}`"
                        :aria-expanded="accountOpen ? 'true' : 'false'"
                        aria-haspopup="true"
                    >
                        <VIcon icon="mdi-account-circle-outline" size="22" aria-hidden="true" class="operator-account__initial" />
                        <span class="operator-account__name">{{ displayName }}</span>
                        <VIcon icon="mdi-chevron-down" size="18" aria-hidden="true" />
                    </VBtn>
                </template>

                <VCard class="operator-menu" min-width="260">
                    <VCardText class="operator-menu__identity">
                        <p class="operator-menu__name">{{ displayName }}</p>
                        <p class="operator-menu__role">{{ props.auth.role === 'operator' ? 'Operator' : (props.auth.role ?? '—') }}</p>
                    </VCardText>
                    <VDivider />
                    <VCardActions>
                        <!-- Logout tetap memakai POST + CSRF sesuai kontrak server; bukan API baru. -->
                        <form action="/logout" method="POST" class="operator-logout">
                            <input type="hidden" name="_token" :value="csrfToken()">
                            <VBtn type="submit" variant="text" color="error" block prepend-icon="mdi-logout">Keluar</VBtn>
                        </form>
                    </VCardActions>
                </VCard>
            </VMenu>
        </header>

        <main id="operator-main" class="operator-main">
            <slot />
        </main>
    </div>
</template>

<style scoped>
.operator-shell {
    display: flex;
    min-height: 100dvh;
    flex-direction: column;
    background: rgb(var(--v-theme-background));
    color: rgb(var(--v-theme-on-background));
}

.operator-header {
    position: sticky;
    top: 0;
    /* Sticky header wajib punya stacking context sendiri agar konten yang
       membawa z-index (progress, action bar) tidak menembus surface header. */
    z-index: 10;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 10px 16px;
    border-bottom: 1px solid rgb(var(--v-theme-divider));
    background: rgb(var(--v-theme-surface));
    box-shadow: 0 1px 2px rgb(30 34 50 / 4%);
}

.operator-header__brand {
    display: flex;
    flex: 1 1 auto;
    min-width: 0;
    align-items: baseline;
    gap: 6px;
}

.operator-brand {
    flex: 0 0 auto;
    font-family: var(--v-font-heading);
    font-size: 0.95rem;
    font-weight: 600;
    letter-spacing: 0.14em;
}

.operator-context {
    overflow: hidden;
    color: rgb(var(--v-theme-navigation-text));
    font-size: 0.78rem;
    font-weight: 600;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.operator-account {
    flex: 0 0 auto;
    min-width: 44px;
    min-height: 44px;
    gap: 8px;
    padding-inline: 8px;
    text-transform: none;
}

.operator-account__initial {
    display: inline-flex;
    width: 28px;
    height: 28px;
    align-items: center;
    justify-content: center;
    border-radius: 50%;
    background: rgb(var(--v-theme-selected-surface));
    color: rgb(var(--v-theme-primary));
}

.operator-account__name {
    max-width: 12rem;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.operator-menu__identity {
    padding-block: 12px;
}

.operator-menu__name {
    margin: 0;
    font-weight: 600;
}

.operator-menu__role {
    margin: 2px 0 0;
    color: rgb(var(--v-theme-navigation-text));
    font-size: 0.8rem;
    text-transform: capitalize;
}

.operator-logout {
    width: 100%;
}

.operator-main {
    width: 100%;
    flex: 1 1 auto;
    /* scroll-padding menjaga field yang menerima fokus tidak tertutup header
       maupun action bar bawah saat browser menggulir otomatis. */
    scroll-padding-block: 72px 112px;
}
.operator-main :deep(:is(input, textarea, select, button, [tabindex])) {
    scroll-margin-block: 80px 120px;
}

@media (max-width: 599px) {
    /* Nama lengkap tetap menjadi accessible name lewat aria-label tombol. */
    .operator-account__name {
        display: none;
    }
}

@media (min-width: 720px) {
    .operator-header {
        padding-inline: 24px;
    }
}
</style>
