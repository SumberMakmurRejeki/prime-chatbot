<?php

namespace App\Services\PM;

use App\Models\PmExecution;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PmExecutionPartNoteService
{
    /**
     * Terapkan catatan Part kontrak part_v1 berdasarkan Execution Part ID.
     *
     * Execution harus sudah terkunci dan status serta authorization
     * tervalidasi oleh caller. Service tidak membuka transaksi baru, tidak
     * menambah revision, dan tidak menulis histori secara independen;
     * perubahan dikembalikan agar caller mencatatnya dalam transaksi yang sama.
     *
     * @param  array<int|string, mixed>  $partNotes
     * @return array<int, array{field_name:string,old_value:?string,new_value:?string,change_note:string}>
     */
    public function apply(PmExecution $execution, array $partNotes, string $changeNote): array
    {
        if ($partNotes === []) {
            return [];
        }

        $parts = $execution->parts()
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($partNotes as $partId => $note) {
            $key = (string) $partId;

            if (! preg_match('/^[1-9][0-9]*$/D', $key) || ! $parts->has($key)) {
                throw ValidationException::withMessages([
                    "part_notes.{$partId}" => 'Bagian mesin tidak sesuai dengan pemeriksaan ini.',
                ]);
            }

            if ($note !== null && ! is_string($note)) {
                throw ValidationException::withMessages([
                    "part_notes.{$partId}" => 'Catatan harus berupa teks.',
                ]);
            }
        }

        $changes = [];

        foreach ($partNotes as $partId => $note) {
            $part = $parts->get($partId);

            $newNote = $note === null ? null : trim($note);
            $newNote = $newNote === '' ? null : $newNote;

            if ($part->note === $newNote) {
                continue;
            }

            $changes[] = [
                'field_name' => $this->historyFieldName((int) $part->id, (string) $part->part_name_snapshot),
                'old_value' => $part->note,
                'new_value' => $newNote,
                'change_note' => $changeNote,
            ];

            $part->note = $newNote;
            $part->save();
        }

        return $changes;
    }

    /**
     * Identitas audit memakai Execution Part ID agar baris histori tetap
     * dapat dibedakan antar execution. Nama Part dipotong mengikuti batas
     * kolom field_name agar prefix identitas tidak pernah hilang.
     */
    private function historyFieldName(int $executionPartId, string $partName): string
    {
        $prefix = sprintf('Catatan Part [EP%d]', $executionPartId);
        $label = Str::squish($partName);
        $remaining = 100 - Str::length($prefix) - 1;

        if ($label === '' || $remaining < 1) {
            return $prefix;
        }

        if (Str::length($label) > $remaining) {
            $label = Str::substr($label, 0, $remaining - 1).'…';
        }

        return $prefix.' '.$label;
    }
}
