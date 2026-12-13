<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Menyimpan identitas definisi dan hasil contextual PM Executor V2.
     *
     * Seluruh kolom nullable dan tanpa foreign key ke master agar histori
     * execution tidak hilang ketika Master Checksheet, Part, Standard atau
     * Master Action berubah atau dihapus. Baris legacy tetap NULL tanpa
     * backfill semantik.
     */
    public function up(): void
    {
        Schema::table('pm_executions', function (Blueprint $table): void {
            $table->foreignId('checksheet_id_snapshot')->nullable();
        });

        Schema::table('pm_execution_items', function (Blueprint $table): void {
            $table->json('definition_context_snapshot')->nullable();
            $table->string('maintenance_state', 20)->nullable();
            $table->text('standard_note')->nullable();
        });

        Schema::table('pm_execution_item_action_results', function (Blueprint $table): void {
            $table->unsignedBigInteger('action_id_snapshot')->nullable();
            $table->string('action_category_snapshot', 30)->nullable();
            $table->string('condition_semantic_snapshot', 10)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('pm_execution_item_action_results', function (Blueprint $table): void {
            $table->dropColumn(['action_id_snapshot', 'action_category_snapshot', 'condition_semantic_snapshot']);
        });

        Schema::table('pm_execution_items', function (Blueprint $table): void {
            $table->dropColumn(['definition_context_snapshot', 'maintenance_state', 'standard_note']);
        });

        Schema::table('pm_executions', function (Blueprint $table): void {
            $table->dropColumn('checksheet_id_snapshot');
        });
    }
};
