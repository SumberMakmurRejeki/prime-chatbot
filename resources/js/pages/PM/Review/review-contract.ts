import type { PageProps } from '@inertiajs/core';
import type { AuthProps, NotesContract, NotificationEndpoints } from '../../../types';

/**
 * Tipe dan serialisasi lokal PM Review.
 *
 * Backend tetap otoritas validasi. Modul ini hanya memastikan intent Edit
 * dikirim secara sparse: field yang tidak berubah tidak boleh ikut terkirim
 * agar nilai atau catatan lain tidak tertimpa tanpa sengaja.
 */

export const REVIEW_SORT_KEYS = [
    'scheduled_date',
    'machine_code',
    'machine_name',
    'operator',
    'submitted_at',
] as const;

export type ReviewSortKey = (typeof REVIEW_SORT_KEYS)[number];

export interface ReviewIdentity {
    machineCode: string;
    machineName: string;
    locationCode: string;
    locationName: string;
}

export interface ReviewListRow {
    id: number;
    scheduledDate: string | null;
    identity: ReviewIdentity | null;
    operatorName: string | null;
    status: string;
    warningCount: number;
    submittedAt: string | null;
    showUrl: string;
}

export interface ReviewFilters {
    search: string;
    status: string;
    location_id: number;
    location: string;
    start_date: string;
    end_date: string;
    sort: string;
    direction: 'asc' | 'desc';
}

export interface ReviewLocationOption {
    id: string;
    name: string;
    legacyId: number | null;
}

export interface ReviewPagination<T> {
    data: T[];
    total: number;
    currentPage: number;
    perPage: number;
    lastPage: number;
}

export interface ReviewIndexProps extends PageProps {
    auth: AuthProps;
    manageAi: boolean;
    notificationEndpoints: NotificationEndpoints | null;
    flash: { success: string | null; error: string | null };
    executions: ReviewPagination<ReviewListRow>;
    filters: ReviewFilters;
    locations: ReviewLocationOption[];
    links: { index: string };
}

export interface ReviewExecution {
    id: number;
    revision: number;
    definitionVersion: 'legacy' | 'v2';
    status: string;
    identity: ReviewIdentity | null;
    checksheet: { id: number | null; code: string; name: string } | null;
    scheduledDate: string | null;
    operatorName: string | null;
    submittedAt: string | null;
    approvedAt: string | null;
    approvedByName: string | null;
    reviewNote: string | null;
    notesContract?: NotesContract;
}

export interface ReviewActionOption {
    action_id: number | null;
    label: string;
    semantic_code: string | null;
}

export interface ReviewContextualResult {
    kind: 'contextual';
    version: string;
    selection_mode: string;
    condition_actions: ReviewActionOption[];
    maintenance_actions: ReviewActionOption[];
    result: {
        condition_action_id: number | null;
        condition_semantic_code: string | null;
        maintenance_state: 'none' | 'performed' | null;
        maintenance_action_ids: number[];
    };
}

export interface ReviewLegacyActionResult {
    kind: 'legacyAction';
    options: string[];
    selected: string[];
    scalar: string | null;
}

export interface ReviewNumericResult {
    kind: 'numeric';
    actual: string | null;
    target: string | null;
    min: string | null;
    max: string | null;
    unit: string | null;
}

export type ReviewResult = ReviewContextualResult | ReviewLegacyActionResult | ReviewNumericResult;

export interface ReviewMedia {
    id: number;
    fileName: string;
    fileType: string;
    mimeType: string | null;
    fileSize: number;
    url: string;
    partNameSnapshot: string | null;
}

export interface ReviewStandard {
    id: number;
    name: string;
    description: string | null;
    definitionVersion: 'legacy' | 'v2';
    inputType: 'action' | 'number' | 'range';
    selectionMode: 'single' | 'multiple' | 'contextual' | null;
    required: boolean;
    result: ReviewResult;
    standardNote: string | null;
    warning: { active: boolean; message: string | null };
    media?: ReviewMedia[];
    canManageStandardNotes?: boolean;
    canManagePartDocumentation?: boolean;
    canUploadPartMedia?: boolean;
}

