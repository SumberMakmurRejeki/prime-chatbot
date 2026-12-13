<script setup lang="ts">
import { computed, onBeforeUnmount, shallowRef, watch } from 'vue';
import type { ManagedUser } from '../../../types';

/**
 * Dialog tampil-sekali password sementara hasil create/reset.
 *
 * Password diterima sebagai prop transien dari parent, ditampilkan hanya
 * selama dialog terbuka, lalu dikosongkan pada penutupan, unmount, dan
 * pagehide. Nilai ini tidak berasal dari Inertia props/session/storage.
 */
const props = withDefaults(defineProps<{
    modelValue: boolean;
    user: Pick<ManagedUser, 'name' | 'username'> | null;
    password: string;
    expiresAt: string | null;
}>(), {
    user: null,
    expiresAt: null,
});

const emit = defineEmits<{
    'update:modelValue': [value: boolean];
    closed: [];
}>();

const copyStatus = shallowRef('');
const revealed = shallowRef(false);

const expiryLabel = computed(() => {
    if (!props.expiresAt) {
        return '';
    }

    const expiresDate = new Date(props.expiresAt);
    if (Number.isNaN(expiresDate.getTime())) {
        return '';
    }

    return `Berlaku hingga ${expiresDate.toLocaleString('id-ID')}`;
});

const displayPassword = computed(() => (revealed.value ? props.password : '••••••••••'));

function clearLocalState(): void {
    copyStatus.value = '';
    revealed.value = false;
}

function close(): void {
    clearLocalState();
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

async function copyPassword(): Promise<void> {
    if (props.password === '') {
        copyStatus.value = '';
        return;
    }

    try {
        if (navigator.clipboard?.writeText) {
            await navigator.clipboard.writeText(props.password);
        } else {
            throw new Error('clipboard_unavailable');
        }

        copyStatus.value = 'Password sementara berhasil disalin.';
    } catch {
        copyStatus.value = 'Salin password secara manual dari kolom di atas.';
    }
}

function onPageHide(): void {
    clearLocalState();
}

watch(() => props.modelValue, (isOpen) => {
    if (isOpen) {
        copyStatus.value = '';
        revealed.value = false;
    }
});

watch(() => props.password, () => {
    copyStatus.value = '';
    revealed.value = false;
});

if (typeof window !== 'undefined') {
    window.addEventListener('pagehide', onPageHide);
}

onBeforeUnmount(() => {
    clearLocalState();
    if (typeof window !== 'undefined') {
        window.removeEventListener('pagehide', onPageHide);
    }
});
</script>

<template>
    <VDialog
        :model-value="props.modelValue"
        max-width="560"
        persistent
        aria-labelledby="temporary-password-dialog-title"
        @update:model-value="handleModelUpdate"
    >
        <VCard>
            <VCardTitle id="temporary-password-dialog-title">
                Password sementara
            </VCardTitle>

            <VCardText class="space-y-4">
                <p v-if="props.user" class="text-sm text-medium-emphasis">
                    Berikan password sementara ini kepada
                    <strong class="text-on-surface">{{ props.user.name }} (@{{ props.user.username }})</strong>.
                </p>
                <p class="text-sm text-medium-emphasis">
                    Password berlaku selama 24 jam dan wajib diganti saat pertama kali login.
                </p>

                <VTextField
                    :model-value="displayPassword"
                    label="Password Sementara"
                    readonly
                    autocomplete="off"
                    :append-inner-icon="revealed ? 'mdi-eye-off-outline' : 'mdi-eye-outline'"
                    :aria-label="revealed ? 'Sembunyikan password sementara' : 'Tampilkan password sementara'"
                    @click:append-inner="revealed = !revealed"
                />

                <p v-if="expiryLabel" class="text-sm text-medium-emphasis">
                    {{ expiryLabel }}
                </p>
                <p class="text-sm font-medium">
                    Password ini hanya ditampilkan sekali.
                </p>
            </VCardText>

            <VCardActions>
                <span class="mr-auto text-sm text-medium-emphasis" role="status" aria-live="polite">
                    {{ copyStatus }}
                </span>
                <VBtn type="button" variant="outlined" @click="copyPassword">
                    Salin password
                </VBtn>
                <VBtn type="button" color="primary" variant="flat" autofocus @click="close">
                    Selesai
                </VBtn>
            </VCardActions>
        </VCard>
    </VDialog>
</template>
