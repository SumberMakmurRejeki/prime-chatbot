<script setup lang="ts">
interface MachineNavigationItem {
    id: number;
    title: string;
    subtitle: string;
    meta: string;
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
    <VAutocomplete
        :model-value="model"
        :items="props.items"
        item-title="title"
        item-value="id"
        :filter-keys="['title', 'raw.subtitle']"
        :label="props.label"
        :disabled="props.disabled"
        hide-details
        @update:model-value="selectMachine"
    >
        <template #item="{ props: itemProps, item }">
            <VListItem v-bind="itemProps" :title="undefined" role="option" class="py-2">
                <p class="navigator-identity font-semibold">{{ item.title }}</p>
                <p class="navigator-identity text-sm text-prime-muted">{{ item.subtitle }} · {{ item.meta }}</p>
            </VListItem>
        </template>
    </VAutocomplete>
</template>

<style scoped>
.navigator-identity {
    min-width: 0;
    white-space: normal;
    overflow-wrap: anywhere;
}
</style>
