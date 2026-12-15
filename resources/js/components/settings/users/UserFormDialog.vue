<script setup lang="ts">
import { computed, reactive, shallowRef, watch } from 'vue';
import type { ManagedUser } from '../../../types';

/**
 * Payload form pengguna sesuai FormRequest existing.
 * `is_active` dikirim sebagai boolean agar cocok dengan rule `boolean`
 * dan normalisasi server; tidak ada field password akun target pada
 * kontrak create. `manage_ai` dan `current_password` hanya disertakan
 * pada mode edit ketika kapabilitas benar-benar berubah, sehingga
 * pengiriman tanpa perubahan tidak menuntut re-autentikasi.
 */
export interface UserFormPayload {
    name: string;
    username: string;
    role: string;
    is_active: boolean;
    manage_ai?: boolean;
    current_password?: string;
}

const props = withDefaults(defineProps<{
    modelValue: boolean;
    mode: 'create' | 'edit';
    user: ManagedUser | null;
    errors: Record<string, string>;
    submitting: boolean;
    summaryError: string | null;
    canManageAi?: boolean;
}>(), {
    user: null,
    canManageAi: false,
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

// Kapabilitas AI hanya relevan pada mode edit untuk target Admin; nilai
// awal disimpan terpisah agar perubahan checkbox dapat dibandingkan
// dengan status yang sedang berlaku sebelum Simpan ditekan.
const manageAi = shallowRef(false);
const initialManageAi = shallowRef(false);
const currentPassword = shallowRef('');

const canChangeManageAi = computed(() => props.mode === 'edit'
    && Boolean(props.canManageAi)
    && form.role === 'admin');

// Nilai efektif hasil form untuk perbandingan checkbox: role Operator
// selalu menyelesaikan kapabilitas menjadi false, mengikuti resolver
// backend, sehingga penurunan role Pengelola AI ikut memunculkan field
// password autentikasi.
const resolvedManageAi = computed(() => (form.role === 'admin' ? manageAi.value : false));
const resolvedManageAiChanged = computed(() => props.mode === 'edit'
    && resolvedManageAi.value !== initialManageAi.value);
const showResolvedCurrentPassword = computed(() => resolvedManageAiChanged.value && Boolean(props.canManageAi));

watch(() => props.modelValue, (isOpen) => {
    if (!isOpen) {
        return;
    }

    form.name = props.mode === 'edit' ? props.user?.name ?? '' : '';
    form.username = props.mode === 'edit' ? props.user?.username ?? '' : '';
    form.role = props.mode === 'edit' ? props.user?.role ?? '' : '';
    form.is_active = props.mode === 'edit' ? props.user?.is_active ?? true : true;

    const initial = props.mode === 'edit' && props.user?.role === 'admin'
        ? Boolean(props.user?.manage_ai)
        : false;
    initialManageAi.value = initial;
    manageAi.value = initial;
    currentPassword.value = '';
}, { immediate: true });

// Operator tidak pernah memiliki kapabilitas AI, sehingga perpindahan
// role ke Operator membatalkan centang agar tidak ada permintaan grant
// yang terbentuk dari dialog.
watch(() => form.role, (role) => {
    if (role !== 'admin') {
        manageAi.value = false;
    }
});

function close(): void {
    if (props.submitting) {
        return;
    }

    currentPassword.value = '';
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

    const payload: UserFormPayload = {
        name: form.name.trim(),
        username: form.username.trim().toLowerCase(),
        role: form.role,
        is_active: form.is_active,
    };

    // Field kapabilitas dan password autentikasi hanya dikirim ketika
    // kapabilitas efektif hasil form berubah; tanpa perubahan keduanya
    // diabaikan sepenuhnya agar backend memperlakukannya sebagai bukan
    // permintaan perubahan. Password lokal dikosongkan segera setelah
    // payload diserahkan ke parent.
    if (resolvedManageAiChanged.value) {
        payload.manage_ai = resolvedManageAi.value;
        payload.current_password = currentPassword.value;
    }

    emit('save', payload);
    currentPassword.value = '';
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

                    <template v-if="props.mode === 'edit'">
                        <div class="space-y-1">
                            <p class="text-sm font-medium text-on-surface">
                                Hak akses tambahan
                            </p>
                            <VCheckbox
                                v-model="manageAi"
                                label="Izinkan mengelola AI"
                                :disabled="props.submitting || !canChangeManageAi"
                                hide-details
                            />
                            <p class="text-sm text-medium-emphasis">
                                Mengizinkan pengguna mengatur provider AI, dokumen knowledge dan hak pengelolaan AI sesuai permission yang berlaku.
                            </p>
                        </div>

                        <VTextField
                            v-if="showResolvedCurrentPassword"
                            v-model="currentPassword"
                            label="Password saat ini"
                            type="password"
                            autocomplete="current-password"
                            required
                            :error-messages="fieldError('current_password')"
                            :disabled="props.submitting"
                        />
                    </template>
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
