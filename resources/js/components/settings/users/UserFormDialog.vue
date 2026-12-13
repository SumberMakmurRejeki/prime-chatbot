<script setup lang="ts">
import { reactive, watch } from 'vue';
import type { ManagedUser } from '../../../types';

/**
 * Payload form pengguna sesuai FormRequest existing.
 * `is_active` dikirim sebagai boolean agar cocok dengan rule `boolean`
 * dan normalisasi server; tidak ada field password pada kontrak create.
 */
export interface UserFormPayload {
    name: string;
    username: string;
    role: string;
    is_active: boolean;
}

const props = withDefaults(defineProps<{
    modelValue: boolean;
    mode: 'create' | 'edit';
    user: ManagedUser | null;
    errors: Record<string, string>;
    submitting: boolean;
    summaryError: string | null;
}>(), {
    user: null,
});

const emit = defineEmits<{
    'update:modelValue': [value: boolean];
    save: [payload: UserFormPayload];
}>();

const roleItems = [
    { title: 'Admin', value: 'admin' },
    { title: 'Operator', value: 'operator' },
];

const statusItems = [
    { title: 'Aktif', value: true },
    { title: 'Nonaktif', value: false },
];

// State lokal dipertahankan selama dialog terbuka agar error validasi tidak
// menghapus isian Admin. Nilai disegarkan hanya ketika dialog dibuka.
const form = reactive<UserFormPayload>({
    name: '',
    username: '',
    role: '',
    is_active: true,
});

watch(() => props.modelValue, (isOpen) => {
    if (!isOpen) {
        return;
    }

    form.name = props.mode === 'edit' ? props.user?.name ?? '' : '';
    form.username = props.mode === 'edit' ? props.user?.username ?? '' : '';
    form.role = props.mode === 'edit' ? props.user?.role ?? '' : '';
    form.is_active = props.mode === 'edit' ? props.user?.is_active ?? true : true;
}, { immediate: true });

function close(): void {
    if (props.submitting) {
        return;
    }

    emit('update:modelValue', false);
}

function handleModelUpdate(value: boolean): void {
    if (!value) {
        close();
        return;
    }

    emit('update:modelValue', value);
}

function submit(): void {
    if (props.submitting) {
        return;
    }

    emit('save', {
        name: form.name.trim(),
        username: form.username.trim().toLowerCase(),
        role: form.role,
        is_active: form.is_active,
    });
}

function fieldError(field: string): string[] {
    const message = props.errors[field];
    return message ? [message] : [];
}
</script>

<template>
    <VDialog
        :model-value="props.modelValue"
        max-width="640"
        :persistent="props.submitting"
        aria-labelledby="user-form-dialog-title"
        @update:model-value="handleModelUpdate"
    >
        <VCard>
            <VCardTitle id="user-form-dialog-title">
                {{ props.mode === 'edit' ? 'Edit User' : 'Tambah User' }}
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

                    <VTextField
                        v-model="form.name"
                        label="Nama"
                        autocomplete="name"
                        maxlength="100"
                        required
                        :error-messages="fieldError('name')"
                        :disabled="props.submitting"
                        autofocus
                    />

                    <VTextField
                        v-model="form.username"
                        label="Username"
                        autocomplete="username"
                        maxlength="50"
                        required
                        :error-messages="fieldError('username')"
                        :disabled="props.submitting"
                    />

                    <div class="grid gap-4 sm:grid-cols-2">
                        <VSelect
                            v-model="form.role"
                            :items="roleItems"
                            label="Role"
                            placeholder="Pilih Role"
                            required
                            :error-messages="fieldError('role')"
                            :disabled="props.submitting"
                        />
                        <VSelect
                            v-model="form.is_active"
                            :items="statusItems"
                            label="Status"
                            required
                            :error-messages="fieldError('is_active')"
                            :disabled="props.submitting"
                        />
                    </div>
                </VCardText>

                <VCardActions>
                    <VSpacer />
                    <VBtn type="button" variant="text" :disabled="props.submitting" @click="close">
                        Batal
                    </VBtn>
                    <VBtn
                        type="submit"
                        color="primary"
                        variant="flat"
                        :loading="props.submitting"
                        :disabled="props.submitting"
                    >
                        {{ props.mode === 'edit' ? 'Simpan Perubahan' : 'Simpan' }}
                    </VBtn>
                </VCardActions>
            </VForm>
        </VCard>
    </VDialog>
</template>
