<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import AuthLayout from '../../layouts/AuthLayout.vue';

/**
 * Halaman penolakan akses PRIME untuk browser dan Inertia.
 *
 * Seluruh props ditentukan server: tujuan tombol mengikuti kewenangan
 * pengguna sah dan tidak menerima URL bebas dari frontend. Halaman hanya
 * memuat pesan aman tanpa detail izin, peran, atau jejak audit.
 */
defineProps<{
    title: string;
    message: string;
    actionLabel: string;
    actionHref: string;
}>();
</script>

<template>
    <Head :title="title" />
    <AuthLayout>
        <div class="forbidden-page">
            <VCard variant="flat" class="forbidden-card">
                <div class="forbidden-icon" aria-hidden="true">
                    <VIcon icon="mdi-shield-lock-outline" size="40" color="error" />
                </div>
                <h1 id="forbidden-title" class="forbidden-title">{{ title }}</h1>
                <p class="forbidden-message">{{ message }}</p>
                <VBtn
                    :href="actionHref"
                    color="primary"
                    variant="flat"
                    size="large"
                    block
                    class="forbidden-action"
                >
                    {{ actionLabel }}
                </VBtn>
            </VCard>
        </div>
    </AuthLayout>
</template>

<style scoped>
.forbidden-page {
    width: 100%;
    max-width: 28rem;
}

.forbidden-card {
    padding: 1.75rem;
    border: 1px solid var(--color-prime-border);
    border-radius: 1rem;
    background: rgb(var(--v-theme-surface));
}

.forbidden-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 3.5rem;
    height: 3.5rem;
    margin-bottom: 1rem;
    border-radius: 999px;
    background: rgba(var(--v-theme-error), 0.08);
}

.forbidden-title {
    margin: 0 0 0.5rem;
    font-size: 1.5rem;
    font-weight: 600;
    letter-spacing: -0.02em;
    line-height: 1.3;
}

.forbidden-message {
    margin: 0 0 1.5rem;
    color: var(--color-prime-muted);
    line-height: 1.6;
}

.forbidden-action {
    min-height: 44px;
}

.forbidden-action:focus-visible {
    outline: 2px solid var(--color-prime-primary);
    outline-offset: 2px;
}
</style>
