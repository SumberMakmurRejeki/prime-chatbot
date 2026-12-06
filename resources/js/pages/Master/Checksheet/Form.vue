<script setup lang="ts">
import { computed, ref, shallowRef, toRaw, watch } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import AppShell from '../../../layouts/AppShell.vue';
import PageHeader from '../../../components/PageHeader.vue';
import ChecksheetStandardEditor from './ChecksheetStandardEditor.vue';
import ChecksheetMachineNavigator from './ChecksheetMachineNavigator.vue';
import { dateOnlyFromInput, formatDateOnly, formatSchedulePattern, localDateFromInput, weekdayLabels } from './checksheet-format.js';
import {
    buildCandidateApplyRequest,
    candidateErrorStep,
    candidateRangeGuidance,
    candidateStandardSummary,
    createCandidateStandardDraftKey,
    duplicateCandidatePart,
    duplicateCandidateStandard,
    groupStandardActions,
    normalizeCandidateStandards,
    resolveStep6Action,
    serializeCandidateStandards,
    withCandidateStandardDraftKeys,
} from './candidate-apply-request.js';
import type { ChecksheetActionMember, ChecksheetCandidateAction, ChecksheetCandidatePreset, ChecksheetCandidateProps, WizardPayload } from '../../../types';

const page = usePage<ChecksheetCandidateProps>();
const props = computed(() => page.props as ChecksheetCandidateProps);
const labels = ['Informasi', 'Pilih mesin', 'Atur part', 'Atur standard', 'Atur jadwal', 'Periksa & simpan'];
const step = shallowRef(errorStep());
const search = shallowRef('');
const location = shallowRef('');
const editingPartIds = shallowRef<Record<string, boolean>>({});
const copyPartOpen = shallowRef(false);
const copySourceMachineId = shallowRef<number | null>(null);
const copySourcePartId = shallowRef<string | null>(null);
const preview = shallowRef<Record<string, unknown> | null>(null);
const previewDraftSnapshot = shallowRef<{ wizard_payload: string; is_active: boolean } | null>(null);
const previewBusy = shallowRef(false);
const applyBusy = shallowRef(false);
const status = shallowRef('');
const applyStatus = shallowRef('');
const weeklyDays = weekdayLabels;
const form = useForm({
    checksheet_code: props.value.checksheet.checksheet_code,
    checksheet_name: props.value.checksheet.checksheet_name,
    description: props.value.checksheet.description,
    is_active: props.value.checksheet.is_active ? '1' : '0',
    wizard_payload: '',
});
const errors = computed(() => form.errors as unknown as Record<string, string>);
watch(() => Object.keys(form.errors), (keys) => {
    const target = errorStepFor(Object.fromEntries(keys.map((key) => [key, true])));
    if (target > 0) setStep(target);
});
const payload = ref<WizardPayload>(normalizePayload(props.value.payload));
function isStepComplete(value: number): boolean {
    if (value === 1) {
        return Boolean(form.checksheet_code.trim() && form.checksheet_name.trim());
    }
    if (value === 2) {
        return payload.value.selected_machine_ids.length > 0;
    }
    if (value < 3 || value > 5 || payload.value.selected_machine_ids.length === 0) {
        return false;
    }
    if (value === 3) {
        return payload.value.selected_machine_ids.every((id) => {
            const parts = payload.value.parts[String(id)] ?? [];
            return parts.length > 0 && parts.every((part) => Boolean(part.name.trim()));
        });
    }
    if (value === 4) {
        return payload.value.selected_machine_ids.every((id) => {
            const parts = payload.value.parts[String(id)] ?? [];
            return parts.length > 0 && parts.every((part) => {
                const rows = payload.value.standards[part.id] ?? [];
                return rows.length > 0 && rows.every((row) => Boolean(String(row.name ?? '').trim()) && ['action', 'number', 'range'].includes(String(row.input_type ?? '')));
            });
        });
    }
    const schedule = payload.value.schedule;
    return Boolean(schedule.frequency_type
        && (schedule.operational_from || props.value.isEdit)
        && (schedule.frequency_type !== 'weekly' || schedule.weekly_days.length > 0)
        && (schedule.frequency_type !== 'monthly' || schedule.monthly_day !== null));
}
const stepItems = computed(() => labels.map((title, index) => {
    const value = index + 1;
    const complete = value < step.value && isStepComplete(value);

    return {
        title,
        value,
        props: {
            complete,
            color: value === step.value || complete ? 'primary' : undefined,
        },
    };
}));

const activeMachineId = shallowRef<number | null>(payload.value.selected_machine_ids[0] ?? null);
const reviewExpandedMachineIds = shallowRef<number[]>([]);
const activePartId = shallowRef<string | null>(null);
const originalSchedule = props.value.originalSchedule ?? payload.value.schedule;
const originalMachineIds = computed(() => new Set(props.value.originalMachineIds.map(Number)));
const scheduleChanged = computed(() => JSON.stringify(scheduleSignature(payload.value.schedule)) !== JSON.stringify(scheduleSignature(originalSchedule)));
const newMachineSelected = computed(() => payload.value.selected_machine_ids.some((id) => !originalMachineIds.value.has(Number(id))));
const scheduleApprovalRequired = computed(() => scheduleChanged.value || newMachineSelected.value);
const previewDraft = computed(() => ({ wizard_payload: serialize(), is_active: form.is_active === '1' }));
const previewMatchesSchedule = computed(() => previewDraftSnapshot.value === previewDraft.value);
const step6Action = computed(() => resolveStep6Action({
    isCreate: ! props.value.isEdit,
    scheduleChanged: scheduleChanged.value,
    newMachineSelected: newMachineSelected.value,
    previewStatus: typeof preview.value?.status === 'string' ? preview.value.status : null,
    previewToken: typeof preview.value?.token === 'string' ? preview.value.token : null,
    previewMatchesSchedule: previewMatchesSchedule.value,
    processing: form.processing || applyBusy.value || previewBusy.value,
}));
const selectedActionIds = (row: unknown): number[] => {
    const ids = (row as Record<string, unknown>).action_ids;
    return Array.isArray(ids) ? ids.map(Number).filter((id) => Number.isInteger(id) && id > 0) : [];
};
function scheduleSignature(schedule: WizardPayload['schedule']): Record<string, unknown> {
    return {
        frequency_type: schedule.frequency_type ?? '',
        weekly_days: (schedule.weekly_days ?? []).map(Number),
        monthly_day: schedule.monthly_day === null ? null : Number(schedule.monthly_day),
        operational_from: schedule.operational_from ?? '',
    };
}

function toggleAction(row: unknown, actionId: number, checked: boolean): void {
    if (applyBusy.value) return;
    const standard = row as Record<string, unknown>;
    const actionIds = selectedActionIds(row);
    standard.action_ids = checked
        ? [...new Set([...actionIds, Number(actionId)])]
        : actionIds.filter((id) => id !== Number(actionId));
}

