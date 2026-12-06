export function buildCandidateApplyRequest(form, wizardPayload, token) {
    return {
        checksheet_code: form.checksheet_code,
        checksheet_name: form.checksheet_name,
        description: form.description,
        is_active: form.is_active,
        wizard_payload: wizardPayload,
        token,
        confirmed: 1,
    };
}



/** Membuat identitas UI yang stabil tanpa mengubah identitas Standard di server. */
export function createCandidateStandardDraftKey(id) {
    return id != null ? `standard-${id}` : `draft-${globalThis.crypto.randomUUID()}`;
}

/**
 * Memberi setiap Standard draft identitas UI sekali saja. Standard tersimpan
 * memakai ID-nya, sedangkan draft baru atau duplikat memakai UUID.
 */
export function withCandidateStandardDraftKeys(standards) {
    return Object.fromEntries(Object.entries(standards ?? {}).map(([partId, rows]) => [
        partId,
        (Array.isArray(rows) ? rows : []).map((row) => {
            const standard = row && typeof row === 'object' && !Array.isArray(row) ? { ...row } : {};
            if (typeof standard.draftKey !== 'string' || standard.draftKey === '') {
                standard.draftKey = createCandidateStandardDraftKey(standard.id);
            }
            return standard;
        }),
    ]));
}
/**
 * Menyiapkan standards untuk request server. Membership contextual dikirim
 * berurutan dengan semantic nullable agar validasi server melihat bentuk asli
 * draft; tipe non-Action dibersihkan dari sisa membership Action.
 */
export function serializeCandidateStandards(standards) {
    return Object.fromEntries(Object.entries(standards ?? {}).map(([partId, rows]) => [
        partId,
        (Array.isArray(rows) ? rows : []).map((row) => {
            const standard = { ...(row && typeof row === 'object' && !Array.isArray(row) ? row : {}) };
            if (standard.input_type !== 'action') {
                delete standard.action_ids;
                delete standard.action_members;
                delete standard.selection_mode;
            } else if (standard.selection_mode === 'contextual') {
                delete standard.action_ids;
                delete standard.action_options;
                if (Array.isArray(standard.action_members)) {
                    standard.action_members = standard.action_members.map((member) => ({
                        id: Number(member?.id),
                        semantic_code: member?.semantic_code === 'ok' || member?.semantic_code === 'ng' ? member.semantic_code : null,
                    }));
                }
            } else if (Array.isArray(standard.action_ids)) {
                standard.action_ids = standard.action_ids.map(Number);
            }
            delete standard.draftKey;
            return standard;
        }),
    ]));
}

/**
 * Menyalin objek dan array draft biasa, termasuk isi proxy Vue bersarang.
 * @template T
 * @param {T} value
 * @returns {T}
 */
function copyDraftValue(value) {
    if (Array.isArray(value)) {
        return value.map(copyDraftValue);
    }

    if (value !== null && typeof value === 'object') {
        return Object.fromEntries(
            Object.entries(value).map(([key, item]) => [key, copyDraftValue(item)]),
        );
    }

    return value;
}

/**
 * Membuat salinan draft Standard tanpa identitas tersimpan dan tanpa berbagi
 * objek konfigurasi atau membership dengan sumber.
 * @param {Record<string, unknown>} source
 * @param {unknown[]} standards
 */
export function duplicateCandidateStandard(source, standards) {
    const duplicate = copyDraftValue(source);
    delete duplicate.id;
    // Salinan wajib memperoleh identitas UI baru agar tidak berbagi komponen
    // dengan Standard sumbernya.
    duplicate.draftKey = createCandidateStandardDraftKey();
    const baseName = (typeof source.name === 'string' ? source.name : '').replace(/\s*\(salinan(?: \d+)?\)$/iu, '').trim();
    const existingNames = new Set(standards.map((standard) => String(standard?.name ?? '').trim().toLocaleLowerCase()));
    let duplicateName = `${baseName} (salinan)`;
    let suffix = 2;
    while (existingNames.has(duplicateName.trim().toLocaleLowerCase())) {
        duplicateName = `${baseName} (salinan ${suffix})`;
        suffix++;
    }
    duplicate.name = duplicateName;

    return duplicate;
}

/**
 * Menyalin Part beserta Standard-nya tanpa identitas tersimpan. Nama unik
 * dijaga dalam mesin tujuan; setiap Standard memperoleh draftKey baru.
 * @param {{ id?: unknown, name?: string, description?: string }} part
 * @param {unknown[]} standards
 * @param {{ name?: string }[]} existingParts
 * @param {string} partId
 */
