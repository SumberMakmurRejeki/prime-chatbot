<?php

namespace App\Services\Master;

use App\Models\PmAction;
use App\Models\PmActionPreset;
use App\Models\PmChecksheetStandard;
use App\Services\Auth\ActivityLogService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PmActionService
{
    public function __construct(
        protected ActivityLogService $activityLog,
    ) {}

    /**
     * Satu normalisasi dipakai request, wizard inline-add, dan backfill supaya
     * perbedaan case/spasi tidak dapat membuat label Master Action ganda.
     */
    public function normalizeLabel(string $input): string
    {
        return mb_strtoupper(Str::squish($input), 'UTF-8');
    }

    /**
     * Identitas label dibandingkan tanpa mengubah teks legacy yang disimpan.
     *
     * @param  array<int, string>  $labels
     */
    public function hasUniqueLabelIdentities(array $labels): bool
    {
        $seen = [];

        foreach ($labels as $label) {
            if (! is_string($label)) {
                return false;
            }

            $identity = $this->normalizeLabel($label);
            if ($identity === '' || isset($seen[$identity])) {
                return false;
            }

            $seen[$identity] = true;
        }

        return true;
    }

    /**
     * Satu-satunya resolusi pilihan multiple terhadap snapshot beku untuk Executor
     * dan Review; Master Action aktif tidak boleh ikut menentukan kebenaran koreksi.
     *
     * Identitas kosong/ambigu/asing tidak boleh ditebak; hasil selalu diurutkan
     * berdasarkan posisi snapshot, bukan urutan kiriman Admin.
     *
     * @param  array<int, string>  $frozenLabels
     * @return array<int, array{selected_label_snapshot: string, selected_label_identity_hash: string, option_position_snapshot: int}>
     *
     * @throws ValidationException
     */
    public function resolveFrozenChoices(array $frozenLabels, mixed $submitted, string $field): array
    {
        if (! is_array($submitted) || $submitted === []) {
            throw ValidationException::withMessages([$field => 'Action multiple memerlukan array pilihan tidak kosong.']);
        }

        $frozen = [];
        foreach ($frozenLabels as $index => $label) {
            $identity = $this->normalizeLabel((string) $label);
            if (isset($frozen[$identity])) {
                $frozen[$identity] = null;
            } elseif (! array_key_exists($identity, $frozen)) {
                $frozen[$identity] = [
                    'selected_label_snapshot' => (string) $label,
                    'selected_label_identity_hash' => hash('sha256', $identity),
                    'option_position_snapshot' => $index + 1,
                ];
            }
        }

        $selected = [];
        $seen = [];
        foreach ($submitted as $label) {
            if (! is_string($label) || $label === '') {
                throw ValidationException::withMessages([$field => 'Pilihan Action multiple tidak valid.']);
            }
            $identity = $this->normalizeLabel($label);
            if (array_key_exists($identity, $seen) || ! isset($frozen[$identity])) {
                throw ValidationException::withMessages([$field => 'Pilihan Action multiple tidak unik atau tidak ada dalam snapshot.']);
            }
            $seen[$identity] = true;
            $selected[] = $frozen[$identity];
        }
        usort($selected, static fn (array $left, array $right): int => $left['option_position_snapshot'] <=> $right['option_position_snapshot']);

        return $selected;
    }

    /**
     * Action baru selalu memperoleh semantic global NULL; penilaian Condition
     * ditentukan kontekstual pada pivot Preset oleh Admin.
     */
    public function create(Request $request, string $label): PmAction
    {
        $canonical = $this->validatedLabel($label);
        $category = $request->input('category');
        if (! in_array($category, [PmAction::CATEGORY_CONDITION, PmAction::CATEGORY_MAINTENANCE], true)) {
            throw ValidationException::withMessages(['category' => 'Kategori Action wajib dipilih sebagai Condition atau Maintenance.']);
        }

        if ($request->input('semantic_code') !== null) {
            throw ValidationException::withMessages(['semantic_code' => 'Action baru tidak boleh memiliki semantic_code global.']);
        }

        return DB::transaction(function () use ($request, $canonical, $category): PmAction {
            try {
                $action = PmAction::query()->create([
                    'action_label' => $canonical,
                    'category' => $category,
                    'semantic_code' => null,
                    'is_active' => true,
                ]);
            } catch (QueryException $exception) {
                if ($this->isLabelUniqueViolation($exception)) {
                    throw ValidationException::withMessages(['action_label' => 'Master Action dengan label tersebut sudah tersedia.']);
                }
                throw $exception;
            }

            $this->activityLog->log(
                request: $request,
                moduleName: 'master_action',
                action: 'create',
                description: sprintf('Create Master Action %s', $action->action_label),
                tableName: 'pm_actions',
                recordId: $action->id,
                newValues: $this->auditValues($action),
            );

            return $action;
        }, attempts: 3);
    }

    /**
     * Memperbarui label dan kategori tanpa mengubah semantic global historis.
     * Relasi Preset dan Standard tetap utuh ketika Legacy diklasifikasikan.
     *
     * @throws ValidationException
     */
    public function update(Request $request, PmAction $action, string $label): PmAction
    {
        if ($request->input('semantic_code') !== null) {
            throw ValidationException::withMessages(['semantic_code' => 'Semantic global tidak dapat diubah melalui update Action.']);
        }

        $canonical = $this->validatedLabel($label);

        return DB::transaction(function () use ($request, $action, $canonical): PmAction {
            // Kunci Action terlebih dahulu; pemeriksaan membership tidak boleh
            // mengambil lock Standard yang berlawanan dengan alur Checksheet.
            $locked = PmAction::query()->whereKey($action->id)->lockForUpdate()->firstOrFail();
            $category = (string) $request->input('category', $locked->category);
            $this->validateClassification($locked, $category);

            $categoryChanged = $category !== (string) $locked->category;
            if ($categoryChanged) {
                // Pivot Preset dan Standard menyimpan kategori/posisi; perubahan
                // kategori akan membuat relasi lama tidak konsisten.
                if ($locked->presets()->lockForUpdate()->exists()) {
                    throw ValidationException::withMessages(['category' => 'Action yang sudah dipakai Preset tidak dapat diubah kategorinya.']);
                }
                if ($locked->category !== PmAction::CATEGORY_LEGACY && $locked->standards()->exists()) {
                    throw ValidationException::withMessages(['category' => 'Action yang sudah dipakai Standard tidak dapat diubah kategorinya.']);
                }
                // Klasifikasi Legacy diizinkan, tetapi penilaian contextual yang
                // tersimpan tetap harus sesuai kategori baru.
                if ($locked->category === PmAction::CATEGORY_LEGACY) {
                    $this->assertStandardMembershipAcceptsCategory($locked, $category);
                }
            }
            if ($category === PmAction::CATEGORY_MAINTENANCE && $locked->semantic_code !== null) {
                throw ValidationException::withMessages(['category' => 'Action dengan semantic global historis tidak dapat menjadi Maintenance.']);
            }
            if ($canonical === $locked->action_label && ! $categoryChanged) {
                return $locked;
            }

            $oldValues = $this->auditValues($locked);
            try {
                $locked->forceFill(['action_label' => $canonical, 'category' => $category])->save();
            } catch (QueryException $exception) {
                if ($this->isLabelUniqueViolation($exception)) {
                    throw ValidationException::withMessages(['action_label' => 'Master Action dengan label tersebut sudah tersedia.']);
                }
                throw $exception;
            }

            $this->activityLog->log(
                request: $request,
                moduleName: 'master_action',
                action: 'update',
                description: sprintf('Update Master Action %s', $locked->action_label),
                tableName: 'pm_actions',
                recordId: $locked->id,
                oldValues: $oldValues,
                newValues: $this->auditValues($locked),
            );

            return $locked;
        }, attempts: 3);
    }

    /** Memastikan kategori target sah dan Legacy tidak dipulihkan. */
    private function validateClassification(PmAction $action, string $category): void
    {
        if (! in_array($category, [PmAction::CATEGORY_LEGACY, PmAction::CATEGORY_CONDITION, PmAction::CATEGORY_MAINTENANCE], true)) {
            throw ValidationException::withMessages(['category' => 'Kategori Action tidak valid.']);
        }

        if ($category === PmAction::CATEGORY_LEGACY && $action->category !== PmAction::CATEGORY_LEGACY) {
            throw ValidationException::withMessages(['category' => 'Action yang sudah diklasifikasikan tidak dapat dikembalikan ke Legacy.']);
        }

        if ($category !== PmAction::CATEGORY_LEGACY && $action->category === PmAction::CATEGORY_LEGACY && ! $action->is_active) {
            throw ValidationException::withMessages(['category' => 'Action Legacy nonaktif tidak dapat diklasifikasikan.']);
        }
    }

    /**
     * Memastikan klasifikasi Action Legacy tidak mengubah makna membership
     * pada Standard contextual aktif yang sudah tersimpan.
     */
    private function assertStandardMembershipAcceptsCategory(PmAction $action, string $category): void
    {
        $memberships = DB::table('pm_checksheet_standard_actions as membership')
            ->join('pm_checksheet_standards as standard', 'standard.id', '=', 'membership.pm_checksheet_standard_id')
            ->where('membership.pm_action_id', $action->id)
            ->where('standard.selection_mode', 'contextual')
            ->where('standard.is_active', true)
            ->get(['membership.semantic_code']);

        foreach ($memberships as $membership) {
            $valid = $category === PmAction::CATEGORY_CONDITION
                ? in_array($membership->semantic_code, PmAction::CONDITION_CODES, true)
                : $membership->semantic_code === null;

            if (! $valid) {
                throw ValidationException::withMessages([
                    'category' => 'Kategori Action tidak sesuai dengan membership Standard contextual yang masih aktif.',
                ]);
            }
        }
    }

    public function activate(Request $request, PmAction $action): PmAction
    {
        return $this->transition($request, $action, true);
    }

    public function deactivate(Request $request, PmAction $action): PmAction
    {
        return DB::transaction(function () use ($request, $action): PmAction {
            $standardIds = PmChecksheetStandard::query()
                ->where('input_type', 'action')
                ->whereHas('actions', fn (Builder $query) => $query->whereKey($action->id))
                ->where('is_active', true)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id');
            $locked = PmAction::query()->whereKey($action->id)->lockForUpdate()->firstOrFail();
            $activePreset = PmActionPreset::query()
                ->join('pm_action_preset_actions', 'pm_action_preset_actions.pm_action_preset_id', '=', 'pm_action_presets.id')
                ->where('pm_action_preset_actions.pm_action_id', $locked->id)
                ->where('pm_action_presets.is_active', true)
                ->orderBy('pm_action_presets.id')
                ->lockForUpdate()
                ->first(['pm_action_presets.id', 'pm_action_presets.preset_name']);
            if ($activePreset) {
                throw ValidationException::withMessages([
                    'action' => sprintf('Master Action masih digunakan oleh Preset aktif "%s".', $activePreset->preset_name),
                ]);
            }

            foreach ($standardIds as $standardId) {
                $standard = PmChecksheetStandard::query()->whereKey($standardId)->first(['selection_mode']);
                $remainingMembers = DB::table('pm_checksheet_standard_actions as pcsa')
                    ->join('pm_actions as pa', 'pa.id', '=', 'pcsa.pm_action_id')
                    ->where('pcsa.pm_checksheet_standard_id', $standardId)
                    ->where('pa.id', '!=', $locked->id)
                    ->where('pa.is_active', true)
                    ->get(['pa.category', 'pcsa.semantic_code']);

                if ($standard?->selection_mode !== 'contextual') {
                    if ($remainingMembers->isEmpty()) {
                        throw ValidationException::withMessages([
                            'action' => 'Master Action tidak dapat dinonaktifkan karena menjadi opsi aktif terakhir pada standard action.',
                        ]);
                    }

                    continue;
                }

                // Contextual membership tidak boleh kosong walaupun seluruh sisa
                // anggota termasuk Maintenance.
                if ($remainingMembers->isEmpty()) {
                    throw ValidationException::withMessages([
                        'action' => 'Master Action tidak dapat dinonaktifkan karena menjadi anggota aktif terakhir pada standard action.',
                    ]);
                }

                $hasConditionMembership = DB::table('pm_checksheet_standard_actions as pcsa')
                    ->join('pm_actions as pa', 'pa.id', '=', 'pcsa.pm_action_id')
                    ->where('pcsa.pm_checksheet_standard_id', $standardId)
                    ->where('pa.category', PmAction::CATEGORY_CONDITION)
                    ->exists();
                $remainingConditionCodes = $remainingMembers
                    ->where('category', PmAction::CATEGORY_CONDITION)
                    ->pluck('semantic_code')
                    ->all();
                // Keberadaan kelompok Condition mengikuti seluruh pivot tersimpan,
                // sedangkan kelengkapannya dihitung hanya dari anggota aktif tersisa.
                if ($hasConditionMembership
                    && (! in_array('ok', $remainingConditionCodes, true) || ! in_array('ng', $remainingConditionCodes, true))
                ) {
                    throw ValidationException::withMessages([
                        'action' => 'Master Action tidak dapat dinonaktifkan karena akan menghilangkan penilaian OK atau NG pada standard Condition.',
                    ]);
                }
            }

            $oldValues = $this->auditValues($locked);
            $locked->forceFill(['is_active' => false])->save();
            $this->logTransition($request, 'deactivate', $locked, $oldValues);

            return $locked;
        }, attempts: 3);
    }

    /** @return Builder<PmAction> */
    public function query(string $search = ''): Builder
    {
        return PmAction::query()
            ->when($search !== '', fn (Builder $query) => $query->where('action_label', 'like', "%{$search}%"))
            ->orderBy('action_label');
    }

    protected function transition(Request $request, PmAction $action, bool $isActive): PmAction
    {
        return DB::transaction(function () use ($request, $action, $isActive): PmAction {
            $locked = PmAction::query()->whereKey($action->id)->lockForUpdate()->firstOrFail();
            $oldValues = $this->auditValues($locked);
            $locked->forceFill(['is_active' => $isActive])->save();
            $this->logTransition($request, $isActive ? 'activate' : 'deactivate', $locked, $oldValues);

            return $locked;
        }, attempts: 3);
    }

    protected function validatedLabel(string $label): string
    {
        $canonical = $this->normalizeLabel($label);
        if ($canonical === '') {
            throw ValidationException::withMessages(['action_label' => 'Label Master Action wajib diisi.']);
        }
        if (mb_strlen($canonical, 'UTF-8') > 50) {
            throw ValidationException::withMessages(['action_label' => 'Label Master Action maksimal 50 karakter.']);
        }

        return $canonical;
    }

    /** @return array{action_label:string,is_active:bool,category:string,semantic_code:?string} */
    protected function auditValues(PmAction $action): array
    {
        return [
            'action_label' => (string) $action->action_label,
            'is_active' => (bool) $action->is_active,
            'category' => (string) $action->category,
            'semantic_code' => $action->semantic_code,
        ];
    }

    protected function logTransition(Request $request, string $event, PmAction $action, array $oldValues): void
    {
        $this->activityLog->log(
            request: $request,
            moduleName: 'master_action',
            action: $event,
            description: sprintf('%s Master Action %s', ucfirst($event), $action->action_label),
            tableName: 'pm_actions',
            recordId: $action->id,
            oldValues: $oldValues,
            newValues: $this->auditValues($action),
        );
    }

    protected function isLabelUniqueViolation(QueryException $exception): bool
    {
        $evidence = strtolower(implode(' ', array_map(static fn ($value): string => (string) $value, [
            $exception->getMessage(),
            $exception->getPrevious()?->getMessage(),
            ...($exception->errorInfo ?? []),
        ])));

        // Hanya terjemahkan konflik unik label; error lain (misal nilai terlalu
        // panjang) harus tetap naik apa adanya agar tidak menyesatkan admin.
        $isDuplicate = str_contains($evidence, 'duplicate')
            || str_contains($evidence, 'unique constraint')
            || str_contains($evidence, '23000')
            || (int) ($exception->errorInfo[1] ?? 0) === 1062;

        return $isDuplicate
            && (str_contains($evidence, 'pm_actions_label_unique') || str_contains($evidence, 'pm_actions.action_label'));
    }
}
