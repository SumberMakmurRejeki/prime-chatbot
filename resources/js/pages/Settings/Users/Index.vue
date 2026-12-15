<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, shallowRef, watch } from 'vue';
import { useDisplay } from 'vuetify';
import { Head, router, usePage } from '@inertiajs/vue3';
import AppShell from '../../../layouts/AppShell.vue';
import PageHeader from '../../../components/PageHeader.vue';
import PrimePagination from '../../../components/PrimePagination.vue';
import ResetPasswordDialog from '../../../components/settings/users/ResetPasswordDialog.vue';
import TemporaryPasswordDialog from '../../../components/settings/users/TemporaryPasswordDialog.vue';
import UserFormDialog from '../../../components/settings/users/UserFormDialog.vue';
import type { UserFormPayload } from '../../../components/settings/users/UserFormDialog.vue';
import type { ManagedUser, ManagedUsersProps, NotificationEndpoints, SharedProps } from '../../../types';

// Kontrak halaman ini menggabungkan props khusus Manajemen Pengguna dengan
// props global HandleInertiaRequests (auth, flash, actorName, role).
// `modalState`/`editingUser`/`resetPasswordUser` adalah kontrak reopen setelah
// redirect validasi Inertia: index menggemakan target dari old input agar
// dialog yang benar terbuka kembali; credential tidak pernah ikut di sini.
type UsersPageProps = ManagedUsersProps & SharedProps & {
    notificationEndpoints?: NotificationEndpoints | null;
    modalState?: { action: string | null; user_id: string | number | null };
    editingUser?: ManagedUser | null;
    resetPasswordUser?: ManagedUser | null;
};

const props = defineProps<UsersPageProps>();
const page = usePage();
const { width } = useDisplay();

const basePath = computed(() => String(page.url).split('?')[0] || '/settings/users');
const useCards = computed(() => width.value < 768);

const search = shallowRef(props.filters.search);
const roleFilter = shallowRef(props.filters.role);
const statusFilter = shallowRef(props.filters.status);

const navigating = shallowRef(false);
let searchTimer: ReturnType<typeof setTimeout> | undefined;
let pendingSearch: string | null = null;
let unsubscribeRouter: (() => void) | null = null;

// Dialog form pengguna (create memakai JSON credential; edit memakai redirect Inertia).
const formOpen = shallowRef(false);
const formMode = shallowRef<'create' | 'edit'>('create');
const formUser = shallowRef<ManagedUser | null>(null);
const formErrors = shallowRef<Record<string, string>>({});
const formSummaryError = shallowRef<string | null>(null);
const createSubmitting = shallowRef(false);
const editSubmitting = shallowRef(false);
const formSubmitting = computed(() => (formMode.value === 'create' ? createSubmitting.value : editSubmitting.value));
const addUserTrigger = shallowRef<HTMLElement | null>(null);
const formTrigger = shallowRef<HTMLElement | null>(null);

// Dialog reset password: token sequence menjaga response terlambat tidak
// membuka dialog password untuk target yang sudah berubah atau ditutup.
const resetOpen = shallowRef(false);
const resetUser = shallowRef<ManagedUser | null>(null);
const resetErrors = shallowRef<Record<string, string>>({});
const resetSummaryError = shallowRef<string | null>(null);
const resetSubmitting = shallowRef(false);
const resetDialog = shallowRef<InstanceType<typeof ResetPasswordDialog> | null>(null);
const resetTrigger = shallowRef<HTMLElement | null>(null);
let resetRequestSeq = 0;
let resetController: AbortController | null = null;

// Dialog password sementara: plaintext hanya hidup pada ref transien ini dan
// dikosongkan saat dialog ditutup, halaman ditinggalkan, atau komponen lepas.
const temporaryOpen = shallowRef(false);
const temporaryPassword = shallowRef('');
const temporaryExpiresAt = shallowRef<string | null>(null);
const temporaryUser = shallowRef<Pick<ManagedUser, 'name' | 'username'> | null>(null);
const temporaryTrigger = shallowRef<HTMLElement | null>(null);
let pendingListRefresh = false;
let createRequestSeq = 0;
let createController: AbortController | null = null;

// Konfirmasi status dan hapus memakai redirect Inertia existing.
const statusTarget = shallowRef<ManagedUser | null>(null);
const statusProcessing = shallowRef(false);
const statusError = shallowRef<string | null>(null);
const statusTrigger = shallowRef<HTMLElement | null>(null);

const deleteTarget = shallowRef<ManagedUser | null>(null);
const deleteProcessing = shallowRef(false);
const deleteError = shallowRef<string | null>(null);
const deleteTrigger = shallowRef<HTMLElement | null>(null);