const dates = shallowRef<string[]>([]);
const scheduleDatesError = shallowRef('');
const confirmClearFiltered = shallowRef(false);
const parts = computed(() => payload.value.selected_machine_ids.flatMap((machineId) => (payload.value.parts[String(machineId)] ?? []).map((part) => ({ machineId, part }))));
const standardCount = computed(() => Object.values(payload.value.standards).reduce((sum, rows) => sum + rows.length, 0));
const summary = computed(() => `${payload.value.selected_machine_ids.length} mesin · ${parts.value.length} part · ${standardCount.value} standard`);
const actionCatalog = shallowRef<ChecksheetCandidateAction[]>([...props.value.actions]);
const actionById = computed(() => new Map(actionCatalog.value.map((action) => [Number(action.id), action] as const)));
const presets = shallowRef<ChecksheetCandidatePreset[]>([]);
const presetsLoading = shallowRef(false);
const filteredMachines = computed(() => props.value.machines.filter((machine) => {
    const query = search.value.trim().toLocaleLowerCase('id-ID');
    return (!query || `${machine.code} ${machine.name}`.toLocaleLowerCase('id-ID').includes(query))
        && (!location.value || machine.location === location.value);
}));
const visibleSelectedCount = computed(() => filteredMachines.value.filter((machine) => payload.value.selected_machine_ids.includes(machine.id)).length);
const locations = computed(() => [...new Set(props.value.machines.map((value) => value.location).filter((value): value is string => Boolean(value)))]);
const selectedMachines = computed(() => props.value.machines.filter((machine) => payload.value.selected_machine_ids.includes(machine.id)));
const activeMachine = computed(() => selectedMachines.value.find((machine) => machine.id === activeMachineId.value) ?? selectedMachines.value[0] ?? null);
const activeParts = computed(() => activeMachine.value ? payload.value.parts[String(activeMachine.value.id)] ?? [] : []);
const activePart = computed(() => activeParts.value.find((part) => part.id === activePartId.value) ?? activeParts.value[0] ?? null);
const activeStandards = computed(() => activePart.value ? payload.value.standards[activePart.value.id] ?? [] : []);
const copySourceMachines = computed(() => selectedMachines.value.filter((machine) => machine.id !== activeMachine.value?.id));
const copySourceParts = computed(() => payload.value.parts[String(copySourceMachineId.value)] ?? []);
const copyPartOptions = computed(() => copySourceParts.value.map((part, index) => ({ title: part.name.trim() || `Part ${index + 1}`, value: part.id })));

if (activePartId.value === null) activePartId.value = activeParts.value[0]?.id ?? null;
const activeMachineProgress = computed(() => {
    if (!activeMachine.value) return 'Belum ada mesin dipilih';
    const count = activeParts.value.reduce((sum, part) => sum + (payload.value.standards[part.id]?.length ?? 0), 0);
    return `${activeParts.value.length} part · ${count} standard`;
});
const nextPmDate = computed(() => {
    const impact = preview.value?.impact as Record<string, unknown> | undefined;
    const previewDates = [...(Array.isArray(impact?.created) ? impact.created : []), ...(Array.isArray(impact?.retained) ? impact.retained : [])]
        .filter((date): date is string => typeof date === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(date))
        .sort();
    const nextDate = previewDates[0] ?? (props.value.isEdit ? null : dates.value[0] ?? null);
    return nextDate ? formatDateOnly(nextDate) : null;
});
const startDateLabel = computed(() => payload.value.schedule.operational_from ? formatDateOnly(payload.value.schedule.operational_from) : '');
const machineNavigation = computed(() => selectedMachines.value.map((machine) => {
    const machineParts = payload.value.parts[String(machine.id)] ?? [];
    const machineStandards = machineParts.reduce((sum, part) => sum + (payload.value.standards[part.id]?.length ?? 0), 0);

    return {
        id: machine.id,
        title: machine.name,
        subtitle: `${machine.code} · ${machine.location || 'Lokasi belum diatur'}`,
        meta: `${machineParts.length} part · ${machineStandards} standard`,
        complete: machineParts.length > 0 && machineParts.every((part) => part.name.trim() !== ''),
    };
}));
const partOptions = computed(() => activeParts.value.map((part, index) => ({ title: part.name.trim() || `Part ${index + 1}`, value: part.id })));
const monthlyDayItems = Array.from({ length: 31 }, (_, index) => ({ title: String(index + 1), value: index + 1 }));
const previewCounts = computed<Record<string, number>>(() => {
    const counts = preview.value?.counts;
    return counts && typeof counts === 'object' ? counts as Record<string, number> : {};
});
const reviewWarnings = computed(() => {
    const warnings: { type: 'warning' | 'error'; title: string; text: string }[] = [];
    const removed = Number(previewCounts.value.removed ?? 0);
    const protectedCount = Number(previewCounts.value.protected ?? 0);
    const conflict = Number(previewCounts.value.conflict ?? 0);

    if (removed > 0) warnings.push({ type: 'warning', title: 'Jadwal akan dihapus', text: `${removed} jadwal mendatang akan dihapus karena tidak sesuai dengan pola jadwal baru.` });
    if (protectedCount > 0) warnings.push({ type: 'warning', title: 'Jadwal terlindungi', text: `${protectedCount} jadwal terlindungi tidak akan diubah. Perubahan yang berbenturan dengan jadwal ini tidak dapat diterapkan.` });
    if (conflict > 0) warnings.push({ type: 'error', title: 'Konflik jadwal', text: `${conflict} tanggal berbenturan dengan jadwal atau data histori yang dilindungi. Sesuaikan jadwal sebelum menerapkan.` });

    return warnings;
});

const frequencySummary = computed(() => formatSchedulePattern(payload.value.schedule));
const scheduleDate = computed(() => localDateFromInput(payload.value.schedule.operational_from));
const scheduleItems = [
    { title: 'Harian', value: 'daily' },
    { title: 'Mingguan', value: 'weekly' },
    { title: 'Bulanan', value: 'monthly' },
];
const standardTypeItems = [
    { title: 'Pemeriksaan & tindakan', value: 'action' },
    { title: 'Pengukuran target', value: 'number' },
    { title: 'Rentang pengukuran', value: 'range' },
];
const statusItems = [{ title: 'Aktif', value: '1' }, { title: 'Nonaktif', value: '0' }];
function setWeeklyDays(value: unknown): void {
    payload.value.schedule.weekly_days = Array.isArray(value)
        ? value.map(Number).filter((day) => Number.isInteger(day) && day >= 0 && day <= 6)
        : [];
}

function setMonthlyDay(value: unknown): void {
    const day = Number(value);
    payload.value.schedule.monthly_day = Number.isInteger(day) && day >= 1 && day <= 31 ? day : null;
}

function setStandardFlag(row: Record<string, unknown>, key: 'is_required' | 'is_active', value: unknown): void {
    row[key] = Boolean(value);
}

watch(selectedMachines, (machines) => {
    if (!machines.some((machine) => machine.id === activeMachineId.value)) {
        activeMachineId.value = machines[0]?.id ?? null;
    }
    if (!activeParts.value.some((part) => part.id === activePartId.value)) {
        activePartId.value = activeParts.value[0]?.id ?? null;
    }
});

function selectAllFilteredMachines(): void {
    for (const machine of filteredMachines.value) toggleMachine(machine.id, true);
}

function clearFilteredMachines(): void {
    const visibleIds = new Set(filteredMachines.value.map((machine) => machine.id));
    for (const machineId of visibleIds) toggleMachine(machineId, false);
}

function editPartStandards(machineId: number, partId: string): void {
    setActiveMachine(machineId);
    activePartId.value = partId;
    setStep(4);
}

function setActiveMachine(value: unknown): void {
    if (value === null || value === undefined || value === '') {
        activeMachineId.value = selectedMachines.value[0]?.id ?? null;
        activePartId.value = activeParts.value[0]?.id ?? null;
        return;
    }
    const machineId = Number(value);
    if (!Number.isInteger(machineId) || !payload.value.selected_machine_ids.includes(machineId)) return;
    activeMachineId.value = machineId;
    activePartId.value = payload.value.parts[String(machineId)]?.[0]?.id ?? null;
}

function setActivePart(value: unknown): void {
    activePartId.value = typeof value === 'string' ? value : null;
}


/**
 * Membaca anggota Action dari katalog untuk ringkasan review. Pilihan yang
 * sudah tidak dikenal tetap tampil ramah tanpa membocorkan ID database.
 */
function actionGroups(row: unknown): { condition: string[]; conditionEntries: { label: string; assessment: string | null }[]; maintenance: string[] } {
    return groupStandardActions(row as Record<string, unknown>, actionCatalog.value);
}

/**
 * Menampilkan penilaian dengan istilah yang sama seperti editor Standard.
 * Nilai kosong tetap terlihat sebagai belum diatur, bukan disembunyikan.
 */
function assessmentLabel(assessment: string | null): string {
    if (assessment === 'Memenuhi') return 'Memenuhi (OK)';
    if (assessment === 'Tidak memenuhi') return 'Tidak memenuhi (NG)';

    return 'Belum diatur';
}

function assessmentClass(assessment: string | null): string {
    if (assessment === 'Memenuhi') return 'text-prime-success';
    if (assessment === 'Tidak memenuhi') return 'text-prime-danger';

    return 'text-prime-muted';
}

