import type {
    ActivityChange,
    ActivityDetail,
    ActivityFilterOption,
    ActivityFilters,
    ActivityOutcome,
} from '../../../types';

/**
 * Helper murni Riwayat Aktivitas.
 *
 * Server tetap pemilik data, filter, dan pagination. Helper ini hanya
 * menerjemahkan state filter lokal menjadi query yang sesuai kontrak dan
 * menyiapkan opsi/label bisnis untuk ditampilkan, tanpa mengubah makna
 * filter khusus aktor ('deleted', 'guest', 'system').
 */

export interface ActivityOutcomeMeta {
    label: string;
    color: string;
    icon: string;
}

/** Label outcome dibekukan bersama backend; warna tidak pernah menjadi satu-satunya pembeda. */
const OUTCOME_META: Record<ActivityOutcome, ActivityOutcomeMeta> = {
    success: { label: 'Berhasil', color: 'success', icon: 'mdi-check-circle-outline' },
    failed: { label: 'Gagal', color: 'error', icon: 'mdi-close-circle-outline' },
    denied: { label: 'Ditolak', color: 'warning', icon: 'mdi-shield-alert-outline' },
    unknown: { label: 'Tidak diketahui', color: 'grey', icon: 'mdi-help-circle-outline' },
};

export const PERIOD_OPTIONS: ActivityFilterOption[] = [
    { title: 'Hari ini', value: 'today' },
    { title: 'Kustom', value: 'custom' },
];

export const OUTCOME_OPTIONS: ActivityFilterOption[] = [
    { title: 'Semua hasil', value: '' },
    { title: 'Berhasil', value: 'success' },
    { title: 'Gagal', value: 'failed' },
    { title: 'Ditolak', value: 'denied' },
    { title: 'Tidak diketahui', value: 'unknown' },
];

/**
 * Kategori aktor khusus. 'deleted' hanya berarti actor_type user dengan
 * user_id null; 'guest' hanya berarti baris actor_type guest sungguhan
 * (login gagal anonim dikirim backend sebagai unauthenticated dan tidak
 * masuk kategori ini); sistem adalah kategori terpisah dan tidak boleh
 * digabungkan ke akun terhapus.
 */
const SPECIAL_USER_OPTIONS: ActivityFilterOption[] = [
    { title: 'Akun terhapus / tidak diketahui', value: 'deleted' },
    { title: 'Tamu', value: 'guest' },
    { title: 'Sistem', value: 'system' },
];

/** Nilai identity_kind backend yang sah untuk aktor. */
const ACTOR_IDENTITY_KINDS: Record<string, boolean> = {
    current_account: true,
    deleted_account: true,
    unauthenticated: true,
    guest: true,
    system: true,
};

/** Nilai identity_kind backend yang sah untuk pengguna terdampak. */
const AFFECTED_IDENTITY_KINDS: Record<string, boolean> = {
    current_account: true,
    deleted_account: true,
};

export const DEFAULT_ACTIVITY_FILTERS: ActivityFilters = {
    period: 'today',
    date_from: '',
    date_to: '',
    user_id: '',
    module: '',
    outcome: '',
    search: '',
};

/**
 * Zona waktu bisnis Riwayat Aktivitas (WIB). Backend adalah otoritas zona
 * ini dan selalu mengirimnya sebagai prop activityTimeZone yang wajib;
 * konstanta hanya menamai zona bisnis tersebut untuk label WIB, bukan
 * cadangan diam-diam apabila prop hilang.
 */
export const DEFAULT_ACTIVITY_TIME_ZONE = 'Asia/Jakarta';

function asString(value: unknown): string {
    if (typeof value === 'string') {
        return value;
    }

    return value === null || value === undefined ? '' : String(value);
}

/**
 * Normalisasi filter dari server menjadi bentuk lokal yang aman.
 * Periode selain 'custom' selalu dianggap 'today' agar tampilan filter
 * tidak pernah berada pada nilai yang tidak dikenal kontrak.
 */