const headers = [
    { title: 'No', key: 'no', sortable: false },
    { title: 'Nama', key: 'name', sortable: false },
    { title: 'Username', key: 'username', sortable: false },
    { title: 'Role', key: 'role', sortable: false },
    { title: 'Status', key: 'is_active', sortable: false },
    { title: 'Kelola AI', key: 'manage_ai', sortable: false },
    { title: 'Last Login', key: 'last_login_at', sortable: false },
    { title: 'Aksi', key: 'actions', sortable: false, align: 'end' as const },
];

const roleItems = [
    { title: 'Semua Role', value: '' },
    { title: 'Admin', value: 'admin' },
    { title: 'Operator', value: 'operator' },
];

const statusItems = [
    { title: 'Semua Status', value: '' },
    { title: 'Aktif', value: 'active' },
    { title: 'Nonaktif', value: 'inactive' },
];

const isFilterActive = computed(() => Boolean(
    props.filters.search || props.filters.role || props.filters.status,
));

const emptyText = computed(() => (isFilterActive.value
    ? 'Tidak ada user yang sesuai dengan pencarian atau filter yang dipilih.'
    : 'Belum ada user. Tambahkan user Admin atau Operator untuk mulai menggunakan sistem.'));

function roleLabel(role: string): string {
    return role === 'admin' ? 'Admin' : 'Operator';
}

// Status Kelola AI bersifat informatif untuk seluruh Admin: kapabilitas
// hanya berlaku bagi Admin, sedangkan Operator selalu tidak berlaku.
function manageAiLabel(user: ManagedUser): string {
    if (user.role !== 'admin') {
        return 'Tidak berlaku';
    }

    return user.manage_ai ? 'Diizinkan' : 'Tidak diizinkan';
}

function formatLastLogin(value: string | null): string {
    if (!value) {
        return '-';
    }

    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
        return '-';
    }

    const pad = (part: number): string => String(part).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

async function restoreFocus(trigger: HTMLElement | null): Promise<void> {
    await nextTick();
    if (trigger?.isConnected) {
        trigger.focus();
        return;
    }

    addUserTrigger.value?.focus();
}

function normalizeErrors(raw: unknown): Record<string, string> {
    const normalized: Record<string, string> = {};
    if (raw === null || typeof raw !== 'object') {
        return normalized;
    }

    Object.entries(raw as Record<string, unknown>).forEach(([field, messages]) => {
        const message = Array.isArray(messages) ? messages[0] : messages;
        if (typeof message === 'string' && message !== '') {
            normalized[field] = message;
        }
    });

    return normalized;
}

function firstErrorMessage(errors: Record<string, string>, fallback: string): string {
    return errors.user ?? errors.session ?? errors.error ?? errors.message ?? fallback;
}

function csrfToken(): string {
    const meta = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]');
    if (meta?.content) {
        return meta.content;
    }

    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
}

/**
 * Transport JSON khusus endpoint credential (create dan reset password).
 * Response endpoint tersebut bertipe JSON no-store, sehingga fetch langsung
 * dipakai agar plaintext tidak pernah masuk Inertia props atau history.
 */
async function postCredentialJson(
    url: string,
    method: 'POST' | 'PATCH',
    payload: Record<string, unknown>,
    signal: AbortSignal,
): Promise<{ status: number; body: Record<string, unknown> | null }> {
    const token = csrfToken();
    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        cache: 'no-store',
        signal,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...(token !== '' ? { 'X-CSRF-TOKEN': token } : {}),
        },
        body: JSON.stringify(payload),
    });

    const body: unknown = await response.json().catch(() => null);
    const record = body !== null && typeof body === 'object'
        ? body as Record<string, unknown>
        : null;

    return { status: response.status, body: record };
}

function credentialStatusMessage(status: number, body: Record<string, unknown> | null, context: 'create' | 'reset'): string {
    const serverMessage = typeof body?.message === 'string' && body.message !== ''
        ? body.message
        : null;

    if (status === 401) {
        return 'Sesi tidak valid. Silakan muat ulang halaman lalu coba lagi.';
    }
    if (status === 403) {
        return 'Akses ditolak.';
    }
    if (status === 404) {
        return serverMessage ?? 'User tidak ditemukan.';
    }
    if (status === 406) {
        return serverMessage ?? (context === 'create'
            ? 'Pembuatan akun memerlukan JavaScript.'
            : 'Reset password memerlukan JavaScript.');
    }
    if (status === 419) {
        return 'Sesi atau CSRF berakhir. Muat ulang halaman lalu coba lagi.';
    }
    if (status === 429) {
        return 'Terlalu banyak percobaan. Silakan coba lagi nanti.';
    }

    return context === 'create'
        ? 'Hasil pembuatan tidak dapat dipastikan. Periksa daftar pengguna sebelum mencoba lagi.'
        : 'Hasil reset tidak dapat dipastikan. Periksa status akun sebelum mencoba lagi.';
}

