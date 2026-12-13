<script setup lang="ts">
import { computed, onBeforeUnmount, shallowRef, watch } from 'vue';
import { Head, usePage } from '@inertiajs/vue3';
import AuthLayout from '../../layouts/AuthLayout.vue';
import LoginShowcase from '../../components/auth/LoginShowcase.vue';

/**
 * Halaman login PRIME (akun dan tamu).
 *
 * Kedua form memakai POST HTML native ke endpoint existing tanpa Inertia
 * XHR: response sukses Fortify/tamu berupa redirect browser biasa ke
 * dashboard, machine access, halaman mesin hasil QR, atau halaman wajib
 * ganti password. Apabila redirect tersebut diikuti lewat XHR Inertia,
 * respons HTML non-Inertia akan memicu modal error; POST native membiarkan
 * browser mengikuti redirect secara utuh dan mempertahankan session
 * regeneration, throttle, serta GuestSession existing.
 *
 * Password hanya hidup dalam state komponen ini dan dibersihkan setiap
 * kali pergantian tab atau komponen dilepas. Kegagalan validasi me-render
 * ulang halaman melalui redirect-back biasa dengan `errors` pada shared
 * props; tidak ada credential yang disimpan pada remembered form state,
 * browser history, maupun storage.
 */

interface LoginOldInput {
    username?: string | null;
    guest_name?: string | null;
}

const page = usePage();

// Token CSRF untuk form POST native diambil dari meta tag root spa.blade.php
// agar submission tetap melewati VerifyCsrfToken Laravel tanpa Inertia XHR.
const csrfToken = typeof document !== 'undefined'
    ? (document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '')
    : '';

const serverErrors = computed<Record<string, string | string[]>>(
    () => (page.props as { errors?: Record<string, string | string[]> }).errors ?? {},
);

const flash = computed<{ success?: string | null; error?: string | null }>(
    () => (page.props as { flash?: { success?: string | null; error?: string | null } }).flash ?? {},
);

const oldInput = computed<LoginOldInput>(
    () => (page.props as { old?: LoginOldInput }).old ?? {},
);

function firstError(key: string): string | null {
    const value = serverErrors.value[key];
    if (Array.isArray(value)) {
        return value[0] ?? null;
    }
    return value ?? null;
}

const usernameError = computed(() => firstError('username'));
const passwordError = computed(() => firstError('password'));
const guestNameError = computed(() => firstError('guest_name'));

/**
 * Mengenali pesan sesi berakhir/dicabut dari middleware auth.
 *
 * Middleware mengirim pesan sesi sebagai error `username` saat me-redirect
 * ke login. Pesan tersebut bukan kesalahan isian pengguna, jadi pesan sesi
 * hanya boleh tampil sebagai alert umum dan tidak boleh diberi error state
 * pada input Username. Kedua string sesi backend berakhiran sama
 * ("Silakan login kembali."); varian Indonesia dan Inggris lain dicocokkan
 * sebagai cadangan. Validasi username yang sah dan pesan generik login
 * salah tidak cocok dengan pola ini sehingga tetap tampil pada field.
 */
function isSessionFeedbackMessage(message: string | null): boolean {
    if (message === null) {
        return false;
    }
    const normalized = message.trim().toLowerCase();
    return normalized.endsWith('silakan login kembali.')
        || normalized.includes('session expired')
        || normalized.includes('session revoked')
        || normalized.includes('sesi telah berakhir')
        || normalized.includes('sesi telah dicabut')
        || normalized.includes('sesi sudah berakhir')
        || normalized.includes('sesi sudah dicabut');
}

const generalError = computed(() => {
    if (flash.value.error) {
        return flash.value.error;
    }
    // Error Fortify yang bukan milik field tertentu (misalnya terlalu
    // banyak percobaan) ditampilkan sebagai alert umum, bukan diabaikan.
    const fieldKeys = new Set(['username', 'password', 'guest_name']);
    for (const [key, value] of Object.entries(serverErrors.value)) {
        if (!fieldKeys.has(key)) {
            const message = Array.isArray(value) ? value[0] : value;
            if (message) {
                return message;
            }
        }
    }
    // Fallback lama mempromosikan error field pertama menjadi alert umum,
    // sehingga pesan sesi tampil dua kali (alert + inline Username) dan
    // error field lain ikut terduplikasi. Promosi hanya dipertahankan
    // untuk pesan sesi, yang memang tidak milik field mana pun; error
    // field lain tetap tampil satu kali pada field masing-masing.
    const usernameMessage = firstError('username');
    return isSessionFeedbackMessage(usernameMessage) ? usernameMessage : null;
});