export interface ReviewPart {
    key: string;
    partId: number | null;
    executionPartId?: number | null;
    name: string;
    description: string | null;
    partNote: string | null;
    standards: ReviewStandard[];
    historicalMedia?: ReviewMedia[];
}

export interface ReviewHistoryEntry {
    id: number;
    changedAt: string | null;
    actorName: string | null;
    fieldLabel: string;
    oldDisplay: string | null;
    newDisplay: string | null;
    changeNote: string | null;
}

export interface ReviewShowProps extends PageProps {
    auth: AuthProps;
    manageAi: boolean;
    notificationEndpoints: NotificationEndpoints | null;
    flash: { success: string | null; error: string | null };
    execution: ReviewExecution;
    summary: {
        standardCount: number;
        standardsWithResults: number;
        warningCount: number;
        photoCount: number;
        videoCount: number;
    };
    parts: ReviewPart[];
    unassignedMedia: ReviewMedia[];
    history: ReviewHistoryEntry[];
    actions: {
        indexUrl: string;
        editUrl: string | null;
        approveUrl: string | null;
        deleteUrl: string | null;
    };
}

export interface ReviewEditProps extends PageProps {
    auth: AuthProps;
    manageAi: boolean;
    notificationEndpoints: NotificationEndpoints | null;
    flash: { success: string | null; error: string | null };
    execution: ReviewExecution;
    parts: ReviewPart[];
    submittedAtInput: string | null;
    updateUrl: string;
    showUrl: string;
}

export type ReviewMaintenanceEdit =
    | { state: 'none'; action_ids: number[] }
    | { state: 'performed'; action_ids: number[] }
    | null;

export interface ReviewContextualEdit {
    condition_action_id: number | null;
    maintenance: ReviewMaintenanceEdit;
}

export interface ReviewEditDraft {
    numbers: Record<number, string>;
    actions: Record<number, string | string[]>;
    legacyClear: Record<number, true>;
    contextual: Record<number, ReviewContextualEdit>;
    standardNotes: Record<number, string>;
    partNotes: Record<number, string>;
    submittedAt: string;
    reviewNote: string;
}

export interface ReviewEditBaseline {
    parts: ReviewPart[];
    submittedAt: string | null;
    reviewNote: string | null;
    notesContract: NotesContract;
}

export interface ReviewUpdateItem {
    number_value?: string | null;
    action_value?: string | string[] | null;
}

export interface ReviewContextualPatch {
    condition_action_id?: number | null;
    maintenance?: ReviewMaintenanceEdit;
}

export interface ReviewUpdatePayload {
    expected_revision: number;
    change_note: string;
    submitted_at?: string;
    review_note?: string;
    items?: Record<number, ReviewUpdateItem>;
    execution_contextual?: Record<number, ReviewContextualPatch>;
    execution_clear?: Record<number, 1>;
    standard_notes?: Record<number, string>;
    part_notes?: Record<number, string>;
}

export type ReviewIndexLocationState =
    | { mode: 'all' }
    | { mode: 'legacy'; locationId: number }
    | { mode: 'opaque'; location: string };

export interface ReviewIndexQueryInput {
    search: string;
    status: string;
    startDate: string;
    endDate: string;
    sort: string;
    direction: 'asc' | 'desc';
}

/**
 * Filter lokasi lama masih berupa ID numerik. Nilai itu dipertahankan apa adanya
 * sampai Admin memilih lokasi baru atau mereset filter, agar URL lama tidak
 * berubah arti hanya karena halaman dibuka ulang.
 */
export function createIndexLocationState(
    filters: Pick<ReviewFilters, 'location' | 'location_id'>,
): ReviewIndexLocationState {
    if (filters.location !== '') {
        return { mode: 'opaque', location: filters.location };
    }
    if (Number.isInteger(filters.location_id) && filters.location_id > 0) {
        return { mode: 'legacy', locationId: filters.location_id };
    }

    return { mode: 'all' };
}

export function selectIndexLocation(location: string): ReviewIndexLocationState {
    return location === '' ? { mode: 'all' } : { mode: 'opaque', location };
}

