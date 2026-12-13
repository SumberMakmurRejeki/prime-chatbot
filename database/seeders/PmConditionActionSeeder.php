<?php

namespace Database\Seeders;

use App\Models\PmAction;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Data awal opsional untuk dua Condition contoh (OK dan NG).
 *
 * Seeder hanya menambah baris yang belum ada, tanpa semantic global, tanpa
 * mengubah, menimpa, menghapus, atau mengaktifkan kembali Action existing.
 */
class PmConditionActionSeeder extends Seeder
{
    /** @var array<int, string> */
    private const SAMPLE_LABELS = ['OK', 'NG'];

    public function run(): void
    {
        DB::transaction(function (): void {
            $existingLabels = PmAction::query()
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('action_label')
                ->map(fn (string $label): string => mb_strtoupper(Str::squish($label), 'UTF-8'))
                ->all();

            foreach (self::SAMPLE_LABELS as $label) {
                if (in_array($label, $existingLabels, true)) {
                    continue;
                }

                PmAction::query()->create([
                    'action_label' => $label,
                    'category' => PmAction::CATEGORY_CONDITION,
                    'semantic_code' => null,
                    'is_active' => true,
                ]);
                $existingLabels[] = $label;
            }
        }, attempts: 3);
    }
}
