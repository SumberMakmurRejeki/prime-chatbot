<script setup lang="ts">
import { computed } from 'vue';
import { assessNumericWarning, isValidDecimal } from './executor-form';
import type { ExecutorFormState } from './executor-form';
import type { ExecutorStandard } from '../../../types';

const props = defineProps<{
    standard: ExecutorStandard;
    state: ExecutorFormState;
    busy: boolean;
    error: string | null;
}>();

const emit = defineEmits<{
    'update:action': [value: string | string[]];
    'update:number': [value: string];
}>();

const key = computed(() => String(props.standard.id));
const labelId = computed(() => `standard-${key.value}-label`);
const isNumeric = computed(() => props.standard.inputType === 'number' || props.standard.inputType === 'range');
const numberInvalid = computed(() => !isValidDecimal(numberValue.value));

/**
 * Metrics perlu diedit; nilai domain yang dipilih langsung tidak dinormalisasi
 * frontend karena backend komponen read-only hanya menerima label seperti
 * yang dikirim Operator.
 */
function formatMeasure(value: string | number | null | undefined): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }
    const numeric = Number(value);

    return Number.isFinite(numeric) ? String(numeric).replace('.', ',') : String(value);
}

const unitSuffix = computed(() => (props.standard.unit ? ` ${props.standard.unit}` : ''));
const boundText = computed(() => {
    if (props.standard.inputType === 'number') {
        return props.standard.targetValue === null
            ? 'Tanpa target'
            : `Target ${formatMeasure(props.standard.targetValue)}${unitSuffix.value}`;
    }
    if (props.standard.inputType === 'range') {
        return `Rentang ${formatMeasure(props.standard.minValue)} sampai ${formatMeasure(props.standard.maxValue)}${unitSuffix.value}`;
    }

    return '';
});

const numberValue = computed({
    get: () => props.state.numbers[key.value] ?? '',
    set: (value: string) => emit('update:number', value),
});
const numericWarning = computed(() => assessNumericWarning(props.standard, numberValue.value));
const warningText = computed(() => (props.standard.inputType === 'range'
    ? 'Hasil pengukuran berada di luar rentang.'
    : 'Hasil pengukuran berbeda dari target.'));

const singleValue = computed<string | null>({
    get: () => (Array.isArray(props.state.actions[key.value])
        ? null
        : (props.state.actions[key.value] as string | undefined) ?? null),
    set: (value: string | null) => emit('update:action', value ?? ''),
});
const multipleValue = computed<string[]>({
    get: () => {
        const value = props.state.actions[key.value];
        return Array.isArray(value) ? value : [];
    },
    set: (value: string[]) => emit('update:action', value),
});
const actionOptions = computed(() => props.standard.actionOptions.map((option) => (typeof option === 'string' ? option : option.label)));
</script>

<template>
    <article :id="`standard-${key}-card`" class="standard-card standard-card--legacy" :aria-labelledby="labelId" tabindex="-1">
        <header class="standard-card__header">
            <div>
                <h3 :id="labelId" class="standard-card__title">{{ standard.name }}</h3>
                <p v-if="standard.description" class="standard-card__description">{{ standard.description }}</p>
            </div>
            <div class="standard-card__chips">
                <VChip v-if="standard.required" size="small" color="primary" variant="tonal">Wajib</VChip>
                <VChip v-else size="small" variant="tonal">Opsional</VChip>
            </div>
        </header>

        <VAlert v-if="error" type="error" variant="tonal" density="compact" class="mb-3" role="alert">{{ error }}</VAlert>

        <div v-if="standard.selectionMode === 'contextual'" class="standard-card__field">
            <VAlert type="info" variant="tonal" density="compact" role="status">
                Standard konteks penerimanya sudah terproyeksi dari snapshot. Nilai pemindaian yang dilampirkan semua tetap harus diperiksa lapangan.
            </VAlert>
        </div>

        <div v-else-if="isNumeric" class="standard-card__field">
            <p class="standard-card__hint">{{ boundText }}</p>
            <VTextField
                :id="`standard-${key}-input`"
                v-model="numberValue"
                :label="`Hasil pengukuran (${boundText || 'nilai'})`"
                inputmode="decimal"
                :suffix="standard.unit ?? undefined"
                :error="numberInvalid"
                :error-messages="numberInvalid ? ['Gunakan angka dengan maksimal dua desimal, koma atau titik.'] : []"
                :disabled="busy"
                hide-details="auto"
                autocomplete="off"
            />
            <VAlert v-if="numberInvalid" type="error" variant="tonal" density="compact" class="standard-card__warning">
                Atur bilangan, misalnya 2,5.
            </VAlert>
            <VAlert v-if="numericWarning" type="warning" variant="tonal" density="compact" class="standard-card__warning" role="status">
                {{ warningText }}
            </VAlert>
        </div>

        <div v-else-if="actionOptions.length" class="standard-card__group">
            <p class="standard-card__legend">{{ standard.selectionMode === 'multiple' ? 'Pilihan (jamak)' : 'Pilihan' }}</p>
            <VRadioGroup v-if="standard.selectionMode !== 'multiple'" v-model="singleValue" :disabled="busy" hide-details>
                <VRadio v-for="option in actionOptions" :key="option" :value="option" :label="option" class="standard-card__touch" />
            </VRadioGroup>
            <template v-else>
                <VCheckbox
                    v-for="option in actionOptions"
                    :key="option"
                    :model-value="multipleValue.includes(option)"
                    :label="option"
                    :disabled="busy"
                    hide-details
                    class="standard-card__touch"
                    @update:model-value="(checked: unknown) => {
                        const next = checked === true
                            ? [...multipleValue, option]
                            : multipleValue.filter((value) => value !== option);
                        emit('update:action', next);
                    }"
                />
            </template>
        </div>
    </article>
</template>

<style scoped>
.standard-card--legacy .standard-card__field + .standard-card__field {
    margin-top: 0.75rem;
}
.standard-card__hint {
    color: rgba(var(--bs-secondary-rgb), 0.85);
    font-size: 0.8125rem;
}
</style>
