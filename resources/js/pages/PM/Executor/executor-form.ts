import type { ExecutorPart, ExecutorStandard, NotesContract } from '../../../types';


/**
 * Proyeksi progress Standard wajib.
 *
 * `fill` memakai rasio aktual agar track tidak pernah tampak penuh sebelum
 * lengkap, sedangkan `label` dibulatkan ke bawah supaya 199/200 terbaca 99%.
 * Tanpa Standard wajib, halaman menampilkan keterangan khusus dan tidak
 * melakukan pembagian dengan nol.
 */
export interface ExecutorProgress {
    fill: number;
    label: number;
    hasRequired: boolean;
}

export function executorProgress(requiredCount: number, requiredCompleted: number): ExecutorProgress {
    if (requiredCount <= 0) {
        return { fill: 0, label: 0, hasRequired: false };
    }

    const completed = Math.min(Math.max(requiredCompleted, 0), requiredCount);
    if (completed >= requiredCount) {
        return { fill: 100, label: 100, hasRequired: true };
    }

    const ratio = (completed / requiredCount) * 100;

    return { fill: ratio, label: Math.floor(ratio), hasRequired: true };
}

export function assessNumericWarning(standard: ExecutorStandard, rawValue: string): boolean {
    const raw = rawValue.trim();
    if (!raw || !isValidDecimal(raw)) {
        return false;
    }

    const value = Number(raw.replace(',', '.'));
    if (standard.inputType === 'number') {
        return standard.targetValue !== null && Number(value) !== Number(standard.targetValue);
    }

    return standard.inputType === 'range'
        && standard.minValue !== null
        && standard.maxValue !== null
        && (value < Number(standard.minValue) || value > Number(standard.maxValue));
}


export type MaintenanceInput =
    | { state: 'performed'; action_ids: number[] }
    | { state: 'none'; action_ids?: [] }
    | null;

export type ContextualInput = {
    condition_action_id?: number | null;
    maintenance?: MaintenanceInput;
};
/**
 * Kontrak penyimpanan menentukan apakah Standard mendukung catatan Operator.
 * Standard legacy tidak punya identitas catatan per Standard, sehingga frontend
 * tidak boleh mengirim maupun menyimpan standard_notes untuk kontrak tersebut.
 */
export function supportsStandardNote(standard: ExecutorStandard): boolean {
    if (standard.standardNoteSupported !== undefined) {
        return standard.standardNoteSupported;
    }

    // Proyeksi tanpa flag eksplisit: dukungan catatan hanya hadir pada kontrak V2,
    // yang ditandai catatan Standard tersimpan atau blok contextual.
    return standard.standardNote !== null || standard.contextual !== null;
}

/**
 * Editor catatan Standard hanya aktif pada kontrak previous. Pada part_v1
 * catatan hidup satu kali per Part, sehingga Standard tidak boleh menerima
 * editor maupun payload standard_notes baru.
 */
export function canEditStandardNote(
    standard: ExecutorStandard,
    notesContract: NotesContract,
): boolean {
    return notesContract === 'previous' && supportsStandardNote(standard);
}

export interface ExecutorFormState {
    actions: Record<string, string | string[]>;
    contextual: Record<string, ContextualInput>;
    numbers: Record<string, string>;
    cleared: Record<string, boolean>;
    standardNotes: Record<string, string>;
    partNotes: Record<string, string>;
    partNotesSeed: Record<string, string>;
}

/**
 * Catatan Part kembali menjadi bagian state dan payload Vue. Proyeksi backend
 * bersifat sparse: hanya key Part yang berubah yang dikirim, sehingga Part yang
 * tidak diedit Operator tetap mempertahankan catatan historisnya.
 */
export interface ExecutorPayload {
    execution_id: number;
    expected_revision: number;
    execution_action: Record<string, string | string[]>;
    execution_clear: Record<string, '1'>;
    execution_number: Record<string, string>;
    execution_contextual: Record<string, ContextualInput>;
    standard_notes: Record<string, string>;
    part_notes: Record<string, string>;
}
/**
 * Menentukan apakah editor catatan Part dikunci. Pada part_v1 kunci mengikuti
 * ketersediaan Execution Part ID beku, sehingga Part numeric, contextual, dan
 * campuran memiliki aturan yang sama. Pada previous perilaku historis tetap
 * berlaku: Part dengan item contextual beku bersifat read-only, dengan
 * `supportsStandardNote` sebagai penanda Standard V2 dan `selectionMode`
 * sebagai penanda Condition beku.
 */
export function partNoteLocked(
    part: ExecutorPart,
    notesContract: NotesContract = 'previous',
): boolean {
    if (notesContract === 'part_v1') {
        return part.executionPartId == null;
    }

    return part.standards.some((standard) => supportsStandardNote(standard)
        && standard.selectionMode === 'contextual');
}

function isNumericInput(standard: ExecutorStandard): boolean {
    return standard.inputType === 'number' || standard.inputType === 'range';
}

