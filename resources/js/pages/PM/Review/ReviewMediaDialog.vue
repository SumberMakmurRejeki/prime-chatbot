<script setup lang="ts">
import { computed, shallowRef, watch } from 'vue';
import type { ReviewMedia } from './review-contract';
import { formatFileSize, isVideoMedia } from './review-contract';

const props = defineProps<{
    modelValue: boolean;
    media: ReviewMedia | null;
}>();

const emit = defineEmits<{
    'update:modelValue': [value: boolean];
    closed: [];
}>();

const titleId = 'pm-review-media-title';
const descriptionId = 'pm-review-media-description';
const videoEl = shallowRef<HTMLVideoElement | null>(null);
const videoFailed = shallowRef(false);

const isVideo = computed(() => props.media !== null && isVideoMedia(props.media));

// Dialog ditutup harus menghentikan pemutaran; tidak ada autoplay saat dibuka.
watch(() => props.modelValue, (open) => {
    videoFailed.value = false;
    if (! open) {
        videoEl.value?.pause();
    }
});

function close(): void {
    emit('update:modelValue', false);
}

function handleClosed(): void {
    videoEl.value?.pause();
    videoFailed.value = false;
    emit('closed');
}
</script>

<template>
    <VDialog
        :model-value="modelValue"
        width="calc(100vw - 24px)"
        max-width="960"
        max-height="90vh"
        scrollable
        class="overscroll-contain"
        :aria-labelledby="titleId"
        :aria-describedby="descriptionId"
        @update:model-value="emit('update:modelValue', $event)"
        @after-leave="handleClosed"
    >
        <VCard v-if="media" class="max-h-[90vh] overflow-y-auto overscroll-contain" color="surface">
            <VCardTitle :id="titleId" class="break-words">{{ media.fileName }}</VCardTitle>
            <p :id="descriptionId" class="px-4 pb-2 text-sm text-prime-muted">
                {{ media.partNameSnapshot ?? 'Dokumentasi PM' }} · {{ isVideo ? 'Video' : 'Foto' }} · {{ formatFileSize(media.fileSize) }}
            </p>
            <VCardText class="space-y-3 overscroll-contain">
                <template v-if="isVideo">
                    <video
                        v-if="!videoFailed"
                        ref="videoEl"
                        :src="media.url"
                        class="max-h-[65vh] w-full rounded-lg bg-black"
                        :aria-label="`Video dokumentasi ${media.fileName}`"
                        controls
                        playsinline
                        preload="none"
                        @error="videoFailed = true"
                    />
                    <VAlert v-else type="warning" variant="tonal" role="alert">
                        Video tidak dapat diputar di peramban ini. Berkas tetap dapat dibuka melalui tautan di bawah.
                    </VAlert>
                </template>
                <template v-else>
                    <VImg
                        :src="media.url"
                        :alt="`Dokumentasi ${media.fileName}`"
                        height="65vh"
                        contain
                        class="rounded-lg bg-black/5"
                    >
                        <template #error>
                            <div class="flex min-h-40 flex-col items-center justify-center gap-2 p-6 text-center">
                                <VIcon icon="mdi-image-broken-variant" size="32" aria-hidden="true" />
                                <p class="text-sm">Foto tidak dapat dimuat.</p>
                            </div>
                        </template>
                    </VImg>
                </template>
                <a
                    :href="media.url"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="inline-flex min-h-11 items-center text-sm font-medium text-prime-primary hover:underline"
                >
                    Buka file di tab baru
                </a>
            </VCardText>
            <VCardActions>
                <VSpacer />
                <VBtn variant="text" @click="close">Tutup</VBtn>
            </VCardActions>
        </VCard>
    </VDialog>
</template>