/** Parameter query hanya memuat filter yang benar-benar aktif. */
export function buildIndexQuery(
    input: ReviewIndexQueryInput,
    location: ReviewIndexLocationState,
    page = 1,
): Record<string, string | number> {
    const query: Record<string, string | number> = {};
    const search = String(input.search ?? '').trim();
    if (search !== '') {
        query.search = search;
    }
    if (input.status !== '') {
        query.status = input.status;
    }
    if (location.mode === 'opaque') {
        query.location = location.location;
    } else if (location.mode === 'legacy') {
        query.location_id = location.locationId;
    }
    if (input.startDate !== '') {
        query.start_date = input.startDate;
    }
    if (input.endDate !== '') {
        query.end_date = input.endDate;
    }
    if (isReviewSortKey(input.sort)) {
        query.sort = input.sort;
        query.direction = input.direction === 'asc' ? 'asc' : 'desc';
    }
    if (Number.isInteger(page) && page > 1) {
        query.page = page;
    }

    return query;
}

export function isReviewSortKey(value: string): value is ReviewSortKey {
    return (REVIEW_SORT_KEYS as readonly string[]).includes(value);
}

export function createEditBaseline(
    parts: ReviewPart[],
    submittedAt: string | null,
    reviewNote: string | null,
    notesContract: NotesContract = 'previous',
): ReviewEditBaseline {
    return { parts, submittedAt, reviewNote, notesContract };
}

export function createEditDraft(baseline: ReviewEditBaseline): ReviewEditDraft {
    const draft: ReviewEditDraft = {
        numbers: {},
        actions: {},
        legacyClear: {},
        contextual: {},
        standardNotes: {},
        partNotes: {},
        submittedAt: baseline.submittedAt ?? '',
        reviewNote: baseline.reviewNote ?? '',
    };

    for (const part of baseline.parts) {
        // Identitas catatan mengikuti kontrak: Execution Part ID beku pada
        // part_v1, Master Part ID historis pada previous. Tanpa identitas
        // yang valid catatan tetap tampil read-only tanpa jalur koreksi.
        const partId = partNoteId(part, baseline.notesContract);
        if (partId !== null && ! partNoteLocked(part, baseline.notesContract)) {
            draft.partNotes[partId] = part.partNote ?? '';
        }
        for (const standard of part.standards) {
            if (baseline.notesContract === 'previous' && standard.definitionVersion === 'v2') {
                draft.standardNotes[standard.id] = standard.standardNote ?? '';
            }
            if (standard.result.kind === 'numeric') {
                draft.numbers[standard.id] = standard.result.actual ?? '';
            } else if (standard.result.kind === 'legacyAction') {
                draft.actions[standard.id] = isLegacyMultiple(standard)
                    ? [...standard.result.selected]
                    : (standard.result.scalar ?? '');
            } else {
                const result = standard.result.result;
                draft.contextual[standard.id] = {
                    condition_action_id: result.condition_action_id,
                    maintenance: maintenanceFromStored(
                        result.maintenance_state,
                        result.maintenance_action_ids,
                    ),
                };
            }
        }
    }

    return draft;
}

/**
 * Mixed memiliki Condition dan Maintenance sekaligus. Hasil kosong pada
 * Submit dikonversi backend menjadi Tanpa Tindakan.
 */
export function isMixedContextual(standard: ReviewStandard): boolean {
    return standard.result.kind === 'contextual'
        && standard.result.condition_actions.length > 0
        && standard.result.maintenance_actions.length > 0;
}

/**
 * Identitas catatan Part mengikuti kontrak penyimpanan: Execution Part ID
 * beku untuk part_v1, Master Part ID historis untuk previous.
 */
export function partNoteId(
    part: ReviewPart,
    notesContract: NotesContract,
): number | null {
    return notesContract === 'part_v1'
        ? part.executionPartId ?? null
        : part.partId;
}

/**
 * True apabila editor catatan Part dikunci. Pada part_v1 kunci mengikuti
 * ketersediaan Execution Part ID, sehingga Part numeric, contextual, dan
 * campuran dapat dikoreksi sama rata. Pada previous Part dengan Standard
 * contextual tetap read-only mengikuti guard backend historis.
 */
