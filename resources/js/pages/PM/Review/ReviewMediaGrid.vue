<script setup lang="ts">
import type { ReviewMedia } from './review-contract';
import { formatFileSize, isVideoMedia } from './review-contract';

defineProps<{
    media: ReviewMedia[];
    label: string;
}>();

const emit = defineEmits<{
    open: [media: ReviewMedia, event: MouseEvent];
}>();
</script>

<template>
    <ul class="flex flex-wrap gap-2" :aria-label="label">
        <li v-for="item in media" :key="item.id" class="w-[8.5rem]">
            <button
                type="button"
                class="group block w-full overflow-hidden rounded-lg border border-prime-border bg-prime-surface text-left hover:border-prime-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-prime-primary"
                :aria-label="`Buka ${isVideoMedia(item) ? 'video' : 'foto'} ${item.fileName}`"
                @click="emit('open', item, $event)"
            >
                <span v-if="isVideoMedia(item)" class="flex h-20 items-center justify-center bg-black/5 text-prime-muted">
                    <VIcon icon="mdi-play-circle-outline" size="32" aria-hidden="true" />
                </span>
                <VImg
                    v-else
                    :src="item.url"
                    :alt="`Pratinjau ${item.fileName}`"
                    height="80"
                    cover
                    class="w-full bg-black/5"
                >
                    <template #error>
                        <span class="flex h-20 flex-col items-center justify-center gap-1 text-prime-muted">
                            <VIcon icon="mdi-image-broken-variant" size="24" aria-hidden="true" />
                            <span class="text-[10px]">Gagal dimuat</span>
                        </span>
                    </template>
                </VImg>
                <span class="block truncate px-2 pt-1 text-xs font-medium" :title="item.fileName">{{ item.fileName }}</span>
                <span class="block px-2 pb-1 text-[10px] text-prime-muted">
                    {{ isVideoMedia(item) ? 'Video' : 'Foto' }} · {{ formatFileSize(item.fileSize) }}
                </span>
            </button>
        </li>
    </ul>
</template>
