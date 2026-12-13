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
        Schema::table('pm_actions', function (Blueprint $table) {
            $table->string('category', 30)->default('legacy_unclassified')->index();
            $table->string('semantic_code', 30)->nullable();
            $table->unique(['category', 'semantic_code'], 'pm_actions_category_code_unique');
        });
    }

    public function down(): void
    {
        Schema::table('pm_actions', function (Blueprint $table) {
            $table->dropUnique('pm_actions_category_code_unique');
            $table->dropColumn(['category', 'semantic_code']);
        });
    }
};
