import type { PageProps } from '@inertiajs/core';

/**
 * Identitas shell bersama. Hanya nama dan peran yang dibagikan global;
 * kapabilitas tambahan (mis. manage_ai) menyusul sebagai prop halaman karena
 * hanya dibutuhkan sebagian shell.
 */
export interface AuthProps {
    name: string | null;
    role: string | null;
}

/** Pesan flash bersama hasil redirect; null berarti tidak ada pesan. */
export interface FlashProps {
    success: string | null;
    error: string | null;
}

/** Old input non-rahasia dari middleware agar field aman terisi ulang setelah validasi gagal. */
export interface OldInputProps {
    username: string | null;
    guest_name: string | null;
}

/** Props global yang dibagikan HandleInertiaRequests ke semua halaman Inertia. */
export interface SharedProps extends PageProps {
    auth: AuthProps;
    actorName: string | null;
    role: string | null;
    flash: FlashProps;
    old: OldInputProps;
}

/** Baris user pada halaman Manajemen Pengguna; credential tidak pernah masuk kontrak ini. */
export interface ManagedUser {
    id: number;
    name: string;
    username: string;
    role: string;
    is_active: boolean;
    manage_ai: boolean;
    last_login_at: string | null;
}

/** Paginator Laravel versi allowlist untuk halaman Manajemen Pengguna. */
export interface ManagedUserPaginator {
    data: ManagedUser[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

/** Filter halaman Manajemen Pengguna; nilai di luar allowlist backend dikembalikan apa adanya untuk ditampilkan. */
export interface ManagedUserFilters {
    search: string;
    role: string;
    status: string;
}

/** Kontrak props halaman Manajemen Pengguna Vue/Inertia. */
export interface ManagedUsersProps extends PageProps {
    users: ManagedUserPaginator;
    filters: ManagedUserFilters;
    loadingError: string | null;
    canManageAi: boolean;
}

/** Hasil aktivitas dari mapping eksplisit backend berdasarkan pasangan modul dan aksi. */
export type ActivityOutcome = 'success' | 'failed' | 'denied' | 'unknown';

/** Identitas aktor dinyatakan sebagai akun terkini, bukan snapshot historis. */
export interface ActivityActor {
    type: 'user' | 'guest' | 'system';
    name: string;
    role_label: string | null;
    identity_kind: 'current_account' | 'deleted_account' | 'unauthenticated' | 'guest' | 'system';
}

/** Ringkasan satu baris daftar; detail before/after tidak ikut di daftar. */
export interface ActivitySummary {
    id: number;
    occurred_at: string | null;
    actor: ActivityActor;
    affected: {
        type: 'user';
        id: number;
        name: string;
        role_label: string | null;
        identity_kind: 'current_account' | 'deleted_account';
    } | null;
    module: { code: string; label: string };
    action: { code: string; label: string };
    outcome: ActivityOutcome;
}

/** Satu perubahan field pada detail; nilai selalu skalar agar tidak menampilkan JSON mentah. */
export interface ActivityChange {
    field: string;
    label: string;
    before: string | number | boolean | null;
    after: string | number | boolean | null;
}

/** Detail aktivitas yang dimuat terpisah saat dialog dibuka. */
export interface ActivityDetail extends ActivitySummary {
    description: string | null;
    changes: ActivityChange[];
}

/** Paginator Laravel khusus Riwayat Aktivitas dengan ukuran halaman tetap 25. */
export interface ActivityPage {
    data: ActivitySummary[];
    current_page: number;
    last_page: number;
    per_page: 25;
    total: number;
    from: number | null;
    to: number | null;
}

export type ActivityPeriod = 'today' | 'custom';

/**
 * Filter Riwayat Aktivitas. user_id kosong berarti semua pengguna, nilai desimal
 * adalah ID akun existing, sedangkan 'deleted', 'guest', dan 'system' adalah
 * kategori aktor khusus yang diterjemahkan backend.
 */
export interface ActivityFilters {
    period: ActivityPeriod;
    date_from: string;
    date_to: string;
    user_id: string;
    module: string;
    outcome: string;
    search: string;
}

export interface ActivityFilterOption {
    title: string;
    value: string;
}

export interface ActivityFilterOptions {
    users: ActivityFilterOption[];
    modules: ActivityFilterOption[];
}

/** Kontrak props halaman Riwayat Aktivitas Vue/Inertia. */
export interface ActivityLogsProps extends PageProps {
    activities: ActivityPage;
    filters: ActivityFilters;
    filterOptions: ActivityFilterOptions;
    /** Zona waktu bisnis tampilan aktivitas (IANA); backend selalu mengirimnya dan frontend tidak menebak zona browser. */
    activityTimeZone: string;
}

export interface DashboardDateRange {
    start: string;
    end: string;
}

export interface MachineSummary {
    total: number;
    active: number;
    inactive: number;
}

export interface PmStatus {
    completed: number;
    overdue: number;
    total: number;
}

export interface PmRatePoint {
    month_key: string;
    month_label: string;
    target_percentage: number;
    actual_percentage: number;
}

export interface BreakdownDurationPoint {
    part_name: string;
    total_duration_hours: number;
    total_breakdown_count: number;
}

export interface ClosedBreakdownLog {
    title: string;
    machine_name: string;
    part_name: string;
    closed_date_label: string;
    status: string;
}

export interface NotificationEndpoints {
    index: string;
    readAll: string;
    readTemplate: string;
    fallback: string;
}

export interface DashboardProps extends PageProps {
    auth: AuthProps;
    manageAi: boolean;
    dateRange: DashboardDateRange;
    defaultDateRange: DashboardDateRange;
    machineSummary: MachineSummary;
    pmStatus: PmStatus;
    mtbfHours: number;
    mtbrHours: number;
    pmRateSeries: PmRatePoint[];
    breakdownDurationSeries: BreakdownDurationPoint[];
    closedBreakdownLogs: ClosedBreakdownLog[];
    loadErrorMessage: string | null;
    errors: Record<string, string>;
    notificationEndpoints: NotificationEndpoints | null;
}

export interface MachineLocation {
    id: number;
    location_name: string;
    is_active: boolean;
}

export interface MasterMachine {
    id: number;
    machine_code: string;
    machine_name: string;
    description: string | null;
    location_id: number;
    location_name: string;
    lifecycle_status: 'active' | 'inactive' | 'retired';
    created_at: string | null;
    updated_at: string | null;
    qr_image_url: string | null;
    update_url: string;
    qr_generate_url: string;
    activate_url: string | null;
    deactivate_url: string | null;
    retire_url: string | null;
    delete_url: string;
}

export interface MachineFilters {
    search: string;
    status: '' | 'active' | 'inactive' | 'retired';
    location_id: number | null;
    sort: 'machine_code' | 'machine_name';
    direction: 'asc' | 'desc';
}

export interface MasterMachineProps extends PageProps {
    auth: AuthProps;
    manageAi: boolean;
    machines: {
        data: MasterMachine[];
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
        from: number | null;
        to: number | null;
        links: { url: string | null; label: string; active: boolean }[];
        next_page_url: string | null;
        prev_page_url: string | null;
    };
    locations: MachineLocation[];
    filters: MachineFilters;
    statusChoices: { value: string; label: string }[];
    storeUrl: string;
    flash: { success: string | null; error: string | null };
    errors: Record<string, string>;
    notificationEndpoints: NotificationEndpoints | null;
}

/** Kontrak props halaman Master Action; Laravel tetap otoritas validasi dan lifecycle. */
export type MasterActionCategory = 'legacy_unclassified' | 'condition' | 'maintenance';
export type MasterActionConditionCode = 'ok' | 'ng';
export type PresetActionCategory = Exclude<MasterActionCategory, 'legacy_unclassified'>;

export interface MasterAction {
    id: number;
    action_label: string;
    category: MasterActionCategory;
    semantic_code: MasterActionConditionCode | null;
    is_active: boolean;
    update_url: string;
    activate_url: string;
    deactivate_url: string;
}

/** Item katalog Action yang tersedia untuk dipilih ke Preset. */
export interface PresetActionCatalogItem {
    id: number;
    action_label: string;
    category: MasterActionCategory;
    is_active?: boolean;
}

/** Anggota Preset dengan penilaian kontekstual dari pivot Preset. */
export interface PresetActionMember extends PresetActionCatalogItem {
    semantic_code: MasterActionConditionCode | null;
}

export interface MasterActionPreset {
    id: number;
    preset_name: string;
    description: string | null;
    is_active: boolean;
    actions: PresetActionMember[];
}

export interface MasterActionPresetPage {
    data: MasterActionPreset[];
    current_page: number;
    last_page: number;
    per_page: number;
    from: number | null;
    to: number | null;
    total: number;
}


export interface MasterActionProps extends PageProps {
    auth: AuthProps;
    manageAi: boolean;
    actions: {
        data: MasterAction[];
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
        from: number | null;
        to: number | null;
        links: { url: string | null; label: string; active: boolean }[];
        next_page_url: string | null;
        prev_page_url: string | null;
    };
    filters: { search: string; status: 'all' | 'active' | 'inactive'; category: 'all' | MasterActionCategory };
    storeUrl: string;
    presetActions: PresetActionCatalogItem[];
    presetIndexUrl: string;
    presetStoreUrl: string;
    presetUpdateUrlTemplate: string;
    presetToggleUrlTemplate: string;
    flash: { success: string | null; error: string | null };
    errors: Record<string, string>;
    notificationEndpoints: NotificationEndpoints | null;
}

export type ProofState = 'server' | 'client';

/** Kontrak props halaman bukti SPA-03. */
export interface SpaProofProps {
    auth: AuthProps;
    proofStage: string;
    state: ProofState;
    clientVisitUrl: string;
    serverVisitUrl: string;
}

/** Kontrak props halaman kandidat create/edit Master Checksheet; server tetap otoritas. */
export interface ChecksheetCandidateMachine {
    id: number;
    code: string;
    name: string;
    location: string | null;
}

export type ChecksheetConditionCode = 'ok' | 'ng';

export interface ChecksheetCandidateAction {
    id: number;
    action_label: string;
    category: MasterActionCategory;
    is_active: boolean;
}

export interface ChecksheetActionMember {
    id: number;
    semantic_code: ChecksheetConditionCode | null;
    position?: number;
}

export interface ChecksheetCandidatePreset {
    id: number;
    preset_name: string;
    actions: ChecksheetActionMember[];
}

export interface ChecksheetCandidate {
    id: number | null;
    checksheet_code: string;
    checksheet_name: string;
    description: string;
    is_active: boolean;
}

/** Payload wizard sesuai FormRequest; urutan kunci tidak penting untuk validasi. */
export interface WizardPayload {
    selected_machine_ids: number[];
    parts: Record<string, { id: string; name: string; description?: string }[]>;
    standards: Record<string, (Record<string, unknown> & { draftKey?: string })[]>;
    schedule: {
        frequency_type: string;
        weekly_days: number[];
        monthly_day: number | null;
        operational_from: string;
        start_date?: string | null;
        generate_until?: string | null;
    };
}

export interface ChecksheetCandidateProps extends PageProps {
    scheduleDatesUrl: string;
    auth: AuthProps;
    manageAi: boolean;
    isEdit: boolean;
    checksheet: ChecksheetCandidate;
    machines: ChecksheetCandidateMachine[];
    actions: ChecksheetCandidateAction[];
    payload: WizardPayload | null;
    originalMachineIds: number[];
    originalSchedule: WizardPayload['schedule'] | null;
    storeUrl: string;
    submitUrl: string;
    showUrl: string | null;
    previewUrl: string | null;
    applyUrl: string | null;
    indexUrl: string;
    presetIndexUrl: string;
    actionStoreUrl: string;
    notificationEndpoints: NotificationEndpoints;
}

/** Opsi Master Action pada Standard detail; semantic_code hanya untuk aksi kondisi. */
export interface ChecksheetDetailActionOption {
    id: number;
    label: string;
    semantic_code: ChecksheetConditionCode | null;
}

export interface ChecksheetDetailStandard {
    id: number;
    name: string;
    description: string | null;
    input_type: string;
    is_required: boolean;
    is_active: boolean;
    unit: string | null;
    target_value: string | number | null;
    min_value: string | number | null;
    max_value: string | number | null;
    condition_options: ChecksheetDetailActionOption[];
    maintenance_options: ChecksheetDetailActionOption[];
    legacy_options: string[];
}

export interface ChecksheetDetailPart {
    id: number;
    name: string;
    description: string | null;
    is_active: boolean;
    standards: ChecksheetDetailStandard[];
}

export interface ChecksheetDetailMachine {
    id: number;
    code: string | null;
    name: string | null;
    location: string | null;
    /** Jadwal current era milik assignment; kosong bila assignment dormant. */
    schedules: ChecksheetDetailSchedule[];
    parts: ChecksheetDetailPart[];
}

export interface ChecksheetDetailSchedule {
    id: number;
    frequency_type: string;
    weekly_days: number[];
    monthly_day: number | null;
    operational_from: string | null;
    start_date: string | null;
    generate_until: string | null;
    is_active: boolean;
}

export interface ChecksheetDetailReconcileTotals {
    examined: number;
    created: number;
    restored: number;
    removed: number;
    unchanged: number;
    conflicts: number;
}

export interface ChecksheetDetailReconcileSchedule {
    id: number;
    machine_code: string | null;
    machine_name: string | null;
    frequency_type: string;
    result: ChecksheetDetailReconcileTotals;
}

/**
 * Rekonsiliasi jadwal hanya aksi lanjutan terpisah dari wizard Step 6.
 * can_apply menentukan tombol; server tetap memvalidasi ulang saat menerapkan.
 */
export interface ChecksheetDetailReconcile {
    state: 'inactive' | 'empty' | 'unresolved' | 'conflict' | 'unchanged' | 'ready';
    can_apply: boolean;
    message: string;
    message_type: 'info' | 'warning' | 'error';
    selected: number;
    totals: ChecksheetDetailReconcileTotals;
    schedules: ChecksheetDetailReconcileSchedule[];
}

export interface ChecksheetDetailProps extends PageProps {
    auth: AuthProps;
    manageAi: boolean;
    notificationEndpoints: NotificationEndpoints;
    checksheet: {
        id: number;
        code: string;
        name: string;
        description: string | null;
        is_active: boolean;
        machine_count: number;
    };
    machines: ChecksheetDetailMachine[];
    reconcile?: ChecksheetDetailReconcile | null;
    dormantAssignments: {
        assignment_id: number;
        machine_code: string | null;
        machine_name: string | null;
        reason: string;
        instruction: string;
    }[];
    urls: {
        index: string;
        edit: string;
        delete: string;
        reconcile: string;
    };
    flash: {
        success: string | null;
        error: string | null;
    };
}

export interface ChecksheetIndexRow {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
    machine_count: number;
    part_count: number;
    standard_count: number;
    schedule_label: string | null;
    show_url: string;
    edit_url: string;
    status_url: string;
    delete_url: string;
}

export interface ChecksheetIndexProps extends PageProps {
    auth: AuthProps;
    manageAi: boolean;
    notificationEndpoints: NotificationEndpoints;
    checksheets: {
        data: ChecksheetIndexRow[];
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
    };
    filters: {
        search: string;
        status: string;
        location_id: number | null;
        machine_id: number | null;
    };
    locations: { id: number; name: string }[];
    machines: { id: number; code: string; name: string }[];
    urls: { index: string; create: string; actions: string };
    flash: { success: string | null; error: string | null };
}

export interface ExecutorActionOption {
    action_id: number;
    label: string;
    semantic_code: string | null;
}

export interface ExecutorContextualResult {
    version: string;
    selection_mode: string;
    condition_actions: ExecutorActionOption[];
    maintenance_actions: ExecutorActionOption[];
    result: {
        condition_action_id: number | null;
        condition_semantic_code: string | null;
        maintenance_state: 'performed' | 'none' | null;
        maintenance_action_ids: number[];
    };
}

/** Media dokumentasi Standard pada eksekusi V2; bentuk sama untuk semua konteks baca. */
export interface ExecutorMedia {
    id: number;
    fileName: string;
    fileType: 'photo' | 'video';
    fileSize: number;
    url: string;
}

export interface ExecutorStandard {
    id: number;
    name: string;
    inputType: 'action' | 'number' | 'range';
    selectionMode: 'single' | 'multiple' | 'contextual' | null;
    required: boolean;
    actionOptions: (string | ExecutorActionOption)[];
    selectedActions: string[];
    actionValue: string | null;
    numberValue: string | number | null;
    targetValue: string | number | null;
    minValue: string | number | null;
    maxValue: string | number | null;
    unit: string | null;
    warningMessage: string | null;
    isWarning: boolean;
    standardNote: string | null;
    description: string | null;
    contextual: ExecutorContextualResult | null;
    media: ExecutorMedia[];

    /**
     * True hanya ketika kontrak penyimpanan Standard mendukung catatan Operator
     * per Standard (V2). Standard legacy memakai catatan Part historis. Field ini
     * opsional agar proyeksi lama yang belum membawanya tetap infer lewat marker
     * kontrak V2 (standardNote / contextual).
     */
    standardNoteSupported?: boolean;
}

export interface ExecutorPart {
    id: number | null;
    key: string;
    /**
     * Identitas Execution Part beku. Hanya tersedia pada execution part_v1
     * yang sudah dimulai; preview tidak memiliki nilai ini sehingga editor
     * catatan canonical tidak boleh diaktifkan dari Part sintetis.
     */
    executionPartId?: number | null;
    name: string;
    description: string | null;
    note: string | null;
    standards: ExecutorStandard[];
    historicalMedia: ExecutorMedia[];
}

/**
 * Kontrak penyimpanan execution: legacy atau V2 (contextual maupun numeric
 * non-contextual). Sumber definisi dan kunci input ditentukan secara
 * terpisah oleh keberadaan snapshot.
 */
export type ExecutorContract = 'legacy' | 'non_contextual_v2' | 'contextual_v2';

/**
 * Kontrak lokasi catatan dan dokumentasi, terpisah dari ExecutorContract
 * yang menentukan renderer Standard. Nilai `previous` mempertahankan
 * perilaku historis; `part_v1` memakai satu catatan dan satu area
 * dokumentasi per Execution Part beku.
 */
export type NotesContract = 'previous' | 'part_v1';

/**
 * Sumber definisi berasal dari master untuk preview, snapshot beku bila ada,
 * atau mekanisme legacy existing untuk execution tanpa snapshot.
 */
export type ExecutorDefinitionSource = 'master_preview' | 'frozen_snapshot' | 'legacy_existing';

export interface ExecutorProps extends PageProps {
    mode: 'preview' | 'execution';
    executionContract: ExecutorContract;
    definitionSource: ExecutorDefinitionSource;
    machine: { code: string; name: string; location: string; is_active: boolean };
    identity: {
        occurrence: { id: number; scheduled_date: string | null; status: string | null };
        execution: { id: number; revision: number; status: string; operator_name: string | null; definition_version: string; notes_contract?: NotesContract } | null;
    };
    checksheet: { code: string; name: string };
    scheduledDate: string | null;
    expectedOccurrenceId: number;
    execution: { id: number; revision: number; status: string; operatorName: string | null } | null;
    parts: (ExecutorPart | { part_id: number | null; name: string; standard_count: number; required_count: number })[];
    unassignedMedia: (ExecutorMedia & { partNameSnapshot: string | null })[];
    startUrl: string | null;
    draftUrl: string | null;
    submitUrl: string | null;
    uploadUrl: string;
    mediaDeleteUrlTemplate: string;
    returnUrl: string;
    showUrl: string;
    flash: { success: string | null; error: string | null };
}
