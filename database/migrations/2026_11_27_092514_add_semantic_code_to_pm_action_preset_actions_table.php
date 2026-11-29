<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Menyimpan penilaian default Condition pada anggota Preset.
     *
     * Backfill hanya menyalin semantic Action Condition yang valid ketika kategori
     * pivot cocok. Maintenance, Legacy dan relasi ambigu tetap NULL agar migration
     * tidak menebak penilaian bisnis.
     */
    public function up(): void
    {
        Schema::table('pm_action_preset_actions', function (Blueprint $table) {
            $table->string('semantic_code', 10)->nullable();
        });

        DB::table('pm_action_preset_actions as pivot')
            ->join('pm_actions as action', 'action.id', '=', 'pivot.pm_action_id')
            ->where('pivot.category', 'condition')
            ->where('action.category', 'condition')
            ->whereIn('action.semantic_code', ['ok', 'ng'])
            ->select('pivot.id', 'action.semantic_code')
            ->orderBy('pivot.id')
            ->chunk(500, function ($rows): void {
                foreach ($rows as $row) {
                    DB::table('pm_action_preset_actions')
                        ->where('id', $row->id)
                        ->update(['semantic_code' => $row->semantic_code]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('pm_action_preset_actions', function (Blueprint $table) {
            $table->dropColumn('semantic_code');
        });
    }
};