const successMessage = computed(() => flash.value.success ?? null);

// Error inline Username hanya disembunyikan apabila pesan sesi yang sama
// sudah ditampilkan sebagai alert umum; apabila alert menunjukkan pesan
// lain, pesan sesi tetap tampil pada field agar tidak hilang.
const usernameFieldError = computed(() => {
    const message = usernameError.value;
    if (isSessionFeedbackMessage(message) && isSessionFeedbackMessage(generalError.value)) {
        return null;
    }
    return message;
});

// Tab awal mengikuti kegagalan validasi sebelumnya, meniru perilaku Blade:
// error atau isian lama guest_name membuka kembali tab Login Tamu.
const activeTab = shallowRef<'staff' | 'guest'>(
    guestNameError.value !== null || oldInput.value.guest_name != null ? 'guest' : 'staff',
);

const username = shallowRef(oldInput.value.username ?? '');
const password = shallowRef('');
const guestName = shallowRef(oldInput.value.guest_name ?? '');

const showPassword = shallowRef(false);
const isSubmittingStaff = shallowRef(false);
const isSubmittingGuest = shallowRef(false);

// Penjaga pending reaktif khusus tombol submit: diaktifkan sinkron pada
// awal handler agar tombol disabled dan submit kedua selama validasi
// pending ditolak, TANPA menonaktifkan field sebelum serialisasi POST
// native — field disabled tidak ikut terkirim dalam payload. Ref
// submitting reaktif terpisah (yang mengikat :disabled field) baru
// diaktifkan setelah submit native Vuetify menyerialisasi form.
const isPendingStaff = shallowRef(false);
const isPendingGuest = shallowRef(false);

function clearPassword(): void {
    password.value = '';
    showPassword.value = false;
}

// Bersihkan credential saat berpindah tab agar password yang belum terkirim
// pada satu panel tidak tertinggal ketika panel lain yang dipakai. Username
// tetap ditampilkan agar pengguna tidak perlu mengetik ulang identitasnya.
watch(activeTab, clearPassword);

/**
 * Handler submit untuk VForm native dengan POST HTML biasa.
 *
 * VForm Vuetify selalu memanggil preventDefault pada event submit, lalu
 * memvalidasi secara asinkron dan hanya memanggil submit native internal
 * apabila valid. Penjaga in-flight non-reaktif diaktifkan secara sinkron
 * pada awal handler — sebelum promise validasi selesai — agar percobaan
 * submit kedua selama validasi pending ditolak dengan preventDefault,
 * tanpa menonaktifkan field sebelum serialisasi POST native (field
 * disabled tidak ikut terkirim). State loading/disabled reaktif dan
 * pembersihan password aktif setelah submit native menyerialisasi form
 * (satu microtask setelah promise validasi selesai). Apabila validasi
 * gagal, kedua penjaga dilepas tanpa menghapus input agar pengguna
 * dapat memperbaiki isian dan mencoba lagi; apabila validasi berhasil,
 * POST native menavigasi pergi sehingga penjaga dibiarkan aktif.
 */
interface VFormSubmitEvent extends Event {
    then?: Promise<unknown>['then'];
    catch?: Promise<unknown>['catch'];
    finally?: Promise<unknown>['finally'];
}

function isThenableFormEvent(event: Event): event is VFormSubmitEvent {
    return typeof (event as VFormSubmitEvent).finally === 'function';
}

