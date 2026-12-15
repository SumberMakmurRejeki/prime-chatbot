<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Models\UserActivityLog;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;

/**
 * Definisi tunggal outcome, label, dan proyeksi aman Riwayat Aktivitas V1.
 *
 * Mapping outcome hanya memakai pasangan module_name/action yang terbukti
 * dari producer existing; nilai historis yang tidak terpetakan menjadi
 * `unknown` dan tidak pernah diklaim berhasil. Proyeksi response menerapkan
 * allowlist eksplisit: kode mentah modul/aksi historis, description lama,
 * dan nama aktor lama tidak pernah diecho apa adanya karena dapat memuat
 * secret; hanya label terkontrol dari definisi ini yang boleh keluar.
 *
 * Nilai before/after lama diperlakukan sebagai tidak tepercaya walaupun
 * kunci field-nya termasuk allowlist. Kontrak nilai ditegakkan ketat per
 * event/field: null, boolean, dan angka selalu diteruskan; string hanya
 * diteruskan bila fieldnya enum/kode tertutup yang nilainya termasuk
 * himpunan yang dikenal atau format tanggal/identitas yang dibatasi
 * producer. Teks bebas historis (nama, ringkasan, keterangan, catatan)
 * tidak pernah diteruskan apa adanya karena bentuknya tidak dapat
 * dibedakan dari credential, dan pada perubahan detail diganti teks tetap
 * "Disembunyikan".  * Pasangan module/action di luar definisi producer yang
 * dikenal diperlakukan unknown untuk nilai stringnya.
 *
 * Identitas aktor dan pengguna terdampak memakai nama dan role akun
 * existing dari batch pemanggil (satu query kolom terbatas), persis
 * kontrak allowlist Pengaturan User yang sudah diberikan kepada Admin.
 * Nama tersebut adalah identitas akun terkini dengan identity_kind
 * current_account, bukan snapshot historis. Risiko teks bebas akun
 * existing dibatasi pada jalur ini: nama dinormalisasi trim, kosong,
 * berisi karakter kontrol, atau rolenya di luar allowlist admin dan
 * operator jatuh ke label numerik Pengguna #ID yang aman. Risiko
 * metadata historis tidak berubah: actor_name_snapshot dan teks bebas
 * old_values/new_values tetap tidak pernah diteruskan, dan presenter
 * tidak mengklaim regex dapat mendeteksi seluruh password. Resolusi
 * objek terdampak tetap hanya untuk pasangan user yang dikenal dengan
 * table_name `users` literal.
 */
final class ActivityLogPresenter
{
    /** Zona waktu bisnis Riwayat Aktivitas yang dikirim ke frontend. */
    public const ACTIVITY_TIME_ZONE = 'Asia/Jakarta';

    /** Teks pengganti nilai teks bebas historis yang tidak dapat dibuktikan aman. */
    private const HIDDEN_VALUE = 'Disembunyikan';

    /** @var array<string, string> Label bisnis role akun existing. */
    private const ACCOUNT_ROLE_LABELS = [
        'admin' => 'Admin',
        'operator' => 'Operator',
    ];

    /** @var array<string, string> Label modul untuk kode yang dikenal. */
    private const MODULE_LABELS = [
        'ai_manager' => 'Pengelola AI',
        'ai_provider_configuration' => 'Konfigurasi Provider AI',
        'auth' => 'Autentikasi',
        'authorization' => 'Otorisasi',
        'breakdown_close' => 'Penutupan Breakdown',
        'breakdown_input' => 'Input Breakdown',
        'breakdown_review' => 'Review Breakdown',
        'knowledge_document_publication' => 'Publikasi SOP',
        'machine' => 'Mesin',
        'master_action' => 'Master Action',
        'master_action_preset' => 'Preset Action',
        'master_checksheet' => 'Master Checksheet',
        'master_lokasi' => 'Master Lokasi',
        'master_mesin' => 'Master Mesin',
        'pengaturan_user' => 'Pengaturan User',
        'pm_executor' => 'Pelaksanaan PM',
        'pm_review' => 'Review PM',
        'pm_schedule' => 'Jadwal PM',
        'report_breakdown' => 'Laporan Breakdown',
        'report_pm' => 'Laporan PM',
    ];

    /**
     * Outcome per pasangan module/action yang terbukti dari producer.
     *
     * Pasangan di luar daftar ini menghasilkan `unknown`. Event async
     * (export report) tidak otomatis dianggap selesai, sehingga tetap
     * `unknown`. Satu-satunya pemetaan bersyarat adalah connection_test
     * provider AI yang dibaca dari final_state new_values.
     *
     * @var array<string, array<string, string>>
     */
    private const OUTCOME_BY_PAIR = [
        'ai_manager' => [
            'grant' => 'success',
            'recovery_grant' => 'success',
            'revoke' => 'success',
        ],
        'ai_provider_configuration' => [
            'activate' => 'success',
            'create' => 'success',
            'provider_deleted' => 'success',
            'restore' => 'success',
            'revise' => 'success',
        ],
        'auth' => [
            'login' => 'success',
            'login_failed' => 'failed',
            'logout' => 'success',
            'password_changed' => 'success',
        ],
        'authorization' => [
            'access_denied' => 'denied',
        ],
        'breakdown_close' => [
            'close_breakdown' => 'success',
        ],
        'breakdown_input' => [
            'create_breakdown_open' => 'success',
        ],
        'breakdown_review' => [
            'delete' => 'success',
            'update' => 'success',
        ],
        'knowledge_document_publication' => [
            'publish' => 'success',
        ],
        'machine' => [
            'machine_not_found' => 'failed',
            'scan_qr' => 'success',
        ],
        'master_action' => [
            'create' => 'success',
            'update' => 'success',
            'activate' => 'success',
            'deactivate' => 'success',
        ],
        'master_action_preset' => [
            'create' => 'success',
            'update' => 'success',
            'activate' => 'success',
            'deactivate' => 'success',
        ],
        'master_checksheet' => [
            'activate' => 'success',
            'create' => 'success',
            'deactivate' => 'success',
            'delete' => 'success',
            'reconcile_schedule_dates' => 'success',
            'update' => 'success',
        ],
        'master_lokasi' => [
            'activate' => 'success',
            'create' => 'success',
            'deactivate' => 'success',
            'delete' => 'success',
            'update' => 'success',
        ],
        'master_mesin' => [
            'create' => 'success',
            'delete' => 'success',
            'generate_qr' => 'success',
            'lifecycle_transition' => 'success',
            'recommission' => 'success',
            'update' => 'success',
        ],
        'pengaturan_user' => [
            'activate' => 'success',
            'bootstrap' => 'success',
            'create' => 'success',
            'deactivate' => 'success',
            'delete' => 'success',
            'qa_provision' => 'success',
            'qa_provision_delivered' => 'success',
            'recover' => 'success',
            'reset_password' => 'success',
            'update' => 'success',
        ],
        'pm_executor' => [
            'start_pm' => 'success',
            'submit_pm' => 'success',
        ],
        'pm_review' => [
            'approve' => 'success',
            'delete' => 'success',
            'update' => 'success',
        ],
        'pm_schedule' => [
            'lifecycle_transition' => 'success',
        ],
    ];