function buildQuery(changes: Record<string, string | number | undefined>, resetPage: boolean): Record<string, string | number> {
    const merged: Record<string, string | number | undefined> = {
        search: props.filters.search,
        role: props.filters.role,
        status: props.filters.status,
        ...changes,
    };
    if (resetPage) {
        merged.page = 1;
    }

    const query: Record<string, string | number> = {};
    Object.entries(merged).forEach(([key, value]) => {
        if (value !== undefined && value !== '') {
            query[key] = value;
        }
    });

    return query;
}

function visit(changes: Record<string, string | number | undefined>, resetPage = false): void {
    // Ukuran halaman dan urutan tetap milik server (per_page/paginate backend);
    // frontend hanya berpindah halaman dan mengubah filter existing.
    router.get(basePath.value, buildQuery(changes, resetPage), {
        preserveState: true,
        preserveScroll: true,
    });
}

function changeRole(value: unknown): void {
    clearTimeout(searchTimer);
    pendingSearch = null;
    roleFilter.value = String(value ?? '');
    visit({ role: roleFilter.value || undefined, search: search.value }, true);
}

function changeStatus(value: unknown): void {
    clearTimeout(searchTimer);
    pendingSearch = null;
    statusFilter.value = String(value ?? '');
    visit({ status: statusFilter.value || undefined, search: search.value }, true);
}

function resetSearch(): void {
    clearTimeout(searchTimer);
    pendingSearch = '';
    search.value = '';
    visit({ search: undefined }, true);
}

function resetFilters(): void {
    clearTimeout(searchTimer);
    pendingSearch = '';
    search.value = '';
    roleFilter.value = '';
    statusFilter.value = '';
    visit({ search: undefined, role: undefined, status: undefined }, true);
}

function reloadList(): void {
    router.reload({ only: ['users', 'filters', 'loadingError'] });
}

function invalidateCreateRequest(): void {
    createRequestSeq += 1;
    createController?.abort();
    createController = null;
}

function invalidateResetRequest(): void {
    resetRequestSeq += 1;
    resetController?.abort();
    resetController = null;
}

function clearTemporaryPassword(): void {
    temporaryPassword.value = '';
    temporaryExpiresAt.value = null;
    temporaryUser.value = null;
}

function openTemporaryPassword(
    password: string,
    expiresAt: unknown,
    identity: Pick<ManagedUser, 'name' | 'username'>,
    trigger: HTMLElement | null,
): void {
    // Service create/reset hanya mengembalikan {temporary_password, expires_at};
    // identitas pengguna diambil dari isian form/target yang baru saja dikirim.
    temporaryPassword.value = password;
    temporaryExpiresAt.value = typeof expiresAt === 'string' && expiresAt !== '' ? expiresAt : null;
    temporaryUser.value = { name: identity.name, username: identity.username };
    temporaryTrigger.value = trigger;
    pendingListRefresh = true;
    temporaryOpen.value = true;
}

function handleTemporaryClosed(): void {
    temporaryOpen.value = false;
    clearTemporaryPassword();
    const trigger = temporaryTrigger.value;
    temporaryTrigger.value = null;

    // Refresh ditunda sampai dialog selesai ditutup agar reload props tidak
    // pernah membersihkan password yang sedang dibaca Admin.
    if (pendingListRefresh) {
        pendingListRefresh = false;
        reloadList();
    }

    void restoreFocus(trigger);
}

function startCreate(event?: Event): void {
    addUserTrigger.value = event?.currentTarget instanceof HTMLElement ? event.currentTarget : null;
    formTrigger.value = addUserTrigger.value;
    formMode.value = 'create';
    formUser.value = null;
    formErrors.value = {};
    formSummaryError.value = null;
    formOpen.value = true;
}

function startEdit(user: ManagedUser, event?: Event): void {
    formTrigger.value = event?.currentTarget instanceof HTMLElement ? event.currentTarget : null;
    formMode.value = 'edit';
    formUser.value = user;
    formErrors.value = {};
    formSummaryError.value = null;
    formOpen.value = true;
}

