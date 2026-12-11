<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Kontrak dokumentasi per Part untuk execution baru.
     *
     * Seluruh perubahan bersifat additive: execution existing tetap memakai
     * kontrak lama (notes_contract NULL) tanpa backfill, dan kolom Part pada
     * item/media tetap nullable agar histori lama tetap terbaca.
     */
    public function up(): void
    {
        Schema::table('pm_executions', function (Blueprint $table): void {
            $table->string('notes_contract', 20)->nullable();
        });

        Schema::create('pm_execution_parts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pm_execution_id')->constrained('pm_executions')->cascadeOnDelete();
            $table->unsignedBigInteger('part_id_snapshot');
            $table->string('part_name_snapshot', 100);
            $table->unsignedInteger('position');
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(
                ['pm_execution_id', 'part_id_snapshot'],
                'pm_exec_parts_identity_unique'
            );
            $table->unique(
                ['pm_execution_id', 'id'],
                'pm_exec_parts_owner_unique'
            );
        });

        foreach (['pm_execution_items', 'pm_execution_media'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                $table->unsignedBigInteger('pm_execution_part_id')->nullable();

                // Composite foreign key: item/media tidak dapat menempel ke
                // Part milik execution lain.
                $table->foreign(
                    ['pm_execution_id', 'pm_execution_part_id'],
                    $this->childForeignKeyName($tableName)
                )->references(['pm_execution_id', 'id'])
                    ->on('pm_execution_parts')
                    ->cascadeOnDelete();
            });
        }
    }

    /**
     * Reverse the migrations.
     *
     * Urutan wajib: foreign key child, kolom child, tabel Part, lalu kolom
     * notes_contract. Jangan menjalankan down() pada database yang sudah
     * menyimpan data part_v1.
     */
    public function down(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        foreach (['pm_execution_items', 'pm_execution_media'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName, $driver): void {
                // SQLite tidak mendukung dropForeign berdasarkan nama constraint;
                // Laravel menangani penurunan FK komposit melalui nama kolomnya.
                // MySQL tetap wajib melewati dropForeign eksplisit per nama.
                if ($driver === 'sqlite') {
                    $table->dropForeign(['pm_execution_id', 'pm_execution_part_id']);
                } else {
                    $table->dropForeign($this->childForeignKeyName($tableName));
                }
                $table->dropColumn('pm_execution_part_id');
            });
        }

        Schema::dropIfExists('pm_execution_parts');

        Schema::table('pm_executions', function (Blueprint $table): void {
            $table->dropColumn('notes_contract');
        });
    }

    private function childForeignKeyName(string $tableName): string
    {
        return $tableName === 'pm_execution_items'
            ? 'pm_execution_items_execution_part_foreign'
            : 'pm_execution_media_execution_part_foreign';
    }
};