    /** @var array<string, string> Label outcome untuk seluruh nilai outcome. */
    private const OUTCOME_LABELS = [
        'success' => 'Berhasil',
        'failed' => 'Gagal',
        'denied' => 'Ditolak',
        'unknown' => 'Tidak diketahui',
    ];

    /**
     * Deskripsi terkontrol per pasangan module/action.
     *
     * Description historis tidak pernah diecho (teks lama belum tentu aman);
     * detail hanya menampilkan teks tetap dari definisi ini, atau null bila
     * pasangannya tidak memiliki deskripsi terkontrol.
     *
     * @var array<string, array<string, string>>
     */
    private const DESCRIPTIONS = [
        'auth' => [
            'login' => 'Pengguna berhasil masuk.',
            'login_failed' => 'Percobaan masuk gagal.',
            'logout' => 'Pengguna keluar.',
            'password_changed' => 'Password berhasil diubah.',
        ],
        'authorization' => [
            'access_denied' => 'Akses ditolak.',
        ],
        'knowledge_document_publication' => [
            'publish' => 'Dokumen SOP berhasil dipublikasikan.',
        ],
        'machine' => [
            'machine_not_found' => 'Mesin tidak ditemukan.',
            'scan_qr' => 'Mesin dibuka melalui QR.',
        ],
    ];

    /**
     * Label field bisnis yang boleh tampil pada tabel perubahan detail.
     *
     * Field di luar daftar ini dibuang dari detail. Label bersifat tetap dari
     * definisi aplikasi, bukan teks historis.
     *
     * @var array<string, string>
     */
    private const CHANGE_FIELD_LABELS = [
        'action_label' => 'Label Action',
        'active_revision_id' => 'ID Revisi Aktif',
        'attempt_id' => 'ID Percobaan',
        'breakdown_code' => 'Kode Breakdown',
        'category' => 'Kategori',
        'checksheet_code' => 'Kode Checksheet',
        'checksheet_name' => 'Nama Checksheet',
        'closed_at' => 'Waktu Tutup',
        'closed_by' => 'Ditutup Oleh',
        'closed_by_name_snapshot' => 'Nama Penutup',
        'credential_configured' => 'Credential Terkonfigurasi',
        'display_name' => 'Nama Tampilan',
        'downtime_minutes' => 'Durasi Downtime (menit)',
        'driver' => 'Driver',
        'effective_live_from' => 'Berlaku Mulai',
        'embedding_dimensions' => 'Dimensi Embedding',
        'frequency_type' => 'Tipe Frekuensi',
        'generate_until' => 'Dihasilkan Sampai',
        'id' => 'ID',
        'is_active' => 'Status akun',
        'lifecycle_status' => 'Status Lifecycle',
        'location_code' => 'Kode Lokasi',
        'location_id' => 'ID Lokasi',
        'location_name' => 'Nama Lokasi',
        'machine_code' => 'Kode Mesin',
        'machine_id' => 'ID Mesin',
        'machine_name' => 'Nama Mesin',
        'manage_ai' => 'Kelola AI',
        'model_id' => 'ID Model',
        'monthly_day' => 'Tanggal Bulanan',
        'name' => 'Nama',
        'operational_from' => 'Berlaku Sejak',
        'operator_name_snapshot' => 'Nama Operator',
        'pm_schedule_id' => 'ID Jadwal PM',
        'position' => 'Urutan',
        'preset_name' => 'Nama Preset',
        'previous_known_good_revision_id' => 'ID Revisi Sebelumnya',
        'provider_id' => 'ID Provider',
        'revision_count' => 'Jumlah Revisi',
        'revision_id' => 'ID Revisi',
        'revision_number' => 'Nomor Revisi',
        'role' => 'Role',
        'semantic_code' => 'Kode Semantik',
        'start_date' => 'Tanggal Mulai',
        'document_code' => 'Kode Dokumen',
        'version' => 'Versi',
        'published_by' => 'Dipublikasikan Oleh',
        'qr_code_path' => 'Path QR',
        'status' => 'Status',
        'test_state' => 'Status Pengujian',
        'tested_at' => 'Waktu Pengujian',
        'username' => 'Username',
        'weekly_days' => 'Hari Mingguan',
    ];

    /**
     * Field ID yang dihasilkan sistem. String hanya boleh tampil bila
     * bentuknya UUID/ULID atau ID numerik database; kode teks bisnis yang
     * dapat diisi manusia tidak termasuk di sini.
     *
     * @var array<string, true>
     */
    private const GENERATED_IDENTITY_FIELDS = [
        'active_revision_id' => true,
        'attempt_id' => true,
        'location_id' => true,
        'machine_id' => true,
        'pm_schedule_id' => true,
        'previous_known_good_revision_id' => true,
        'provider_id' => true,
        'revision_id' => true,
    ];

