<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Menyimpan penilaian final Condition pada Standard pemeriksaan.
     *
     * Kolom nullable karena Standard Maintenance-only tidak memiliki penilaian.
     * Backfill hanya menyalin semantic global Action Condition yang valid dan
     * membiarkan Maintenance, Legacy, serta nilai ambigu tetap NULL. Pivot ini
     * tidak memiliki kolom kategori; kategori ditentukan oleh Action yang dirujuk.
     */
    public function up(): void
    {
        Schema::table('pm_checksheet_standard_actions', function (Blueprint $table) {
            $table->string('semantic_code', 10)->nullable();
        });

        $this->backfillConditionSemantics();
    }

    public function down(): void
    {
        Schema::table('pm_checksheet_standard_actions', function (Blueprint $table) {
            $table->dropColumn('semantic_code');
        });
    }

    /**
     * Menyalin semantic global ke pivot hanya ketika relasi Action valid,
     * Action berkategori Condition, dan semantic bernilai ok/ng.
     */
    private function backfillConditionSemantics(): void
    {
        DB::table('pm_checksheet_standard_actions as pivot')
            ->join('pm_actions as action', 'action.id', '=', 'pivot.pm_action_id')
            ->where('action.category', 'condition')
            ->whereIn('action.semantic_code', ['ok', 'ng'])
            ->select('pivot.id', 'action.semantic_code')
            ->orderBy('pivot.id')
            ->chunk(500, function ($rows): void {
                foreach ($rows as $row) {
                    DB::table('pm_checksheet_standard_actions')
                        ->where('id', $row->id)
                        ->update(['semantic_code' => $row->semantic_code]);
                }
            });
    }
};