function closeForm(): void {
    if (formSubmitting.value) {
        return;
    }

    invalidateCreateRequest();
    formOpen.value = false;
    formErrors.value = {};
    formSummaryError.value = null;
    void restoreFocus(formTrigger.value);
}

async function submitCreate(payload: UserFormPayload): Promise<void> {
    if (createSubmitting.value) {
        return;
    }

    const seq = ++createRequestSeq;
    const controller = new AbortController();
    createController = controller;
    createSubmitting.value = true;
    formErrors.value = {};
    formSummaryError.value = null;

    try {
        const { status, body } = await postCredentialJson(basePath.value, 'POST', {
            name: payload.name,
            username: payload.username,
            role: payload.role,
            is_active: payload.is_active,
        }, controller.signal);

        if (seq !== createRequestSeq) {
            return;
        }

        if (status === 201) {
            const password = typeof body?.temporary_password === 'string' ? body.temporary_password : '';
            if (password === '') {
                formSummaryError.value = 'Akun mungkin sudah dibuat, tetapi password tidak diterima. Periksa daftar pengguna sebelum mencoba lagi.';
                return;
            }

            formOpen.value = false;
            openTemporaryPassword(password, body?.expires_at, {
                name: payload.name,
                username: payload.username,
            }, formTrigger.value);
            return;
        }

        if (status === 422) {
            formErrors.value = normalizeErrors(body?.errors);
            formSummaryError.value = 'Periksa kembali isian berikut, lalu coba lagi.';
            return;
        }

        formSummaryError.value = credentialStatusMessage(status, body, 'create');
    } catch {
        if (seq !== createRequestSeq) {
            return;
        }

        // Kegagalan jaringan tidak boleh menampilkan detail request atau credential.
        formSummaryError.value = 'Hasil pembuatan tidak dapat dipastikan. Periksa daftar pengguna sebelum mencoba lagi.';
    } finally {
        if (seq === createRequestSeq) {
            createSubmitting.value = false;
            if (createController === controller) {
                createController = null;
            }
        }
    }
}

function submitEdit(payload: UserFormPayload): void {
    const user = formUser.value;
    if (!user || editSubmitting.value) {
        return;
    }

    editSubmitting.value = true;
    formErrors.value = {};
    formSummaryError.value = null;

    router.put(`${basePath.value}/${user.id}`, { ...payload }, {
        preserveScroll: true,
        onSuccess: () => {
            formOpen.value = false;
            void restoreFocus(formTrigger.value);
        },
        onError: (errors) => {
            formErrors.value = normalizeErrors(errors);
            formSummaryError.value = firstErrorMessage(
                formErrors.value,
                'Perubahan ditolak. Periksa kembali isian lalu coba lagi.',
            );
        },
        onFinish: () => {
            editSubmitting.value = false;
        },
    });
}

function handleFormSave(payload: UserFormPayload): void {
    if (formMode.value === 'create') {
        void submitCreate(payload);
        return;
    }

    submitEdit(payload);
}

function startReset(user: ManagedUser, event?: Event): void {
    resetTrigger.value = event?.currentTarget instanceof HTMLElement ? event.currentTarget : null;
    invalidateResetRequest();
    resetUser.value = user;
    resetErrors.value = {};
    resetSummaryError.value = null;
    resetOpen.value = true;
}

function closeReset(): void {
    if (resetSubmitting.value) {
        return;
    }

    invalidateResetRequest();
    resetOpen.value = false;
    resetErrors.value = {};
    resetSummaryError.value = null;
    resetUser.value = null;
    void restoreFocus(resetTrigger.value);
}