export function partNoteLocked(
    part: ReviewPart,
    notesContract: NotesContract = 'previous',
): boolean {
    if (notesContract === 'part_v1') {
        return part.executionPartId == null;
    }

    return part.standards.some((standard) => standard.result.kind === 'contextual');
}

/**
 * Mengubah pilihan Maintenance. Mixed yang dihapus seluruhnya menjadi none;
 * kategori Maintenance-only tetap dapat kembali ke unanswered.
 */
export function toggleMaintenanceSelection(
    current: ReviewMaintenanceEdit,
    actionId: number,
    checked: boolean,
    mixed: boolean,
): ReviewMaintenanceEdit {
    const selected = new Set(current?.state === 'performed' ? current.action_ids : []);
    if (checked) {
        selected.add(actionId);
    } else {
        selected.delete(actionId);
    }
    if (selected.size > 0) {
        return { state: 'performed', action_ids: [...selected] };
    }

    return mixed ? { state: 'none', action_ids: [] } : null;
}

/**
 * Menyusun payload PUT sparse. Perubahan dibandingkan dengan baseline beku
 * agar hasil yang tidak disentuh tidak mengirim nilai lama sebagai koreksi.
 */
export function buildEditPayload(
    draft: ReviewEditDraft,
    baseline: ReviewEditBaseline,
    expectedRevision: number,
    changeNote: string,
): ReviewUpdatePayload {
    const payload: ReviewUpdatePayload = {
        expected_revision: expectedRevision,
        change_note: changeNote.trim(),
    };

    for (const part of baseline.parts) {
        for (const standard of part.standards) {
            const result = standard.result;
            if (result.kind === 'numeric') {
                const next = (draft.numbers[standard.id] ?? '').trim();
                if (canonicalDecimal(next) === canonicalDecimal(result.actual)) {
                    continue;
                }
                if (next === '') {
                    // Hanya numeric V2 optional yang boleh dikosongkan; legacy
                    // dan wajib tetap mempertahankan nilai agar payload tidak
                    // mengirim clear yang pasti ditolak backend.
                    if (! isNumericClearable(standard)) {
                        continue;
                    }
                    payload.items ??= {};
                    payload.items[standard.id] = { number_value: null };
                    continue;
                }
                payload.items ??= {};
                payload.items[standard.id] = { number_value: next };
                continue;
            }

            if (result.kind === 'legacyAction') {
                if (isLegacyMultiple(standard)) {
                    const next = selectionList(draft.actions[standard.id]);
                    const explicitClear = draft.legacyClear[standard.id] === true;
                    if (sameStringSet(next, result.selected) && ! (next.length === 0 && explicitClear)) {
                        continue;
                    }
                    if (next.length === 0) {
                        // Clear multiple legacy harus eksplisit agar tidak disamakan
                        // dengan item yang memang belum pernah diisi. Scalar lama
                        // tanpa child row juga hanya dapat dibersihkan eksplisit.
                        const hasStoredResult = result.selected.length > 0
                            || (result.scalar !== null && result.scalar !== '');
                        if (! hasStoredResult) {
                            continue;
                        }
                        payload.execution_clear ??= {};
                        payload.execution_clear[standard.id] = 1;
                    } else {
                        payload.items ??= {};
                        payload.items[standard.id] = { action_value: next };
                    }
                    continue;
                }

                const next = typeof draft.actions[standard.id] === 'string'
                    ? String(draft.actions[standard.id]).trim()
                    : '';
                const current = (result.scalar ?? '').trim();
                if (next === current || next === '') {
                    continue;
                }
                payload.items ??= {};
                payload.items[standard.id] = { action_value: next };
                continue;
            }

            const next = draft.contextual[standard.id];
            if (next === undefined) {
                continue;
            }
            const current = result.result;
            const patch: ReviewContextualPatch = {};

            if (next.condition_action_id !== current.condition_action_id) {
                patch.condition_action_id = next.condition_action_id;
            }

            const currentMaintenance = maintenanceFromStored(
                current.maintenance_state,
                current.maintenance_action_ids,
            );
            if (!sameMaintenance(next.maintenance, currentMaintenance)) {
                patch.maintenance = normalizeMaintenance(next.maintenance);
            }

            if (patch.condition_action_id !== undefined || patch.maintenance !== undefined) {
                payload.execution_contextual ??= {};
                payload.execution_contextual[standard.id] = patch;
            }
        }

    }
    for (const standardId of Object.keys(draft.standardNotes)) {
        const standard = findStandard(baseline.parts, Number(standardId));
        if (standard === undefined) {
            continue;
        }
        const next = (draft.standardNotes[Number(standardId)] ?? '').trim();
        if (standard.definitionVersion !== 'v2') {
            continue;
        }
        const current = (standard.standardNote ?? '').trim();
        if (baseline.notesContract !== 'previous') {
            continue;
        }
        if (next !== current) {
            payload.standard_notes ??= {};
            payload.standard_notes[Number(standardId)] = next;
        }
    }
    for (const partId of Object.keys(draft.partNotes)) {
        const part = baseline.parts.find(
            (candidate) => partNoteId(candidate, baseline.notesContract) === Number(partId),
        );
        if (part === undefined || partNoteLocked(part, baseline.notesContract)) {
            continue;
        }
        // Backend memangkas catatan sebelum membandingkan dan menulis null
        // untuk hasil kosong, jadi klien memakai normalisasi yang sama agar
        // catatan spasi tidak dikirim sebagai koreksi.
        const next = (draft.partNotes[Number(partId)] ?? '').trim();
        const current = (part.partNote ?? '').trim();
        if (next !== current) {
            payload.part_notes ??= {};
            payload.part_notes[Number(partId)] = next;
        }
    }

    const nextSubmittedAt = jakartaLocalToUtcIso(draft.submittedAt);
    const currentSubmittedAt = jakartaLocalToUtcIso(baseline.submittedAt ?? '');
    if (nextSubmittedAt !== currentSubmittedAt && nextSubmittedAt !== '') {
        payload.submitted_at = nextSubmittedAt;
    }

    const nextReviewNote = draft.reviewNote.trim();
    const currentReviewNote = (baseline.reviewNote ?? '').trim();
    if (nextReviewNote !== currentReviewNote) {
        payload.review_note = nextReviewNote;
    }

    return payload;
}