    /**
     * Nilai enum tertutup per field dari producer/migrasi existing. String
     * di luar himpunan ini tidak pernah diteruskan, walaupun bentuknya
     * terlihat seperti teks bisnis biasa.
     *
     * @var array<string, array<int, string>>
     */
    private const CLOSED_ENUM_VALUES = [
        'role' => ['admin', 'operator'],
        'category' => ['condition', 'maintenance', 'legacy_unclassified'],
        'frequency_type' => ['daily', 'weekly', 'monthly'],
        'lifecycle_status' => ['active', 'inactive', 'retired', 'paused', 'ended'],
        'test_state' => ['untested', 'testing', 'passed', 'failed'],
        'final_state' => ['passed', 'failed', 'superseded'],
        'purpose' => ['chat', 'embedding'],
        'semantic_code' => ['ok', 'ng'],
        'driver' => ['openai-compatible'],
        'status' => [
            'open', 'closed', // breakdown
            'in_progress', 'waiting_review', 'approved', // pm execution/schedule date
            'scheduled', 'overdue', 'missed', // pm schedule date
            'processing', 'completed', 'failed', // report export
            'ready', 'uploaded', // knowledge document
            'stale', 'dormant_skipped', 'unresolved', 'applied', // reconciliation internal
        ],
    ];

    /**
     * Kategori connection_test dari enum ProviderTestCategory existing.
     *
     * @var array<int, string>
     */
    private const CONNECTION_TEST_CATEGORIES = [
        'success',
        'authentication_rejected',
        'model_unavailable',
        'rate_limited',
        'quota_or_credit_exhausted',
        'timeout',
        'provider_unavailable',
        'unsupported_configuration',
        'unsafe_base_url',
        'redirect_rejected',
        'malformed_response',
        'generation_rejected',
        'provider_request_rejected',
    ];

    /**
     * Field tanggal/waktu yang nilainya ditulis producer dalam format
     * tertutup (DATE_ATOM/ISO8601 dari DateTimeInterface, atau Y-m-d dari
     * cast date) sehingga bentuknya dapat dibuktikan aman.
     *
     * @var array<string, true>
     */
    private const STRICT_DATE_FIELDS = [
        'closed_at' => true,
        'tested_at' => true,
        'effective_live_from' => true,
        'operational_from' => true,
        'start_date' => true,
        'generate_until' => true,
    ];

    // Kode bisnis teks seperti machine_code, location_code, checksheet_code,
    // breakdown_code, document_code, version, dan model_id sengaja tidak
    // memiliki allowlist nilai string: producer menerima teks yang dapat
    // diisi manusia, sehingga bentuk regex tidak dapat membuktikan bahwa
    // nilainya bukan credential pendek. Field tersebut selalu
    // diproyeksikan sebagai "Disembunyikan".

    /**
     * Daftar kode modul yang dikenal, untuk opsi filter dan validasi.
     *
     * @return array<int, array{title: string, value: string}>
     */
    public static function moduleOptions(): array
    {
        $options = [];
        foreach (self::MODULE_LABELS as $code => $label) {
            $options[] = ['title' => $label, 'value' => $code];
        }

        return $options;
    }

    /**
     * Label outcome tetap untuk nilai outcome yang valid.
     */
    public static function outcomeLabel(string $outcome): string
    {
        return self::OUTCOME_LABELS[$outcome] ?? self::OUTCOME_LABELS['unknown'];
    }

    /**
     * Label aktivitas terkontrol untuk pasangan yang dikenal.
     *
     * Pasangan tidak dikenal memakai label generik agar kode mentah historis
     * tidak pernah keluar ke UI.
     */
    public static function actionLabel(string $moduleCode, string $actionCode): string
    {
        $label = match ([$moduleCode, $actionCode]) {
            ['auth', 'login'] => 'Masuk',
            ['auth', 'login_failed'] => 'Masuk Gagal',
            ['auth', 'logout'] => 'Keluar',
            ['auth', 'password_changed'] => 'Password Diubah',
            ['authorization', 'access_denied'] => 'Akses Ditolak',
            ['ai_provider_configuration', 'connection_test'] => 'Uji Koneksi Provider',
            ['knowledge_document_publication', 'publish'] => 'Publikasi SOP',
            ['machine', 'machine_not_found'] => 'Mesin Tidak Ditemukan',
            ['machine', 'scan_qr'] => 'Pindai QR Mesin',
            ['report_pm', 'export_pdf'] => 'Ekspor PDF Laporan PM',
            ['report_pm', 'export_excel'] => 'Ekspor Excel Laporan PM',
            ['report_breakdown', 'export_pdf'] => 'Ekspor PDF Laporan Breakdown',
            ['report_breakdown', 'export_excel'] => 'Ekspor Excel Laporan Breakdown',
            ['pengaturan_user', 'create'] => 'Membuat Akun',
            ['pengaturan_user', 'update'] => 'Mengubah Akun',
            ['pengaturan_user', 'activate'] => 'Mengaktifkan Akun',
            ['pengaturan_user', 'deactivate'] => 'Menonaktifkan Akun',
            ['pengaturan_user', 'delete'] => 'Menghapus Akun',
            ['pengaturan_user', 'reset_password'] => 'Mengatur Ulang Password',
            ['ai_manager', 'grant'] => 'Memberikan Hak Kelola AI',
            ['ai_manager', 'recovery_grant'] => 'Memulihkan Hak Kelola AI',
            ['ai_manager', 'revoke'] => 'Mencabut Hak Kelola AI',
            ['master_action', 'create'] => 'Membuat Action',
            ['master_action', 'update'] => 'Mengubah Action',
            ['master_action', 'activate'] => 'Mengaktifkan Action',
            ['master_action', 'deactivate'] => 'Menonaktifkan Action',
            ['master_action_preset', 'create'] => 'Membuat Preset Action',
            ['master_action_preset', 'update'] => 'Mengubah Preset Action',
            ['master_action_preset', 'activate'] => 'Mengaktifkan Preset Action',
            ['master_action_preset', 'deactivate'] => 'Menonaktifkan Preset Action',
            ['master_checksheet', 'create'] => 'Membuat Checksheet',
            ['master_checksheet', 'update'] => 'Mengubah Checksheet',
            ['master_checksheet', 'activate'] => 'Mengaktifkan Checksheet',
            ['master_checksheet', 'deactivate'] => 'Menonaktifkan Checksheet',
            ['master_checksheet', 'delete'] => 'Menghapus Checksheet',
            ['master_lokasi', 'create'] => 'Membuat Lokasi',
            ['master_lokasi', 'update'] => 'Mengubah Lokasi',
            ['master_lokasi', 'activate'] => 'Mengaktifkan Lokasi',
            ['master_lokasi', 'deactivate'] => 'Menonaktifkan Lokasi',
            ['master_mesin', 'create'] => 'Membuat Mesin',
            ['master_mesin', 'update'] => 'Mengubah Mesin',
            ['master_mesin', 'delete'] => 'Menghapus Mesin',
            default => self::genericActionLabel($actionCode),
        };

        return $label;
    }

