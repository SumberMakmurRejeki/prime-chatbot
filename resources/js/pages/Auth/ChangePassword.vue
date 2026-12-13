<script setup lang="ts">
import { computed, onBeforeUnmount, shallowRef } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import AuthLayout from '../../layouts/AuthLayout.vue';

/**
 * Halaman ganti password sementara PRIME.
 *
 * Password hanya hidup dalam state useForm komponen ini; tidak ada
 * remembered state, localStorage, atau sessionStorage yang menyimpan
 * credential. Seluruh field dibersihkan saat submit selesai, logout, dan
 * komponen dilepas.
 */
const props = defineProps<{
    actorName: string | null;
    role: string | null;
}>();

const page = usePage();
const serverErrors = computed<Record<string, string>>(() => (page.props as { errors?: Record<string, string> }).errors ?? {});

const form = useForm({
    current_password: '',
    password: '',
    password_confirmation: '',
});

const showCurrentPassword = shallowRef(false);
const showNewPassword = shallowRef(false);
const showConfirmation = shallowRef(false);

const currentPasswordError = computed(() => serverErrors.value.current_password ?? null);
const passwordError = computed(() => serverErrors.value.password ?? null);
const confirmationError = computed(() => serverErrors.value.password_confirmation ?? null);

/**
 * Kosongkan seluruh credential dari state form.
 *
 * Dipanggil setelah submit, sebelum logout, dan saat komponen dilepas agar
 * plaintext tidak tertinggal dalam memori komponen lebih lama dari yang
 * dibutuhkan interaksi saat ini.
 */
function clearCredentials(): void {
    form.current_password = '';
    form.password = '';
    form.password_confirmation = '';
    form.clearErrors();
}

function submit(): void {
    if (form.processing) {
        return;
    }

    form.post('/account/change-password', {
        preserveScroll: true,
        onFinish: clearCredentials,
        onError: clearCredentials,
    });
}

function logout(): void {
    clearCredentials();
    router.post('/logout');
}

onBeforeUnmount(clearCredentials);
</script>

<template>
    <Head title="Buat password baru" />
    <AuthLayout>
        <div class="change-password-page">
            <VCard variant="flat" class="change-card">
                <h1 class="change-title">Buat password baru</h1>
                <p class="change-description">Ganti password sementara sebelum melanjutkan.</p>

                <VForm @submit.prevent="submit">
                    <!-- Label statis di atas input mengikuti pola halaman login. -->
                    <div class="change-field">
                        <label class="change-label" for="current_password">Password sementara</label>
                        <VTextField
                            id="current_password"
                            v-model="form.current_password"
                            name="current_password"
                            placeholder="Masukkan password sementara"
                            :type="showCurrentPassword ? 'text' : 'password'"
                            autocomplete="current-password"
                            :append-inner-icon="showCurrentPassword ? 'mdi-eye-off' : 'mdi-eye'"
                            :error="currentPasswordError !== null"
                            :error-messages="currentPasswordError !== null ? [currentPasswordError] : []"
                            :disabled="form.processing"
                            hide-details="auto"
                            @click:append-inner="showCurrentPassword = !showCurrentPassword"
                        />
                    </div>

                    <div class="change-field">
                        <label class="change-label" for="password">Password baru</label>
                        <VTextField
                            id="password"
                            v-model="form.password"
                            name="password"
                            placeholder="Masukkan password baru"
                            :type="showNewPassword ? 'text' : 'password'"
                            autocomplete="new-password"
                            hint="Gunakan minimal 8 karakter."
                            persistent-hint
                            :append-inner-icon="showNewPassword ? 'mdi-eye-off' : 'mdi-eye'"
                            :error="passwordError !== null"
                            :error-messages="passwordError !== null ? [passwordError] : []"
                            :disabled="form.processing"
                            hide-details="auto"
                            @click:append-inner="showNewPassword = !showNewPassword"
                        />
                    </div>

                    <div class="change-field">
                        <label class="change-label" for="password_confirmation">Konfirmasi password baru</label>
                        <VTextField
                            id="password_confirmation"
                            v-model="form.password_confirmation"
                            name="password_confirmation"
                            placeholder="Masukkan kembali password baru"
                            :type="showConfirmation ? 'text' : 'password'"
                            autocomplete="new-password"
                            :append-inner-icon="showConfirmation ? 'mdi-eye-off' : 'mdi-eye'"
                            :error="confirmationError !== null"
                            :error-messages="confirmationError !== null ? [confirmationError] : []"
                            :disabled="form.processing"
                            hide-details="auto"
                            @click:append-inner="showConfirmation = !showConfirmation"
                        />
                    </div>

                    <div class="change-actions">
                        <VBtn type="button" variant="text" :disabled="form.processing" @click="logout">Keluar</VBtn>
                        <VBtn type="submit" color="primary" :loading="form.processing" :disabled="form.processing">
                            Simpan password
                        </VBtn>
                    </div>
                </VForm>
            </VCard>
        </div>
    </AuthLayout>
</template>

<style scoped>
.change-password-page {
    width: 100%;
    max-width: 28rem;
}

.change-card {
    padding: 1.75rem;
    border: 1px solid var(--color-prime-border, #e5e0d8);
    border-radius: 1rem;
    background: #fff;
}

.change-title {
    margin: 0 0 0.5rem;
    font-size: 1.5rem;
    font-weight: 600;
    letter-spacing: -0.02em;
}

.change-description {
    margin: 0 0 1.5rem;
    color: var(--color-prime-muted, #6b675f);
    line-height: 1.6;
}

.change-field {
    margin-bottom: 1rem;
}

/* Label ke input: 8px (token spacing-8 design system). */
.change-label {
    display: block;
    margin-bottom: 0.5rem;
    font-size: 0.875rem;
    font-weight: 600;
    line-height: 1.5;
    color: #16181d;
}

.change-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 0.75rem;
    margin-top: 1.25rem;
}
</style>