export function normalizeActivityFilters(
    raw: Partial<Record<keyof ActivityFilters, unknown>> | null | undefined,
): ActivityFilters {
    return {
        period: raw?.period === 'custom' ? 'custom' : 'today',
        date_from: asString(raw?.date_from),
        date_to: asString(raw?.date_to),
        user_id: asString(raw?.user_id),
        module: asString(raw?.module),
        outcome: asString(raw?.outcome),
        search: asString(raw?.search),
    };
}

/**
 * Susun query Inertia dari state filter dan halaman tujuan.
 * Parameter kosong tidak dikirim karena backend memperlakukan ketiadaan
 * parameter sebagai "semua"; tanggal hanya dikirim pada periode kustom,
 * dan halaman pertama tidak perlu ditulis eksplisit.
 */
export function buildActivityQuery(
    filters: ActivityFilters,
    page: number,
): Record<string, string | number> {
    const query: Record<string, string | number> = { period: filters.period };

    if (filters.period === 'custom') {
        if (filters.date_from !== '') {
            query.date_from = filters.date_from;
        }
        if (filters.date_to !== '') {
            query.date_to = filters.date_to;
        }
    }

    if (filters.user_id !== '') {
        query.user_id = filters.user_id;
    }
    if (filters.module !== '') {
        query.module = filters.module;
    }
    if (filters.outcome !== '') {
        query.outcome = filters.outcome;
    }
    if (filters.search !== '') {
        query.search = filters.search;
    }
    if (page > 1) {
        query.page = page;
    }

    return query;
}

/**
 * Rentang kustom hanya boleh dikirim ke backend setelah lengkap dan valid:
 * kedua tanggal wajib terisi dengan format Y-m-d dan tanggal mulai tidak
 * boleh setelah tanggal selesai. Rentang yang belum lengkap adalah draf
 * lokal, bukan query, agar validation redirect backend tidak pernah
 * mengembalikan Admin ke keadaan default secara diam-diam.
 */
export function isCompleteCustomRange(filters: ActivityFilters): boolean {
    if (filters.period !== 'custom') {
        return true;
    }

    const datePattern = /^\d{4}-\d{2}-\d{2}$/;
    if (!datePattern.test(filters.date_from) || !datePattern.test(filters.date_to)) {
        return false;
    }

    const from = new Date(`${filters.date_from}T00:00:00Z`);
    const to = new Date(`${filters.date_to}T00:00:00Z`);
    if (Number.isNaN(from.getTime()) || Number.isNaN(to.getTime())) {
        return false;
    }

    return from.getTime() <= to.getTime();
}

/** Filter dianggap aktif apabila menyimpang dari keadaan default Hari ini.
 * Tanggal hanya dihitung pada periode kustom: pada mode Hari ini backend
 * menggemakan tanggal hari ini sebagai date_from/date_to, dan tanggal itu
 * bukan filter aktif yang dipilih Admin.
 */
export function hasActiveActivityFilters(filters: ActivityFilters): boolean {
    return filters.period === 'custom'
        || filters.user_id !== ''
        || filters.module !== ''
        || filters.outcome !== ''
        || filters.search !== '';
}

/**
 * Jumlah filter lanjutan mobile yang aktif (Pengguna, Modul, Hasil).
 * Periode dan pencarian selalu terlihat di mobile sehingga tidak ikut
 * dihitung di sini; nilai ini menjadi penanda jumlah pada tombol buka
 * filter lanjutan, bukan sumber kebenaran filter itu sendiri.
 */
export function countActiveAdvancedFilters(filters: ActivityFilters): number {
    let count = 0;
    if (filters.user_id !== '') {
        count += 1;
    }
    if (filters.module !== '') {
        count += 1;
    }
    if (filters.outcome !== '') {
        count += 1;
    }

    return count;
}

/**
 * Opsi pengguna: semua pengguna, akun existing dari backend, lalu kategori
 * khusus. Nilai kosong dan nilai khusus yang mungkin sudah dikirim backend
 * disaring agar tidak muncul dua kali.
 */