    /**
     * Proyeksi outcome dari satu record historis.
     *
     * Connection test provider AI dibaca dari final_state new_values yang
     * aman (nilai hanya dibandingkan dengan konstanta passed/failed);
     * pasangan lain memakai mapping tetap. Nilai tak dikenal selalu
     * `unknown`.
     */
    public function outcome(UserActivityLog $log): string
    {
        $moduleCode = (string) $log->module_name;
        $actionCode = (string) $log->action;

        if ($moduleCode === 'ai_provider_configuration' && $actionCode === 'connection_test') {
            $finalState = $log->new_values['final_state'] ?? null;
            if ($finalState === 'passed') {
                return 'success';
            }
            if ($finalState === 'failed') {
                return 'failed';
            }

            return 'unknown';
        }

        return self::OUTCOME_BY_PAIR[$moduleCode][$actionCode] ?? 'unknown';
    }

    /**
     * Terjemahkan outcome filter menjadi kondisi query yang sama persis
     * dengan proyeksi outcome(): satu definisi untuk filter dan response.
     *
     * Pasangan yang terpetakan memakai kondisi OR module/action; outcome
     * `unknown` adalah komplemennya (termasuk connection_test dengan
     * final_state selain passed/failed) agar tidak ada record yang hilang
     * dari pembagian outcome mana pun.
     *
     * @param  EloquentBuilder<UserActivityLog>  $query
     * @return EloquentBuilder<UserActivityLog>
     */
    public static function applyOutcomeFilter(EloquentBuilder $query, string $outcome): EloquentBuilder
    {
        $pairs = self::pairsForOutcome($outcome);

        if ($outcome === 'unknown') {
            // Komplemen sejati dari gabungan terpetakan: NOT (seluruh
            // pasangan success/failed/denied OR connection_test
            // passed/failed). pairsForOutcome('unknown') selalu kosong
            // karena tidak ada pasangan yang dipetakan ke unknown, jadi
            // komplemen wajib dibangun dari seluruh pasangan terpetakan.
            $allMappedPairs = self::allMappedPairs();

            return $query->whereNot(function (EloquentBuilder $inner) use ($allMappedPairs): void {
                // Setiap istilah OR di dalam negasi wajib tidak pernah
                // menghasilkan NULL: bila satu istilah saja NULL,
                // NOT(... OR NULL) dapat menjadi NULL dan baris yang
                // seharusnya masuk komplemen unknown ikut terbuang.
                // Guard NOT NULL pada kolom pembanding memastikan istilah
                // bernilai FALSE (bukan NULL) untuk nilai null/hilang.
                foreach ($allMappedPairs as [$moduleCode, $actionCode]) {
                    $inner->orWhere(function (EloquentBuilder $pairQuery) use ($moduleCode, $actionCode): void {
                        $pairQuery->whereNotNull('module_name')
                            ->whereNotNull('action')
                            ->where('module_name', $moduleCode)
                            ->where('action', $actionCode)
                            ->whereNotNull('id');
                    });
                }

                $inner->orWhere(function (EloquentBuilder $testQuery): void {
                    $testQuery->whereNotNull('module_name')
                        ->whereNotNull('action')
                        ->where('module_name', 'ai_provider_configuration')
                        ->where('action', 'connection_test')
                        // Guard NOT NULL mencegah logika tiga-nilai SQL
                        // mengembalikan NULL (bukan TRUE/FALSE) untuk
                        // final_state yang null/tidak ada/tidak valid JSON;
                        // tanpa guard itu NOT(NULL) = NULL sehingga baris
                        // connection_test tersebut hilang dari outcome
                        // unknown meskipun outcome() memproyeksikannya
                        // sebagai unknown. Berlaku pada SQLite dan MySQL.
                        ->whereNotNull('new_values->final_state')
                        ->whereIn('new_values->final_state', ['passed', 'failed']);
                });
            });
        }

        return $query->where(function (EloquentBuilder $inner) use ($pairs, $outcome): void {
            foreach ($pairs as [$moduleCode, $actionCode]) {
                $inner->orWhere(function (EloquentBuilder $pairQuery) use ($moduleCode, $actionCode): void {
                    $pairQuery->where('module_name', $moduleCode)->where('action', $actionCode);
                });
            }

            if ($outcome === 'success' || $outcome === 'failed') {
                $state = $outcome === 'success' ? 'passed' : 'failed';
                $inner->orWhere(function (EloquentBuilder $testQuery) use ($state): void {
                    $testQuery->where('module_name', 'ai_provider_configuration')
                        ->where('action', 'connection_test')
                        ->where('new_values->final_state', $state);
                });
            }
        });
    }