export function hasSparseChanges(payload: ReviewUpdatePayload): boolean {
    return payload.submitted_at !== undefined
        || payload.review_note !== undefined
        || nonEmpty(payload.items)
        || nonEmpty(payload.execution_contextual)
        || nonEmpty(payload.execution_clear)
        || nonEmpty(payload.standard_notes)
        || nonEmpty(payload.part_notes)
}

/**
 * Validasi klien hanya untuk umpan balik dekat field; server tetap memutuskan.
 * Path error sengaja sama dengan nama field request backend.
 */
export function validateEditDraft(
    draft: ReviewEditDraft,
    baseline: ReviewEditBaseline,
    changeNote = '',
): Record<string, string> {
    const errors: Record<string, string> = {};

    if (changeNote.trim() === '') {
        errors.change_note = 'Alasan perubahan wajib diisi.';
    } else if (changeNote.trim().length > 1000) {
        errors.change_note = 'Alasan perubahan maksimal 1000 karakter.';
    }

    const submittedAt = draft.submittedAt.trim();
    if (submittedAt === '' && baseline.submittedAt !== null && baseline.submittedAt.trim() !== '') {
        errors.submitted_at = 'Tanggal Submit PM wajib diisi.';
    } else if (submittedAt !== '' && !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?$/.test(submittedAt)) {
        errors.submitted_at = 'Format tanggal submit tidak valid.';
    }

    for (const part of baseline.parts) {
        for (const standard of part.standards) {
            const result = standard.result;
            if (result.kind === 'numeric') {
                if (! isNumericClearable(standard) && canonicalDecimal(draft.numbers[standard.id] ?? '') === null) {
                    errors[`items.${standard.id}.number_value`] = 'Nilai wajib diisi.';
                }
                continue;
            }

            if (result.kind === 'legacyAction') {
                if (isLegacyMultiple(standard)) {
                    if (standard.required && selectionList(draft.actions[standard.id]).length === 0) {
                        errors[`items.${standard.id}.action_value`] = 'Pilih minimal satu tindakan.';
                    }
                } else if (standard.required) {
                    const value = typeof draft.actions[standard.id] === 'string'
                        ? String(draft.actions[standard.id]).trim()
                        : '';
                    if (value === '') {
                        errors[`items.${standard.id}.action_value`] = 'Pilih hasil pemeriksaan.';
                    }
                }
                continue;
            }

            const next = draft.contextual[standard.id];
            if (next === undefined) {
                continue;
            }
            if (result.condition_actions.length > 0
                && standard.required
                && next.condition_action_id === null) {
                errors[`execution_contextual.${standard.id}.condition_action_id`] = 'Pilih Condition.';
            }
            if (result.maintenance_actions.length > 0) {
                const hasCondition = result.condition_actions.length > 0;
                if (next.maintenance?.state === 'performed' && next.maintenance.action_ids.length === 0) {
                    errors[`execution_contextual.${standard.id}.maintenance.action_ids`] = 'Pilih minimal satu Maintenance.';
                } else if (next.maintenance !== null
                    && hasCondition
                    && next.condition_action_id === null) {
                    // Mixed wajib memilih Condition sebelum Maintenance; writer backend
                    // juga menolak payload Maintenance tanpa Condition.
                    errors[`execution_contextual.${standard.id}.maintenance`] = 'Pilih Condition sebelum Maintenance.';
                } else if (next.maintenance === null && standard.required && ! hasCondition) {
                    // Maintenance-only Required tetap wajib memiliki jawaban eksplisit.
                    errors[`execution_contextual.${standard.id}.maintenance`] = 'Tentukan Maintenance atau Tanpa Tindakan.';
                }
            }
        }
    }

    return errors;
}

