import type {
    MasterActionCategory,
    MasterActionConditionCode,
    PresetActionCatalogItem,
    PresetActionMember,
} from '../../../types';

export type PresetMemberRow = PresetActionMember | null;
export type PresetAssessment = MasterActionConditionCode | null;

export interface PresetValidationState {
    hasIneligibleMembers: boolean;
    unassessedConditionIds: number[];
    showIncompleteConditionGroup: boolean;
}

export interface PresetDialogSource {
    preset_name: string;
    description: string | null;
    actions: PresetActionMember[];
}

export interface PresetDialogState {
    preset_name: string;
    description: string;
    actions: { id: number; semantic_code: PresetAssessment }[];
    selectedActionIds: number[];
    assessments: Record<number, PresetAssessment>;
}

/** Form Create Action selalu mulai tanpa kategori agar Admin memilih secara eksplisit. */
export function createActionFormState(): { action_label: string; category: MasterActionCategory | null } {
    return { action_label: '', category: null };
}

/**
 * Legacy hanya dipertahankan untuk Action yang memang belum diklasifikasikan.
 * Frontend tidak menebak penolakan relasi; backend tetap otoritas validasi.
 */
export function actionCategoryItems(currentCategory: MasterActionCategory | null): { title: string; value: MasterActionCategory }[] {
    const items: { title: string; value: MasterActionCategory }[] = [
        { title: 'Kondisi', value: 'condition' },
        { title: 'Maintenance', value: 'maintenance' },
    ];
    if (currentCategory === 'legacy_unclassified') {
        items.unshift({ title: 'Belum diklasifikasikan', value: 'legacy_unclassified' });
    }

    return items;
}

/** Dialog Preset tanpa sisa state Edit sebelumnya. */
export function createPresetCreateState(): PresetDialogState {
    return { preset_name: '', description: '', actions: [], selectedActionIds: [], assessments: {} };
}

/** Dialog Edit memuat nama, deskripsi, urutan anggota, dan penilaian pivot existing. */
export function createPresetEditState(preset: PresetDialogSource): PresetDialogState {
    return {
        preset_name: preset.preset_name,
        description: preset.description ?? '',
        actions: [],
        selectedActionIds: preset.actions.map((member) => member.id),
        assessments: Object.fromEntries(preset.actions.map((member) => [member.id, member.semantic_code])),
    };
}

/**
 * Katalog aktif dilengkapi anggota existing yang sudah tidak tersedia, tanpa
 * ID ganda. Anggota lama tidak dihapus diam-diam agar dapat dihapus eksplisit.
 */
export function mergePresetChoices(
    catalog: PresetActionCatalogItem[],
    existingMembers: PresetActionMember[],
): PresetActionCatalogItem[] {
    const choicesById = new Map<number, PresetActionCatalogItem>(catalog.map((action) => [action.id, action]));
    for (const member of existingMembers) {
        if (! choicesById.has(member.id)) choicesById.set(member.id, member);
    }

    return [...choicesById.values()];
}

/**
 * Label kategori untuk item Autocomplete Preset agar Admin mengenali
 * kelompok Kondisi/Maintenance sebelum memilih. Item asli tidak diubah.
 */
const presetChoiceSubtitles: Record<MasterActionCategory, string> = {
    condition: 'Kondisi',
    maintenance: 'Maintenance',
    legacy_unclassified: 'Belum diklasifikasikan',
};

export function presetChoiceItemProps(item: PresetActionCatalogItem): { subtitle: string } {
    return { subtitle: presetChoiceSubtitles[item.category] };
}

/**
 * Memisahkan tiga penyebab masalah Preset: anggota tidak memenuhi syarat,
 * Condition belum dinilai, dan kelompok Condition yang belum lengkap.
 * Pesan kelompok hanya muncul setelah seluruh Condition memiliki penilaian.
 */
export function validatePresetMembers(members: PresetMemberRow[]): PresetValidationState {
    const resolvedMembers = members.filter((member): member is PresetActionMember => member !== null);
    const conditions = resolvedMembers.filter((member) => member.category === 'condition');
    const unassessedConditionIds = conditions
        .filter((member) => member.semantic_code !== 'ok' && member.semantic_code !== 'ng')
        .map((member) => member.id);
    const codes = new Set(conditions.map((member) => member.semantic_code));

    return {
        hasIneligibleMembers: members.some((member) => (
            member === null || member.is_active === false || member.category === 'legacy_unclassified'
        )),
        unassessedConditionIds,
        showIncompleteConditionGroup: conditions.length > 0
            && unassessedConditionIds.length === 0
            && !(codes.has('ok') && codes.has('ng')),
    };
}

/** Penilaian dikirim dari pivot Preset; Maintenance selalu tanpa penilaian. */
export function buildPresetActionPayload(members: PresetActionMember[]): { id: number; semantic_code: PresetAssessment }[] {
    return members.map((member) => ({
        id: member.id,
        semantic_code: member.category === 'maintenance' ? null : member.semantic_code,
    }));
}