    /**
     * Pasangan module/action tetap untuk satu outcome (tanpa connection_test
     * yang bersyarat).
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private static function pairsForOutcome(string $outcome): array
    {
        $pairs = [];
        foreach (self::OUTCOME_BY_PAIR as $moduleCode => $actions) {
            foreach ($actions as $actionCode => $mappedOutcome) {
                if ($mappedOutcome === $outcome) {
                    $pairs[] = [$moduleCode, $actionCode];
                }
            }
        }

        return $pairs;
    }

    /**
     * Seluruh pasangan module/action yang memiliki outcome tetap.
     *
     * Dipakai untuk membangun komplemen outcome `unknown` secara sejati.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private static function allMappedPairs(): array
    {
        $pairs = [];
        foreach (self::OUTCOME_BY_PAIR as $moduleCode => $actions) {
            foreach (array_keys($actions) as $actionCode) {
                $pairs[] = [$moduleCode, $actionCode];
            }
        }

        return $pairs;
    }

    /**
     * Proyeksi summary list yang persis sesuai kontrak ActivitySummary.
     *
     * Nama aktor historis tidak diecho apa adanya: snapshot lama dapat
     * memuat secret dan teks bebas tidak memiliki jaminan keamanan,
     * sehingga selalu dipakai label aman per tipe aktor (lihat
     * actorProjection). Record asli di database tidak diubah.
     *
     * Pemanggil wajib meneruskan batch akun existing halaman ini sebagai
     * $usersById (terindeks id, dibuat satu query whereIn di controller)
     * agar identity_kind current_account hanya keluar bila relasi User
     * benar-benar ada dan tidak ada query per baris (tanpa N+1).
     *
     * @param  array<int, User>  $usersById
     * @return array{id: int, occurred_at: string|null, actor: array{type: string, name: string, role_label: string|null, identity_kind: string}, affected: array{type: string, id: int, name: string, role_label: string|null, identity_kind: string}|null, module: array{code: string, label: string}, action: array{code: string, label: string}, outcome: string}
     */
    public function summary(UserActivityLog $log, array $usersById = []): array
    {
        $moduleCode = self::knownModuleCode((string) $log->module_name);
        $actorType = in_array($log->actor_type, ['user', 'guest', 'system'], true)
            ? (string) $log->actor_type
            : 'system';

        $actorUser = null;
        if ($actorType === 'user' && $log->user_id !== null) {
            $actorUser = $usersById[(int) $log->user_id] ?? null;
        }

        return [
            'id' => (int) $log->id,
            // Cast datetime menafsirkan string tersimpan dalam timezone
            // aplikasi, sehingga ISO8601 ini menyatakan instant sebenarnya
            // yang sama dengan instant tersimpan.
            'occurred_at' => $log->created_at?->toIso8601String(),
            'actor' => $this->actorProjection($log, $actorType, $actorUser),
            'affected' => self::affectedProjection($log, $usersById),
            'module' => [
                'code' => $moduleCode,
                'label' => self::MODULE_LABELS[$moduleCode] ?? 'Aktivitas Lainnya',
            ],
            'action' => [
                'code' => self::knownActionCode($moduleCode, (string) $log->action),
                'label' => self::actionLabel($moduleCode, (string) $log->action),
            ],
            'outcome' => $this->outcome($log),
        ];
    }

    /**
     * Proyeksi detail: summary ditambah description terkontrol dan changes.
     *
     * @param  array<int, User>  $usersById  Batch akun existing (satu baris pada jalur detail).
     * @return array<string, mixed>
     */
    public function detail(UserActivityLog $log, array $usersById = []): array
    {
        $moduleCode = self::knownModuleCode((string) $log->module_name);

        return $this->summary($log, $usersById) + [
            'description' => self::DESCRIPTIONS[$moduleCode][(string) $log->action] ?? null,
            'changes' => $this->changes($log),
        ];
    }

    /**
     * Kode modul aman: kode historis di luar definisi diganti tombstone
     * internal agar kode mentah tidak pernah keluar ke UI.
     */
    private static function knownModuleCode(string $code): string
    {
        return isset(self::MODULE_LABELS[$code]) ? $code : 'unknown_module';
    }

    /**
     * Kode aksi aman: hanya aksi yang terpetakan untuk modulnya yang boleh
     * keluar; sisanya diganti tombstone internal.
     */
    private static function knownActionCode(string $moduleCode, string $actionCode): string
    {
        if (isset(self::OUTCOME_BY_PAIR[$moduleCode][$actionCode])) {
            return $actionCode;
        }

        if ($moduleCode === 'ai_provider_configuration' && $actionCode === 'connection_test') {
            return $actionCode;
        }

        if ($moduleCode === 'auth' && $actionCode === 'login_failed') {
            return $actionCode;
        }

        if (isset(self::DESCRIPTIONS[$moduleCode][$actionCode])) {
            return $actionCode;
        }

        // Export report producer-nya dikenal (ReportPmController dan
        // ReportBreakdownController) tetapi outcome-nya tetap unknown:
        // kode aksi spesifik boleh tampil tanpa mengklaim keberhasilan.
        if (in_array($moduleCode, ['report_pm', 'report_breakdown'], true)
            && in_array($actionCode, ['export_pdf', 'export_excel'], true)) {
            return $actionCode;
        }

        return 'unknown_action';
    }

    /**
     * Label generik dari kode aksi yang dikenal secara struktural.
     *
     * Hanya kata kerja CRUD/akhiran umum yang diterjemahkan; kode asing
     * tidak pernah diteruskan sebagai label.
     */
    private static function genericActionLabel(string $actionCode): string
    {
        return match ($actionCode) {
            'activate' => 'Diaktifkan',
            'approve' => 'Disetujui',
            'recover' => 'Akun Dipulihkan',
            'bootstrap' => 'Bootstrap Akun',
            'close_breakdown' => 'Breakdown Ditutup',
            'connection_test' => 'Uji Koneksi Provider',
            'create' => 'Dibuat',
            'create_breakdown_open' => 'Breakdown Dibuat',
            'deactivate' => 'Dinonaktifkan',
            'delete' => 'Dihapus',
            'generate_qr' => 'QR Dibuat',
            'grant' => 'Akses Diberikan',
            'lifecycle_transition' => 'Perubahan Lifecycle',
            'provider_deleted' => 'Provider Dihapus',
            'qa_provision' => 'Provisioning QA',
            'qa_provision_delivered' => 'Provisioning QA Dikirim',
            'recommission' => 'Dikembalikan ke Layanan',
            'reconcile_schedule_dates' => 'Rekonsiliasi Jadwal',
            'recovery_grant' => 'Akses Dipulihkan',
            'reset_password' => 'Password Direset',
            'restore' => 'Dipulihkan',
            'revise' => 'Revisi Dibuat',
            'revoke' => 'Akses Dicabut',
            'start_pm' => 'PM Dimulai',
            'submit_pm' => 'PM Dikirim',
            'update' => 'Diperbarui',
            default => 'Aktivitas Lainnya',
        };
    }