function standardSummary(row: Record<string, unknown>): string {
    return candidateStandardSummary(row, actionCatalog.value);
}

function partStandardCount(partId: string): number {
    return payload.value.standards[partId]?.length ?? 0;
}

function machineStandardCount(machineId: number): number {
    return (payload.value.parts[String(machineId)] ?? []).reduce((sum, part) => sum + partStandardCount(part.id), 0);
}

function rangeGuidance(row: Record<string, unknown>): string {
    return candidateRangeGuidance(row);
}

function isPartEditing(partId: string): boolean {
    return editingPartIds.value[partId] === true;
}

function openPartEditor(partId: string): void {
    editingPartIds.value = { ...editingPartIds.value, [partId]: true };
}

function togglePartEditor(partId: string): void {
    editingPartIds.value = { ...editingPartIds.value, [partId]: !isPartEditing(partId) };
}

function setScheduleDate(value: unknown): void {
    payload.value.schedule.operational_from = dateOnlyFromInput(value);
}

function normalizePayload(input: unknown): WizardPayload {
    const value = (input && typeof input === 'object' ? input : {}) as Partial<WizardPayload>;
    const schedule = value.schedule ?? {} as WizardPayload['schedule'];
    return {
        selected_machine_ids: Array.isArray(value.selected_machine_ids) ? value.selected_machine_ids.map(Number) : [],
        parts: value.parts && !Array.isArray(value.parts) ? value.parts : {},
        standards: withCandidateStandardDraftKeys(normalizeCandidateStandards(value.standards)),
        schedule: {
            frequency_type: schedule.frequency_type ?? '',
            weekly_days: schedule.weekly_days ?? [],
            monthly_day: schedule.monthly_day ?? null,
            operational_from: schedule.operational_from ?? '',
            start_date: schedule.start_date ?? null,
            generate_until: schedule.generate_until ?? null,
        },
    };
}

function errorStepFor(errors: Record<string, unknown>): number {
    return candidateErrorStep(errors);
}

function errorStep(): number {
    return errorStepFor(page.props.errors ?? {}) || 1;
}

function setStep(next: number): void {
    if (applyBusy.value) return;
    step.value = Math.max(1, Math.min(6, next));
    if (step.value === 6 && props.value.isEdit) void loadPreview();
}

/** Menandai langkah wizard yang bermasalah; key mengikuti pemetaan candidateErrorStep. */
function setWizardError(key: string, message: string): void {
    (form.setError as unknown as (field: string, value: string) => void)(key, message);
}
function next(): void {
    if (applyBusy.value) return;
    if (step.value === 2 && payload.value.selected_machine_ids.length === 0) {
        setWizardError('wizard_payload', 'Pilih minimal satu mesin.');
        return;
    }
    if (step.value === 3 && payload.value.selected_machine_ids.some((id) => !(payload.value.parts[String(id)] ?? []).length || payload.value.parts[String(id)].some((part) => !part.name.trim()))) {
        setWizardError('parts', 'Setiap mesin harus memiliki minimal satu part dengan nama.');
        return;
    }
    if (step.value === 5 && (!payload.value.schedule.frequency_type
        || (!payload.value.schedule.operational_from && !props.value.isEdit)
        || (payload.value.schedule.frequency_type === 'weekly' && payload.value.schedule.weekly_days.length === 0)
        || (payload.value.schedule.frequency_type === 'monthly' && payload.value.schedule.monthly_day === null))) {
        setWizardError('schedule', 'Pilih frekuensi, rincian jadwal, dan tanggal mulai.');
        return;
    }
    if (step.value === 4 && payload.value.selected_machine_ids.some((id) => (payload.value.parts[String(id)] ?? []).some((part) => {
        const rows = payload.value.standards[part.id] ?? [];

        return rows.length === 0 || rows.some((row) => !String(row.name ?? '').trim() || !['action', 'number', 'range'].includes(String(row.input_type ?? '')));
    }))) {
        setWizardError('standards', 'Lengkapi nama dan tipe setiap standard.');
        return;
    }
    form.clearErrors();
    setStep(step.value + 1);
}

function toggleMachine(id: number, checked: boolean): void {
    if (applyBusy.value) return;
    const key = String(id);
    payload.value.selected_machine_ids = checked
        ? [...new Set([...payload.value.selected_machine_ids, id])]
        : payload.value.selected_machine_ids.filter((value) => value !== id);
    if (checked && !payload.value.parts[key]) {
        const partId = newPartId(id);
        payload.value.parts[key] = [{ id: partId, name: '', description: '' }];
        payload.value.standards[partId] = [newStandard()];
        openPartEditor(partId);
    }
    if (!checked) {
        for (const part of payload.value.parts[key] ?? []) {
            delete payload.value.standards[part.id];
        }
        delete payload.value.parts[key];
    }
    if (payload.value.selected_machine_ids.length) form.clearErrors('wizard_payload');
}

function newPartId(machineId: number): string {
    return `${machineId}-${globalThis.crypto.randomUUID()}`;
}

function duplicatePart(machineId: number, sourcePartId: string): void {
    if (applyBusy.value) return;
    const rows = payload.value.parts[String(machineId)] ?? [];
    const source = rows.find((part) => part.id === sourcePartId);
    if (!source) return;

    const copy = duplicateCandidatePart(toRaw(source), toRaw(payload.value.standards[sourcePartId] ?? []), toRaw(rows), newPartId(machineId));
    rows.push(copy.part);
    payload.value.standards[copy.part.id] = copy.standards;
    openPartEditor(copy.part.id);
}

/**
 * Menyalin konfigurasi Part ke mesin terpilih lain tanpa membawa identitas
 * tersimpan. Nama Part dibuat unik pada mesin tujuan dan setiap Standard
 * mendapat draftKey baru agar draft kedua mesin tidak berbagi state.
 */
function copyPartToMachine(sourceMachineId: number, sourcePartId: string, targetMachineId: number): string | null {
    if (applyBusy.value || sourceMachineId === targetMachineId) return null;
    const source = (payload.value.parts[String(sourceMachineId)] ?? []).find((part) => part.id === sourcePartId);
    if (!source) return null;

    const targetRows = payload.value.parts[String(targetMachineId)] ??= [];
    const copy = duplicateCandidatePart(
        toRaw(source),
        toRaw(payload.value.standards[sourcePartId] ?? []),
        toRaw(targetRows),
        newPartId(targetMachineId),
    );
    targetRows.push(copy.part);
    payload.value.standards[copy.part.id] = copy.standards;
    activePartId.value = copy.part.id;
    openPartEditor(copy.part.id);

    return copy.part.id;
}

function openCopyPartDialog(): void {
    if (!activeMachine.value || !copySourceMachines.value.length) return;
    copySourceMachineId.value = copySourceMachines.value[0].id;
    copySourcePartId.value = payload.value.parts[String(copySourceMachineId.value)]?.[0]?.id ?? null;
    copyPartOpen.value = true;
}

function setCopySourceMachine(value: unknown): void {
    copySourceMachineId.value = typeof value === 'number' ? value : null;
    copySourcePartId.value = payload.value.parts[String(copySourceMachineId.value)]?.[0]?.id ?? null;
}

function copyPartFromMachine(): void {
    if (!activeMachine.value || copySourceMachineId.value === null || !copySourcePartId.value) return;
    if (copyPartToMachine(copySourceMachineId.value, copySourcePartId.value, activeMachine.value.id) === null) return;
    copyPartOpen.value = false;
    copySourceMachineId.value = null;
    copySourcePartId.value = null;
}

function addPart(machineId: number): void {
    if (applyBusy.value) return;
    const key = String(machineId);
    payload.value.parts[key] ??= [];
    const id = newPartId(machineId);
    payload.value.parts[key].push({ id, name: '', description: '' });
    payload.value.standards[id] = [newStandard()];
    activePartId.value = id;
    openPartEditor(id);
}
function removePart(machineId: number, partId: string): void {
    if (applyBusy.value) return;
    const rows = payload.value.parts[String(machineId)] ?? [];
    if (rows.length < 2) return;
    payload.value.parts[String(machineId)] = rows.filter((part) => part.id !== partId);
    delete payload.value.standards[partId];
    const remainingEditors = { ...editingPartIds.value };
    delete remainingEditors[partId];
    editingPartIds.value = remainingEditors;
}

