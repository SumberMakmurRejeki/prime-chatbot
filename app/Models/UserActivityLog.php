<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserActivityLog extends Model
{
    use HasFactory, Prunable;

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

    /**
     * Field sensitif yang dibuang dari proyeksi baca historis.
     *
     * Nama field dinormalisasi sebelum pencocokan. Daftar ini adalah
     * pertahanan tambahan untuk metadata lama; proyeksi baca tidak pernah
     * mengembalikan nilai dari field ini.
     *
     * @var array<int, string>
     */
    private const SENSITIVE_HISTORICAL_FIELDS = [
        'accesstoken',
        'apikey',
        'authorization',
        'cookie',
        'credential',
        'credentials',
        'csrf',
        'csrftoken',
        'dbcredential',
        'dbcredentials',
        'databasecredential',
        'databasecredentials',
        'newpassword',
        'oldpassword',
        'pass',
        'password',
        'passwordconfirmation',
        'passwordhash',
        'qrcode',
        'qrtoken',
        'refreshtoken',
        'secret',
        'secretkey',
        'session',
        'sessionid',
        'temporarypassword',
        'token',
        'xapikey',
        'xsrf',
        'xsrftoken',
        'url',
        'targeturl',
        'redirecturl',
        'qrurl',
        'fullurl',
        'requesturl',
        'passwordurl',
    ];

    /**
     * Membersihkan teks historis: relative path QR difilter utuh
     * sejak awal, URL bercredential disembunyikan utuh sebelum
     * fragmen path QR ditangani, pola token QR lama diganti teks
     * tetap, dan karakter kontrol dihapus. Nilai yang meragukan selalu
     * fail-closed; input tidak pernah dipulihkan apa adanya saat parsing
     * atau sanitasi gagal.
     */
    private function sanitizeHistoricalText(string $text): string
    {
        $cleanText = mb_scrub($text, 'UTF-8');
        $cleanText = preg_replace('/QR token\s+\S+(?:\s+not found)?/i', 'QR mesin tidak valid atau tidak ditemukan.', $cleanText) ?? '';
        $cleanText = preg_replace('/Manual machine code\s+\S+\s+not found/i', 'Kode mesin manual tidak ditemukan.', $cleanText) ?? '';
        // Relative QR path difilter sebagai satu unit termasuk query/fragment-nya
        // sebelum penggalan path yang membuat credential dapat tertinggal.
        $cleanText = preg_replace_callback('/(^|\s|["\'([{:])\/?((?:qr-codes)|qr)\/[^\s\'"<>]+/i', function (array $matches): string {
            $path = $matches[0];
            $suffix = preg_replace('/^[\s"\'([{:]*\/?/', '', $path) ?? '';

            return $this->containsCredentialInUrl('/'.$suffix)
                ? $matches[1].'[URL disembunyikan]'
                : $path;
        }, $cleanText) ?? '';
        $cleanText = preg_replace_callback('/(?:https?:)?\/\/[^\s\'"<>]+/i', function (array $matches): string {
            $url = $matches[0];

            return $this->containsCredentialInUrl($url) || preg_match('/\/qr(?:-codes)?\/[^\s?#]+/i', $url) === 1
                ? '[URL disembunyikan]'
                : $url;
        }, $cleanText) ?? '';
        $cleanText = preg_replace('/(^|\/)((?:qr-codes)|qr)\/[^\s?#]+/i', '$1$2/[token disembunyikan]', $cleanText) ?? '';
        $cleanText = preg_replace('/\bqr-[a-z0-9][a-z0-9_-]*/i', '[token disembunyikan]', $cleanText) ?? '';
        $cleanText = preg_replace('/[A-Za-z0-9_-]{24,}/', '[token disembunyikan]', $cleanText) ?? '';
        $cleanText = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $cleanText) ?? '';

        return trim((string) preg_replace('/\s+/u', ' ', $cleanText) ?? '');
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function sanitizeHistoricalMetadata(array $values, int $depth = 0): array
    {
        if ($depth >= 4) {
            return [];
        }

        $sanitized = [];
        $itemCount = 0;

        foreach ($values as $key => $value) {
            if ($itemCount >= 100) {
                break;
            }

            $itemCount++;

            if (is_string($key) && $this->isSensitiveHistoricalField($key)) {
                continue;
            }

            if (is_array($value)) {
                $sanitized[$key] = $this->sanitizeHistoricalMetadata($value, $depth + 1);

                continue;
            }

            if (is_string($value)) {
                $sanitized[$key] = $this->sanitizeHistoricalBusinessValue($key, $value);

                continue;
            }

            $sanitized[$key] = $value;
        }

        return $sanitized;
    }

    /**
     * Mempertahankan identitas bisnis hanya bila bentuk nilainya valid.
     *
     * machine_code mengikuti batas validasi Master (maksimal 50 karakter,
     * alfanumerik dengan strip), UUID/ULID hanya dipertahankan pada field
     * identitas, dan qr_code_path hanya dipertahankan bila terbentuk seperti
     * qr-codes/{kode-mesin}.svg yang dihasilkan service. Nilai bercredential,
     * berisi karakter kontrol, atau berbentuk token tetap disanitasi—nama
     * field saja bukan pengecualian.
     */
    private function sanitizeHistoricalBusinessValue(string|int $key, string $value): string
    {
        $normalizedField = is_string($key)
            ? (preg_replace('/[^a-z0-9]/', '', strtolower($key)) ?? '')
            : '';

        if ($this->isValidHistoricalMachineCode($normalizedField, $value)) {
            return $value;
        }

        if ($this->isValidHistoricalQrCodePath($normalizedField, $value)) {
            return $value;
        }

        if ($this->isValidHistoricalBusinessId($normalizedField, $value)) {
            return $value;
        }

        return $this->sanitizeHistoricalText($value);
    }

    private function isValidHistoricalMachineCode(string $normalizedField, string $value): bool
    {
        return $normalizedField === 'machinecode'
            && mb_strlen($value, 'UTF-8') <= 50
            && preg_match('/^[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*\z/', $value) === 1
            && ! $this->looksLikeQrToken($value)
            && preg_match('/^qr-[a-z0-9]{26}\z/i', $value) !== 1;
    }

    private function isValidHistoricalQrCodePath(string $normalizedField, string $value): bool
    {
        if ($normalizedField !== 'qrcodepath') {
            return false;
        }

        if (preg_match('/^qr-codes\/([a-z0-9]+(?:-[a-z0-9]+)*)\.svg\z/', $value, $matches) !== 1) {
            return false;
        }

        $machineCodeSegment = $matches[1];

        return ! $this->looksLikeQrToken($machineCodeSegment)
            && preg_match('/qr-[a-z0-9]{26}$/', $machineCodeSegment) !== 1;
    }

    private function isValidHistoricalBusinessId(string $normalizedField, string $value): bool
    {
        if (! str_ends_with($normalizedField, 'id') && ! str_contains($normalizedField, 'uuid')) {
            return false;
        }

        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-578][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i', $value) === 1
            || preg_match('/^[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}\z/', $value) === 1;
    }

    private function looksLikeQrToken(string $value): bool
    {
        return preg_match('/^qr-[a-z0-9_-]+$/i', $value) === 1
            && preg_match('/[a-z]/i', $value) === 1
            && preg_match('/[0-9]/', $value) === 1;
    }

    private function isSensitiveHistoricalField(string $field): bool
    {
        $normalizedField = preg_replace('/[^a-z0-9]/', '', strtolower($field)) ?? $field;

        return in_array($normalizedField, self::SENSITIVE_HISTORICAL_FIELDS, true);
    }

    private function containsCredentialInUrl(string $url): bool
    {
        if (preg_match('/^[a-z][a-z0-9+.-]*:\/\/[^\/\s@]+@/i', $url) === 1) {
            return true;
        }

        $parts = parse_url($url);

        // URL relatif diperbolehkan selama bagian query/fragment-nya
        // aman; bentuk tanpa host lain tetap fail-closed seperti sebelumnya.
        if ($parts === false || (! isset($parts['host']) && ! str_starts_with($url, '/'))) {
            return true;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return true;
        }

        foreach (['query', 'fragment'] as $partName) {
            if (! isset($parts[$partName]) || $parts[$partName] === '') {
                continue;
            }
            foreach (preg_split('/[&#;]/', $parts[$partName]) ?: [] as $pair) {
                $rawKey = strtolower(urldecode((string) strtok($pair, '=')));
                $segments = preg_split('/[^a-z0-9]+/', $rawKey) ?: [];
                $segments[] = preg_replace('/[^a-z0-9]/', '', $rawKey) ?? '';

                foreach ($segments as $segment) {
                    if ($segment !== '' && $this->isSensitiveHistoricalField($segment)) {
                        return true;
                    }
                }

                // Nilai query dapat memuat URL lain yang bercredential,
                // misalnya next=/login?password=...; periksa semua pasangan.
                $separatorPosition = strpos($pair, '=');
                if ($separatorPosition === false) {
                    continue;
                }

                $nestedValue = substr($pair, $separatorPosition + 1);
                $decodedNestedValue = urldecode($nestedValue);
                while ($decodedNestedValue !== $nestedValue) {
                    $nestedValue = $decodedNestedValue;
                    $decodedNestedValue = urldecode($nestedValue);
                }

                while (($nestedQueryPosition = strpos($nestedValue, '?')) !== false) {
                    $nestedValue = substr($nestedValue, $nestedQueryPosition + 1);
                    foreach (preg_split('/[&#;]/', $nestedValue) ?: [] as $nestedPair) {
                        $nestedSeparatorPosition = strpos($nestedPair, '=');
                        if ($nestedSeparatorPosition === false) {
                            continue;
                        }

                        $nestedKey = strtolower(substr($nestedPair, 0, $nestedSeparatorPosition));
                        $nestedSegments = preg_split('/[^a-z0-9]+/', $nestedKey) ?: [];
                        $nestedSegments[] = preg_replace('/[^a-z0-9]/', '', $nestedKey) ?? '';

                        foreach ($nestedSegments as $segment) {
                            if ($segment !== '' && $this->isSensitiveHistoricalField($segment)) {
                                return true;
                            }
                        }
                    }
                }
            }
        }

        return false;
    }

    protected $appends = [
        'safe_description',
        'safe_old_values',
        'safe_new_values',
        'safe_actor_name_snapshot',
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

    /**
     * Query record yang melewati retensi 365 hari untuk pruning terkontrol.
     *
     * Cutoff ketat: hanya created_at < now - 365 hari yang boleh dihapus.
     * Record tepat pada cutoff dan timestamp null tidak pernah cocok
     * dengan perbandingan `<`, sehingga tetap dipertahankan. Pruning
     * bersifat opt-in melalui `model:prune`; scheduler belum diaktifkan.
     */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays(365));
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