function submitStaff(event: Event): void {
    if (isPendingStaff.value || isSubmittingStaff.value) {
        event.preventDefault();
        return;
    }

    // Aktifkan penjaga pending sebelum menunggu validasi agar submit
    // kedua pada fase validasi pending tidak lolos dan tidak
    // mendaftarkan submit native kedua. Field sengaja TIDAK
    // dinonaktifkan pada titik ini: hanya tombol submit yang mengikat
    // ref pending; serialisasi POST native Vuetify membaca field yang
    // aktif setelah validasi selesai.
    isPendingStaff.value = true;

    if (isThenableFormEvent(event) && typeof event.then === 'function') {
        void event.then((result) => {
            const validation = result as { valid?: boolean } | undefined;
            if (validation?.valid === false) {
                // Validasi gagal: lepas penjaga pending tanpa menghapus
                // input agar pengguna dapat memperbaiki isian dan
                // melakukan submit ulang. Ref submitting reaktif tidak
                // pernah diaktifkan pada jalur ini.
                isPendingStaff.value = false;
                return;
            }
            // Satu microtask tambahan menempatkan aktivasi loading dan
            // pembersihan setelah callback then() Vuetify yang
            // terdaftar sesudah emit menjalankan formRef.submit(),
            // sehingga serialisasi POST membaca password utuh dan
            // plaintext tidak tertinggal pada jalur submit yang
            // melewati unmount atau bfcache.
            void Promise.resolve().then(() => {
                isSubmittingStaff.value = true;
                clearPassword();
            });
        }, () => {
            // Validasi ter-reject: tidak ada submit native yang akan
            // terjadi, jadi lepas penjaga pending agar form tidak
            // terkunci dan pengguna dapat mencoba lagi.
            isPendingStaff.value = false;
        });
        return;
    }

    // Fallback non-thenable: aktivasi loading dan pembersihan menunggu
    // microtask yang sama agar serialisasi submit native apa pun
    // membaca password utuh lebih dulu sebelum state dibersihkan.
    void Promise.resolve().then(() => {
        isSubmittingStaff.value = true;
        clearPassword();
    });
}

function submitGuest(event: Event): void {
    if (isPendingGuest.value || isSubmittingGuest.value) {
        event.preventDefault();
        return;
    }

    // Sama seperti jalur staf: penjaga pending sinkron menolak submit
    // kedua selama validasi pending tanpa menonaktifkan field sebelum
    // serialisasi POST native; hanya tombol tamu yang mengikat ref
    // pending, loading field aktif setelah submit native menyerialisasi
    // form.
    isPendingGuest.value = true;

    if (isThenableFormEvent(event) && typeof event.then === 'function') {
        void event.then((result) => {
            const validation = result as { valid?: boolean } | undefined;
            if (validation?.valid === false) {
                // Validasi gagal: lepas penjaga pending tanpa menghapus
                // nama tamu agar pengguna dapat memperbaiki dan mencoba lagi.
                isPendingGuest.value = false;
                return;
            }
            void Promise.resolve().then(() => {
                isSubmittingGuest.value = true;
            });
        }, () => {
            // Validasi ter-reject: lepas penjaga pending tanpa
            // menghapus nama tamu agar form tidak terkunci.
            isPendingGuest.value = false;
        });
        return;
    }

    void Promise.resolve().then(() => {
        isSubmittingGuest.value = true;
    });
}

onBeforeUnmount(() => {
    clearPassword();
});
</script>