function newStandard(): Record<string, unknown> {
    return { name: '', input_type: '', action_options: [], is_required: true, is_active: true, draftKey: createCandidateStandardDraftKey() };
}

function standardMembers(row: unknown): ChecksheetActionMember[] {
    const members = (row as Record<string, unknown>).action_members;
    return Array.isArray(members) ? members as ChecksheetActionMember[] : [];
}
function updateStandardMembers(row: unknown, members: ChecksheetActionMember[]): void {
    const standard = row as Record<string, unknown>;
    standard.selection_mode = 'contextual';
    standard.action_members = members.map((member) => ({ id: Number(member.id), semantic_code: member.semantic_code }));
    delete standard.action_ids;
    standard.action_options = [];
}


async function loadConditionPresets(): Promise<void> {
    presetsLoading.value = true;
    try {
        const url = new URL(props.value.presetIndexUrl, window.location.origin);
        const allPresets: import('../../../types').ChecksheetCandidatePreset[] = [];
        let pageNumber = 1;
        let lastPage = 1;

        do {
            url.searchParams.set('page', String(pageNumber));
            const response = await fetch(url, { headers: { Accept: 'application/json' } });
            const result = await responseJson(response);
            if (!response.ok || !Array.isArray(result?.data)) {
                status.value = 'Preset tidak dapat dimuat. Silakan muat ulang halaman.';
                return;
            }
            allPresets.push(...result.data
                .filter((preset) => preset && typeof preset === 'object' && preset.is_active === true)
                .map((preset) => preset as import('../../../types').ChecksheetCandidatePreset));
            const reportedLastPage = result.last_page;
            lastPage = typeof reportedLastPage === 'number' && Number.isInteger(reportedLastPage) && reportedLastPage > pageNumber
                ? reportedLastPage
                : pageNumber;
            pageNumber++;
        } while (pageNumber <= lastPage);

        presets.value = allPresets;
    } catch {
        status.value = 'Preset tidak dapat dimuat. Silakan muat ulang halaman.';
    } finally {
        presetsLoading.value = false;
    }
}

void loadConditionPresets();

function addStandard(partId: string): void {
    if (applyBusy.value) return;
    payload.value.standards[partId] ??= [];
    payload.value.standards[partId].push({ ...newStandard(), input_type: 'number', target_value: '', unit: '' });
}

function duplicateStandard(partId: string, index: number): void {
    if (applyBusy.value) return;
    const rows = payload.value.standards[partId] ?? [];
    const source = rows[index] as Record<string, unknown> | undefined;
    if (!source) return;

    rows.splice(index + 1, 0, duplicateCandidateStandard(toRaw(source), toRaw(rows)));
}

function addCreatedAction(action: import('../../../types').ChecksheetCandidateAction): void {
    if (!actionCatalog.value.some((candidate) => candidate.id === action.id)) {
        actionCatalog.value = [...actionCatalog.value, action].sort((left, right) => left.action_label.localeCompare(right.action_label));
    }
}


function removeStandard(partId: string, index: number): void {
    if (applyBusy.value) return;
    const rows = payload.value.standards[partId] ?? [];
    if (rows.length <= 1) return;
    rows.splice(index, 1);
}

function setStandardType(partId: string, index: number, type: string): void {
    if (applyBusy.value) return;
    const row = payload.value.standards[partId][index] as Record<string, unknown>;
    Object.assign(row, { input_type: type, action_options: [] });
    delete row.action_ids;
    delete row.action_members;
    delete row.selection_mode;
    if (type === 'action') {
        row.selection_mode = 'contextual';
        row.action_members = [];
    }
    delete row.target_value;
    delete row.min_value;
    delete row.max_value;
}

/**
 * Draft menyimpan nilai numerik sebagai string agar input kosong dapat
 * dibedakan dari nol; VNumberInput memakai number|null.
 */
function decimalValue(row: unknown, key: 'target_value' | 'min_value' | 'max_value'): number | null {
    const raw = (row as Record<string, unknown>)[key];
    if (typeof raw === 'number' && Number.isFinite(raw)) return raw;
    if (typeof raw === 'string' && raw.trim() !== '' && Number.isFinite(Number(raw))) return Number(raw);

    return null;
}

function setDecimalValue(row: unknown, key: 'target_value' | 'min_value' | 'max_value', value: unknown): void {
    (row as Record<string, unknown>)[key] = typeof value === 'number' && Number.isFinite(value) ? String(value) : '';
}

function setUnit(row: unknown, value: unknown): void {
    (row as Record<string, unknown>).unit = typeof value === 'string' ? value : '';
}

/** Peringatan awal di UI; batas tetap divalidasi ulang oleh server. */
function boundaryInvalid(row: unknown): boolean {
    const min = decimalValue(row, 'min_value');
    const max = decimalValue(row, 'max_value');

    return min !== null && max !== null && min > max;
}

function serialize(): string {
    return JSON.stringify({
        ...payload.value,
        standards: serializeCandidateStandards(payload.value.standards),
    });
}

let previewRequestId = 0;

function invalidatePreview(): void {
    previewRequestId++;
    previewDraftSnapshot.value = null;
    preview.value = null;
    previewBusy.value = false;
    status.value = '';
}
// Token hanya berlaku untuk jadwal dan status tujuan yang ditinjau bersama.
watch(previewDraft, invalidatePreview, { flush: 'sync' });

function submit(payloadSnapshot = serialize()): void {
    if (applyBusy.value || form.processing) return;
    if (props.value.isEdit && scheduleApprovalRequired.value) {
        status.value = newMachineSelected.value
            ? 'Mesin baru dan jadwal harus ditinjau serta diterapkan sebelum checksheet disimpan.'
            : 'Perubahan jadwal harus ditinjau dan diterapkan sebelum checksheet disimpan.';
        setStep(6);
        return;
    }
    form.wizard_payload = payloadSnapshot;
    const options = { preserveScroll: true };
    if (props.value.isEdit) {
        form.put(props.value.submitUrl, options);
        return;
    }
    form.post(props.value.submitUrl, options);
}

let datesRequestId = 0;
async function refreshDates(): Promise<void> {
    const requestId = ++datesRequestId;
    dates.value = [];
    scheduleDatesError.value = '';
    const schedule = payload.value.schedule;
    if (!schedule.frequency_type || !schedule.operational_from) return;

    try {
        const response = await fetch(props.value.scheduleDatesUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
            body: JSON.stringify({ wizard_payload: schedule }),
        });
        const result = await responseJson(response);
        if (requestId !== datesRequestId) return;
        if (!response.ok || !result || !Array.isArray(result.dates)) {
            scheduleDatesError.value = 'Tanggal PM belum dapat dimuat. Coba lagi.';
            return;
        }
        dates.value = result.dates.filter((date): date is string => typeof date === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(date));
        scheduleDatesError.value = '';
    } catch {
        if (requestId === datesRequestId) scheduleDatesError.value = 'Tanggal PM belum dapat dimuat. Coba lagi.';
    }
}

watch(() => JSON.stringify(payload.value.schedule), () => void refreshDates(), { immediate: true });

async function responseJson(response: Response): Promise<Record<string, unknown> | null> {
    if (!(response.headers.get('content-type') ?? '').includes('application/json')) return null;
    try { return await response.json() as Record<string, unknown>; } catch { return null; }
}