export function isLegacyMultiple(standard: ReviewStandard): standard is ReviewStandard & {
    result: ReviewLegacyActionResult;
} {
    return standard.result.kind === 'legacyAction'
        && (standard.selectionMode === 'multiple'
            || (standard.selectionMode === null && standard.result.selected.length > 0));
}

/** Numeric legacy dan numeric wajib tidak memiliki jalur clear pada backend existing. */
export function isNumericClearable(standard: ReviewStandard): boolean {
    return standard.definitionVersion === 'v2' && ! standard.required;
}

export function canonicalDecimal(value: string | null | undefined): string | null {
    if (value === null || value === undefined) {
        return null;
    }
    let text = value.trim().replace(',', '.');
    if (text === '') {
        return null;
    }
    if (!/^[+-]?\d+(?:\.\d+)?$/.test(text)) {
        return text.toLowerCase();
    }

    let sign = '';
    if (text.startsWith('+') || text.startsWith('-')) {
        sign = text.startsWith('-') ? '-' : '';
        text = text.slice(1);
    }
    const [whole = '', fraction = ''] = text.split('.');
    const normalizedWhole = whole.replace(/^0+(?=\d)/, '');
    const normalizedFraction = fraction.replace(/0+$/, '');
    const joined = normalizedFraction === ''
        ? normalizedWhole
        : `${normalizedWhole}.${normalizedFraction}`;

    return joined === '0' ? '0' : `${sign}${joined}`;
}

export const REVIEW_STATUS_LABELS: Record<string, string> = {
    draft: 'Draft',
    in_progress: 'Sedang dikerjakan',
    waiting_review: 'Menunggu Review',
    approved: 'Disetujui',
};

export function reviewStatusLabel(status: string): string {
    return REVIEW_STATUS_LABELS[status] ?? status;
}

const JAKARTA_UTC_OFFSET = '+07:00';

/**
 * Mengubah nilai datetime-local Asia/Jakarta menjadi ISO UTC untuk payload.
 * Backend menyimpan waktu pada zona aplikasi; tanpa konversi, input 11.52
 * akan tersimpan sebagai 11.52 UTC dan bergeser tujuh jam.
 */