export function duplicateCandidatePart(part, standards, existingParts, partId) {
    const baseName = (typeof part?.name === 'string' ? part.name : '').replace(/\s*\(salinan(?: \d+)?\)$/iu, '').trim();
    const existingNames = new Set((Array.isArray(existingParts) ? existingParts : []).map((row) => String(row?.name ?? '').trim().toLocaleLowerCase()));
    let name = `${baseName} (salinan)`;
    let suffix = 2;
    while (existingNames.has(name.trim().toLocaleLowerCase())) {
        name = `${baseName} (salinan ${suffix})`;
        suffix++;
    }

    const rows = [];
    for (const row of Array.isArray(standards) ? standards : []) {
        const standard = copyDraftValue(row);
        // Standard pada Part salinan mempertahankan nama sumbernya.
        delete standard.id;
        standard.draftKey = createCandidateStandardDraftKey();
        rows.push(standard);
    }

    return {
        part: { id: partId, name, description: typeof part?.description === 'string' ? part.description : '' },
        standards: rows,
    };
}

/**
 * Menyalin membership Preset ke draft tanpa menyimpan relasi ke Preset asal.
 * Urutan Preset dipertahankan; Action tidak dikenal atau nonaktif dilewati.
 * Maintenance selalu nullable, Condition hanya menerima ok/ng.
 * @param {{actions?: {id: unknown, semantic_code?: unknown}[]} | null} preset
 * @param {unknown[]} catalog
 * @returns {{id: number, semantic_code: 'ok' | 'ng' | null}[]}
 */
export function presetMembersForDraft(preset, catalog) {
    const actions = new Map(
        (Array.isArray(catalog) ? catalog : []).map((action) => [Number(action?.id), action]),
    );
    const members = [];
    for (const member of Array.isArray(preset?.actions) ? preset.actions : []) {
        const action = actions.get(Number(member?.id));
        if (! action || action.is_active !== true) continue;
        if (action.category === 'condition') {
            if (member.semantic_code !== 'ok' && member.semantic_code !== 'ng') continue;
            members.push({ id: Number(action.id), semantic_code: member.semantic_code });
        } else if (action.category === 'maintenance') {
            members.push({ id: Number(action.id), semantic_code: null });
        }
    }

    return members;
}

/**
 * Menentukan langkah wizard dari key error validasi server. Mengembalikan 0
 * bila error tidak dapat dipetakan, sehingga pemanggil mempertahankan langkah.
 */
export function candidateErrorStep(errors) {
    for (const key of Object.keys(errors ?? {})) {
        if (key.startsWith('schedule') || key.startsWith('wizard_payload.schedule')) return 5;
        if (key.includes('standards')) return 4;
        if (key.includes('parts')) return 3;
        if (key.includes('selected_machine_ids')) return 2;
        if (['checksheet_code', 'checksheet_name', 'description', 'is_active'].includes(key)) return 1;
        if (key === 'wizard_payload') return 2;
    }

    return 0;
}

export function normalizeCandidateStandards(input) {
    if (!input || typeof input !== 'object' || Array.isArray(input)) return {};

    return Object.fromEntries(Object.entries(input).map(([partId, rows]) => [
        partId,
        Array.isArray(rows) ? rows.map((row) => {
            const standard = row && typeof row === 'object' && !Array.isArray(row) ? { ...row } : {};
            if (standard.input_type === 'action') {
                if (Array.isArray(standard.action_ids)) standard.action_ids = standard.action_ids.map(Number);
                if (standard.selection_mode !== 'multiple' && standard.selection_mode !== 'contextual') standard.selection_mode = 'single';
            } else {
                delete standard.action_ids;
                delete standard.selection_mode;
            }

            return standard;
        }) : [{}],
    ]));
}
/**
 * Mengelompokkan pilihan Action satu Standard untuk ringkasan review.
 * Condition dan penilaiannya disimpan terpisah supaya label dapat memuat tanda pisah.
 * @param {Record<string, unknown>} standard
 * @param {unknown[]} catalog
 * @returns {{condition: string[], conditionEntries: {label: string, assessment: string|null}[], maintenance: string[]}}
 */
export function groupStandardActions(standard, catalog) {
    const actions = new Map(
        (Array.isArray(catalog) ? catalog : []).map((action) => [Number(action?.id), action]),
    );
    const condition = [];
    const conditionEntries = [];
    const maintenance = [];
    const seenCondition = new Set();
    const seenMaintenance = new Set();
    const add = (list, label, seen) => {
        if (seen.has(label)) return;
        seen.add(label);
        list.push(label);
    };
    const addCondition = (label, assessment) => {
        const key = `${label}\u0000${assessment ?? ''}`;
        if (seenCondition.has(key)) return;
        seenCondition.add(key);
        condition.push(assessment ? `${label} — ${assessment}` : label);
        conditionEntries.push({ label, assessment });
    };
    const members = Array.isArray(standard?.action_members) ? standard.action_members : [];

    for (const member of members) {
        const action = actions.get(Number(member?.id));
        const label = action?.action_label ?? 'Pilihan tidak tersedia';
        if (action?.category === 'condition' || (! action && member?.semantic_code != null)) {
            const semantic = member?.semantic_code === 'ok'
                ? 'Memenuhi'
                : member?.semantic_code === 'ng' ? 'Tidak memenuhi' : null;
            addCondition(label, semantic);
        } else {
            add(maintenance, label, seenMaintenance);
        }
    }

    for (const id of Array.isArray(standard?.action_ids) ? standard.action_ids : []) {
        if (members.some((member) => Number(member?.id) === Number(id))) continue;
        const action = actions.get(Number(id));
        const label = action?.action_label ?? 'Pilihan tidak tersedia';
        if (action?.category === 'condition') {
            addCondition(label, null);
        } else {
            add(maintenance, label, seenMaintenance);
        }
    }

    for (const option of Array.isArray(standard?.action_options) ? standard.action_options : []) {
        if (typeof option === 'string' && option.trim() !== '') add(maintenance, option, seenMaintenance);
    }

    return { condition, conditionEntries, maintenance };
}

