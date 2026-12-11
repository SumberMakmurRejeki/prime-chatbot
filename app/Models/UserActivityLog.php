<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserActivityLog extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $hidden = [
        'description',
        'old_values',
        'new_values',
        'actor_name_snapshot',
        'user_agent',
    ];
    protected $fillable = [
        'user_id',
        'guest_session_id',
        'actor_type',
        'actor_name_snapshot',
        'module_name',
        'action',
        'table_name',
        'record_id',
        'description',
        'old_values',
        'new_values',
        'ip_address',
        'user_agent',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'old_values' => 'array',
            'new_values' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Proyeksi baca aman untuk description historis.
     *
     * Record asli di database tidak diubah. Proyeksi ini hanya dipakai saat
     * log dibaca atau diserialisasi: pola QR token lama diganti teks tetap,
     * karakter kontrol dibersihkan, dan URL bercredential tidak ditampilkan.
     */
    public function getSafeDescriptionAttribute(): ?string
    {
        if ($this->description === null) {
            return null;
        }

        return $this->sanitizeHistoricalText($this->description);
    }

    /**
     * Proyeksi baca aman untuk old_values historis tanpa memutasi record asli.
     *
     * @return array<array-key, mixed>|null
     */
    public function getSafeOldValuesAttribute(): ?array
    {
        $values = $this->old_values;

        return is_array($values) ? $this->sanitizeHistoricalMetadata($values) : null;
    }

    /**
     * Proyeksi baca aman untuk new_values historis tanpa memutasi record asli.
     *
     * @return array<array-key, mixed>|null
     */
    public function getSafeNewValuesAttribute(): ?array
    {
        $values = $this->new_values;

        return is_array($values) ? $this->sanitizeHistoricalMetadata($values) : null;
    }

    /**
     * Proyeksi baca aman untuk nama aktor historis.
     *
     * Atribut mentah tetap tersedia di dalam aplikasi untuk persistence,
     * tetapi tidak diserialisasi; bentuk aman ini yang ditampilkan.
     */
    public function getSafeActorNameSnapshotAttribute(): ?string
    {
        if ($this->actor_name_snapshot === null) {
            return null;
        }

        return $this->sanitizeHistoricalText($this->actor_name_snapshot);
    }

    /**
     * Mengembalikan bentuk array aman yang dapat dipakai frontend Riwayat
     * Aktivitas berikutnya tanpa endpoint atau tabel audit baru.
     *
     * @return array<string, mixed>
     */
    public function toSafeArray(): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'guest_session_id' => $this->guest_session_id,
            'actor_type' => $this->actor_type,
            'actor_name_snapshot' => $this->safe_actor_name_snapshot,
            'module_name' => $this->module_name,
            'action' => $this->action,
            'table_name' => $this->table_name,
            'record_id' => $this->record_id,
            'description' => $this->safe_description,
            'old_values' => $this->safe_old_values,
            'new_values' => $this->safe_new_values,
            'ip_address' => $this->ip_address,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function guestSession(): BelongsTo
    {
        return $this->belongsTo(GuestSession::class);
    }
}
