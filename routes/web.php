<?php

use App\Http\Controllers\AI\AssistantConversationController;
use App\Http\Controllers\AI\KnowledgeDocumentController;
use App\Http\Controllers\Auth\ChangePasswordController;
use App\Http\Controllers\Auth\ForbiddenController;
use App\Http\Controllers\Auth\GuestLoginController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Auth\MachineAccessController;
use App\Http\Controllers\Auth\QrRedirectController;
use App\Http\Controllers\Breakdown\BreakdownCloseController;
use App\Http\Controllers\Breakdown\BreakdownInputController;
use App\Http\Controllers\Breakdown\BreakdownReviewController;
use App\Http\Controllers\Calendar\CalendarController;
use App\Http\Controllers\Dashboard\DashboardController;
use App\Http\Controllers\Dashboard\DashboardVueCandidateController;
use App\Http\Controllers\Internal\SpaProofController;
use App\Http\Controllers\Master\MasterLokasiController;
use App\Http\Controllers\Master\MasterMesinController;
use App\Http\Controllers\Master\MasterPmActionController;
use App\Http\Controllers\Master\MasterPmChecksheetController;
use App\Http\Controllers\Master\MasterPmChecksheetVueCandidateController;
use App\Http\Controllers\Master\PmActionPresetController;
use App\Http\Controllers\Media\PrivateMediaPreviewController;
use App\Http\Controllers\Notification\AdminNotificationController;
use App\Http\Controllers\PM\MachineLandingController;
use App\Http\Controllers\PM\PmExecutorController;
use App\Http\Controllers\PM\PmReviewController;
use App\Http\Controllers\Report\ReportBreakdownController;
use App\Http\Controllers\Report\ReportPmController;
use App\Http\Controllers\Settings\ActivityLogController;
use App\Http\Controllers\Settings\AiManagerController;
use App\Http\Controllers\Settings\AiProviderConfigurationController;
use App\Http\Controllers\Settings\UserSettingController;
use App\Http\Middleware\EnsureActiveAdmin;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;

Route::redirect('/', '/login');

Route::middleware('prime.guest')->group(function (): void {
    // Middleware Inertia hanya pada GET agar errors/flash/old input
    // terbagikan ke halaman login; POST tamu tetap redirect native.
    Route::get('/login', [LoginController::class, 'create'])
        ->middleware(HandleInertiaRequests::class)
        ->name('login');
    Route::post('/guest-login', [GuestLoginController::class, 'store'])->name('guest-login.store');
});

// Pipeline login akun dimiliki Fortify. Middleware hanya `guest:web`
// (bukan `prime.guest`) agar sesi Tamu yang masih tersimpan dapat ditutup
// oleh LoginResponse PRIME setelah authentication berhasil, sesuai kontrak
// existing. Route name `login.store` dan URL existing dipertahankan.
Route::post('/login', [AuthenticatedSessionController::class, 'store'])
    ->middleware('guest:web')
    ->name('login.store');

Route::get('/qr/{qrToken}', QrRedirectController::class)->name('qr.redirect');
Route::view('/machine-not-found', 'pages.machine.not-found')->name('machine-not-found');
Route::get('/403', ForbiddenController::class)
    ->middleware(HandleInertiaRequests::class)
    ->name('forbidden');