async function submitReset(adminPassword: string): Promise<void> {
    const target = resetUser.value;
    if (!target || resetSubmitting.value) {
        return;
    }

    const seq = ++resetRequestSeq;
    const controller = new AbortController();
    resetController = controller;
    const requestUserId = target.id;
    resetSubmitting.value = true;
    resetErrors.value = {};
    resetSummaryError.value = null;

    try {
        const { status, body } = await postCredentialJson(
            `${basePath.value}/${requestUserId}/reset-password`,
            'PATCH',
            { admin_password: adminPassword },
            controller.signal,
        );

        // Credential konfirmasi selalu dikosongkan setelah request selesai,
        // termasuk ketika response datang setelah target dialog berubah.
        resetDialog.value?.clearPassword();

        if (seq !== resetRequestSeq || resetUser.value?.id !== requestUserId || !resetOpen.value) {
            return;
        }

        if (status === 201) {
            const password = typeof body?.temporary_password === 'string' ? body.temporary_password : '';
            if (password === '') {
                resetSummaryError.value = 'Password sementara mungkin sudah dibuat, tetapi tidak diterima. Periksa kembali sebelum mencoba lagi.';
                return;
            }

            resetOpen.value = false;
            resetUser.value = null;
            openTemporaryPassword(password, body?.expires_at, {
                name: target.name,
                username: target.username,
            }, resetTrigger.value);
            return;
        }

        if (status === 422) {
            resetErrors.value = normalizeErrors(body?.errors);
            resetSummaryError.value = 'Periksa kembali password Anda, lalu coba lagi.';
            return;
        }

        resetSummaryError.value = credentialStatusMessage(status, body, 'reset');
    } catch {
        resetDialog.value?.clearPassword();
        if (seq !== resetRequestSeq || resetUser.value?.id !== requestUserId || !resetOpen.value) {
            return;
        }

        resetSummaryError.value = 'Hasil reset tidak dapat dipastikan. Periksa status akun sebelum mencoba lagi.';
    } finally {
        if (seq === resetRequestSeq) {
            resetSubmitting.value = false;
            if (resetController === controller) {
                resetController = null;
            }
        }
    }
}

function startStatusChange(user: ManagedUser, event?: Event): void {
    statusTrigger.value = event?.currentTarget instanceof HTMLElement ? event.currentTarget : null;
    statusTarget.value = user;
    statusError.value = null;
}

function closeStatus(): void {
    if (statusProcessing.value) {
        return;
    }

    statusTarget.value = null;
    statusError.value = null;
    void restoreFocus(statusTrigger.value);
}

function confirmStatusChange(): void {
    const user = statusTarget.value;
    if (!user || statusProcessing.value) {
        return;
    }

    statusProcessing.value = true;
    statusError.value = null;
    const action = user.is_active ? 'nonaktifkan' : 'aktifkan';

    router.patch(`${basePath.value}/${user.id}/${action}`, {}, {
        preserveScroll: true,
        onSuccess: () => {
            statusTarget.value = null;
            void restoreFocus(statusTrigger.value);
        },
        onError: (errors) => {
            // Perlindungan Admin terakhir dan akun Pengelola AI tetap
            // diputuskan backend; pesannya hanya diteruskan ke dialog.
            statusError.value = firstErrorMessage(
                normalizeErrors(errors),
                'Perubahan status ditolak. Muat ulang halaman lalu coba lagi.',
            );
        },
        onFinish: () => {
            statusProcessing.value = false;
        },
    });
}

function startDelete(user: ManagedUser, event?: Event): void {
    deleteTrigger.value = event?.currentTarget instanceof HTMLElement ? event.currentTarget : null;
    deleteTarget.value = user;
    deleteError.value = null;
}

function closeDelete(): void {
    if (deleteProcessing.value) {
        return;
    }

    deleteTarget.value = null;
    deleteError.value = null;
    void restoreFocus(deleteTrigger.value);
}

function confirmDelete(): void {
    const user = deleteTarget.value;
    if (!user || deleteProcessing.value) {
        return;
    }

    deleteProcessing.value = true;
    deleteError.value = null;

    router.delete(`${basePath.value}/${user.id}`, {
        preserveScroll: true,
        onSuccess: () => {
            deleteTarget.value = null;
            void restoreFocus(deleteTrigger.value);
        },
        onError: (errors) => {
            deleteError.value = firstErrorMessage(
                normalizeErrors(errors),
                'Penghapusan ditolak. Muat ulang halaman lalu coba lagi.',
            );
        },
        onFinish: () => {
            deleteProcessing.value = false;
        },
    });
}

function handleTableOptions(options: { page: number }): void {
    // Footer tabel disembunyikan dan seluruh header sortable:false, jadi
    // satu-satunya perubahan options yang sah adalah perpindahan halaman.
    if (options.page !== props.users.current_page) {
        visit({ page: options.page });
    }
}

function handlePageHide(): void {
    // Halaman ditinggalkan di tengah request: batalkan operasi credential dan
    // kosongkan plaintext agar tidak tampil kembali pada-state halaman lama.
    invalidateCreateRequest();
    invalidateResetRequest();
    clearTemporaryPassword();
    resetDialog.value?.clearPassword();
}

watch(() => props.filters.search, (value) => {
    if (value === pendingSearch) {
        pendingSearch = null;
        return;
    }

    clearTimeout(searchTimer);
    pendingSearch = null;
    search.value = value;
});

watch(() => props.filters.role, (value) => {
    roleFilter.value = value;
});

watch(() => props.filters.status, (value) => {
    statusFilter.value = value;
});