export function buildUserFilterOptions(
    users: ActivityFilterOption[] | null | undefined,
): ActivityFilterOption[] {
    const specialValues = new Set(SPECIAL_USER_OPTIONS.map((option) => option.value));
    const existing = (users ?? []).filter(
        (option) => option.value !== '' && !specialValues.has(option.value),
    );

    return [{ title: 'Semua pengguna', value: '' }, ...existing, ...SPECIAL_USER_OPTIONS];
}

/** Opsi modul berasal dari backend; frontend hanya menambahkan pilihan "semua modul". */
export function buildModuleFilterOptions(
    modules: ActivityFilterOption[] | null | undefined,
): ActivityFilterOption[] {
    return [{ title: 'Semua modul', value: '' }, ...(modules ?? []).filter((option) => option.value !== '')];
}

/** Meta label outcome; nilai di luar kontrak diperlakukan sebagai tidak diketahui. */
export function outcomeMeta(outcome: string): ActivityOutcomeMeta {
    return OUTCOME_META[outcome as ActivityOutcome] ?? OUTCOME_META.unknown;
}

/** Label jenis aktor untuk sublabel; label utama aktor selalu berasal dari backend. */
export function actorTypeLabel(type: string): string {
    switch (type) {
        case 'guest':
            return 'Pengguna belum terautentikasi';
        case 'system':
            return 'Sistem';
        default:
            return 'Pengguna';
    }
}

/**
 * Sublabel aktor dari identity_kind backend. current_account selalu
 * ditandai sebagai akun saat ini, bukan nama saat kejadian berlangsung;
 * nilai asing jatuh ke label generik agar identitas tidak pernah
 * diklaim historis tanpa bukti. Label role backend bila tersedia
 * ditampilkan lebih dulu, misalnya Admin · Akun saat ini.
 */
export function actorIdentityLabel(identityKind: string, roleLabel?: string | null): string {
    switch (identityKind) {
        case 'current_account':
            return roleLabel ? `${roleLabel} · Akun saat ini` : 'Akun saat ini';
        case 'deleted_account':
            return 'Akun terhapus';
        case 'unauthenticated':
            return 'Belum terautentikasi';
        case 'guest':
            return 'Tamu';
        case 'system':
            return 'Sistem';
        default:
            return 'Identitas tidak tersedia';
    }
}

/** Sublabel pengguna terdampak dari identity_kind backend. */
export function affectedIdentityLabel(identityKind: string, roleLabel?: string | null): string {
    switch (identityKind) {
        case 'current_account':
            return roleLabel ? `${roleLabel} · Akun saat ini` : 'Akun saat ini';
        case 'deleted_account':
            return 'Akun terhapus';
        default:
            return 'Identitas tidak tersedia';
    }
}

/**
 * Format nilai before/after secara bisnis berdasarkan field mesinnya.
 * Field tidak dirender sebagai teks, hanya dipakai memilih format:
 * is_active menjadi Aktif/Nonaktif untuk semua representasi boolean
 * (true/false, 1/0, '1'/'0'), manage_ai menjadi Diizinkan/Tidak
 * diizinkan, role menjadi Admin/Operator. Boolean field lain tetap
 * Ya/Tidak. Nilai kosong ditampilkan sebagai tanda hubung.
 */
export function formatActivityValue(value: ActivityChange['before'], field?: string): string {
    if (value === null || value === undefined) {
        return '-';
    }

    const isActiveBoolean = value === true || value === 1 || value === '1';
    const isInactiveBoolean = value === false || value === 0 || value === '0';

    if (field === 'is_active') {
        if (isActiveBoolean) {
            return 'Aktif';
        }
        if (isInactiveBoolean) {
            return 'Nonaktif';
        }
        return 'Disembunyikan';
    }

    if (field === 'manage_ai') {
        if (isActiveBoolean) {
            return 'Diizinkan';
        }
        if (isInactiveBoolean) {
            return 'Tidak diizinkan';
        }
        return 'Disembunyikan';
    }

    if (field === 'role') {
        if (value === 'admin') {
            return 'Admin';
        }
        if (value === 'operator') {
            return 'Operator';
        }
        return 'Disembunyikan';
    }

    if (typeof value === 'boolean') {
        return value ? 'Ya' : 'Tidak';
    }
    if (typeof value === 'string') {
        return value === '' ? '-' : value;
    }

    return String(value);
}