<template>
    <Head title="Login PRIME" />
    <AuthLayout>
        <template #showcase>
            <LoginShowcase />
        </template>

        <div class="login-page">
            <img :src="'/images/prime-logo.png'" alt="PRIME" class="login-page__logo">

            <header class="login-page__header">
                <h2 class="login-page__title" tabindex="-1">Masuk ke PRIME</h2>
                <p class="login-page__description">Masuk untuk melanjutkan.</p>
            </header>

            <VAlert
                v-if="successMessage"
                type="success"
                variant="tonal"
                density="comfortable"
                class="login-page__alert"
            >
                {{ successMessage }}
            </VAlert>

            <VAlert
                v-if="generalError"
                type="warning"
                variant="tonal"
                density="comfortable"
                class="login-page__alert"
                role="alert"
            >
                {{ generalError }}
            </VAlert>

            <div class="login-page__form-panel">
                <VTabs v-model="activeTab" grow aria-label="Pilih jenis login">
                    <VTab value="staff">Login Akun</VTab>
                    <VTab value="guest">Login Tamu</VTab>
                </VTabs>

                <VWindow v-model="activeTab" :touch="false">
                    <VWindowItem value="staff">
                        <VForm method="POST" action="/login" @submit="submitStaff">
                            <input type="hidden" name="_token" :value="csrfToken">
                            <!-- Label statis di atas input agar tidak terpotong oleh indikator tab -->
                            <div class="login-page__field">
                                <label class="login-page__label" for="username">Username</label>
                                <VTextField
                                    id="username"
                                    v-model="username"
                                    name="username"
                                    placeholder="Masukkan username"
                                    autocomplete="username"
                                    :error="usernameFieldError !== null"
                                    :error-messages="usernameFieldError !== null ? [usernameFieldError] : []"
                                    :disabled="isSubmittingStaff"
                                    hide-details="auto"
                                />
                            </div>

                            <div class="login-page__field">
                                <label class="login-page__label" for="password">Password</label>
                                <VTextField
                                    id="password"
                                    v-model="password"
                                    name="password"
                                    placeholder="Masukkan password"
                                    :type="showPassword ? 'text' : 'password'"
                                    autocomplete="current-password"
                                    :append-inner-icon="showPassword ? 'mdi-eye-off' : 'mdi-eye'"
                                    :error="passwordError !== null"
                                    :error-messages="passwordError !== null ? [passwordError] : []"
                                    :disabled="isSubmittingStaff"
                                    hide-details="auto"
                                    @click:append-inner="showPassword = !showPassword"
                                />
                            </div>

                            <VBtn
                                type="submit"
                                color="primary"
                                size="large"
                                block
                                :loading="isPendingStaff || isSubmittingStaff"
                                :disabled="isPendingStaff || isSubmittingStaff"
                                class="login-page__submit"
                            >
                                Masuk
                            </VBtn>
                        </VForm>
                    </VWindowItem>

                    <VWindowItem value="guest">
                        <VForm method="POST" action="/guest-login" @submit="submitGuest">
                            <input type="hidden" name="_token" :value="csrfToken">
                            <div class="login-page__field">
                                <label class="login-page__label" for="guest_name">Nama Lengkap</label>
                                <VTextField
                                    id="guest_name"
                                    v-model="guestName"
                                    name="guest_name"
                                    placeholder="Masukkan nama lengkap"
                                    autocomplete="name"
                                    :error="guestNameError !== null"
                                    :error-messages="guestNameError !== null ? [guestNameError] : []"
                                    :disabled="isSubmittingGuest"
                                    hide-details="auto"
                                />
                            </div>

                            <VBtn
                                type="submit"
                                color="primary"
                                size="large"
                                block
                                :loading="isPendingGuest || isSubmittingGuest"
                                :disabled="isPendingGuest || isSubmittingGuest"
                                class="login-page__submit"
                            >
                                Masuk sebagai Tamu
                            </VBtn>
                        </VForm>
                    </VWindowItem>
                </VWindow>
            </div>

            <p class="login-page__forgot">Lupa password? Hubungi Admin.</p>
            <p class="login-page__footer">Preventive Intelligence Maintenance</p>
        </div>
    </AuthLayout>
</template>

<style scoped>
.login-page {
    width: 100%;
    max-width: 28rem;
}

.login-page__logo {
    display: block;
    width: 10rem;
    height: auto;
    margin: 0 auto 1.75rem;
}

.login-page__header {
    margin-bottom: 1.5rem;
}

.login-page__title {
    margin: 0;
    font-size: 1.9rem;
    font-weight: 600;
    line-height: 1.2;
    letter-spacing: -0.02em;
}

.login-page__description {
    margin: 0.6rem 0 0;
    color: rgb(var(--v-theme-secondary-text));
    line-height: 1.6;
}

.login-page__alert {
    margin-bottom: 1.25rem;
}

.login-page__form-panel {
    margin-bottom: 1.25rem;
}

/* Tab ke form: 24px (token spacing-24 design system). */
.login-page__form-panel :deep(.v-window) {
    margin-top: 1.5rem;
}

.login-page__field {
    margin-bottom: 1rem;
}

/* Label ke input: 8px (token spacing-8 design system). */
.login-page__label {
    display: block;
    margin-bottom: 0.5rem;
    font-size: 0.875rem;
    font-weight: 600;
    line-height: 1.5;
    color: rgb(var(--v-theme-on-surface));
}

.login-page__submit {
    /* Field terakhir ke button: 20px (token spacing-20 design system). */
    margin-top: 1.25rem;
}

.login-page__forgot {
    margin: 0 0 1.5rem;
    text-align: center;
    color: rgb(var(--v-theme-secondary-text));
    font-size: 0.92rem;
}

.login-page__footer {
    margin: 0;
    text-align: center;
    color: rgb(var(--v-theme-navigation-text));
    font-size: 0.78rem;
}

@media (min-width: 1024px) {
    .login-page__logo {
        display: none;
    }

    .login-page__title {
        font-size: 2.2rem;
    }
}

@media (max-width: 390px) {
    .login-page__title {
        font-size: 1.65rem;
    }
}
</style>