// Debounce 300 ms: server tetap satu-satunya otoritas pencarian dan paging.
watch(search, (value) => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => {
        if (value !== props.filters.search) {
            pendingSearch = value;
            visit({ search: value }, true);
        }
    }, 300);
});

// Setelah redirect validasi (mis. edit ditolak), server mengembalikan
// modalState + editingUser/resetPasswordUser. Buka kembali dialog yang sama
// dengan error bersama Inertia agar Admin dapat memperbaiki isian; tanpa
// identitas target yang valid, dialog lama tidak dipaksakan terbuka.
function reopenFromServerProps(): void {
    const sharedErrors = normalizeErrors((page.props as { errors?: unknown }).errors);
    const hasSharedErrors = Object.keys(sharedErrors).length > 0;

    if (props.modalState?.action === 'edit' && props.editingUser) {
        formMode.value = 'edit';
        formUser.value = props.editingUser;
        formErrors.value = sharedErrors;
        formSummaryError.value = props.editingUser
            ? firstErrorMessage(sharedErrors, 'Perubahan ditolak. Periksa kembali isian lalu coba lagi.')
            : null;
        formOpen.value = true;
        return;
    }

    if (props.modalState?.action === 'reset_password' && props.resetPasswordUser) {
        resetUser.value = props.resetPasswordUser;
        resetErrors.value = sharedErrors;
        resetSummaryError.value = hasSharedErrors
            ? 'Periksa kembali password Anda, lalu coba lagi.'
            : null;
        resetOpen.value = true;
    }
}

onMounted(() => {
    reopenFromServerProps();
    window.addEventListener('pagehide', handlePageHide);
    unsubscribeRouter = router.on('start', () => {
        navigating.value = true;
    });
    const finish = router.on('finish', () => {
        navigating.value = false;
    });
    const cancel = router.on('cancel', () => {
        navigating.value = false;
    });
    const previous = unsubscribeRouter;
    unsubscribeRouter = () => {
        previous?.();
        finish();
        cancel();
    };
});

onBeforeUnmount(() => {
    clearTimeout(searchTimer);
    window.removeEventListener('pagehide', handlePageHide);
    invalidateCreateRequest();
    invalidateResetRequest();
    clearTemporaryPassword();
    unsubscribeRouter?.();
});
</script>

