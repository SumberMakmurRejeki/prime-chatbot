<script setup lang="ts">
import { shallowRef, watch } from 'vue';
import type { ManagedUser } from '../../../types';

/**
 * Dialog konfirmasi reset password.
 *
 * Komponen ini hanya mengumpulkan `admin_password` untuk satu request JSON;
 * credential tersebut dikosongkan oleh parent segera setelah request selesai
 * dan tidak pernah menjadi bagian props Inertia atau browser history.
 */
const props = withDefaults(defineProps<{
    modelValue: boolean;
    user: ManagedUser | null;
    errors: Record<string, string>;
    submitting: boolean;
    summaryError: string | null;
}>(), {
    user: null,
});

const emit = defineEmits<{
    'update:modelValue': [value: boolean];
    confirm: [adminPassword: string];
    closed: [];
}>();

const adminPassword = shallowRef('');

watch(() => props.modelValue, (isOpen) => {
    if (isOpen) {
        adminPassword.value = '';
    }
});

watch(() => props.user?.id, () => {
    // Target berubah saat dialog masih terbuka berarti request lama tidak
    // boleh memakai credential dari interaksi target sebelumnya.
    adminPassword.value = '';
});

function clearPassword(): void {
    adminPassword.value = '';
}

function close(): void {
    if (props.submitting) {
        return;
    }

    clearPassword();
    emit('update:modelValue', false);
    emit('closed');
}

function handleModelUpdate(value: boolean): void {
    if (!value) {
        close();
        return;
    }

    emit('update:modelValue', value);
}

function submit(): void {
    if (props.submitting || !props.user) {
        return;
    }

    emit('confirm', adminPassword.value);
}

function fieldError(field: string): string[] {
    const message = props.errors[field];
    return message ? [message] : [];
}

defineExpose({ clearPassword });
</script>

<template>
    <VDialog
        :model-value="props.modelValue"
        max-width="560"
        :persistent="props.submitting"
        aria-labelledby="reset-password-dialog-title"
        @update:model-value="handleModelUpdate"
    >
        <VCard>
            <VCardTitle id="reset-password-dialog-title">
                Reset password
            </VCardTitle>

            <VForm novalidate @submit.prevent="submit">
                <VCardText class="space-y-4">
                    <VAlert
                        v-if="props.summaryError"
                        type="error"
                        variant="tonal"
                        role="alert"
                        :text="props.summaryError"
                    />

                    <p v-if="props.user" class="text-sm text-medium-emphasis">
                        Ubah sandi untuk:
                        <strong class="text-on-surface">{{ props.user.name }} (@{{ props.user.username }})</strong>
                    </p>
                    <p v-else class="text-sm text-medium-emphasis">
                        Pilih pengguna terlebih dahulu.
                    </p>

                    <p class="text-sm text-medium-emphasis">
                        Masukkan password Anda untuk melanjutkan. Password lama dan sesi pengguna akan dinonaktifkan.
                    </p>

                    <VTextField
                        v-model="adminPassword"
                        label="Password Anda"
                        type="password"
                        autocomplete="current-password"
                        required
                        :error-messages="fieldError('admin_password')"
                        :disabled="props.submitting"
                        autofocus
                    />
                </VCardText>

                <VCardActions>
                    <VSpacer />
                    <VBtn type="button" variant="text" :disabled="props.submitting" @click="close">
                        Batal
                    </VBtn>
                    <VBtn
                        type="submit"
                        color="warning"
                        variant="flat"
                        :loading="props.submitting"
                        :disabled="props.submitting || !props.user"
                    >
                        Buat password sementara
                    </VBtn>
                </VCardActions>
            </VForm>
        </VCard>
    </VDialog>
</template>