    /**
     * Label aktor untuk UI tanpa pernah meneruskan snapshot historis.
     *
     * Untuk aktor user yang akunnya ada pada batch pemanggil, nama dan
     * label role akun existing dipakai sebagai identitas bisnis terkini.
     * Nama yang tidak lolos normalisasi aman atau role di luar allowlist
     * jatuh ke label numerik `Pengguna #<id>`; akun yang tidak ada pada
     * batch berpindah ke deleted_account tanpa snapshot historis.
     * actor_name_snapshot tidak pernah dibaca pada jalur ini.
     *
     * Identitas aktor ditandai eksplisit lewat identity_kind agar UI tidak
     * pernah menyebut identitas akun terkini sebagai nama historis.
     * Login gagal anonim (`auth`/`login_failed`) selalu berlabel
     * "Pengguna belum terautentikasi" dengan kind `unauthenticated`,
     * bukan Tamu, karena producer anonim menulis actor_type guest tanpa
     * sesi tamu yang sah. Tamu sungguhan hanya dari actor_type guest di
     * luar event login_failed tersebut.
     *
     * @return array{type: string, name: string, role_label: string|null, identity_kind: string}
     */
    private function actorProjection(UserActivityLog $log, string $actorType, ?User $actorUser): array
    {
        if ($actorType === 'user') {
            if ($log->user_id === null) {
                return ['type' => 'user', 'name' => 'Pengguna Terhapus', 'role_label' => null, 'identity_kind' => 'deleted_account'];
            }

            $identity = self::currentAccountIdentity($actorUser, (int) $log->user_id);

            return [
                'type' => 'user',
                'name' => $identity['name'],
                'role_label' => $identity['role_label'],
                'identity_kind' => $actorUser !== null ? 'current_account' : 'deleted_account',
            ];
        }

        if ($actorType === 'system') {
            return ['type' => 'system', 'name' => 'Sistem', 'role_label' => null, 'identity_kind' => 'system'];
        }

        // actor_type guest: login gagal anonim dari producer eksplisit
        // tidak memiliki sesi tamu, sehingga tidak boleh dilabeli Tamu.
        if ((string) $log->module_name === 'auth' && (string) $log->action === 'login_failed') {
            return ['type' => 'guest', 'name' => 'Pengguna belum terautentikasi', 'role_label' => null, 'identity_kind' => 'unauthenticated'];
        }

        return ['type' => 'guest', 'name' => 'Tamu', 'role_label' => null, 'identity_kind' => 'guest'];
    }

    /**
     * Identitas akun existing yang aman untuk proyeksi Activity Log.
     *
     * Nama berasal dari akun existing pada batch pemanggil, bukan dari
     * snapshot historis. Nama dinormalisasi dengan trim; nama kosong,
     * berisi karakter kontrol, atau akun tanpa nama yang termuat jatuh ke
     * label numerik. Label role hanya berasal dari allowlist role akun
     * existing. Fungsi ini tidak memakai regex deteksi password dan tidak
     * membaca metadata audit historis.
     *
     * @return array{name: string, role_label: string|null}
     */
    private static function currentAccountIdentity(?User $user, int $userId): array
    {
        $fallback = [
            'name' => 'Pengguna #'.$userId,
            'role_label' => null,
        ];

        if ($user === null) {
            return $fallback;
        }

        $name = trim((string) ($user->name ?? ''));

        if ($name === '' || preg_match('/\p{Cc}/u', $name) === 1) {
            return $fallback;
        }

        return [
            'name' => $name,
            'role_label' => self::ACCOUNT_ROLE_LABELS[(string) ($user->role ?? '')] ?? null,
        ];
    }

    /**
     * Proyeksi pengguna terdampak (objek aktivitas), terpisah dari aktor.
     *
     * Resolusi hanya terjadi bila module/action adalah pasangan user yang
     * dikenal (pengaturan_user dan ai_manager), table_name hasil
     * normalisasi trim/lower sama persis `users`, dan record_id integer
     * positif. Hanya model User yang diizinkan secara eksplisit yang
     * menyelesaikan objek; nilai table_name historis tidak pernah dipakai
     * sebagai lookup tabel/model dinamis. Nama dan role berasal dari akun
     * existing pada batch pemanggil sebagai identitas terkini; nama yang
     * tidak lolos normalisasi aman jatuh ke label numerik `Pengguna #<id>`.
     * Semua kondisi lain menghasilkan null tanpa query tambahan.
     *
     * @param  array<int, User>  $usersById  Batch akun existing halaman ini, terindeks id.
     * @return array{type: string, id: int, name: string, role_label: string|null, identity_kind: string}|null
     */
    public static function affectedProjection(UserActivityLog $log, array $usersById): ?array
    {
        $recordId = self::affectedRecordId($log);

        if ($recordId === null) {
            return null;
        }

        $exists = isset($usersById[$recordId]);
        $identity = self::currentAccountIdentity($exists ? $usersById[$recordId] : null, $recordId);

        return [
            'type' => 'user',
            'id' => $recordId,
            'name' => $identity['name'],
            'role_label' => $identity['role_label'],
            'identity_kind' => $exists ? 'current_account' : 'deleted_account',
        ];
    }

    /**
     * Pasangan module/action pengguna yang boleh menyelesaikan objek.
     * Event user lain (termasuk provision/bootstrap/recover akun sistem)
     * tidak ikut agar label terdampak tidak diklaim dari log spoofable.
     */
    private static function isAffectedUserEvent(string $moduleCode, string $actionCode): bool
    {
        return ($moduleCode === 'pengaturan_user'
            && in_array($actionCode, ['create', 'update', 'activate', 'deactivate', 'delete', 'reset_password'], true))
            || ($moduleCode === 'ai_manager'
                && in_array($actionCode, ['grant', 'revoke', 'recovery_grant'], true));
    }

