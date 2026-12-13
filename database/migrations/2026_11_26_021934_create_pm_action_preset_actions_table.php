<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('pm_action_preset_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pm_action_preset_id')->constrained('pm_action_presets')->cascadeOnDelete();
            $table->foreignId('pm_action_id')->constrained('pm_actions')->restrictOnDelete();
            $table->string('category', 30);
            $table->unsignedSmallInteger('position');
            $table->timestamps();
            $table->unique(['pm_action_preset_id', 'pm_action_id'], 'pm_preset_action_unique');
            $table->unique(['pm_action_preset_id', 'position'], 'pm_preset_position_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pm_action_preset_actions');
    }
};
