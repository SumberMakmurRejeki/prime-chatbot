<?php

namespace App\Services\Auth;

use App\Models\UserActivityLog;
use Illuminate\Http\Request;

/**
 * Menulis Activity Log existing dengan sanitasi sebelum persistensi.
 *
 * Sanitasi bersifat fail-closed untuk metadata sensitif: hanya field bisnis
 * yang dikenal dan dibutuhkan consumer yang disimpan, nilai sensitif tidak
 * pernah ditulis, dan karakter kontrol dibersihkan untuk mencegah log
 * injection. Metode ini tidak mengubah kontrak pemanggil, tidak membuat
 * tabel audit kedua, dan tidak menulis event tambahan.
 */
class ActivityLogService
{
    /**
     * Field bisnis yang diketahui dari seluruh pemanggil Activity Log existing.
     *
     * Allowlist diterapkan rekursif pada nested metadata. Field baru dari
     * pemanggil di masa depan wajib ditambahkan secara eksplisit di sini
     * setelah dinilai tidak sensitif; field yang mirip kata sensitif tetapi
     * sah secara bisnis (mis. `semantic_code`, `model_id`, `attempt_id`,
     * `category`) tetap dipertahankan.
     *
     * @var array<int, string>
     */
    private const ALLOWED_METADATA_FIELDS = [
        'action_label',
        'actions',
        'active_revision_id',
        'attempt_id',
        'breakdown_code',
        'category',
        'checksheet_code',
        'checksheet_name',
        'closed_at',
        'closed_by',
        'closed_by_name_snapshot',
        'conflicts',
        'countermeasure',
        'created',
        'credential_configured',
        'description',
        'document_code',
        'display_name',
        'downtime_minutes',
        'driver',
        'effective_live_from',
        'embedding_dimensions',
        'examined',
        'final_state',
        'frequency_type',
        'id',
        'is_active',
        'lifecycle_status',
        'location_code',
        'location_id',
        'location_name',
        'machine_code',
        'machine_id',
        'machine_name',
        'manage_ai',
        'model_id',
        'monthly_day',
        'name',
        'operational_from',
        'operator_name_snapshot',
        'pm_schedule_id',
        'position',
        'preset_name',
        'previous_known_good_revision_id',
        'provider_id',
        'published_by',
        'purpose',
        'qr_code_path',
        'removed',
        'restored',
        'revision_count',
        'revision_id',
        'revision_number',
        'role',
        'root_cause',
        'action_taken',
        'selected',
        'semantic_code',
        'start_date',
        'status',
        'superseded',
        'test_state',
        'tested_at',
        'unchanged',
        'username',
        'version',
        'weekly_days',
        'generate_until',
    ];

    /**
     * Pertahanan tambahan setelah allowlist.
     *
     * Nama field dinormalisasi sebelum pencocokan agar varian penulisan
     * tetap terdeteksi. Denylist tidak pernah dipakai sendirian; setiap
     * field yang tidak ada pada allowlist sudah dibuang lebih dahulu.
     *
     * @var array<int, string>
     */
    private const SENSITIVE_METADATA_FIELDS = [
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
    ];

    private const MAX_DESCRIPTION_LENGTH = 1000;

    private const MAX_METADATA_DEPTH = 4;

    private const MAX_METADATA_ITEMS = 100;

    private const MAX_STRING_LENGTH = 1000;

    private const MAX_USER_AGENT_LENGTH = 255;

    private const MAX_ACTOR_NAME_LENGTH = 100;

    public function __construct(
        protected PrimeAuthService $primeAuth,
    ) {}

    /**
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    public function log(
        Request $request,
        string $moduleName,
        string $action,
        ?string $description = null,
        ?string $tableName = null,
        ?int $recordId = null,
        ?array $oldValues = null,
        ?array $newValues = null,
    ): void {
        $user = $this->primeAuth->authenticatedUser();
        $guestSession = $this->primeAuth->guestSession($request);

        UserActivityLog::query()->create([
            'user_id' => $user?->id,
            'guest_session_id' => $guestSession?->id,
            'actor_type' => $user ? 'user' : ($guestSession ? 'guest' : 'system'),
            'actor_name_snapshot' => $this->sanitizeShortText($user?->name ?? $guestSession?->guest_name, self::MAX_ACTOR_NAME_LENGTH),
            'module_name' => $moduleName,
            'action' => $action,
            'table_name' => $tableName,
            'record_id' => $recordId,
            'description' => $this->sanitizeDescription($description),
            'old_values' => $this->sanitizeMetadata($oldValues),
            'new_values' => $this->sanitizeMetadata($newValues),
            'ip_address' => $request->ip(),
            'user_agent' => $this->sanitizeShortText($request->userAgent(), self::MAX_USER_AGENT_LENGTH),
            'created_at' => now(),
        ]);
    }

    /**
     * Catat percobaan login gagal sebagai event anonim yang eksplisit.
     *
     * Berbeda dari log() generik, method ini tidak pernah menyimpulkan aktor
     * dari request: actor_type selalu guest, user_id/guest_session_id/
     * actor_name_snapshot selalu null, dan description selalu teks tetap.
     * Dengan demikian tidak ada identifier akun, nama tamu, credential, atau
     * raw request yang tercatat, meskipun sesi tamu PRIME sedang aktif.
     * IP dan user-agent sengaja tidak disimpan sama sekali: keduanya berasal
     * dari request dan user-agent jahat dapat membawa secret/token.
     */
    public function logAnonymousLoginFailure(Request $request): void
    {
        UserActivityLog::query()->create([
            'user_id' => null,
            'guest_session_id' => null,
            'actor_type' => 'guest',
            'actor_name_snapshot' => null,
            'module_name' => 'auth',
            'action' => 'login_failed',
            'table_name' => null,
            'record_id' => null,
            'description' => $this->sanitizeDescription('Percobaan masuk gagal.'),
            'old_values' => null,
            'new_values' => null,
            'ip_address' => null,
            'user_agent' => null,
            'created_at' => now(),
        ]);
    }