<template>
    <AppShell :auth="props.auth" :manage-ai="props.canManageAi" :notification-endpoints="props.notificationEndpoints">
        <Head title="Pengaturan User PRIME" />

        <section class="mx-auto max-w-[1440px] space-y-6 text-sm" aria-labelledby="users-title">
            <header class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                <PageHeader
                    id="users-title"
                    title="Pengaturan User"
                    description="Kelola akun Admin dan Operator yang dapat mengakses sistem PRIME."
                    eyebrow="Settings"
                />
                <VBtn ref="addUserTrigger" color="primary" variant="flat" prepend-icon="mdi-plus" @click="startCreate($event)">
                    Tambah User
                </VBtn>
            </header>

            <VAlert v-if="props.flash.success" type="success" variant="tonal" closable role="status">
                {{ props.flash.success }}
            </VAlert>
            <VAlert v-else-if="props.flash.error" type="error" variant="tonal" closable role="alert">
                {{ props.flash.error }}
            </VAlert>

            <VAlert v-if="props.loadingError" type="error" variant="tonal" role="alert">
                {{ props.loadingError }}
                <template #append>
                    <VBtn size="small" variant="text" @click="reloadList">Coba lagi</VBtn>
                </template>
            </VAlert>

            <VCard>
                <div class="grid gap-3 border-b border-prime-border p-4 md:grid-cols-3">
                    <VTextField
                        v-model="search"
                        label="Cari nama atau username"
                        placeholder="Cari nama atau username..."
                        prepend-inner-icon="mdi-magnify"
                        clearable
                        hide-details
                        @click:clear="resetSearch"
                    />
                    <VSelect
                        :model-value="roleFilter"
                        :items="roleItems"
                        label="Role"
                        hide-details
                        @update:model-value="changeRole"
                    />
                    <VSelect
                        :model-value="statusFilter"
                        :items="statusItems"
                        label="Status"
                        hide-details
                        @update:model-value="changeStatus"
                    />
                </div>

                <div v-if="isFilterActive" class="flex flex-wrap items-center justify-between gap-3 px-4 pt-4">
                    <p class="text-sm text-medium-emphasis">Filter aktif diterapkan pada daftar pengguna.</p>
                    <VBtn variant="outlined" prepend-icon="mdi-refresh" @click="resetFilters">
                        Reset Filter
                    </VBtn>
                </div>

                <template v-if="!useCards">
                    <VDataTableServer
                        :headers="headers"
                        :items="props.users.data"
                        :items-length="props.users.total"
                        :page="props.users.current_page"
                        :items-per-page="props.users.per_page"
                        :loading="navigating"
                        item-value="id"
                        hide-default-footer
                        :no-data-text="emptyText"
                        @update:options="handleTableOptions"
                    >
                        <template #item.no="{ index }">
                            {{ (props.users.current_page - 1) * props.users.per_page + index + 1 }}
                        </template>
                        <template #item.name="{ item }">
                            <span class="font-semibold text-on-surface">{{ item.name }}</span>
                        </template>
                        <template #item.username="{ item }">
                            @{{ item.username }}
                        </template>
                        <template #item.role="{ item }">
                            <VChip size="small" variant="tonal" :color="item.role === 'admin' ? 'primary' : undefined">
                                {{ roleLabel(item.role) }}
                            </VChip>
                        </template>
                        <template #item.is_active="{ item }">
                            <VChip size="small" variant="tonal" :color="item.is_active ? 'success' : 'warning'">
                                {{ item.is_active ? 'Aktif' : 'Nonaktif' }}
                            </VChip>
                        </template>
                        <template #item.manage_ai="{ item }">
                            <span>{{ manageAiLabel(item) }}</span>
                        </template>
                        <template #item.last_login_at="{ item }">
                            {{ formatLastLogin(item.last_login_at) }}
                        </template>
                        <template #item.actions="{ item }">
                            <div class="flex flex-wrap justify-end gap-1">
                                <VBtn
                                    icon="mdi-pencil-outline"
                                    size="small"
                                    variant="text"
                                    color="primary"
                                    :aria-label="`Edit user ${item.name}`"
                                    @click="startEdit(item, $event)"
                                />
                                <VBtn
                                    icon="mdi-key-outline"
                                    size="small"
                                    variant="text"
                                    color="warning"
                                    :aria-label="`Reset password user ${item.name}`"
                                    @click="startReset(item, $event)"
                                />
                                <VBtn
                                    :icon="item.is_active ? 'mdi-power' : 'mdi-play'"
                                    size="small"
                                    variant="text"
                                    :color="item.is_active ? 'warning' : 'success'"
                                    :aria-label="`${item.is_active ? 'Nonaktifkan' : 'Aktifkan'} user ${item.name}`"
                                    @click="startStatusChange(item, $event)"
                                />
                                <VBtn
                                    icon="mdi-delete-outline"
                                    size="small"
                                    variant="text"
                                    color="error"
                                    :aria-label="`Delete user ${item.name}`"
                                    @click="startDelete(item, $event)"
                                />
                            </div>
                        </template>
                    </VDataTableServer>
                </template>

                <div v-else class="space-y-3 p-4">
                    <VAlert v-if="props.users.data.length === 0" type="info" variant="tonal">
                        {{ emptyText }}
                    </VAlert>
                    <VCard v-for="user in props.users.data" :key="user.id" variant="outlined">
                        <VCardText class="space-y-3">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <h2 class="break-words text-base font-semibold text-on-surface">{{ user.name }}</h2>
                                    <p class="mt-1 text-sm text-medium-emphasis">@{{ user.username }}</p>
                                    <p class="mt-1 text-sm text-medium-emphasis">Kelola AI: {{ manageAiLabel(user) }}</p>
                                    <p class="mt-1 text-sm text-medium-emphasis">Last Login: {{ formatLastLogin(user.last_login_at) }}</p>
                                </div>
                                <div class="flex shrink-0 flex-wrap justify-end gap-1">
                                    <VChip size="small" variant="tonal" :color="user.role === 'admin' ? 'primary' : undefined">
                                        {{ roleLabel(user.role) }}
                                    </VChip>
                                    <VChip size="small" variant="tonal" :color="user.is_active ? 'success' : 'warning'">
                                        {{ user.is_active ? 'Aktif' : 'Nonaktif' }}
                                    </VChip>
                                </div>
                            </div>
                        </VCardText>
                        <VCardActions class="flex-wrap justify-end">
                            <VBtn size="small" variant="text" color="primary" @click="startEdit(user, $event)">Edit</VBtn>
                            <VBtn size="small" variant="text" color="warning" @click="startReset(user, $event)">Reset password</VBtn>
                            <VBtn
                                size="small"
                                variant="text"
                                :color="user.is_active ? 'warning' : 'success'"
                                @click="startStatusChange(user, $event)"
                            >
                                {{ user.is_active ? 'Nonaktifkan' : 'Aktifkan' }}
                            </VBtn>
                            <VBtn size="small" variant="text" color="error" @click="startDelete(user, $event)">Delete</VBtn>
                        </VCardActions>
                    </VCard>
                </div>

                <PrimePagination
                    :page="props.users.current_page"
                    :last-page="props.users.last_page"
                    :from="props.users.from"
                    :to="props.users.to"
                    :total="props.users.total"
                    unit="user"
                    label="Navigasi halaman pengguna"
                    class="border-t border-prime-border px-4 py-3"
                    @update:page="(nextPage: number) => visit({ page: nextPage })"
                />
            </VCard>
        </section>

        <UserFormDialog
            v-model="formOpen"
            :mode="formMode"
            :user="formUser"
            :errors="formErrors"
            :submitting="formSubmitting"
            :summary-error="formSummaryError"
            :can-manage-ai="props.canManageAi"
            @update:model-value="!$event && closeForm()"
            @save="handleFormSave"
        />

        <ResetPasswordDialog
            ref="resetDialog"
            v-model="resetOpen"
            :user="resetUser"
            :errors="resetErrors"
            :submitting="resetSubmitting"
            :summary-error="resetSummaryError"
            @update:model-value="!$event && closeReset()"
            @confirm="submitReset"
            @closed="resetDialog?.clearPassword()"
        />

        <TemporaryPasswordDialog
            v-model="temporaryOpen"
            :user="temporaryUser"
            :password="temporaryPassword"
            :expires-at="temporaryExpiresAt"
            @update:model-value="!$event && handleTemporaryClosed()"
            @closed="handleTemporaryClosed"
        />

        <VDialog
            :model-value="Boolean(statusTarget)"
            max-width="480"
            :persistent="statusProcessing"
            aria-labelledby="user-status-dialog-title"
            @update:model-value="!$event && closeStatus()"
            @after-leave="restoreFocus(statusTrigger)"
        >
            <VCard>
                <VCardTitle id="user-status-dialog-title">
                    {{ statusTarget?.is_active ? 'Nonaktifkan User' : 'Aktifkan User' }}
                </VCardTitle>
                <VCardText class="space-y-4">
                    <VAlert v-if="statusError" type="error" variant="tonal" role="alert" :text="statusError" />
                    <p v-if="statusTarget" class="text-sm text-medium-emphasis">
                        {{
                            statusTarget.is_active
                                ? `User ${statusTarget.name} tidak akan bisa login setelah dinonaktifkan.`
                                : `User ${statusTarget.name} akan bisa login kembali setelah diaktifkan.`
                        }}
                    </p>
                </VCardText>
                <VCardActions>
                    <VSpacer />
                    <VBtn variant="text" :disabled="statusProcessing" @click="closeStatus">Batalkan</VBtn>
                    <VBtn
                        color="primary"
                        variant="flat"
                        :loading="statusProcessing"
                        :disabled="statusProcessing"
                        @click="confirmStatusChange"
                    >
                        {{ statusTarget?.is_active ? 'Nonaktifkan' : 'Aktifkan' }}
                    </VBtn>
                </VCardActions>
            </VCard>
        </VDialog>

        <VDialog
            :model-value="Boolean(deleteTarget)"
            max-width="480"
            :persistent="deleteProcessing"
            aria-labelledby="user-delete-dialog-title"
            @update:model-value="!$event && closeDelete()"
            @after-leave="restoreFocus(deleteTrigger)"
        >
            <VCard>
                <VCardTitle id="user-delete-dialog-title">
                    Delete User
                </VCardTitle>
                <VCardText class="space-y-4">
                    <VAlert v-if="deleteError" type="error" variant="tonal" role="alert" :text="deleteError" />
                    <p v-if="deleteTarget" class="text-sm text-medium-emphasis">
                        User {{ deleteTarget.name }} akan dihapus dari sistem. History PM dan breakdown yang pernah dikerjakan user tetap tersimpan.
                    </p>
                </VCardText>
                <VCardActions>
                    <VSpacer />
                    <VBtn variant="text" :disabled="deleteProcessing" @click="closeDelete">Batalkan</VBtn>
                    <VBtn
                        color="error"
                        variant="flat"
                        :loading="deleteProcessing"
                        :disabled="deleteProcessing"
                        @click="confirmDelete"
                    >
                        Delete
                    </VBtn>
                </VCardActions>
            </VCard>
        </VDialog>
    </AppShell>
</template>
