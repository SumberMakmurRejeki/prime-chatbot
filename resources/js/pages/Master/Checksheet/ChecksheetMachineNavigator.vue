<script setup lang="ts">
interface MachineNavigationItem {
    id: number;
    title: string;
    subtitle: string;
    meta: string;
    complete: boolean;
}

const props = defineProps<{
    items: MachineNavigationItem[];
    label: string;
    disabled?: boolean;
}>();

const model = defineModel<number | null>({ default: null });

function selectMachine(value: unknown): void {
    model.value = typeof value === 'number' ? value : (props.items[0]?.id ?? null);
}
</script>

<template>
    <div class="space-y-2">
        <VAutocomplete
            class="lg:hidden"
            :model-value="model"
            :items="props.items"
            item-title="title"
            item-value="id"
            :label="props.label"
            :disabled="props.disabled"
            hide-details
            @update:model-value="selectMachine"
        />

        <nav class="hidden rounded-card border border-prime-border bg-white p-2 lg:block" :aria-label="props.label">
            <p class="px-3 pb-1 pt-2 text-xs font-semibold uppercase tracking-micro text-prime-muted">{{ props.label }}</p>
            <VList density="compact" nav class="max-h-[70vh] overflow-y-auto">
                <VListItem
                    v-for="item in props.items"
                    :key="item.id"
                    :active="item.id === model"
                    :disabled="props.disabled"
                    :aria-current="item.id === model ? 'true' : undefined"
                    @click="selectMachine(item.id)"
                >
                    <template #prepend>
                        <VIcon :icon="item.complete ? 'mdi-check-circle-outline' : 'mdi-cog-outline'" :color="item.complete ? 'success' : undefined" />
                    </template>
                    <VListItemTitle class="whitespace-normal break-words font-semibold">{{ item.title }}</VListItemTitle>
                    <VListItemSubtitle class="whitespace-normal break-words">{{ item.subtitle }}</VListItemSubtitle>
                    <template #append>
                        <div class="flex flex-col items-end gap-1 text-right">
                            <span class="text-xs text-prime-muted">{{ item.meta }}</span>
                            <VChip v-if="item.complete" size="x-small" color="success" variant="tonal">Lengkap</VChip>
                        </div>
                    </template>
                </VListItem>
            </VList>
        </nav>
    </div>
</template>