async function loadPreview(): Promise<void> {
    if (!props.value.previewUrl || !props.value.applyUrl) return;

    const draft = previewDraft.value;
    previewDraftSnapshot.value = draft;
    const requestId = ++previewRequestId;
    preview.value = null;
    previewBusy.value = true;
    status.value = 'Memuat pratinjau perubahan jadwal…';

    const isCurrentRequest = (): boolean => requestId === previewRequestId && draft === previewDraft.value;

    try {
        const response = await fetch(props.value.previewUrl, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() }, body: JSON.stringify(draft) });
        const result = await responseJson(response);
        if (!isCurrentRequest()) return;
        if (!response.ok || !result) throw new Error('Pratinjau tidak dapat dimuat. Silakan coba kembali.');

        preview.value = result;
        const state = String(result.status ?? '');
        status.value = state === 'conflict' ? 'Ada konflik dengan jadwal atau data histori yang dilindungi; perubahan jadwal tidak dapat diterapkan.' : state === 'unresolved' ? 'Jadwal lama belum memiliki tanggal awal operasional; perubahan jadwal tidak akan disinkronkan.' : state === 'zero' ? 'Tidak ada perubahan jadwal baru; konfigurasi tetap dapat disimpan setelah pratinjau ditinjau.' : 'Pratinjau terbaru siap ditinjau.';
        if (applyStatus.value) applyStatus.value = 'Pratinjau diperbarui karena kondisi jadwal berubah. Tinjau kembali sebelum menerapkan.';
    } catch (error) {
        if (isCurrentRequest()) status.value = error instanceof Error ? error.message : 'Pratinjau tidak dapat dimuat.';
    } finally {
        if (isCurrentRequest()) previewBusy.value = false;
    }
}

async function applySchedule(): Promise<void> {
    if (step6Action.value.mode !== 'apply' || step6Action.value.disabled) return;

    const draft = previewDraftSnapshot.value;
    const token = preview.value?.token;
    if (! props.value.applyUrl || draft === null || draft !== previewDraft.value || typeof token !== 'string' || ! token) return;

    applyBusy.value = true;
    form.clearErrors();
    applyStatus.value = '';
    try {
        const requestBody = { ...buildCandidateApplyRequest(form, draft.wizard_payload, token), is_active: draft.is_active };
        const response = await fetch(props.value.applyUrl, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() }, body: JSON.stringify(requestBody) });
        const result = await responseJson(response);
        if (response.status === 422) {
            const validationErrors = result?.errors;
            const firstMessage = validationErrors && typeof validationErrors === 'object'
                ? Object.values(validationErrors).flat().find((message): message is string => typeof message === 'string')
                : undefined;
            const message = firstMessage ?? 'Data master tidak dapat disimpan. Periksa kembali input checksheet.';
            form.setError('wizard_payload', message);
            applyStatus.value = message;
            return;
        }
        if (response.status === 409) {
            applyStatus.value = 'Jadwal berubah sejak pratinjau dibuat; pratinjau diperbarui. Tinjau kembali sebelum menerapkan.';
            await loadPreview();
            return;
        }
        if (!response.ok || result?.status !== 'applied') throw new Error('Jadwal belum dapat diterapkan. Periksa kembali dampak jadwal.');
        if (draft !== previewDraft.value) {
            applyStatus.value = 'Data berubah selama penerapan jadwal. Preview baru diperlukan sebelum menyimpan.';
            invalidatePreview();
            return;
        }
        if (!props.value.showUrl) throw new Error('Halaman checksheet tidak tersedia setelah penerapan jadwal.');
        router.visit(props.value.showUrl);
    } catch (error) {
        applyStatus.value = error instanceof Error ? error.message : 'Penerapan jadwal gagal.';
    } finally {
        applyBusy.value = false;
    }
}

function preventNavigationDuringApply(event: MouseEvent): void {
    if (applyBusy.value) event.preventDefault();
}

function runStep6Primary(): void {
    if (step6Action.value.mode === 'apply') void applySchedule();
}

function csrf(): string { return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? ''; }
</script>