export function jakartaLocalToUtcIso(value: string): string {
    const trimmed = value.trim();
    if (! /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/.test(trimmed)) {
        return trimmed;
    }
    const withSeconds = trimmed.length === 16 ? `${trimmed}:00` : trimmed;
    const parsed = new Date(`${withSeconds}${JAKARTA_UTC_OFFSET}`);

    return Number.isNaN(parsed.getTime()) ? trimmed : parsed.toISOString();
}

export function formatReviewDate(value: string | null): string {
    if (value === null || value === '') {
        return '—';
    }
    const parsed = new Date(`${value.slice(0, 10)}T00:00:00`);

    return Number.isNaN(parsed.getTime())
        ? value
        : parsed.toLocaleDateString('id-ID', { day: '2-digit', month: 'short', year: 'numeric' });
}

export function formatReviewDateTime(value: string | null): string {
    if (value === null || value === '') {
        return '—';
    }
    const parsed = new Date(value);
    if (Number.isNaN(parsed.getTime())) {
        return value;
    }

    return parsed.toLocaleString('id-ID', {
        timeZone: 'Asia/Jakarta',
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

export function formatMeasure(value: string | null): string {
    if (value === null || value === '') {
        return '—';
    }

    return value.replace('.', ',');
}

export function formatFileSize(bytes: number): string {
    if (! Number.isFinite(bytes) || bytes <= 0) {
        return '—';
    }
    if (bytes >= 1024 * 1024) {
        return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
    }

    return `${Math.max(1, Math.round(bytes / 1024))} KB`;
}

export function isVideoMedia(media: ReviewMedia): boolean {
    return media.fileType === 'video';
}

function nonEmpty(value: unknown): boolean {
    if (value === null || value === undefined) {
        return false;
    }
    if (Array.isArray(value)) {
        return value.length > 0;
    }

    return typeof value === 'object' && Object.keys(value).length > 0;
}

function selectionList(value: string | string[] | undefined): string[] {
    if (Array.isArray(value)) {
        return value.filter((entry): entry is string => typeof entry === 'string');
    }

    return [];
}

function sameStringSet(left: string[], right: string[]): boolean {
    if (left.length !== right.length) {
        return false;
    }
    const counts = new Map<string, number>();
    for (const value of left) {
        counts.set(value, (counts.get(value) ?? 0) + 1);
    }
    for (const value of right) {
        const count = counts.get(value);
        if (count === undefined || count === 0) {
            return false;
        }
        counts.set(value, count - 1);
    }

    return true;
}

function maintenanceFromStored(
    state: 'none' | 'performed' | null,
    actionIds: number[],
): ReviewMaintenanceEdit {
    if (state === 'performed') {
        return { state: 'performed', action_ids: [...actionIds] };
    }
    if (state === 'none') {
        return { state: 'none', action_ids: [] };
    }

    return null;
}

function normalizeMaintenance(maintenance: ReviewMaintenanceEdit): ReviewMaintenanceEdit {
    if (maintenance === null) {
        return null;
    }
    if (maintenance.state === 'none') {
        return { state: 'none', action_ids: [] };
    }

    return { state: 'performed', action_ids: [...maintenance.action_ids] };
}

function sameMaintenance(left: ReviewMaintenanceEdit, right: ReviewMaintenanceEdit): boolean {
    if (left === null || right === null) {
        return left === right;
    }
    if (left.state !== right.state) {
        return false;
    }
    if (left.state === 'none') {
        return true;
    }

    return sameNumberSet(left.action_ids, right.action_ids);
}

function sameNumberSet(left: number[], right: number[]): boolean {
    if (left.length !== right.length) {
        return false;
    }
    const values = new Set(left);
    if (values.size !== new Set(right).size) {
        return false;
    }

    return right.every((value) => values.has(value));
}

function findStandard(parts: ReviewPart[], standardId: number): ReviewStandard | undefined {
    for (const part of parts) {
        const standard = part.standards.find((candidate) => candidate.id === standardId);
        if (standard !== undefined) {
            return standard;
        }
    }

    return undefined;
}