    /**
     * Kumpulkan ID user yang perlu di-batch: aktor user existing dan
     * record_id event pengguna yang memenuhi syarat resolusi di atas.
     *
     * @param  array<int, UserActivityLog>  $logs
     * @return array<int, int>
     */
    public static function collectUserIds(array $logs): array
    {
        $ids = [];

        foreach ($logs as $log) {
            if ($log->actor_type === 'user' && $log->user_id !== null && (int) $log->user_id > 0) {
                $ids[(int) $log->user_id] = true;
            }

            $affectedId = self::affectedRecordId($log);
            if ($affectedId !== null) {
                $ids[$affectedId] = true;
            }
        }

        return array_keys($ids);
    }

    private static function affectedRecordId(UserActivityLog $log): ?int
    {
        if (! self::isAffectedUserEvent((string) $log->module_name, (string) $log->action)) {
            return null;
        }

        if (strtolower(trim((string) ($log->table_name ?? ''))) !== 'users') {
            return null;
        }

        return self::normalizedPositiveId($log->record_id);
    }

    /**
     * Normalisasi record_id positif tanpa cast bebas.
     *
     * Model tidak memiliki cast int untuk record_id, sehingga baris hasil
     * fetch database dapat membawa string digit. Hanya integer positif
     * atau string digit murni yang rentangnya muat integer PHP yang
     * diterima; null, float, string non-digit, nol, negatif, dan overflow
     * ditolak. String arbitrer tidak pernah di-cast dengan (int).
     */
    private static function normalizedPositiveId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (! is_string($value) || preg_match('/^\d+\z/', $value) !== 1) {
            return null;
        }

        $digits = ltrim($value, '0');

        if ($digits === '') {
            return null;
        }

        $max = (string) PHP_INT_MAX;
        if (strlen($digits) > strlen($max)
            || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
            return null;
        }