<template>
    <AppShell :auth="props.auth" :manage-ai="props.manageAi" :notification-endpoints="props.notificationEndpoints">
        <Head :title="props.isEdit ? 'Ubah checksheet' : 'Buat checksheet'" />
        <section class="mx-auto max-w-5xl space-y-6" aria-labelledby="checksheet-title">
            <header class="flex flex-wrap items-start justify-between gap-4">
                <PageHeader id="checksheet-title" :title="props.isEdit ? 'Ubah checksheet' : 'Buat checksheet'" description="Atur mesin, pemeriksaan, dan jadwal PM." eyebrow="PM Management / Master" />
                <VBtn :href="props.indexUrl" variant="outlined" class="bg-prime-surface border-prime-border wizard-secondary" :disabled="applyBusy" @click="preventNavigationDuringApply">Kembali ke daftar</VBtn>

            </header>
            <p v-if="form.hasErrors" class="rounded-card border border-red-200 bg-red-50 p-4 text-sm text-red-900" role="alert">{{ Object.values(form.errors)[0] }}</p>
            <form class="space-y-4" :inert="applyBusy" @submit.prevent="submit()">
                <div class="rounded-card border border-prime-border bg-white p-4 shadow-level-2 sm:p-6">
                    <div class="mb-3 border-b border-prime-border pb-2">
                        <div class="space-y-1 md:hidden">
                            <p class="text-sm font-medium text-prime-ink">Langkah {{ step }} dari 6 · {{ labels[step - 1] }}</p>
                            <VProgressLinear :model-value="step" :max="6" color="primary" height="6" rounded aria-label="Kemajuan wizard" />
                        </div>
                        <div class="hidden md:block">
                            <VStepper :model-value="step" :items="stepItems" item-value="value" item-props="props" complete-icon="mdi-check" flat hide-actions class="min-w-0 [&_.v-stepper-window]:hidden" @update:model-value="(value) => Number(value) <= step ? setStep(Number(value)) : next()" />
                        </div>
                    </div>
                    <section v-if="step === 1" class="space-y-3" aria-labelledby="step-one-title">
                        <h2 id="step-one-title" class="text-xl font-semibold text-prime-ink">Informasi checksheet</h2>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <VTextField v-model="form.checksheet_code" label="Kode checksheet" required maxlength="50" :error-messages="form.errors.checksheet_code" />
                            <VTextField v-model="form.checksheet_name" label="Nama checksheet" required maxlength="150" :error-messages="form.errors.checksheet_name" />
                        </div>
                        <VTextarea v-model="form.description" label="Deskripsi (opsional)" rows="2" />
                        <VSelect v-model="form.is_active" :items="statusItems" label="Status" class="max-w-sm" />
                    </section>
                    <section v-else-if="step === 2" class="space-y-4" aria-labelledby="step-two-title">
                        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(14rem,1fr)_14rem]">
                            <VTextField v-model="search" label="Cari nama atau kode mesin" prepend-inner-icon="mdi-magnify" hide-details />
                            <VAutocomplete v-model="location" :items="locations" label="Lokasi" clearable hide-details />
                        </div>
                        <VAlert v-if="errors.selected_machine_ids || errors.wizard_payload" type="error" variant="tonal" density="compact">{{ errors.selected_machine_ids || errors.wizard_payload }}</VAlert>
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <VChip color="primary" variant="tonal">{{ payload.selected_machine_ids.length }} mesin dipilih</VChip>
                            <div class="flex flex-wrap gap-2">
                                <VBtn variant="text" :disabled="applyBusy || !filteredMachines.length" @click="selectAllFilteredMachines">Pilih semua hasil ({{ filteredMachines.length }})</VBtn>
                                <VBtn variant="text" color="error" :disabled="applyBusy || !visibleSelectedCount" @click="confirmClearFiltered = true">Batalkan pilihan hasil ({{ visibleSelectedCount }})</VBtn>
                            </div>
                        </div>
                        <VList v-if="filteredMachines.length" lines="two" select-strategy="leaf" class="rounded-card border border-prime-border">
                            <VListItem v-for="machine in filteredMachines" :key="machine.id" :disabled="applyBusy" @click="toggleMachine(machine.id, !payload.selected_machine_ids.includes(machine.id))">
                                <template #prepend>
                                    <VCheckbox :model-value="payload.selected_machine_ids.includes(machine.id)" :disabled="applyBusy" :aria-label="`Pilih ${machine.name}`" hide-details @click.stop @update:model-value="toggleMachine(machine.id, Boolean($event))" />
                                </template>
                                <VListItemTitle class="whitespace-normal break-words font-semibold">{{ machine.name }}</VListItemTitle>
                                <VListItemSubtitle class="whitespace-normal break-words">{{ machine.code }} · {{ machine.location || 'Lokasi belum diatur' }}</VListItemSubtitle>
                            </VListItem>
                        </VList>
                        <VAlert v-else type="info" variant="tonal" density="compact">Tidak ada mesin yang cocok dengan filter.</VAlert>
                    </section>
                    <section v-else-if="step === 3" class="space-y-4" aria-labelledby="step-three-title">
                        <h2 id="step-three-title" class="text-xl font-semibold text-prime-ink">Atur part</h2>
                        <p v-if="errors.wizard_payload || errors.parts" class="text-sm text-prime-danger" role="alert">{{ errors.wizard_payload || errors.parts }}</p>
                        <div class="grid gap-4" :class="selectedMachines.length > 1 ? 'lg:grid-cols-[18rem_minmax(0,1fr)]' : ''">
                            <ChecksheetMachineNavigator v-if="selectedMachines.length > 1" :model-value="activeMachineId" :items="machineNavigation" label="Pilih mesin" :disabled="applyBusy" @update:model-value="setActiveMachine" />
                            <VCard v-if="activeMachine" variant="outlined">
                                <VCardItem>
                                    <template #title>{{ activeMachine.name }}</template>
                                    <template #subtitle>{{ activeMachine.code }} · {{ activeMachine.location || 'Lokasi belum diatur' }}</template>
                                </VCardItem>
                                <VCardText class="space-y-3">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <p class="text-sm text-prime-muted">{{ activeMachineProgress }}</p>
                                        <div class="flex flex-wrap gap-2">
                                            <VBtn v-if="copySourceMachines.length" color="primary" variant="tonal" prepend-icon="mdi-content-copy" :disabled="applyBusy" @click="openCopyPartDialog">Salin dari mesin lain</VBtn>
                                            <VBtn color="primary" variant="flat" prepend-icon="mdi-plus" :disabled="applyBusy" @click="addPart(activeMachine.id)">Tambah part</VBtn>
                                        </div>
                                    </div>
                                    <VAlert v-if="!activeParts.length" type="info" variant="tonal">Belum ada part. Tambahkan part untuk mulai mengatur pemeriksaan.</VAlert>
                                    <div v-for="(part, index) in activeParts" :key="part.id" class="space-y-3 rounded-card border border-prime-border p-3">
                                        <div class="flex flex-wrap items-center justify-between gap-2">
                                            <div class="min-w-0">
                                                <p class="font-semibold">{{ part.name.trim() || `Part ${index + 1}` }}</p>
                                                <p class="text-sm text-prime-muted">{{ partStandardCount(part.id) }} standard</p>
                                            </div>
                                            <div class="flex flex-wrap gap-1">
                                                <VBtn size="small" variant="text" prepend-icon="mdi-pencil-outline" :disabled="applyBusy" @click="togglePartEditor(part.id)">{{ isPartEditing(part.id) ? 'Tutup' : 'Ubah' }}</VBtn>
                                                <VBtn size="small" color="primary" variant="tonal" prepend-icon="mdi-content-copy" :disabled="applyBusy" @click="duplicatePart(activeMachine.id, part.id)">Duplikasi</VBtn>
                                                <VBtn size="small" variant="text" color="error" :disabled="activeParts.length < 2 || applyBusy" @click="removePart(activeMachine.id, part.id)">Hapus</VBtn>
                                            </div>
                                        </div>
                                        <div v-if="isPartEditing(part.id)" class="grid gap-3 border-t border-prime-border pt-3 sm:grid-cols-2">
                                            <VTextField v-model="part.name" label="Nama part" required maxlength="100" :error-messages="(errors.wizard_payload || errors.parts) && !part.name.trim() ? 'Nama part wajib diisi.' : ''" />
                                            <VTextField v-model="part.description" label="Deskripsi (opsional)" />
                                        </div>
                                    </div>
                                </VCardText>
                            </VCard>
                            <VAlert v-else type="info" variant="tonal">Pilih mesin untuk mengatur part.</VAlert>
                        </div>
                    </section>
                    <section v-else-if="step === 4" class="space-y-4" aria-labelledby="step-four-title">
                        <h2 id="step-four-title" class="text-xl font-semibold text-prime-ink">Atur standard</h2>
                        <p v-if="errors.wizard_payload || errors.standards" class="text-sm text-prime-danger" role="alert">{{ errors.wizard_payload || errors.standards }}</p>
                        <div class="grid gap-4" :class="selectedMachines.length > 1 ? 'lg:grid-cols-[18rem_minmax(0,1fr)]' : ''">
                            <ChecksheetMachineNavigator v-if="selectedMachines.length > 1" :model-value="activeMachineId" :items="machineNavigation" label="Pilih mesin" :disabled="applyBusy" @update:model-value="setActiveMachine" />
                            <VCard v-if="activeMachine && activePart" variant="outlined">
                                <VCardItem>
                                    <template #title>{{ activePart.name || 'Part belum diisi' }}</template>
                                    <template #subtitle>{{ activeMachine.name }} · {{ activeMachine.code }}</template>
                                </VCardItem>
                                <VCardText>
                                    <div class="mb-3 grid gap-2 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end">
                                        <VSelect :model-value="activePartId" :items="partOptions" label="Part" hide-details :disabled="!activeParts.length || applyBusy" @update:model-value="setActivePart" />
                                        <VBtn color="primary" variant="flat" prepend-icon="mdi-plus" :disabled="applyBusy" @click="addStandard(activePart.id)">Tambah standard</VBtn>
                                    </div>
                                    <VExpansionPanels multiple>
                                        <VExpansionPanel v-for="(row, index) in activeStandards" :key="String((row as Record<string, unknown>).draftKey)" :value="String((row as Record<string, unknown>).draftKey)">
                                            <VExpansionPanelTitle>
                                                <div class="min-w-0 flex-1 pr-3">
                                                    <p class="break-words font-semibold">{{ (row as Record<string, unknown>).name || `Standard ${index + 1}` }}</p>
                                                    <p class="break-words text-sm text-prime-muted">{{ standardSummary(row as Record<string, unknown>) }}</p>
                                                </div>
                                            </VExpansionPanelTitle>
                                            <VExpansionPanelText>
                                                <div class="space-y-3">
                                                    <div class="grid gap-3 sm:grid-cols-2">
                                                        <VTextField v-model="(row as Record<string, unknown>).name" label="Nama standard" required maxlength="150" />
                                                        <VSelect :model-value="(row as Record<string, unknown>).input_type" :items="standardTypeItems" label="Tipe" clearable @update:model-value="setStandardType(activePart.id, index, String($event ?? ''))" />
                                                    </div>
                                                    <div class="flex flex-wrap items-center gap-2">
                                                        <VCheckbox :model-value="Boolean((row as Record<string, unknown>).is_required)" label="Wajib diisi" hide-details @update:model-value="setStandardFlag(row as Record<string, unknown>, 'is_required', $event)" />
                                                        <VCheckbox :model-value="Boolean((row as Record<string, unknown>).is_active)" label="Aktif" hide-details @update:model-value="setStandardFlag(row as Record<string, unknown>, 'is_active', $event)" />
                                                        <VSpacer />
                                                        <VBtn size="small" color="primary" variant="tonal" :disabled="applyBusy" @click="duplicateStandard(activePart.id, index)">Duplikasi</VBtn>
                                                        <VBtn size="small" variant="text" color="error" :disabled="activeStandards.length < 2 || applyBusy" @click="removeStandard(activePart.id, index)">Hapus</VBtn>
                                                    </div>
                                                    <div v-if="(row as Record<string, unknown>).input_type === 'action'" class="space-y-3">
                                                        <ChecksheetStandardEditor v-if="(row as Record<string, unknown>).selection_mode === 'contextual'" :members="standardMembers(row)" :catalog="actionCatalog" :presets="presets" :presets-loading="presetsLoading" :action-store-url="props.actionStoreUrl" :disabled="applyBusy" @action-created="addCreatedAction" @update:members="updateStandardMembers(row, $event)" />
                                                        <template v-else>
                                                            <VSelect v-model="(row as Record<string, unknown>).selection_mode" :items="[{ title: 'Satu pilihan', value: 'single' }, { title: 'Beberapa pilihan', value: 'multiple' }]" label="Mode pilihan" />
                                                            <VAlert v-if="!Array.isArray((row as Record<string, unknown>).action_ids) && ((row as Record<string, unknown>).action_options as string[] | undefined)?.length" type="info" variant="tonal">Opsi lama tetap tersimpan: {{ ((row as Record<string, unknown>).action_options as string[]).join(', ') }}</VAlert>
                                                            <VAlert v-if="selectedActionIds(row).some((id) => !actionById.has(id))" type="warning" variant="tonal">Sebagian pilihan tidak tersedia. Pilihan lama tetap dipertahankan.</VAlert>
                                                            <VCheckbox v-for="action in actionCatalog" :key="action.id" :model-value="selectedActionIds(row).includes(Number(action.id))" :disabled="(!action.is_active && !selectedActionIds(row).includes(Number(action.id))) || applyBusy" :label="`${action.action_label}${action.is_active ? '' : ' — Tidak aktif'}`" hide-details @update:model-value="toggleAction(row, Number(action.id), Boolean($event))" />
                                                            <VAlert v-if="!actionCatalog.length" type="info" variant="tonal">Belum ada pilihan tindakan yang tersedia.</VAlert>
                                                        </template>
                                                    </div>
                                                    <div v-else-if="(row as Record<string, unknown>).input_type === 'number'" class="grid gap-3 sm:grid-cols-2">
                                                        <VNumberInput :model-value="decimalValue(row, 'target_value')" label="Nilai target" variant="outlined" :step="0.01" :precision="2" @update:model-value="setDecimalValue(row, 'target_value', $event)" />
                                                        <VTextField :model-value="String((row as Record<string, unknown>).unit ?? '')" label="Satuan (opsional)" maxlength="30" @update:model-value="setUnit(row, $event)" />
                                                    </div>
                                                    <div v-else-if="(row as Record<string, unknown>).input_type === 'range'" class="space-y-2">
                                                        <div class="grid gap-3 sm:grid-cols-2">
                                                            <VNumberInput :model-value="decimalValue(row, 'min_value')" label="Batas minimum" variant="outlined" :step="0.01" :precision="2" @update:model-value="setDecimalValue(row, 'min_value', $event)" />
                                                            <VNumberInput :model-value="decimalValue(row, 'max_value')" label="Batas maksimum" variant="outlined" :step="0.01" :precision="2" @update:model-value="setDecimalValue(row, 'max_value', $event)" />
                                                        </div>
                                                        <VTextField :model-value="String((row as Record<string, unknown>).unit ?? '')" label="Satuan (opsional)" maxlength="30" @update:model-value="setUnit(row, $event)" />
                                                        <VAlert v-if="boundaryInvalid(row)" type="warning" variant="tonal" density="compact" role="alert">Batas minimum tidak boleh melebihi batas maksimum.</VAlert>
                                                        <p v-if="rangeGuidance(row as Record<string, unknown>)" class="text-sm text-prime-muted">{{ rangeGuidance(row as Record<string, unknown>) }}</p>
                                                    </div>
                                                </div>
                                            </VExpansionPanelText>
                                        </VExpansionPanel>
                                    </VExpansionPanels>
                                    <VAlert v-if="!activeStandards.length" class="mt-3" type="info" variant="tonal">Tambahkan standard untuk part ini.</VAlert>
                                </VCardText>
                            </VCard>
                            <VAlert v-else type="info" variant="tonal">Pilih mesin dan part untuk mengatur standard.</VAlert>
                        </div>
                    </section>
                    <section v-else-if="step === 5" class="space-y-4" aria-labelledby="step-five-title">
                        <h2 id="step-five-title" class="text-xl font-semibold text-prime-ink">Atur jadwal PM</h2>
                        <p v-if="errors.wizard_payload || errors.schedule" class="text-sm text-prime-danger" role="alert">{{ errors.wizard_payload || errors.schedule }}</p>
                        <VSelect v-model="payload.schedule.frequency_type" :items="scheduleItems" label="Frekuensi" clearable />
                        <div v-if="payload.schedule.frequency_type === 'weekly'" class="space-y-2">
                            <p class="text-sm font-medium">Hari pelaksanaan</p>
                            <div class="flex flex-wrap gap-2">
                                <VBtn v-for="day in weeklyDays" :key="day.id" size="small" :variant="payload.schedule.weekly_days.includes(day.id) ? 'flat' : 'outlined'" :color="payload.schedule.weekly_days.includes(day.id) ? 'primary' : undefined" :aria-pressed="payload.schedule.weekly_days.includes(day.id)" @click="setWeeklyDays(payload.schedule.weekly_days.includes(day.id) ? payload.schedule.weekly_days.filter((selected) => selected !== day.id) : [...payload.schedule.weekly_days, day.id])">{{ day.label }}</VBtn>
                            </div>
                        </div>
                        <VSelect v-if="payload.schedule.frequency_type === 'monthly'" :model-value="payload.schedule.monthly_day" :items="monthlyDayItems" label="Tanggal dalam bulan" clearable @update:model-value="setMonthlyDay" />
                        <VDateInput :model-value="scheduleDate" input-format="yyyy-MM-dd" :display-format="formatDateOnly" label="Mulai jadwal" variant="outlined" density="comfortable" prepend-icon="" prepend-inner-icon="mdi-calendar" :error-messages="errors['schedule.operational_from']" @update:model-value="setScheduleDate" />
                        <p v-if="startDateLabel" class="text-sm text-prime-muted">{{ frequencySummary }}<span class="block">Mulai jadwal: {{ startDateLabel }}</span><span v-if="nextPmDate" class="block">Jadwal PM berikutnya: {{ nextPmDate }}</span></p>
                        <VAlert v-if="scheduleDatesError" type="warning" variant="tonal" closable @click:close="scheduleDatesError = ''">{{ scheduleDatesError }}</VAlert>
                    </section>
                    <section v-else class="space-y-4" aria-labelledby="step-six-title">
                        <h2 id="step-six-title" class="text-xl font-semibold text-prime-ink">Periksa & simpan</h2>
                        <VCard variant="outlined">
                            <VCardItem title="Informasi checksheet">
                                <template #append><VBtn size="small" variant="text" prepend-icon="mdi-pencil-outline" @click="setStep(1)">Ubah</VBtn></template>
                            </VCardItem>
                            <VCardText class="grid gap-3 text-sm sm:grid-cols-3">
                                <div>
                                    <p class="text-prime-muted">Nama</p>
                                    <p class="font-medium">{{ form.checksheet_name || '—' }}</p>
                                </div>
                                <div>
                                    <p class="text-prime-muted">Kode</p>
                                    <p class="font-medium">{{ form.checksheet_code || '—' }}</p>
                                </div>
                                <div>
                                    <p class="text-prime-muted">Status</p>
                                    <p class="font-medium">{{ form.is_active === '1' ? 'Aktif' : 'Nonaktif' }}</p>
                                </div>
                                <div v-if="form.description" class="sm:col-span-3">
                                    <p class="text-prime-muted">Deskripsi</p>
                                    <p class="break-words">{{ form.description }}</p>
                                </div>
                            </VCardText>
                        </VCard>
                        <VCard variant="outlined">
                            <VCardItem title="Mesin dan pemeriksaan">
                                <template #subtitle>{{ summary }}</template>
                                <template #append><VBtn size="small" variant="text" prepend-icon="mdi-pencil-outline" @click="setStep(3)">Ubah</VBtn></template>
                            </VCardItem>
                            <VCardText>
                                <VExpansionPanels v-model="reviewExpandedMachineIds" multiple>
                                    <VExpansionPanel v-for="machine in selectedMachines" :key="machine.id" :value="machine.id">
                                        <VExpansionPanelTitle>
                                            <div class="min-w-0 flex-1 pr-3">
                                                <p class="break-words font-semibold">{{ machine.name }}</p>
                                                <p class="break-words text-sm text-prime-muted">{{ machine.code }} · {{ machine.location || 'Lokasi belum diatur' }} · {{ (payload.parts[String(machine.id)] ?? []).length }} part · {{ machineStandardCount(machine.id) }} standard</p>
                                            </div>
                                        </VExpansionPanelTitle>
                                        <VExpansionPanelText>
                                            <div v-for="part in payload.parts[String(machine.id)] ?? []" :key="part.id" class="border-b border-prime-border py-3 last:border-0">
                                                <div class="flex flex-wrap items-center justify-between gap-2">
                                                    <div class="min-w-0">
                                                        <p class="break-words font-semibold">{{ part.name || 'Part belum diisi' }}</p>
                                                        <p v-if="part.description" class="break-words text-sm text-prime-muted">{{ part.description }}</p>
                                                    </div>
                                                    <VBtn size="small" variant="text" @click="editPartStandards(machine.id, part.id)">Ubah standard</VBtn>
                                                </div>
                                                <div v-if="payload.standards[part.id]?.length" class="mt-3 space-y-3">
                                                    <article v-for="standard in payload.standards[part.id]" :key="String(standard.draftKey)" class="space-y-1 border-l-2 border-prime-border pl-3 text-sm">
                                                        <p class="break-words font-medium">{{ standard.name || 'Standard belum bernama' }}</p>
                                                        <template v-if="standard.input_type === 'action'">
                                                            <div class="space-y-1">
                                                                <p class="font-medium">Pilihan kondisi</p>
                                                                <VList v-if="actionGroups(standard as Record<string, unknown>).conditionEntries.length" density="compact" bg-color="transparent" class="py-0">
                                                                    <VListItem v-for="choice in actionGroups(standard as Record<string, unknown>).conditionEntries" :key="`${choice.label}-${choice.assessment ?? 'none'}`" class="min-h-0 px-0 py-1">
                                                                        <div class="flex w-full min-w-0 flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                                                                            <span class="min-w-0 break-words">{{ choice.label }}</span>
                                                                            <span class="shrink-0 text-xs font-medium sm:text-sm" :class="assessmentClass(choice.assessment)">{{ assessmentLabel(choice.assessment) }}</span>
                                                                        </div>
                                                                    </VListItem>
                                                                </VList>
                                                                <p v-else class="text-prime-muted">Tidak ada</p>
                                                            </div>
                                                            <div class="space-y-1">
                                                                <p class="font-medium">Pilihan tindakan</p>
                                                                <p class="break-words">{{ actionGroups(standard as Record<string, unknown>).maintenance.join(', ') || 'Tidak ada' }}</p>
                                                            </div>
                                                        </template>
                                                        <p v-else-if="standard.input_type === 'range'"><span class="font-medium">Rentang pengukuran:</span> {{ String(standard.min_value ?? '—') }}–{{ String(standard.max_value ?? '—') }} {{ String(standard.unit ?? '') }}</p>
                                                        <p v-else-if="standard.input_type === 'number'"><span class="font-medium">Nilai target:</span> {{ String(standard.target_value ?? '—') }} {{ String(standard.unit ?? '') }}</p>
                                                        <p v-else>{{ standardSummary(standard as Record<string, unknown>) }}</p>
                                                    </article>
                                                </div>
                                                <p v-else class="mt-2 text-sm text-prime-muted">Belum ada standard.</p>
                                            </div>
                                        </VExpansionPanelText>
                                    </VExpansionPanel>
                                </VExpansionPanels>
                            </VCardText>
                        </VCard>
                        <VCard variant="outlined">
                            <VCardItem title="Jadwal PM">
                                <template #append><VBtn size="small" variant="text" prepend-icon="mdi-pencil-outline" @click="setStep(5)">Ubah</VBtn></template>
                            </VCardItem>
                            <VCardText class="space-y-1 text-sm">
                                <p>{{ frequencySummary }}</p>
                                <p><span class="font-medium">Mulai jadwal:</span> {{ startDateLabel || 'belum diatur' }}</p>
                                <p v-if="nextPmDate"><span class="font-medium">Jadwal PM berikutnya:</span> {{ nextPmDate }}</p>
                            </VCardText>
                        </VCard>
                        <VAlert v-for="warning in reviewWarnings" :key="warning.title" :type="warning.type" variant="tonal" :title="warning.title">{{ warning.text }}</VAlert>
                        <div v-if="status" class="flex items-center gap-3 rounded-card border border-prime-border p-3 text-sm" role="status">
                            <VProgressCircular v-if="previewBusy" indeterminate size="18" width="2" />
                            <span>{{ status }}</span>
                        </div>
                        <VAlert v-if="applyStatus" type="warning" variant="tonal" role="alert">{{ applyStatus }}</VAlert>
                        <div v-if="props.isEdit && step6Action.mode === 'apply' && (step6Action.reloadVisible || step6Action.reason)" class="space-y-2">
                            <p v-if="step6Action.reason" class="text-sm text-prime-danger" role="alert">{{ step6Action.reason }}</p>
                            <VBtn v-if="step6Action.reloadVisible" variant="tonal" prepend-icon="mdi-refresh" :disabled="previewBusy || applyBusy" @click="loadPreview">Muat ulang pratinjau</VBtn>
                        </div>
                    </section>
                </div>
                <footer class="flex flex-wrap items-center justify-between gap-3">
                    <VBtn variant="outlined" class="bg-prime-surface border-prime-border wizard-secondary" :disabled="step === 1 || applyBusy" @click="setStep(step - 1)">Kembali</VBtn>
                    <div class="flex flex-wrap gap-2">
                        <VBtn v-if="step < 6" color="primary" variant="flat" :disabled="applyBusy" @click="next">Selanjutnya</VBtn>
                        <VBtn v-else-if="step === 6" :type="step6Action.mode === 'apply' ? 'button' : 'submit'" color="primary" variant="flat" :loading="form.processing || applyBusy" :disabled="step6Action.disabled" @click="runStep6Primary">{{ step6Action.label }}</VBtn>
                    </div>
                </footer>
            </form>
        </section>
        <VDialog :model-value="confirmClearFiltered" max-width="480" @update:model-value="confirmClearFiltered = Boolean($event)">
            <VCard>
                <VCardTitle>Batalkan pilihan dari hasil filter?</VCardTitle>
                <VCardText>{{ visibleSelectedCount }} mesin yang sedang tampil akan dilepas. Mesin yang dipilih di luar filter tetap tersimpan.</VCardText>
                <VCardActions>
                    <VSpacer />
                    <VBtn variant="text" @click="confirmClearFiltered = false">Batal</VBtn>
                    <VBtn color="error" variant="text" @click="clearFilteredMachines">Batalkan pilihan</VBtn>
                </VCardActions>
            </VCard>

        </VDialog>
        <VDialog :model-value="copyPartOpen" max-width="520" @update:model-value="copyPartOpen = Boolean($event)">
            <VCard>
                <VCardTitle>Salin dari mesin lain</VCardTitle>
                <VCardText class="space-y-3">
                    <VSelect :model-value="copySourceMachineId" :items="copySourceMachines.map((machine) => ({ title: `${machine.name} · ${machine.code}`, value: machine.id }))" label="Mesin sumber" @update:model-value="setCopySourceMachine" />
                    <VSelect v-model="copySourcePartId" :items="copyPartOptions" label="Part sumber" :disabled="!copyPartOptions.length" />
                    <p v-if="!copyPartOptions.length" class="text-sm text-prime-muted">Mesin sumber belum memiliki part.</p>
                </VCardText>
                <VCardActions class="flex-wrap justify-end">
                    <VBtn variant="text" @click="copyPartOpen = false">Batal</VBtn>
                    <VBtn color="primary" variant="flat" :disabled="!copySourcePartId || applyBusy" @click="copyPartFromMachine">Salin part</VBtn>
                </VCardActions>
            </VCard>
        </VDialog>
    </AppShell>
</template>

<style scoped>
/*
 * Tombol sekunder wizard memakai White Surface dan Divider Ash dari tema.
 * Gaya scoped berada di luar layer CSS Vuetify sehingga latar tombol outlined
 * tidak kembali transparan di atas Cloud Canvas.
 */
.wizard-secondary.v-btn {
    background-color: rgb(var(--v-theme-surface));
    border-color: rgb(var(--v-theme-divider));
}
</style>