Route::middleware(['prime.auth', 'prime.operator.session'])->group(function (): void {
    Route::middleware('prime.role:admin,operator')->group(function (): void {
        Route::get('/media/pm/{media}/preview', [PrivateMediaPreviewController::class, 'showPmMedia'])->name('media.pm.preview');
        Route::get('/media/breakdown/{media}/preview', [PrivateMediaPreviewController::class, 'showBreakdownMedia'])->name('media.breakdown.preview');
    });

    Route::post('/logout', LogoutController::class)->name('logout');
    // Ganti password wajib berada di dalam prime.auth agar akun temporary
    // tetap tunduk pada pemeriksaan versi session, status aktif, expiry,
    // dan lifetime Operator existing.
    Route::middleware([HandleInertiaRequests::class, 'prime.role:admin,operator'])->group(function (): void {
        Route::get('/account/change-password', [ChangePasswordController::class, 'edit'])->name('account.password.edit');
        Route::post('/account/change-password', [ChangePasswordController::class, 'update'])->name('account.password.update');
    });
    Route::middleware([HandleInertiaRequests::class, 'prime.role:admin,guest'])
        ->get('/dashboard', DashboardController::class)
        ->name('dashboard');
    Route::get('/machine-access', [MachineAccessController::class, 'create'])
        ->name('machine-access')
        ->middleware([HandleInertiaRequests::class, 'prime.role:operator']);
    Route::post('/machine-access', [MachineAccessController::class, 'store'])
        ->name('machine-access.store')
        ->middleware('prime.role:operator');
    Route::get('/machines/{machine}', [MachineLandingController::class, 'show'])
        ->middleware([HandleInertiaRequests::class, 'prime.role:admin,operator'])
        ->name('machines.show');
    Route::get('/pm/executor/{machine}', [PmExecutorController::class, 'show'])
        ->middleware([HandleInertiaRequests::class, 'prime.role:operator'])
        ->name('pm-executor.show');
    Route::post('/pm/executor/{machine}/start', [PmExecutorController::class, 'start'])
        ->middleware('prime.role:operator')
        ->name('pm-executor.start');
    Route::post('/pm/executor/{machine}/draft', [PmExecutorController::class, 'saveDraft'])
        ->middleware('prime.role:operator')
        ->name('pm-executor.draft');
    Route::post('/pm/executor/{machine}/submit', [PmExecutorController::class, 'submit'])
        ->middleware('prime.role:operator')
        ->name('pm-executor.submit');
    Route::post('/pm/executor/{machine}/media/upload', [PmExecutorController::class, 'uploadMedia'])
        ->middleware('prime.role:operator')
        ->name('pm-executor.media.upload');
    Route::delete('/pm/executor/{machine}/media/{media}', [PmExecutorController::class, 'deleteMedia'])
        ->middleware('prime.role:operator')
        ->name('pm-executor.media.destroy');
    // Halaman Input Breakdown sudah dimigrasikan ke Inertia/Vuetify; endpoint
    // store dan media tetap memakai kontrak POST/fetch existing.
    Route::get('/breakdown/input/{machine}', [BreakdownInputController::class, 'create'])
        ->middleware([HandleInertiaRequests::class, 'prime.role:admin,operator'])
        ->name('machines.breakdown-input');
    Route::get('/breakdown/input', [BreakdownInputController::class, 'index'])
        ->middleware([HandleInertiaRequests::class, 'prime.role:admin,operator'])
        ->name('breakdown-input.index');
    Route::post('/breakdown/input/{machine}', [BreakdownInputController::class, 'store'])
        ->middleware('prime.role:admin,operator')
        ->name('breakdown-input.store');
    Route::post('/breakdown/media/upload', [BreakdownInputController::class, 'uploadMedia'])
        ->middleware('prime.role:admin,operator')
        ->name('breakdown-media.upload');
    Route::delete('/breakdown/media/{mediaId}', [BreakdownInputController::class, 'deleteMedia'])
        ->middleware('prime.role:admin,operator')
        ->name('breakdown-media.destroy');
    Route::get('/breakdown/{breakdown}/close', [BreakdownCloseController::class, 'show'])
        ->middleware('prime.role:admin,operator')
        ->name('machines.breakdown-close');
    Route::patch('/breakdown/{breakdown}/close', [BreakdownCloseController::class, 'update'])
        ->middleware('prime.role:admin,operator')
        ->name('machines.breakdown-close.update');
    Route::middleware('prime.role:admin')->prefix('/breakdown/review')->group(function (): void {
        Route::get('/', [BreakdownReviewController::class, 'index'])->name('breakdown-review.index');
        Route::get('/{id}', [BreakdownReviewController::class, 'show'])->name('breakdown-review.show');
        Route::get('/{id}/edit', [BreakdownReviewController::class, 'edit'])->name('breakdown-review.edit');
        Route::put('/{id}', [BreakdownReviewController::class, 'update'])->name('breakdown-review.update');
        Route::delete('/{id}', [BreakdownReviewController::class, 'destroy'])->name('breakdown-review.destroy');
    });

    Route::middleware('prime.role:admin')->prefix('/pm/master-lokasi')->group(function (): void {
        Route::get('/', [MasterLokasiController::class, 'index'])->name('master-lokasi.index');
        Route::post('/', [MasterLokasiController::class, 'store'])->name('master-lokasi.store');
        Route::put('/{location}', [MasterLokasiController::class, 'update'])->name('master-lokasi.update');
        Route::patch('/{location}/nonaktifkan', [MasterLokasiController::class, 'deactivate'])->name('master-lokasi.deactivate');
        Route::patch('/{location}/aktifkan', [MasterLokasiController::class, 'activate'])->name('master-lokasi.activate');
        Route::delete('/{location}', [MasterLokasiController::class, 'destroy'])->name('master-lokasi.destroy');
    });

    Route::middleware('prime.role:admin')->prefix('/pm/master-mesin')->group(function (): void {
        Route::middleware(HandleInertiaRequests::class)
            ->get('/', [MasterMesinController::class, 'index'])
            ->name('master-mesin.index');
        Route::post('/', [MasterMesinController::class, 'store'])->name('master-mesin.store');
        Route::put('/{machineId}', [MasterMesinController::class, 'update'])->name('master-mesin.update');
        Route::patch('/{machineId}/nonaktifkan', [MasterMesinController::class, 'deactivate'])->name('master-mesin.deactivate');
        Route::patch('/{machineId}/aktifkan', [MasterMesinController::class, 'activate'])->name('master-mesin.activate');
        // Retirement memakai endpoint khusus agar tidak tercampur dengan deactivate biasa.
        Route::patch('/{machineId}/pensiunkan', [MasterMesinController::class, 'retire'])->name('master-mesin.retire');
        Route::delete('/{machineId}', [MasterMesinController::class, 'destroy'])->name('master-mesin.destroy');
        Route::post('/{machineId}/generate-qr', [MasterMesinController::class, 'generateQr'])->name('master-mesin.generate-qr');
    });

    Route::middleware('prime.role:admin')->prefix('/pm/master-checksheet')->group(function (): void {
        Route::middleware(HandleInertiaRequests::class)->group(function (): void {
            Route::get('/', [MasterPmChecksheetController::class, 'index'])->name('master-checksheet.index');
            Route::get('/create', [MasterPmChecksheetController::class, 'create'])->name('master-checksheet.create');
            Route::get('/{id}/edit', [MasterPmChecksheetController::class, 'edit'])->whereNumber('id')->name('master-checksheet.edit');
        });
        Route::post('/', [MasterPmChecksheetController::class, 'store'])->name('master-checksheet.store');
        Route::middleware(HandleInertiaRequests::class)->group(function (): void {
            Route::get('/vue-candidate/create', [MasterPmChecksheetVueCandidateController::class, 'createCandidate'])
                ->name('master-checksheet.vue-candidate.create');
            Route::get('/vue-candidate/{id}/edit', [MasterPmChecksheetVueCandidateController::class, 'editCandidate'])
                ->whereNumber('id')
                ->name('master-checksheet.vue-candidate.edit');
        });
        Route::middleware(HandleInertiaRequests::class)
            ->post('/vue-candidate/store', [MasterPmChecksheetVueCandidateController::class, 'storeCandidate'])
            ->name('master-checksheet.vue-candidate.store');
        Route::middleware(HandleInertiaRequests::class)
            ->put('/vue-candidate/{id}/store', [MasterPmChecksheetVueCandidateController::class, 'updateCandidate'])
            ->name('master-checksheet.vue-candidate.update');
        Route::post('/vue-candidate/preview-schedule-dates', [MasterPmChecksheetVueCandidateController::class, 'previewCandidateScheduleDates'])
            ->name('master-checksheet.vue-candidate.preview-schedule-dates');
        Route::post('/vue-candidate/{id}/preview-schedule-update', [MasterPmChecksheetVueCandidateController::class, 'previewCandidateScheduleUpdate'])
            ->whereNumber('id')
            ->name('master-checksheet.vue-candidate.preview-schedule-update');
        Route::post('/vue-candidate/{id}/apply-schedule-update', [MasterPmChecksheetVueCandidateController::class, 'applyCandidateScheduleUpdate'])
            ->whereNumber('id')
            ->name('master-checksheet.vue-candidate.apply-schedule-update');
        // Master Action harus terdaftar sebelum route dinamis '/{id}' agar
        // '/actions' tidak pernah ditafsirkan sebagai checksheet id.
        // Halaman Master Action kini dirender Inertia/Vue; middleware hanya dipasang
        // pada GET index agar endpoint mutasi tetap memakai alur redirect/flash lama.
        Route::middleware(HandleInertiaRequests::class)
            ->get('/actions', [MasterPmActionController::class, 'index'])
            ->name('master-checksheet.actions.index');
        Route::post('/actions', [MasterPmActionController::class, 'store'])->name('master-checksheet.actions.store');
        Route::patch('/actions/{action}', [MasterPmActionController::class, 'update'])->name('master-checksheet.actions.update');
        Route::patch('/actions/{action}/aktifkan', [MasterPmActionController::class, 'activate'])->name('master-checksheet.actions.activate');
        Route::patch('/actions/{action}/nonaktifkan', [MasterPmActionController::class, 'deactivate'])->name('master-checksheet.actions.deactivate');
        Route::get('/action-presets', [PmActionPresetController::class, 'index'])->name('master-checksheet.action-presets.index');
        Route::post('/action-presets', [PmActionPresetController::class, 'store'])->name('master-checksheet.action-presets.store');
        Route::put('/action-presets/{preset}', [PmActionPresetController::class, 'update'])->name('master-checksheet.action-presets.update');
        Route::patch('/action-presets/{preset}/toggle', [PmActionPresetController::class, 'toggle'])->name('master-checksheet.action-presets.toggle');
        Route::post('/{id}/reconcile-schedule-dates', [MasterPmChecksheetController::class, 'reconcileScheduleDates'])->name('master-checksheet.reconcile-schedule-dates');
        // Slice 2: preview (tanpa tulis DB) dan apply (dengan transaksi + lock)
        // untuk update jadwal PM dari halaman edit wizard.
        Route::post('/{id}/preview-schedule-update', [MasterPmChecksheetController::class, 'previewScheduleUpdate'])->name('master-checksheet.preview-schedule-update');
        Route::post('/{id}/apply-schedule-update', [MasterPmChecksheetController::class, 'applyScheduleUpdate'])->name('master-checksheet.apply-schedule-update');
        Route::middleware(HandleInertiaRequests::class)->get('/{id}', [MasterPmChecksheetController::class, 'show'])->name('master-checksheet.show');
        Route::put('/{id}', [MasterPmChecksheetController::class, 'update'])->name('master-checksheet.update');
        Route::patch('/{id}/nonaktifkan', [MasterPmChecksheetController::class, 'deactivate'])->name('master-checksheet.deactivate');
        Route::patch('/{id}/aktifkan', [MasterPmChecksheetController::class, 'activate'])->name('master-checksheet.activate');
        Route::delete('/{id}', [MasterPmChecksheetController::class, 'destroy'])->name('master-checksheet.destroy');
    });
    Route::middleware(['prime.role:admin', HandleInertiaRequests::class])->prefix('/pm/review')->group(function (): void {
        Route::get('/', [PmReviewController::class, 'index'])->name('pm-review.index');
        Route::get('/{executionId}', [PmReviewController::class, 'show'])->name('pm-review.show');
        Route::get('/{executionId}/edit', [PmReviewController::class, 'edit'])->name('pm-review.edit');
        Route::put('/{executionId}', [PmReviewController::class, 'update'])->name('pm-review.update');
        Route::patch('/{executionId}/approve', [PmReviewController::class, 'approve'])->name('pm-review.approve');
        Route::delete('/{executionId}', [PmReviewController::class, 'destroy'])->name('pm-review.destroy');
    });

    Route::middleware('prime.role:admin')->prefix('/admin/notifications')->group(function (): void {
        Route::get('/', [AdminNotificationController::class, 'index'])->name('admin-notifications.index');
        Route::post('/read-all', [AdminNotificationController::class, 'markAllAsRead'])->name('admin-notifications.read-all');
        Route::post('/{notificationId}/read', [AdminNotificationController::class, 'markAsRead'])->name('admin-notifications.read');
        Route::get('/{notificationId}/go', [AdminNotificationController::class, 'go'])->name('admin-notifications.go');
    });

    Route::middleware('prime.role:admin')->prefix('/report')->group(function (): void {
        Route::get('/pm', [ReportPmController::class, 'index'])->name('report-pm.index');
        Route::post('/pm/export/pdf', [ReportPmController::class, 'exportPdf'])->name('report-pm.export-pdf');
        Route::post('/pm/export/excel', [ReportPmController::class, 'exportExcel'])->name('report-pm.export-excel');
        Route::get('/exports/{reportExport}/download', [ReportPmController::class, 'download'])->name('report-exports.download');
        Route::get('/breakdown', [ReportBreakdownController::class, 'index'])->name('report-breakdown.index');
        Route::post('/breakdown/export/pdf', [ReportBreakdownController::class, 'exportPdf'])->name('report-breakdown.export-pdf');
        Route::post('/breakdown/export/excel', [ReportBreakdownController::class, 'exportExcel'])->name('report-breakdown.export-excel');
        Route::get('/breakdown/exports/{reportExport}/download', [ReportBreakdownController::class, 'download'])->name('report-breakdown.download');
    });

    Route::middleware(['prime.role:admin', 'can:manage_ai'])->prefix('/settings/ai/providers')->group(function (): void {
        Route::get('/', [AiProviderConfigurationController::class, 'index'])->name('settings-ai-providers.index');
        Route::post('/', [AiProviderConfigurationController::class, 'store'])->name('settings-ai-providers.store');
        Route::post('/models', [AiProviderConfigurationController::class, 'discoverModels'])->name('settings-ai-providers.models');
        Route::post('/{configuration}/revisions', [AiProviderConfigurationController::class, 'revise'])->name('settings-ai-providers.revise');
        Route::post('/{configuration}/revisions/{revision}/test', [AiProviderConfigurationController::class, 'test'])->name('settings-ai-providers.test');
        Route::post('/{configuration}/revisions/{revision}/activate', [AiProviderConfigurationController::class, 'activate'])->name('settings-ai-providers.activate');
        Route::post('/{configuration}/restore', [AiProviderConfigurationController::class, 'restore'])->name('settings-ai-providers.restore');
        Route::delete('/{configuration}', [AiProviderConfigurationController::class, 'destroy'])->name('settings-ai-providers.destroy');
    });
    Route::middleware(['prime.role:admin', 'can:manage_ai'])->prefix('/settings/ai/managers')->group(function (): void {
        Route::get('/', fn () => redirect()->route('settings-users.index'))->name('settings-ai-managers.index');
        Route::post('/', [AiManagerController::class, 'grant'])->name('settings-ai-managers.grant');
        Route::delete('/{userId}', [AiManagerController::class, 'revoke'])->name('settings-ai-managers.revoke');
    });
    Route::middleware(['prime.role:admin', 'can:manage_ai'])->prefix('/settings/ai/knowledge-documents')->group(function (): void {
        Route::get('/', [KnowledgeDocumentController::class, 'index'])->name('knowledge-documents.index');
        Route::get('/status', [KnowledgeDocumentController::class, 'status'])->name('knowledge-documents.status');
        Route::post('/', [KnowledgeDocumentController::class, 'store'])->name('knowledge-documents.store');
        Route::post('/{knowledgeDocument}/publish', [KnowledgeDocumentController::class, 'publish'])->name('knowledge-documents.publish');
        Route::post('/{knowledgeDocument}/retry', [KnowledgeDocumentController::class, 'retry'])->name('knowledge-documents.retry');
    });
    Route::middleware(EnsureActiveAdmin::class)->prefix('/assistant')->group(function (): void {
        Route::get('/', [AssistantConversationController::class, 'index'])->name('assistant.index');
        Route::post('/conversations', [AssistantConversationController::class, 'store'])->name('assistant.store');
        Route::get('/conversations/{conversationId}', [AssistantConversationController::class, 'show'])->name('assistant.show');
        Route::post('/conversations/{conversationId}/messages', [AssistantConversationController::class, 'appendMessage'])->name('assistant.messages.store');
        Route::delete('/conversations/{conversationId}', [AssistantConversationController::class, 'destroy'])->name('assistant.conversations.destroy');
    });
    // Bukti terisolasi SPA-03: baca-saja, tanpa data domain, ditutup di luar lokal/QA.
    Route::middleware([EnsureActiveAdmin::class, HandleInertiaRequests::class])->group(function (): void {
        Route::get('/internal/spa-proof', SpaProofController::class)
            ->name('internal.spa-proof');
    });
    // Rute kandidat Dashboard Vue dipertahankan sementara sebagai permukaan
    // pembanding pada fase verifikasi cutover /dashboard; presentasinya sudah
    // identik dengan produksi karena memakai controller yang sama.
    Route::middleware([HandleInertiaRequests::class, 'prime.role:admin,guest'])->group(function (): void {
        Route::get('/internal/dashboard-vue', DashboardVueCandidateController::class)
            ->name('internal.dashboard-vue');
    });
    Route::middleware('prime.role:admin')->prefix('/settings/users')->group(function (): void {
        // Halaman daftar user dirender Inertia; mutation lain mempertahankan
        // kontrak native/JSON existing sehingga dialog frontend tetap aman.
        Route::get('/', [UserSettingController::class, 'index'])
            ->middleware(HandleInertiaRequests::class)
            ->name('settings-users.index');
        Route::post('/', [UserSettingController::class, 'store'])->name('settings-users.store');
        Route::put('/{userId}', [UserSettingController::class, 'update'])->name('settings-users.update');
        Route::patch('/{userId}/reset-password', [UserSettingController::class, 'resetPassword'])->name('settings-users.reset-password');
        Route::patch('/{userId}/nonaktifkan', [UserSettingController::class, 'deactivate'])->name('settings-users.deactivate');
        Route::patch('/{userId}/aktifkan', [UserSettingController::class, 'activate'])->name('settings-users.activate');
        Route::delete('/{userId}', [UserSettingController::class, 'destroy'])->name('settings-users.destroy');
    });

    Route::middleware(['prime.role:admin', HandleInertiaRequests::class])->prefix('/settings/activity-logs')->group(function (): void {
        Route::get('/', [ActivityLogController::class, 'index'])->name('settings-activity-logs.index');
    });

    // Detail JSON berada di luar `prime.role:admin` (middleware tersebut
    // selalu redirect HTML) agar pemanggil fetch menerima 403/404 generik
    // tanpa data; otorisasi Admin ditegakkan controller dengan audit
    // access_denied yang sama. Tetap di dalam grup `prime.auth` existing.
    Route::get('/settings/activity-logs/{activityLog}', [ActivityLogController::class, 'show'])
        ->name('settings-activity-logs.show')
        ->whereNumber('activityLog');

    Route::middleware('prime.role:admin,operator')->group(function (): void {
        Route::get('/calendar', [CalendarController::class, 'index'])->name('calendar.index');
        Route::get('/calendar/events', [CalendarController::class, 'events'])->name('calendar.events');
    });
});
