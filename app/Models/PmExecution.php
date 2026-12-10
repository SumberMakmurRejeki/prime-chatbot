<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class PmExecution extends Model
{
    use HasFactory;
    use SoftDeletes;

    public const NOTES_CONTRACT_PART = 'part_v1';

    protected $fillable = [
        'pm_schedule_date_id',
        'machine_id',
        'operator_id',
        'operator_name_snapshot',
        'status',
        'started_at',
        'submitted_at',
        'approved_at',
        'approved_by',
        'approved_by_name_snapshot',
        'review_note',
        // ADR-007 Slice A: snapshot identitas transaksi; immutable setelah creation.
        'machine_code_snapshot',
        'machine_name_snapshot',
        'location_code_snapshot',
        'location_name_snapshot',
        'checksheet_code_snapshot',
        'checksheet_name_snapshot',
        // Marker definisi beku (pm_execution_items) saat Mulai PM.
        'definition_snapshot_at',
        // Identitas Checksheet beku tanpa foreign key agar histori tetap utuh.
        'checksheet_id_snapshot',
        // Kontrak dokumentasi Part; hanya ditentukan server saat Start.
        'notes_contract',
    ];

    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'started_at' => 'datetime',
            'submitted_at' => 'datetime',
            'definition_snapshot_at' => 'datetime',
            'checksheet_id_snapshot' => 'integer',
            'approved_at' => 'datetime',
        ];
    }

    public function scheduleDate(): BelongsTo
    {
        return $this->belongsTo(PmScheduleDate::class, 'pm_schedule_date_id');
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PmExecutionItem::class);
    }

    public function media(): HasMany
    {
        return $this->hasMany(PmExecutionMedia::class);
    }

    public function history(): HasMany
    {
        return $this->hasMany(PmExecutionHistory::class);
    }

    public function parts(): HasMany
    {
        return $this->hasMany(PmExecutionPart::class, 'pm_execution_id');
    }

    /**
     * True hanya untuk execution part_v1 yang catatan dan media dimiliki
     * baris pm_execution_parts. NULL berarti kontrak lama tanpa tebakan baru.
     */
    public function usesPartDocumentation(): bool
    {
        return $this->notes_contract === self::NOTES_CONTRACT_PART;
    }

    public function scopeByStatus(Builder $query, string $status): void
    {
        $query->where('status', $status);
    }

    /**
     * Execution V2 selalu membekukan identitas Checksheet saat Mulai; execution
     * legacy tidak pernah menulis kolom ini meski snapshot item dibuat belakangan.
     */
    public function hasV2Definition(): bool
    {
        return $this->checksheet_id_snapshot !== null;
    }

    public function scopeByDateRange(Builder $query, string $startDate, string $endDate): void
    {
        $query->whereBetween('submitted_at', [$startDate, $endDate]);
    }
}