export function createExecutorForm(
    parts: ExecutorPart[],
    notesContract: NotesContract = 'previous',
): ExecutorFormState {
    const state: ExecutorFormState = { actions: {}, contextual: {}, numbers: {}, cleared: {}, standardNotes: {}, partNotes: {}, partNotesSeed: {} };
    for (const part of parts) {
        if (! partNoteLocked(part, notesContract)) {
            state.partNotes[part.key] = part.note ?? '';
            state.partNotesSeed[part.key] = part.note ?? '';
        }
        for (const standard of part.standards) {
            const key = String(standard.id);
            if (canEditStandardNote(standard, notesContract)) {
                state.standardNotes[key] = standard.standardNote ?? '';
            }
            if (isNumericInput(standard)) {
                state.numbers[key] = standard.numberValue === null || standard.numberValue === undefined ? '' : String(standard.numberValue);
            } else if (standard.selectionMode === 'contextual' && standard.contextual) {
                const context = standard.contextual;
                const result = context.result;
                const entry: ContextualInput = {};
                if (context.condition_actions.length > 0) {
                    entry.condition_action_id = result.condition_action_id;
                }
                if (context.maintenance_actions.length > 0) {
                    entry.maintenance = result.maintenance_state === 'performed'
                        ? { state: 'performed', action_ids: [...result.maintenance_action_ids] }
                        : result.maintenance_state === 'none' ? { state: 'none' } : null;
                }
                state.contextual[key] = entry;
            } else if (Array.isArray(standard.selectedActions) && standard.selectedActions.length > 0) {
                state.actions[key] = standard.selectedActions;
            } else if (standard.actionValue !== null && standard.actionValue !== undefined) {
                state.actions[key] = String(standard.actionValue);
            }
        }
    }
    return state;
}

export function buildExecutorPayload(
    parts: ExecutorPart[],
    state: ExecutorFormState,
    executionId: number,
    revision: number,
    notesContract: NotesContract = 'previous',
): ExecutorPayload {
    const actions: Record<string, string | string[]> = {};
    const numbers: Record<string, string> = {};
    const contextual: Record<string, ContextualInput> = {};
    const standardNotes: Record<string, string> = {};
    const executionClear: Record<string, '1'> = {};

    for (const part of parts) {
        for (const standard of part.standards) {
            const key = String(standard.id);
            if (isNumericInput(standard)) {
                numbers[key] = state.numbers[key] ?? '';
            } else if (standard.selectionMode === 'contextual' && standard.contextual) {
                const entry = state.contextual[key] ?? {};
                const supported: ContextualInput = {};
                if (standard.contextual.condition_actions.length > 0 && Object.hasOwn(entry, 'condition_action_id')) {
                    supported.condition_action_id = entry.condition_action_id;
                }
                if (standard.contextual.maintenance_actions.length > 0 && Object.hasOwn(entry, 'maintenance')) {
                    supported.maintenance = entry.maintenance ?? null;
                }
                contextual[key] = supported;
            } else if (state.cleared[key] && standard.selectionMode === 'multiple') {
                executionClear[key] = '1';
            } else {
                const value = state.actions[key];
                if (Array.isArray(value) && value.length > 0) {
                    actions[key] = value;
                } else if (typeof value === 'string') {
                    actions[key] = value;
                }
            }
            if (canEditStandardNote(standard, notesContract)) {
                standardNotes[key] = state.standardNotes[key] ?? '';
            }
        }
    }

    const partNotes: Record<string, string> = {};
    for (const part of parts) {
        // Kunci ringan: context eksplisit dikirim empty entry; catatan tidak
        // boleh diubah, sehingga key-dikarenakannya tadi dihilangkan.
        if (partNoteLocked(part, notesContract)) {
            continue;
        }
        const current = state.partNotes[part.key] ?? '';
        const seeded = state.partNotesSeed[part.key] ?? '';
        if (current !== seeded) {
            partNotes[part.key] = current;
        }
    }

    return {
        execution_id: executionId,
        expected_revision: revision,
        execution_action: actions,
        execution_clear: executionClear,
        execution_number: numbers,
        execution_contextual: contextual,
        standard_notes: standardNotes,
        part_notes: partNotes,
    };
}

export function isValidDecimal(value: string): boolean {
    return value.trim() === '' || /^[+-]?\d{1,10}(?:[.,]\d{1,2})?$/.test(value.trim());
}

export function allStandards(parts: ExecutorPart[]): ExecutorStandard[] {
    return parts.flatMap((part) => part.standards);
}

export function isStandardComplete(standard: ExecutorStandard, state: ExecutorFormState): boolean {
    const key = String(standard.id);
    if (isNumericInput(standard)) {
        const value = state.numbers[key]?.trim() ?? '';
        return value !== '' && isValidDecimal(value);
    }
    if (standard.selectionMode === 'contextual') {
        const result = state.contextual[key];
        const context = standard.contextual;
        if (context?.condition_actions.length && context.maintenance_actions.length) {
            return result?.condition_action_id != null;
        }
        if (context?.condition_actions.length) {
            return result?.condition_action_id != null;
        }
        return result?.maintenance != null;
    }
    const value = state.actions[key];
    return Array.isArray(value) ? value.length > 0 : Boolean(value);
}