/**
 * Merangkum konfigurasi Standard dalam satu baris untuk panel wizard.
 * Nilai numerik dan rentang memakai satuan apa adanya dari payload.
 * @param {Record<string, unknown>} standard
 * @param {unknown[]} catalog
 * @returns {string}
 */
export function candidateStandardSummary(standard, catalog) {
    if (standard?.input_type === 'action') {
        const groups = groupStandardActions(standard, catalog);
        return [
            groups.condition.length ? `Kondisi: ${groups.condition.join(', ')}` : '',
            groups.maintenance.length ? `Tindakan: ${groups.maintenance.join(', ')}` : '',
        ].filter(Boolean).join(' · ') || 'Belum ada pilihan';
    }
    if (standard?.input_type === 'number') return `Target ${String(standard.target_value ?? '—')} ${String(standard.unit ?? '')}`.trim();
    if (standard?.input_type === 'range') return `Rentang ${String(standard.min_value ?? '—')}–${String(standard.max_value ?? '—')} ${String(standard.unit ?? '')}`.trim();

    return 'Tipe belum dipilih';
}

/**
 * Menjelaskan batas numerik yang berlaku tanpa menampilkan istilah teknis.
 * String kosong dikembalikan bila batas belum lengkap atau urutannya salah.
 * @param {Record<string, unknown>} standard
 * @returns {string}
 */
export function candidateRangeGuidance(standard) {
    const minimum = standard?.min_value;
    const maximum = standard?.max_value;
    const hasValue = (value) => value !== null && value !== undefined && String(value).trim() !== '';
    if (! hasValue(minimum) || ! hasValue(maximum)) return '';
    const min = Number(minimum);
    const max = Number(maximum);
    if (! Number.isFinite(min) || ! Number.isFinite(max) || min > max) return '';
    const unit = String(standard.unit ?? '').trim();
    const range = `${String(minimum).trim()}–${String(maximum).trim()}${unit ? ` ${unit}` : ''}`;

    return `Nilai ${range} memenuhi standard.`;
}

/**
 * Menentukan satu aksi utama langkah 6. Pratinjau hanya boleh dipakai bila
 * snapshot-nya masih cocok dengan draft; keberadaan token saja tidak cukup.
 * Status zero tetap dapat diterapkan karena hanya berarti tidak ada jadwal
 * baru yang perlu dibuat.
 * @param {{isCreate?: boolean, scheduleChanged?: boolean, newMachineSelected?: boolean, previewStatus?: string|null, previewToken?: string|null, previewMatchesSchedule?: boolean, processing?: boolean}} state
 * @returns {{label: string, mode: 'post'|'put'|'apply', disabled: boolean, reloadVisible: boolean, reason: string}}
 */
export function resolveStep6Action(state = {}) {
    const {
        isCreate = false,
        scheduleChanged = false,
        newMachineSelected = false,
        previewStatus = null,
        previewToken = null,
        previewMatchesSchedule = false,
        processing = false,
    } = state;

    if (isCreate) {
        return { label: 'Simpan checksheet', mode: 'post', disabled: processing, reloadVisible: false, reason: '' };
    }
    if (! scheduleChanged && ! newMachineSelected) {
        return { label: 'Simpan checksheet', mode: 'put', disabled: processing, reloadVisible: false, reason: '' };
    }

    const status = typeof previewStatus === 'string' ? previewStatus : '';
    const hasToken = typeof previewToken === 'string' && previewToken !== '';
    const applicable = previewMatchesSchedule && hasToken && (status === 'normal' || status === 'zero');
    const reason = status === 'conflict'
        ? 'Ada konflik dengan jadwal atau data histori yang dilindungi. Sesuaikan jadwal lalu muat ulang pratinjau.'
        : status === 'unresolved'
            ? 'Jadwal lama belum memiliki tanggal awal operasional. Perbaiki jadwal lalu muat ulang pratinjau.'
            : applicable ? '' : 'Pratinjau jadwal belum sesuai dengan data terbaru. Muat ulang pratinjau sebelum menerapkan.';

    return {
        label: 'Simpan & terapkan jadwal',
        mode: 'apply',
        disabled: processing || ! applicable,
        reloadVisible: ! applicable,
        reason,
    };
}