const occurredAtFormatters = new Map<string, { formatter: Intl.DateTimeFormat; effectiveZone: string }>();

function occurredAtFormatter(timeZone: string): { formatter: Intl.DateTimeFormat; effectiveZone: string } {
    // Formatter mahal dibuat sekali per zona. Pasangan formatter dan zona
    // efektifnya disimpan bersama, agar panggilan cache berikutnya untuk
    // zona tidak valid tetap memakai label WIB yang sama seperti panggilan
    // pertama (zona tidak valid jatuh ke WIB agar tampilan tidak rusak).
    const cached = occurredAtFormatters.get(timeZone);
    if (cached) {
        return cached;
    }

    const options: Intl.DateTimeFormatOptions = {
        timeZone,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
        timeZoneName: 'short',
    };

    try {
        const entry = { formatter: new Intl.DateTimeFormat('id-ID', options), effectiveZone: timeZone };
        occurredAtFormatters.set(timeZone, entry);
        return entry;
    } catch {
        const entry = {
            formatter: new Intl.DateTimeFormat('id-ID', { ...options, timeZone: DEFAULT_ACTIVITY_TIME_ZONE }),
            effectiveZone: DEFAULT_ACTIVITY_TIME_ZONE,
        };
        occurredAtFormatters.set(timeZone, entry);
        return entry;
    }
}

/**
 * Format timestamp aktivitas ke zona waktu bisnis wajib dari backend.
 *
 * Kontrak backend adalah ISO 8601 dengan instant sebenarnya (akhiran Z
 * atau offset); pemisah spasi dinormalisasi ke 'T' agar bentuk database
 * lama tetap terbaca. Zona eksplisit pada Intl membuat hasil tidak
 * bergantung pada zona browser. Nilai kosong/invalid tetap '-'.
 */
export function formatOccurredAt(value: string | null, timeZone: string): string {
    if (!value) {
        return '-';
    }

    const date = new Date(value.includes('T') ? value : value.replace(' ', 'T'));
    if (Number.isNaN(date.getTime())) {
        return '-';
    }

    const { formatter, effectiveZone } = occurredAtFormatter(timeZone);
    const dateParts = formatter.formatToParts(date);
    const part = (type: string): string => dateParts.find((candidate) => candidate.type === type)?.value ?? '';
    // Nama pendek ICU untuk Asia/Jakarta tidak konsisten antar browser
    // (ada yang menulis GMT+07), jadi label WIB ditulis literal hanya
    // untuk zona bisnis tersebut; zona lain memakai nama dari Intl.
    const zoneLabel = effectiveZone === DEFAULT_ACTIVITY_TIME_ZONE ? 'WIB' : part('timeZoneName');

    return `${part('year')}-${part('month')}-${part('day')} ${part('hour')}:${part('minute')} ${zoneLabel}`.trim();
}

function isActivityChange(value: unknown): value is ActivityChange {
    if (value === null || typeof value !== 'object') {
        return false;
    }

    const change = value as Record<string, unknown>;
    const scalar = (item: unknown): boolean =>
        item === null || typeof item === 'string' || typeof item === 'number' || typeof item === 'boolean';

    return typeof change.field === 'string'
        && typeof change.label === 'string'
        && scalar(change.before)
        && scalar(change.after);
}

const ACTOR_TYPES: Record<string, boolean> = { user: true, guest: true, system: true };
const OUTCOMES: Record<string, boolean> = { success: true, failed: true, denied: true, unknown: true };