    /**
     * Membersihkan metadata sebelum disimpan dengan allowlist rekursif.
     *
     * Field bisnis yang sah mempertahankan tipe int, bool, float, null, dan
     * struktur array. Field sensitif atau tidak dikenal dibuang; nilai objek
     * seperti Carbon dinormalisasi menjadi string ISO agar kontrak JSON
     * existing tidak berubah. String dan object langsung di bawah kunci
     * numerik dibuang karena belum ada producer yang membutuhkannya; record
     * terstruktur seperti actions preset tetap dipertahankan. Kedalaman,
     * jumlah item per level, dan panjang string dibatasi agar metadata tidak
     * membengkak tanpa batas.
     *
     * @param  array<string, mixed>|null  $values
     * @return array<string, mixed>|null
     */
    private function sanitizeMetadata(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }

        return $this->sanitizeMetadataLevel($values, 0);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function sanitizeMetadataLevel(array $values, int $depth): array
    {
        if ($depth >= self::MAX_METADATA_DEPTH) {
            return [];
        }

        $sanitized = [];
        $itemCount = 0;

        foreach ($values as $key => $value) {
            if ($itemCount >= self::MAX_METADATA_ITEMS) {
                break;
            }

            $itemCount++;

            if (is_int($key) && (is_string($value) || is_object($value))) {
                continue;
            }

            if (is_string($key)) {
                if (! $this->isAllowedMetadataField($key)) {
                    continue;
                }

                if ($this->isSensitiveMetadataField($key)) {
                    continue;
                }
            }

            $sanitized[$key] = $this->sanitizeMetadataValue($value, $depth);
        }

        return $sanitized;
    }

    private function sanitizeMetadataValue(mixed $value, int $depth): mixed
    {
        if (is_array($value)) {
            return $this->sanitizeMetadataLevel($value, $depth + 1);
        }

        if ($value instanceof \DateTimeInterface) {
            return $this->sanitizeText($value->format(DATE_ATOM), self::MAX_STRING_LENGTH);
        }

        if ($value instanceof \BackedEnum) {
            return is_string($value->value)
                ? $this->sanitizeText(
                    $value->value,
                    self::MAX_STRING_LENGTH
                )
                : $value->value;
        }

        if ($value instanceof \Stringable) {
            return $this->sanitizeText((string) $value, self::MAX_STRING_LENGTH);
        }

        if (is_object($value)) {
            return null;
        }

        if (is_string($value)) {
            return $this->sanitizeText($value, self::MAX_STRING_LENGTH);
        }

        if (is_int($value) || is_bool($value) || is_float($value) || $value === null) {
            return $value;
        }

        return null;
    }

    private function isAllowedMetadataField(string $field): bool
    {
        return in_array($field, self::ALLOWED_METADATA_FIELDS, true);
    }

    private function isSensitiveMetadataField(string $field): bool
    {
        $normalizedField = preg_replace('/[^a-z0-9]/', '', strtolower($field)) ?? $field;

        return in_array($normalizedField, self::SENSITIVE_METADATA_FIELDS, true);
    }

    private function sanitizeDescription(?string $description): ?string
    {
        if ($description === null) {
            return null;
        }

        return $this->sanitizeText($description, self::MAX_DESCRIPTION_LENGTH);
    }

    private function sanitizeShortText(?string $text, int $maxLength): ?string
    {
        if ($text === null) {
            return null;
        }

        return $this->sanitizeText($text, $maxLength);
    }

    /**
     * Menghapus karakter kontrol untuk mencegah log injection dan membatasi
     * panjang string agar metadata tidak membengkak tanpa batas. Input yang
     * bukan UTF-8 valid dinormalisasi lebih dulu agar karakter kontrol tidak
     * lolos; kegagalan sanitasi selalu fail-closed ke string kosong.
     */
    private function sanitizeText(string $text, int $maxLength): string
    {
        $cleanText = mb_scrub($text, 'UTF-8');
        $cleanText = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $cleanText) ?? '';
        $cleanText = preg_replace('/\s+/u', ' ', $cleanText) ?? '';

        return mb_substr(trim($cleanText), 0, $maxLength, 'UTF-8');
    }
}