        return (int) $digits;
    }

    /**
     * Bangun daftar perubahan before/after dari old/new values historis.
     *
     * Hanya field allowlist yang dimasukkan. Null tetap null; boolean dan
     * angka diteruskan apa adanya. String diteruskan hanya bila kontrak
     * field membuktikannya aman; string lain diganti "Disembunyikan"
     * tanpa membuang baris perubahan, agar detail tetap menunjukkan field
     * yang berubah tanpa menjadi jalur kebocoran secret lama.
     *
     * @return array<int, array{field: string, label: string, before: string|int|float|bool|null, after: string|int|float|bool|null}>
     */
    private function changes(UserActivityLog $log): array
    {
        // Selalu mulai dari accessor aman model (sanitasi historis
        // metadata), lalu allowlist dan kontrak nilai presenter; atribut
        // mentah old/new values tidak pernah dibaca.
        $oldValues = is_array($log->safe_old_values) ? $log->safe_old_values : [];
        $newValues = is_array($log->safe_new_values) ? $log->safe_new_values : [];

        $fields = [];
        foreach (array_keys($oldValues + $newValues) as $field) {
            if (is_string($field) && self::isSafeChangeField($field)) {
                $fields[] = $field;
            }
        }
        sort($fields, SORT_STRING);

        $changes = [];
        foreach ($fields as $field) {
            $beforeExists = array_key_exists($field, $oldValues);
            $afterExists = array_key_exists($field, $newValues);
            $rawBefore = $beforeExists ? $oldValues[$field] : null;
            $rawAfter = $afterExists ? $newValues[$field] : null;

            // Perbandingan memakai nilai mentah ter-sanitasi model, bukan
            // nilai proyeksi: dua teks bebas berbeda sama-sama menjadi
            // "Disembunyikan" namun tetap merupakan perubahan nyata dan
            // barisnya harus tampil tanpa membuka isinya. Kunci yang hanya
            // hadir di satu sisi tetap perubahan nyata, dengan sisi yang
            // tidak ada dinilai null.
            if ($beforeExists === $afterExists && $rawBefore === $rawAfter) {
                continue;
            }

            $before = self::safeChangeValue($log, $field, $rawBefore);
            $after = self::safeChangeValue($log, $field, $rawAfter);

            $changes[] = [
                'field' => $field,
                'label' => self::CHANGE_FIELD_LABELS[$field],
                'before' => $before,
                'after' => $after,
            ];
        }

        return $changes;
    }

    private static function isSafeChangeField(string $field): bool
    {
        return isset(self::CHANGE_FIELD_LABELS[$field]);
    }

    /**
     * Nilai perubahan sesuai kontrak ketat per field/event.
     *
     * Konteks connection_test dinilai sebelum enum category umum agar
     * himpunan ProviderTestCategory tidak tertutup oleh nilai PM.
     *
     * Null, boolean, dan angka adalah nilai yang dapat dibuktikan aman dan
     * diteruskan apa adanya (termasuk 0). String hanya diteruskan bila
     * termasuk kosakata enum tertutup, merupakan UUID/ULID atau ID numerik
     * untuk field ID yang dihasilkan sistem, atau merupakan tanggal pada
     * field tanggal ketat. Semua kode bisnis teks lain, termasuk
     * machine_code, version, semantic_code di luar ok/ng, model_id, dan
     * qr_code_path, menjadi "Disembunyikan" pada event dikenal maupun
     * asing. Array/objek selalu menjadi "Disembunyikan".
     */
    private static function safeChangeValue(UserActivityLog $log, string $field, mixed $value): string|int|float|bool|null
    {
        if ($value === null || is_int($value) || is_bool($value) || is_float($value)) {
            return $value;
        }

        if (! is_string($value)) {
            return self::HIDDEN_VALUE;
        }

        if ($field === 'category'
            && (string) $log->module_name === 'ai_provider_configuration'
            && (string) $log->action === 'connection_test') {
            return in_array($value, self::CONNECTION_TEST_CATEGORIES, true)
                ? $value
                : self::HIDDEN_VALUE;
        }

        if (isset(self::CLOSED_ENUM_VALUES[$field])) {
            return in_array($value, self::CLOSED_ENUM_VALUES[$field], true)
                ? $value
                : self::HIDDEN_VALUE;
        }

        if (isset(self::GENERATED_IDENTITY_FIELDS[$field])) {
            return self::isGeneratedIdentityValue($value) ? $value : self::HIDDEN_VALUE;
        }

        if (isset(self::STRICT_DATE_FIELDS[$field])) {
            return self::isStrictDateValue($value) ? $value : self::HIDDEN_VALUE;
        }

        return self::HIDDEN_VALUE;
    }

    /**
     * Tanggal/waktu producer memiliki format tertutup: tanggal Y-m-d dari
     * cast date atau datetime ISO8601/DATE_ATOM dari DateTimeInterface.
     */
    private static function isStrictDateValue(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}\z/', $value) === 1) {
            return checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4));
        }

        return preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?\z/', $value) === 1;
    }

    /**
     * Identifier yang dihasilkan sistem: UUID/ULID atau ID numerik database.
     *attempt_id producer adalah Str::uuid(), sedangkan revision/provider/
     * location/machine/schedule ID adalah integer database yang dapat
     * muncul sebagai string numerik.
     */
    private static function isGeneratedIdentityValue(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-578][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i', $value) === 1
            || preg_match('/^[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}\z/', $value) === 1
            || preg_match('/^\d{1,19}\z/', $value) === 1;
    }

    /**
     * Query pencarian label: hanya pasangan module/action yang dikenal
     * boleh cocok, dicari pada label aplikasi (bukan description/JSON).
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public static function pairsMatchingSearch(string $search): array
    {
        $needle = mb_strtolower(trim($search));
        if ($needle === '') {
            return [];
        }

        $pairs = [];
        foreach (self::MODULE_LABELS as $moduleCode => $moduleLabel) {
            if (str_contains(mb_strtolower($moduleLabel), $needle)) {
                foreach (self::knownActionsForModule($moduleCode) as $actionCode) {
                    $pairs[] = [$moduleCode, $actionCode];
                }
            }
        }

        foreach (self::OUTCOME_BY_PAIR as $moduleCode => $actions) {
            foreach (array_keys($actions) as $actionCode) {
                if (str_contains(mb_strtolower(self::actionLabel($moduleCode, $actionCode)), $needle)) {
                    $pairs[] = [$moduleCode, $actionCode];
                }
            }
        }

        if (str_contains(mb_strtolower(self::actionLabel('ai_provider_configuration', 'connection_test')), $needle)) {
            $pairs[] = ['ai_provider_configuration', 'connection_test'];
        }

        if (str_contains(mb_strtolower(self::actionLabel('auth', 'login_failed')), $needle)) {
            $pairs[] = ['auth', 'login_failed'];
        }

        if (str_contains(mb_strtolower(self::actionLabel('knowledge_document_publication', 'publish')), $needle)) {
            $pairs[] = ['knowledge_document_publication', 'publish'];
        }

        // Label export report spesifik dicari per pasangan producer yang
        // dikenal; outcome-nya tetap unknown dan tidak ditambahkan ke
        // mapping outcome mana pun.
        foreach (['report_pm', 'report_breakdown'] as $moduleCode) {
            foreach (['export_pdf', 'export_excel'] as $actionCode) {
                if (str_contains(mb_strtolower(self::actionLabel($moduleCode, $actionCode)), $needle)) {
                    $pairs[] = [$moduleCode, $actionCode];
                }
            }
        }

        // Hilangkan duplikasi pasangan dari dua jalur pencarian di atas.
        $unique = [];
        foreach ($pairs as $pair) {
            $unique[json_encode($pair)] = $pair;
        }

        return array_values($unique);
    }

    /**
     * Aksi yang dikenal untuk satu modul (termasuk aksi bersyarat).
     *
     * @return array<int, string>
     */
    private static function knownActionsForModule(string $moduleCode): array
    {
        $actions = array_keys(self::OUTCOME_BY_PAIR[$moduleCode] ?? []);

        if ($moduleCode === 'ai_provider_configuration') {
            $actions[] = 'connection_test';
        }

        if ($moduleCode === 'auth') {
            $actions[] = 'login_failed';
        }

        if ($moduleCode === 'knowledge_document_publication') {
            $actions[] = 'publish';
        }

        if (in_array($moduleCode, ['report_pm', 'report_breakdown'], true)) {
            $actions[] = 'export_pdf';
            $actions[] = 'export_excel';
        }

        return array_values(array_unique($actions));
    }

    /**
     * Pencarian pada label outcome tetap.
     *
     * @param  EloquentBuilder<UserActivityLog>  $query
     * @return bool true bila ada label outcome yang cocok dan klausa OR
     *              telah ditambahkan ke grup pemanggil
     */
    public static function applyOutcomeLabelSearch(EloquentBuilder $query, string $search): bool
    {
        $needle = mb_strtolower(trim($search));
        if ($needle === '') {
            return false;
        }

        $outcomes = [];
        foreach (self::OUTCOME_LABELS as $code => $label) {
            if (str_contains(mb_strtolower($label), $needle)) {
                $outcomes[] = $code;
            }
        }

        // Tanpa label outcome yang cocok, cabang pencarian ini tidak
        // berkontribusi; pemanggil tetap dapat meng-OR pasangan label lain.
        if ($outcomes === []) {
            return false;
        }

        // Setiap outcome yang cocok ditambahkan sebagai klausa OR langsung
        // pada grup pemanggil, bukan grup where() bersarang, agar hasil
        // pencarian outcome selalu memperluas (bukan mempersempit)
        // gabungan pasangan label.
        foreach ($outcomes as $outcomeCode) {
            $query->orWhere(function (EloquentBuilder $outcomeQuery) use ($outcomeCode): void {
                self::applyOutcomeFilter($outcomeQuery, $outcomeCode);
            });
        }

        return true;
    }
}