/**
 * Validasi langsung body JSON detail menjadi kontrak ActivityDetail.
 * Response detail dibekukan sebagai objek langsung, sehingga wrapper atau
 * bentuk lain ditolak dan dialog menampilkan error generik, bukan data
 * yang tidak dikenal kontrak. Outcome di luar kontrak diturunkan menjadi
 * 'unknown' agar detail yang sah tetap terbaca sebagai tidak diketahui.
 */
export function parseActivityDetail(body: unknown): ActivityDetail | null {
    if (body === null || typeof body !== 'object') {
        return null;
    }

    const detail = body as Record<string, unknown>;
    const actor = detail.actor as Record<string, unknown> | null;
    const moduleRef = detail.module as Record<string, unknown> | null;
    const actionRef = detail.action as Record<string, unknown> | null;
    const occurredAt = detail.occurred_at;

    if (typeof detail.id !== 'number'
        || !(typeof occurredAt === 'string' || occurredAt === null)
        || actor === null || typeof actor !== 'object'
        || typeof actor.name !== 'string'
        || typeof actor.type !== 'string'
        || ACTOR_TYPES[actor.type] !== true
        || moduleRef === null || typeof moduleRef !== 'object'
        || typeof moduleRef.code !== 'string'
        || typeof moduleRef.label !== 'string'
        || actionRef === null || typeof actionRef !== 'object'
        || typeof actionRef.code !== 'string'
        || typeof actionRef.label !== 'string') {
        return null;
    }

    const description = detail.description;
    if (!(typeof description === 'string' || description === null || description === undefined)) {
        return null;
    }

    const changes = detail.changes;
    if (!Array.isArray(changes) || !changes.every(isActivityChange)) {
        return null;
    }

    // Kontrak wajib sesudah konsolidasi: security shape actor dan
    // affected selalu ada. Body tanpa identity_kind atau affected yang
    // tidak valid ditolak sebagai detail tidak dapat dimuat, bukan
    // diisi diam-diam dengan nilai kompatibilitas lama. role_label boleh
    // null untuk fallback aman, tetapi bila hadir harus berupa string.
    if (typeof actor.identity_kind !== 'string' || ACTOR_IDENTITY_KINDS[actor.identity_kind] !== true) {
        return null;
    }

    if (!(typeof actor.role_label === 'string' || actor.role_label === null)) {
        return null;
    }

    const affected = detail.affected;
    let parsedAffected: ActivityDetail['affected'] = null;
    if (affected !== null) {
        if (typeof affected !== 'object') {
            return null;
        }

        const affectedRecord = affected as Record<string, unknown>;
        if (affectedRecord.type !== 'user'
            || typeof affectedRecord.id !== 'number'
            || !Number.isInteger(affectedRecord.id)
            || affectedRecord.id <= 0
            || typeof affectedRecord.name !== 'string'
            || !(typeof affectedRecord.role_label === 'string' || affectedRecord.role_label === null)
            || typeof affectedRecord.identity_kind !== 'string'
            || AFFECTED_IDENTITY_KINDS[affectedRecord.identity_kind] !== true) {
            return null;
        }

        parsedAffected = {
            type: 'user',
            id: affectedRecord.id,
            name: affectedRecord.name,
            role_label: affectedRecord.role_label,
            identity_kind: affectedRecord.identity_kind as NonNullable<ActivityDetail['affected']>['identity_kind'],
        };
    }

    const outcome = typeof detail.outcome === 'string' && OUTCOMES[detail.outcome] === true
        ? detail.outcome as ActivityOutcome
        : 'unknown';

    return {
        id: detail.id,
        occurred_at: occurredAt,
        actor: {
            type: actor.type as ActivityDetail['actor']['type'],
            name: actor.name,
            role_label: actor.role_label,
            identity_kind: actor.identity_kind as ActivityDetail['actor']['identity_kind'],
        },
        affected: parsedAffected,
        module: { code: moduleRef.code, label: moduleRef.label },
        action: { code: actionRef.code, label: actionRef.label },
        outcome,
        description: typeof description === 'string' ? description : null,
        changes,
    };
}
