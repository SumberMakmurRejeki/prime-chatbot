<?php

namespace Tests\Feature;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ContextualConditionMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_pivot_semantics_are_backfilled_only_from_valid_condition_actions_and_constraints_are_preserved(): void
    {
        $presetMigration = require database_path('migrations/2026_11_27_092514_add_semantic_code_to_pm_action_preset_actions_table.php');
        $standardMigration = require database_path('migrations/2026_11_27_092515_add_semantic_code_to_pm_checksheet_standard_actions_table.php');
        $standardMigration->down();
        $presetMigration->down();

        $timestamp = '2026-11-27 12:00:00';
        $conditionOkId = $this->createAction('OK', 'condition', 'ok', $timestamp);
        $conditionNgId = $this->createAction('NG', 'condition', 'ng', $timestamp);
        $conditionAmbiguousId = $this->createAction('AMBIGU', 'condition', 'unknown', $timestamp);
        $maintenanceId = $this->createAction('LUBRIKASI', 'maintenance', null, $timestamp);
        $legacyId = $this->createAction('LEGACY', 'legacy_unclassified', null, $timestamp);
        $presetId = DB::table('pm_action_presets')->insertGetId([
            'preset_name' => 'Preset migration',
            'is_active' => true,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
        $standardId = $this->createStandard($timestamp);

        $presetMembers = [
            [$conditionOkId, 'condition', 1],
            [$conditionNgId, 'condition', 2],
            [$conditionAmbiguousId, 'condition', 3],
            [$maintenanceId, 'maintenance', 4],
            [$legacyId, 'legacy_unclassified', 5],
        ];
        $mismatchedPresetId = DB::table('pm_action_presets')->insertGetId([
            'preset_name' => 'Preset kategori berbeda',
            'is_active' => true,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
        $standardMembers = [
            [$conditionOkId, 1],
            [$conditionNgId, 2],
            [$conditionAmbiguousId, 3],
            [$maintenanceId, 4],
            [$legacyId, 5],
        ];

        foreach ($presetMembers as [$actionId, $category, $position]) {
            DB::table('pm_action_preset_actions')->insert([
                'pm_action_preset_id' => $presetId,
                'pm_action_id' => $actionId,
                'category' => $category,
                'position' => $position,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
        }

        DB::table('pm_action_preset_actions')->insert([
            'pm_action_preset_id' => $mismatchedPresetId,
            'pm_action_id' => $conditionOkId,
            'category' => 'maintenance',
            'position' => 1,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);

        foreach ($standardMembers as [$actionId, $position]) {
            DB::table('pm_checksheet_standard_actions')->insert([
                'pm_checksheet_standard_id' => $standardId,
                'pm_action_id' => $actionId,
                'position' => $position,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
        }

        $extraMaintenanceId = $this->createAction('TAMBAH OLI', 'maintenance', null, $timestamp);
        $presetBefore = $this->rows('pm_action_preset_actions');
        $standardBefore = $this->rows('pm_checksheet_standard_actions');
        $actionsBefore = $this->rows('pm_actions');
        $presetIndexesBefore = $this->uniqueIndexSnapshot('pm_action_preset_actions');
        $standardIndexesBefore = $this->uniqueIndexSnapshot('pm_checksheet_standard_actions');
        $presetForeignKeysBefore = $this->foreignKeySnapshot('pm_action_preset_actions');
        $standardForeignKeysBefore = $this->foreignKeySnapshot('pm_checksheet_standard_actions');
        $actionIndexesBefore = $this->uniqueIndexSnapshot('pm_actions');

        // Foreign key SQLite hanya menegakkan constraint ketika PRAGMA ini aktif.
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
        }

        $presetMigration->up();
        $standardMigration->up();

        $this->assertSame(
            ['ok', 'ng', null, null, null],
            DB::table('pm_action_preset_actions')->where('pm_action_preset_id', $presetId)->orderBy('position')->pluck('semantic_code')->all()
        );
        $this->assertNull(DB::table('pm_action_preset_actions')->where('pm_action_preset_id', $mismatchedPresetId)->value('semantic_code'));
        $this->assertSame(
            ['ok', 'ng', null, null, null],
            DB::table('pm_checksheet_standard_actions')->where('pm_checksheet_standard_id', $standardId)->orderBy('position')->pluck('semantic_code')->all()
        );

        // Bandingkan seluruh row existing tanpa kolom baru agar preservasi terbukti utuh.
        $this->assertSame($presetBefore, $this->rows('pm_action_preset_actions', ['semantic_code']));
        $this->assertSame($standardBefore, $this->rows('pm_checksheet_standard_actions', ['semantic_code']));
        $this->assertSame($actionsBefore, $this->rows('pm_actions'));

        $this->assertSame($presetIndexesBefore, $this->uniqueIndexSnapshot('pm_action_preset_actions'));
        $this->assertSame($standardIndexesBefore, $this->uniqueIndexSnapshot('pm_checksheet_standard_actions'));
        $this->assertSame($actionIndexesBefore, $this->uniqueIndexSnapshot('pm_actions'));
        $this->assertSame($presetForeignKeysBefore, $this->foreignKeySnapshot('pm_action_preset_actions'));
        $this->assertSame($standardForeignKeysBefore, $this->foreignKeySnapshot('pm_checksheet_standard_actions'));
        $this->assertSame($this->expectedForeignKeys('pm_action_preset_actions'), $presetForeignKeysBefore);
        $this->assertSame($this->expectedForeignKeys('pm_checksheet_standard_actions'), $standardForeignKeysBefore);
        $liveIndexes = [...$presetIndexesBefore, ...$standardIndexesBefore, ...$actionIndexesBefore];
        foreach ($this->expectedUniqueIndexes() as $expectedIndex) {
            $this->assertContains($expectedIndex, $liveIndexes);
        }

        // SQLite tidak menyimpan panjang varchar; panjang 10 adalah acceptance MySQL.
        foreach (['pm_action_preset_actions', 'pm_checksheet_standard_actions'] as $table) {
            $column = collect(Schema::getColumns($table))->firstWhere('name', 'semantic_code');
            $this->assertNotNull($column);
            $this->assertSame('varchar', $column['type_name']);
            $this->assertTrue($column['nullable']);
        }

        $presetRowsBeforeConstraintChecks = $this->rows('pm_action_preset_actions');
        try {
            DB::table('pm_action_preset_actions')->insert([
                'pm_action_preset_id' => $presetId,
                'pm_action_id' => $conditionOkId,
                'category' => 'condition',
                'position' => 7,
                'semantic_code' => 'ok',
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
            $this->fail('Unique membership seharusnya menolak anggota Preset duplikat.');
        } catch (UniqueConstraintViolationException) {
            $this->assertSame($presetRowsBeforeConstraintChecks, $this->rows('pm_action_preset_actions'));
        }

        try {
            DB::table('pm_action_preset_actions')->insert([
                'pm_action_preset_id' => $presetId,
                'pm_action_id' => $extraMaintenanceId,
                'category' => 'maintenance',
                'position' => 1,
                'semantic_code' => null,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
            $this->fail('Unique position seharusnya menolak posisi Preset duplikat.');
        } catch (UniqueConstraintViolationException) {
            $this->assertSame($presetRowsBeforeConstraintChecks, $this->rows('pm_action_preset_actions'));
        }

        $standardRowsBeforeConstraintChecks = $this->rows('pm_checksheet_standard_actions');
        try {
            DB::table('pm_checksheet_standard_actions')->insert([
                'pm_checksheet_standard_id' => $standardId,
                'pm_action_id' => $conditionOkId,
                'position' => 6,
                'semantic_code' => 'ok',
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
            $this->fail('Unique membership seharusnya menolak anggota Standard duplikat.');
        } catch (UniqueConstraintViolationException) {
            $this->assertSame($standardRowsBeforeConstraintChecks, $this->rows('pm_checksheet_standard_actions'));
        }

        try {
            DB::table('pm_checksheet_standard_actions')->insert([
                'pm_checksheet_standard_id' => $standardId,
                'pm_action_id' => $extraMaintenanceId,
                'position' => 1,
                'semantic_code' => null,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
            $this->fail('Unique position seharusnya menolak posisi Standard duplikat.');
        } catch (UniqueConstraintViolationException) {
            $this->assertSame($standardRowsBeforeConstraintChecks, $this->rows('pm_checksheet_standard_actions'));
        }

        $standardMigration->down();
        $presetMigration->down();
        $this->assertFalse(Schema::hasColumn('pm_checksheet_standard_actions', 'semantic_code'));
        $this->assertFalse(Schema::hasColumn('pm_action_preset_actions', 'semantic_code'));
        $this->assertSame($presetBefore, $this->rows('pm_action_preset_actions'));
        $this->assertSame($standardBefore, $this->rows('pm_checksheet_standard_actions'));
        $this->assertSame($actionsBefore, $this->rows('pm_actions'));
        $this->assertSame($presetIndexesBefore, $this->uniqueIndexSnapshot('pm_action_preset_actions'));
        $this->assertSame($standardIndexesBefore, $this->uniqueIndexSnapshot('pm_checksheet_standard_actions'));
        $this->assertSame($presetForeignKeysBefore, $this->foreignKeySnapshot('pm_action_preset_actions'));
        $this->assertSame($standardForeignKeysBefore, $this->foreignKeySnapshot('pm_checksheet_standard_actions'));
        $this->assertSame($actionIndexesBefore, $this->uniqueIndexSnapshot('pm_actions'));

        $presetMigration->up();
        $standardMigration->up();
        $this->assertSame($presetBefore, $this->rows('pm_action_preset_actions', ['semantic_code']));
        $this->assertSame($standardBefore, $this->rows('pm_checksheet_standard_actions', ['semantic_code']));
        $this->assertSame($actionsBefore, $this->rows('pm_actions'));
        $this->assertSame($presetIndexesBefore, $this->uniqueIndexSnapshot('pm_action_preset_actions'));
        $this->assertSame($standardIndexesBefore, $this->uniqueIndexSnapshot('pm_checksheet_standard_actions'));
        $this->assertSame($presetForeignKeysBefore, $this->foreignKeySnapshot('pm_action_preset_actions'));
        $this->assertSame($standardForeignKeysBefore, $this->foreignKeySnapshot('pm_checksheet_standard_actions'));
        $this->assertSame($actionIndexesBefore, $this->uniqueIndexSnapshot('pm_actions'));

        $this->assertSame(
            ['ok', 'ng', null, null, null],
            DB::table('pm_action_preset_actions')->where('pm_action_preset_id', $presetId)->orderBy('position')->pluck('semantic_code')->all()
        );
        $this->assertNull(DB::table('pm_action_preset_actions')->where('pm_action_preset_id', $mismatchedPresetId)->value('semantic_code'));
        $this->assertSame(
            ['ok', 'ng', null, null, null],
            DB::table('pm_checksheet_standard_actions')->where('pm_checksheet_standard_id', $standardId)->orderBy('position')->pluck('semantic_code')->all()
        );
        $this->assertSame($actionIndexesBefore, $this->uniqueIndexSnapshot('pm_actions'));
    }

    /**
     * Mengambil seluruh isi tabel secara stabil dan mengabaikan hanya kolom tambahan.
     *
     * @param  list<string>  $ignoredColumns
     * @return list<array<string, mixed>>
     */
    private function rows(string $table, array $ignoredColumns = []): array
    {
        return DB::table($table)->orderBy('id')->get()
            ->map(function ($row) use ($ignoredColumns): array {
                $values = (array) $row;

                foreach ($ignoredColumns as $column) {
                    unset($values[$column]);
                }

                return $values;
            })
            ->all();
    }

    /**
     * @return list<array{name: string, columns: list<string>, unique: bool}>
     */
    private function uniqueIndexSnapshot(string $table): array
    {
        return collect(Schema::getIndexes($table))
            ->filter(fn (array $index): bool => $index['unique'])
            ->map(fn (array $index): array => ['name' => $index['name'], 'columns' => $index['columns'], 'unique' => $index['unique']])
            ->sortBy('name')
            ->values()
            ->all();
    }

    /**
     * @return list<array{columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_delete: string, on_update: string}>
     */
    private function foreignKeySnapshot(string $table): array
    {
        return collect(Schema::getForeignKeys($table))
            ->map(fn (array $foreignKey): array => [
                'columns' => $foreignKey['columns'],
                'foreign_table' => $foreignKey['foreign_table'],
                'foreign_columns' => $foreignKey['foreign_columns'],
                'on_delete' => $foreignKey['on_delete'],
                'on_update' => $foreignKey['on_update'],
            ])
            ->sortBy(fn (array $foreignKey): string => implode(',', $foreignKey['columns']))
            ->values()
            ->all();
    }

    /**
     * @return list<array{name: string, columns: list<string>, unique: bool}>
     */
    private function expectedUniqueIndexes(): array
    {
        return [
            ['name' => 'pcsa_standard_action_unique', 'columns' => ['pm_checksheet_standard_id', 'pm_action_id'], 'unique' => true],
            ['name' => 'pcsa_standard_position_unique', 'columns' => ['pm_checksheet_standard_id', 'position'], 'unique' => true],
            ['name' => 'pm_actions_category_code_unique', 'columns' => ['category', 'semantic_code'], 'unique' => true],
            ['name' => 'pm_preset_action_unique', 'columns' => ['pm_action_preset_id', 'pm_action_id'], 'unique' => true],
            ['name' => 'pm_preset_position_unique', 'columns' => ['pm_action_preset_id', 'position'], 'unique' => true],
        ];
    }

    /**
     * @return list<array{columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_delete: string, on_update: string}>
     */
    private function expectedForeignKeys(string $table): array
    {
        $parentKey = [
            'columns' => [$table === 'pm_action_preset_actions' ? 'pm_action_preset_id' : 'pm_checksheet_standard_id'],
            'foreign_table' => $table === 'pm_action_preset_actions' ? 'pm_action_presets' : 'pm_checksheet_standards',
            'foreign_columns' => ['id'],
            'on_delete' => 'cascade',
            'on_update' => 'no action',
        ];
        $actionKey = [
            'columns' => ['pm_action_id'],
            'foreign_table' => 'pm_actions',
            'foreign_columns' => ['id'],
            'on_delete' => 'restrict',
            'on_update' => 'no action',
        ];

        return collect([$parentKey, $actionKey])
            ->sortBy(fn (array $foreignKey): string => implode(',', $foreignKey['columns']))
            ->values()
            ->all();
    }

    private function createAction(string $label, string $category, ?string $semantic, string $timestamp): int
    {
        return DB::table('pm_actions')->insertGetId([
            'action_label' => $label,
            'is_active' => true,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
            'category' => $category,
            'semantic_code' => $semantic,
        ]);
    }

    private function createStandard(string $timestamp): int
    {
        $locationId = DB::table('locations')->insertGetId([
            'location_code' => 'LOC-MIGRATION',
            'location_name' => 'Lokasi migrasi',
            'is_active' => true,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
        $machineId = DB::table('machines')->insertGetId([
            'location_id' => $locationId,
            'machine_code' => 'MC-MIGRATION',
            'machine_name' => 'Mesin migrasi',
            'qr_token' => 'QR-MIGRATION',
            'is_active' => true,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
        $checksheetId = DB::table('pm_checksheets')->insertGetId([
            'checksheet_code' => 'PM-MIGRATION',
            'checksheet_name' => 'Checksheet migrasi',
            'is_active' => true,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
        $assignmentId = DB::table('pm_checksheet_machines')->insertGetId([
            'pm_checksheet_id' => $checksheetId,
            'machine_id' => $machineId,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
        $partId = DB::table('pm_checksheet_parts')->insertGetId([
            'pm_checksheet_machine_id' => $assignmentId,
            'part_name' => 'Part migrasi',
            'is_active' => true,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);

        return DB::table('pm_checksheet_standards')->insertGetId([
            'pm_checksheet_part_id' => $partId,
            'standard_name' => 'Standard migrasi',
            'input_type' => 'action',
            'is_required' => true,
            'is_active' => true,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
    }
}
