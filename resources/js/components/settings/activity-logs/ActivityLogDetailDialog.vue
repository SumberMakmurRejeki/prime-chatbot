<script setup lang="ts">
import type { ActivityDetail } from '../../../types';
import {
    actorIdentityLabel,
    affectedIdentityLabel,
    formatActivityValue,
    formatOccurredAt,
    outcomeMeta,
} from './activityLog';

/**
 * Dialog detail aktivitas yang presentasional.
 *
 * Pengambilan data, pembatalan request, dan pengelolaan error berada di
 * halaman pemilik. Komponen ini hanya menampilkan kontrak detail yang
 * sudah tervalidasi atau keadaan loading/error generik, sehingga teks
 * error dari server tidak pernah dirender sebagai data.
 */
const props = withDefaults(defineProps<{
    modelValue: boolean;
    detail: ActivityDetail | null;
    loading: boolean;
    error: string | null;
    /** Zona waktu bisnis dari backend (wajib), diteruskan ke formatter waktu. */
    activityTimeZone: string;
}>(), {
    detail: null,
});

const emit = defineEmits<{
    'update:modelValue': [value: boolean];
    retry: [];
}>();

function handleModelUpdate(value: boolean): void {
    emit('update:modelValue', value);
}

function close(): void {
    emit('update:modelValue', false);
}
</script>

<template>
    <VDialog
        :model-value="props.modelValue"
        max-width="760"
        aria-labelledby="activity-log-detail-title"
        @update:model-value="handleModelUpdate"
    >
        <VCard class="border border-prime-border">
            <VCardTitle id="activity-log-detail-title" class="border-b border-prime-border">
                <div class="flex w-full items-center justify-between gap-3">
                    <span>Detail Aktivitas</span>
                    <VBtn
                        icon="mdi-close"
                        variant="text"
                        size="small"
                        aria-label="Tutup detail aktivitas"
                        @click="close"
                    />
                </div>
            </VCardTitle>

            <VCardText class="space-y-5">
                <!-- Keadaan loading tetap berada di dalam dialog agar konteks baris yang dibuka tidak hilang. -->
                <div v-if="props.loading" role="status" aria-busy="true" class="space-y-3">
                    <p class="text-sm text-medium-emphasis">Memuat detail aktivitas...</p>
                    <VSkeletonLoader type="article" />
                </div>

                <template v-else-if="props.detail">
                    <p v-if="props.detail.description" class="text-sm leading-6">
                        {{ props.detail.description }}
                    </p>

                    <dl class="grid gap-x-6 gap-y-4 text-sm sm:grid-cols-2">
                        <div>
                            <dt class="font-medium text-medium-emphasis">Waktu</dt>
                            <dd class="mt-1">{{ formatOccurredAt(props.detail.occurred_at, props.activityTimeZone) }}</dd>
                        </div>
                        <div>
                            <dt class="font-medium text-medium-emphasis">Dilakukan oleh</dt>
                            <dd class="mt-1">
                                <span class="font-semibold">{{ props.detail.actor.name }}</span>
                                <span class="text-medium-emphasis"> &middot; {{ actorIdentityLabel(props.detail.actor.identity_kind, props.detail.actor.role_label) }}</span>
                            </dd>
                        </div>
                        <div v-if="props.detail.affected">
                            <dt class="font-medium text-medium-emphasis">Pengguna terdampak</dt>
                            <dd class="mt-1">
                                <span class="font-semibold">{{ props.detail.affected.name }}</span>
                                <span class="text-medium-emphasis"> &middot; {{ affectedIdentityLabel(props.detail.affected.identity_kind, props.detail.affected.role_label) }}</span>
                            </dd>
                        </div>
                        <div>
                            <dt class="font-medium text-medium-emphasis">Modul</dt>
                            <dd class="mt-1">{{ props.detail.module.label }}</dd>
                        </div>
                        <div>
                            <dt class="font-medium text-medium-emphasis">Aktivitas</dt>
                            <dd class="mt-1">{{ props.detail.action.label }}</dd>
                        </div>
                        <div>
                            <dt class="font-medium text-medium-emphasis">Hasil</dt>
                            <dd class="mt-1">
                                <VChip size="small" variant="tonal" :color="outcomeMeta(props.detail.outcome).color">
                                    <VIcon start :icon="outcomeMeta(props.detail.outcome).icon" />
                                    {{ outcomeMeta(props.detail.outcome).label }}
                                </VChip>
                            </dd>
                        </div>
                    </dl>

                    <section aria-labelledby="activity-log-changes-title" class="space-y-3">
                        <h3 id="activity-log-changes-title" class="text-base font-semibold">Perubahan</h3>

                        <div
                            v-if="props.detail.changes.length > 0"
                            class="overflow-x-auto"
                            tabindex="0"
                            aria-label="Tabel perubahan aktivitas (dapat digeser)"
                        >
                            <VTable density="compact" class="min-w-[520px]">
                                <thead>
                                    <tr>
                                        <th scope="col" class="text-start">Perubahan</th>
                                        <th scope="col" class="text-start">Sebelum</th>
                                        <th scope="col" class="text-start">Sesudah</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="change in props.detail.changes" :key="change.field">
                                        <th scope="row" class="text-start font-medium">{{ change.label }}</th>
                                        <td class="text-medium-emphasis">{{ formatActivityValue(change.before, change.field) }}</td>
                                        <td class="font-medium">{{ formatActivityValue(change.after, change.field) }}</td>
                                    </tr>
                                </tbody>
                            </VTable>
                        </div>
                        <p v-else class="text-sm text-medium-emphasis">
                            Tidak ada perubahan tercatat untuk aktivitas ini.
                        </p>
                    </section>
                </template>

                <VAlert v-else-if="props.error" type="error" variant="tonal" role="alert">
                    {{ props.error }}
                    <template #append>
                        <VBtn size="small" variant="text" prepend-icon="mdi-refresh" @click="emit('retry')">
                            Coba lagi
                        </VBtn>
                    </template>
                </VAlert>

                <p v-else class="text-sm text-medium-emphasis">Detail aktivitas tidak tersedia.</p>
            </VCardText>

            <VCardActions class="border-t border-prime-border">
                <VSpacer />
                <VBtn type="button" variant="text" autofocus @click="close">
                    Tutup
                </VBtn>
            </VCardActions>
        </VCard>
    </VDialog>
</template>
