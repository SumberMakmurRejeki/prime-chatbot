<?php

namespace App\Services\PM;

use App\Models\PmExecution;
use App\Models\PmExecutionItem;
use App\Models\PmExecutionMedia;
use Illuminate\Support\Facades\Storage;

/**
 * Proyeksi DTO PM Review V2 untuk halaman Index, Show dan Edit.
 *
 * Class ini hanya membaca relasi yang sudah eager-loaded oleh service.
 * Presenter tidak menjalankan query database dan tidak pernah memakai master
 * live sebagai fallback identitas atau definisi.
 */
class PmReviewPresenter
{
    /** @return array<string, mixed> */
    public static function index(array $data, array $filters): array
    {
        $paginator = $data['executions'];
        $rows = collect($paginator->items())
            ->map(static fn (PmExecution $execution): array => self::listRow($execution))
            ->values()
            ->all();

        return [
            'executions' => [
                'data' => $rows,
                'total' => (int) $paginator->total(),
                'currentPage' => (int) $paginator->currentPage(),
                'perPage' => (int) $paginator->perPage(),
                'lastPage' => (int) $paginator->lastPage(),
            ],
            'filters' => self::filters($filters),
            'locations' => array_values($data['locations'] ?? []),
            'links' => [
                'index' => route('pm-review.index'),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function show(PmExecution $execution): array
    {
        $groups = self::groupedMedia($execution);
        $parts = self::parts($execution, $groups, withMedia: true);

        return [
            'execution' => self::execution($execution),
            'summary' => self::summary($execution, $parts),
            'parts' => $parts,
            'unassignedMedia' => array_map(
                static fn (PmExecutionMedia $media): array => self::media($media),
                $groups['unassigned'],
            ),
            'history' => self::history($execution),
            'actions' => self::actions($execution),
        ];
    }

    /** @return array<string, mixed> */
    public static function edit(PmExecution $execution): array
    {
        // Dokumentasi Part tersedia sebagai referensi read-only pada
        // kontrak part_v1. Projection previous tetap lean tanpa media.
        $withMedia = $execution->usesPartDocumentation();
        $groups = [
            'item' => [],
            'historical' => [],
            'execution_part' => [],
            'unassigned' => [],
        ];

        if ($withMedia) {
            $execution->loadMissing('media');
            $groups = self::groupedMedia($execution);
        }

        return [
            'execution' => self::execution($execution),
            'parts' => self::parts(
                $execution,
                $groups,
                withMedia: $withMedia,
            ),
            // Form Edit dan Detail harus menampilkan waktu submit yang sama
            // (Asia/Jakarta), bukan waktu aplikasi UTC yang berbeda tujuh jam.
            'submittedAtInput' => $execution->submitted_at?->copy()
                ->setTimezone('Asia/Jakarta')
                ->format('Y-m-d\TH:i'),
            'updateUrl' => route('pm-review.update', $execution->id),
            'showUrl' => route('pm-review.show', $execution->id),
        ];
    }

    /** @return array<string, mixed> */
    private static function listRow(PmExecution $execution): array
    {
        return [
            'id' => (int) $execution->id,
            'scheduledDate' => $execution->scheduleDate?->scheduled_date?->toDateString(),
            'identity' => self::identity($execution),
            'operatorName' => $execution->operator_name_snapshot !== null
                ? (string) $execution->operator_name_snapshot
                : null,
            'status' => (string) $execution->status,
            'warningCount' => (int) ($execution->warning_count ?? 0),
            'submittedAt' => $execution->submitted_at?->toIso8601String(),
            'showUrl' => route('pm-review.show', $execution->id),
        ];
    }

    /** @return array<string, mixed> */
    private static function execution(PmExecution $execution): array
    {
        $checksheetCode = trim((string) ($execution->checksheet_code_snapshot ?? ''));
        $checksheetName = trim((string) ($execution->checksheet_name_snapshot ?? ''));
        $checksheet = $checksheetCode !== '' && $checksheetName !== ''
            ? [
                'id' => $execution->checksheet_id_snapshot !== null ? (int) $execution->checksheet_id_snapshot : null,
                'code' => $checksheetCode,
                'name' => $checksheetName,
            ]
            : null;

        return [
            'id' => (int) $execution->id,
            'revision' => (int) $execution->revision,
            'definitionVersion' => $execution->hasV2Definition() ? 'v2' : 'legacy',
            'status' => (string) $execution->status,
            'identity' => self::identity($execution),
            'checksheet' => $checksheet,
            'scheduledDate' => $execution->scheduleDate?->scheduled_date?->toDateString(),
            'operatorName' => $execution->operator_name_snapshot !== null
                ? (string) $execution->operator_name_snapshot
                : null,
            'notesContract' => $execution->usesPartDocumentation() ? 'part_v1' : 'previous',
            'submittedAt' => $execution->submitted_at?->toIso8601String(),
            'approvedAt' => $execution->approved_at?->toIso8601String(),
            'approvedByName' => $execution->approved_by_name_snapshot !== null
                ? (string) $execution->approved_by_name_snapshot
                : null,
            'reviewNote' => self::trimmed($execution->review_note),
        ];
    }

    /**
     * Identitas historis atomik: null bila salah satu dari empat snapshot
     * tidak lengkap. Tidak ada fallback ke mesin/lokasi live.
     */
    private static function identity(PmExecution $execution): ?array
    {
        $machineCode = self::trimmed($execution->machine_code_snapshot);
        $machineName = self::trimmed($execution->machine_name_snapshot);
        $locationCode = self::trimmed($execution->location_code_snapshot);
        $locationName = self::trimmed($execution->location_name_snapshot);

        if ($machineCode === null || $machineName === null || $locationCode === null || $locationName === null) {
            return null;
        }

        return [
            'machineCode' => $machineCode,
            'machineName' => $machineName,
            'locationCode' => $locationCode,
            'locationName' => $locationName,
        ];
    }

    /**
     * Kelompokkan media satu kali saja: item yang valid, dokumentasi historis
     * per Part yang cocok positif, selain itu unassigned.
     *
     * @return array{item:array<int, array<int, PmExecutionMedia>>, historical:array<int, array<int, PmExecutionMedia>>, execution_part:array<int, array<int, PmExecutionMedia>>, unassigned:array<int, PmExecutionMedia>}
     */
    private static function groupedMedia(PmExecution $execution): array
    {
        $itemIds = $execution->items->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $partIds = $execution->items
            ->pluck('pm_checksheet_part_id')
            ->filter(static fn ($id): bool => $id !== null)
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->all();

        $groups = ['item' => [], 'historical' => [], 'execution_part' => [], 'unassigned' => []];
        foreach ($execution->media as $media) {
            $itemId = $media->pm_execution_item_id !== null ? (int) $media->pm_execution_item_id : null;
            $partId = $media->pm_checksheet_part_id !== null ? (int) $media->pm_checksheet_part_id : null;

            if ($execution->usesPartDocumentation() && $media->pm_execution_part_id !== null) {
                $groups['execution_part'][(int) $media->pm_execution_part_id][] = $media;

                continue;
            }

            if ($itemId !== null && in_array($itemId, $itemIds, true)) {
                $groups['item'][$itemId][] = $media;
            } elseif ($itemId === null && $partId !== null && in_array($partId, $partIds, true)) {
                $groups['historical'][$partId][] = $media;
            } else {
                $groups['unassigned'][] = $media;
            }
        }

        return $groups;
    }

    /**
     * @param  array{item:array<int, array<int, PmExecutionMedia>>, historical:array<int, array<int, PmExecutionMedia>>, execution_part:array<int, array<int, PmExecutionMedia>>, unassigned:array<int, PmExecutionMedia>}  $groups
     * @return array<int, array<string, mixed>>
     */
    private static function parts(PmExecution $execution, array $groups, bool $withMedia): array
    {
        $parts = [];
        $indexByGroup = [];
        $executionPartsById = $execution->relationLoaded('parts')
            ? $execution->parts->keyBy('id')
            : collect();

        foreach ($execution->items as $item) {
            $partId = $item->pm_checksheet_part_id !== null ? (int) $item->pm_checksheet_part_id : null;
            $context = self::definitionContext($item);
            // Part positif dikelompokkan hanya dengan Part ID yang sama; label
            // snapshot yang berbeda tidak boleh menduplikasi key atau media.
            $executionPartId = $item->pm_execution_part_id !== null ? (int) $item->pm_execution_part_id : null;
            $executionPart = $execution->usesPartDocumentation() ? $executionPartsById->get($executionPartId) : null;
            $groupKey = $executionPartId !== null && $execution->usesPartDocumentation()
                ? 'execution-part-'.$executionPartId
                : ($partId !== null ? 'part-'.$partId : 'item-'.$item->id);
            $canonicalNote = $executionPart !== null ? self::trimmed($executionPart->note) : null;

            if (! isset($indexByGroup[$groupKey])) {
                $part = [
                    'key' => $execution->usesPartDocumentation() && $executionPartId !== null
                        ? (string) $executionPartId
                        : ($partId !== null ? (string) $partId : 'item'.$item->id),
                    'partId' => $partId,
                    'executionPartId' => $execution->usesPartDocumentation() ? $executionPartId : null,
                    'name' => trim((string) $item->part_name_snapshot),
                    'description' => self::nestedDescription($context, 'part'),
                    'partNote' => $execution->usesPartDocumentation() ? $canonicalNote : self::trimmed($item->note),
                    'standards' => [],
                    '_position' => (int) ($context['part']['position'] ?? PHP_INT_MAX),
                    '_fallback' => $partId ?? (int) $item->id,
                ];
                if ($withMedia) {
                    $part['historicalMedia'] = array_map(
                        static fn (PmExecutionMedia $media): array => self::media($media),
                        $execution->usesPartDocumentation()
                            ? ($groups['execution_part'][$executionPartId] ?? [])
                            : ($groups['historical'][$partId] ?? []),
                    );
                }

                $indexByGroup[$groupKey] = count($parts);
                $parts[] = $part;
            }

            $standard = self::standard(
                $item,
                $groups['item'][$item->id] ?? [],
                $withMedia,
                $execution->usesPartDocumentation(),
            );
            $standard['_position'] = (int) ($context['standard']['position'] ?? PHP_INT_MAX);
            $parts[$indexByGroup[$groupKey]]['standards'][] = $standard;
        }

        foreach ($parts as &$part) {
            usort(
                $part['standards'],
                static fn (array $left, array $right): int => [$left['_position'], $left['id']]
                    <=> [$right['_position'], $right['id']],
            );
            foreach ($part['standards'] as &$standard) {
                unset($standard['_position']);
            }
            unset($standard);
        }
        unset($part);

        usort(
            $parts,
            static fn (array $left, array $right): int => [$left['_position'], $left['_fallback']]
                <=> [$right['_position'], $right['_fallback']],
        );
        foreach ($parts as &$part) {
            unset($part['_position'], $part['_fallback']);
        }
        unset($part);

        return $parts;
    }

    /**
     * @param  array<int, PmExecutionMedia>  $media
     * @return array<string, mixed>
     */
    private static function standard(PmExecutionItem $item, array $media, bool $withMedia, bool $usesPartDocumentation = false): array
    {
        $context = self::definitionContext($item);
        $standard = [
            'id' => (int) $item->id,
            'name' => (string) $item->standard_name_snapshot,
            'description' => self::nestedDescription($context, 'standard'),
            'definitionVersion' => $item->hasV2Definition() ? 'v2' : 'legacy',
            'inputType' => (string) $item->input_type_snapshot,
            'selectionMode' => $item->effectiveSelectionMode(),
            'required' => (bool) $item->is_required_snapshot,
            'result' => self::result($item),
            'standardNote' => self::trimmed($item->standard_note),
            'warning' => [
                'active' => (bool) $item->is_warning,
                'message' => self::trimmed($item->warning_message),
            ],
        ];
        $standard['canManageStandardNotes'] = ! $usesPartDocumentation;
        $standard['canManagePartDocumentation'] = $usesPartDocumentation;
        $standard['canUploadPartMedia'] = $usesPartDocumentation;

        if ($withMedia) {
            $standard['media'] = array_map(
                static fn (PmExecutionMedia $executionMedia): array => self::media($executionMedia),
                $media,
            );
        }

        return $standard;
    }

    /** @return array<string, mixed> */
    private static function result(PmExecutionItem $item): array
    {
        if ($item->isFrozenContextual()) {
            $presented = app(PmContextualResultService::class)->present($item, $item->actionResults);

            return ['kind' => 'contextual', ...$presented];
        }

        if ($item->input_type_snapshot === 'action') {
            $selected = [];
            if ($item->effectiveSelectionMode() === 'multiple') {
                $selected = $item->actionResults
                    ->pluck('selected_label_snapshot')
                    ->map(static fn ($label): string => strtoupper(trim((string) $label)))
                    ->filter(static fn (string $label): bool => $label !== '')
                    ->values()
                    ->all();
            }

            return [
                'kind' => 'legacyAction',
                'options' => collect($item->action_options_snapshot ?? [])
                    ->map(static fn ($option): string => strtoupper((string) $option))
                    ->values()
                    ->all(),
                'selected' => $selected,
                'scalar' => self::trimmed($item->action_value) !== null
                    ? strtoupper(trim((string) $item->action_value))
                    : null,
            ];
        }

        return [
            'kind' => 'numeric',
            'actual' => $item->number_value !== null ? (string) $item->number_value : null,
            'target' => $item->target_value_snapshot !== null ? (string) $item->target_value_snapshot : null,
            'min' => $item->min_value_snapshot !== null ? (string) $item->min_value_snapshot : null,
            'max' => $item->max_value_snapshot !== null ? (string) $item->max_value_snapshot : null,
            'unit' => self::trimmed($item->unit_snapshot),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $parts
     * @return array{standardCount:int,standardsWithResults:int,warningCount:int,photoCount:int,videoCount:int}
     */
    private static function summary(PmExecution $execution, array $parts): array
    {
        $standards = collect($parts)->flatMap(static fn (array $part): array => $part['standards']);

        return [
            'standardCount' => $standards->count(),
            'standardsWithResults' => $standards->filter(
                static fn (array $standard): bool => self::resultHasValue($standard['result']),
            )->count(),
            'warningCount' => $standards->filter(
                static fn (array $standard): bool => (bool) $standard['warning']['active'],
            )->count(),
            'photoCount' => $execution->media->filter(
                static fn (PmExecutionMedia $media): bool => $media->file_type === 'photo',
            )->count(),
            'videoCount' => $execution->media->filter(
                static fn (PmExecutionMedia $media): bool => $media->file_type === 'video',
            )->count(),
        ];
    }

    /** @param array<string, mixed> $result */
    private static function resultHasValue(array $result): bool
    {
        return match ($result['kind'] ?? null) {
            'contextual' => ($result['result']['condition_action_id'] ?? null) !== null
                || ($result['result']['maintenance_state'] ?? null) !== null
                || ($result['result']['maintenance_action_ids'] ?? []) !== [],
            'legacyAction' => ($result['selected'] ?? []) !== [] || ($result['scalar'] ?? null) !== null,
            'numeric' => ($result['actual'] ?? null) !== null,
            default => false,
        };
    }

    /** @return array<int, array<string, mixed>> */
    private static function history(PmExecution $execution): array
    {
        return $execution->history->map(static fn ($history): array => [
            'id' => (int) $history->id,
            'changedAt' => $history->changed_at?->toIso8601String(),
            'fieldLabel' => (string) $history->field_name,
            'actorName' => $history->changer?->name,
            'oldDisplay' => self::historyDisplay((string) $history->field_name, $history->old_value),
            'newDisplay' => self::historyDisplay((string) $history->field_name, $history->new_value),
            'changeNote' => $history->change_note !== null ? (string) $history->change_note : null,
        ])->values()->all();
    }

    /**
     * Ubah hanya format histori hasil PM yang dikenal menjadi teks Indonesia.
     * Field lain dan objek JSON asing dikembalikan apa adanya sebagai fallback,
     * tanpa pernah mengubah raw audit yang tersimpan.
     */
    private static function historyDisplay(string $fieldName, ?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return $value;
        }

        // Catatan, tanggal, status dan field non-hasil tidak boleh diparse
        // sebagai JSON hasil meski kebetulan berbentuk array/objek.
        if (! str_starts_with($fieldName, 'Hasil PM')) {
            return $value;
        }

        $decoded = json_decode($value, true);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
            return $value;
        }

        if (array_is_list($decoded)) {
            foreach ($decoded as $item) {
                if (! is_string($item) && ! is_int($item) && ! is_float($item)) {
                    return $value;
                }
            }

            $labels = array_values(array_filter(
                array_map(static fn ($item): string => trim((string) $item), $decoded),
                static fn (string $item): bool => $item !== '',
            ));

            return $labels !== [] ? implode(', ', $labels) : $value;
        }

        if (! array_key_exists('condition', $decoded) && ! array_key_exists('maintenance', $decoded)) {
            return $value;
        }

        $condition = $decoded['condition'] ?? null;
        if ($condition !== null && ! is_string($condition)) {
            return $value;
        }

        $maintenance = $decoded['maintenance'] ?? null;
        if ($maintenance !== null && ! is_array($maintenance)) {
            return $value;
        }

        $state = null;
        $actions = [];
        if (is_array($maintenance)) {
            $state = $maintenance['state'] ?? null;
            if ($state !== null && ! is_string($state)) {
                return $value;
            }

            $rawActions = $maintenance['actions'] ?? [];
            if (! is_array($rawActions)) {
                return $value;
            }
            foreach ($rawActions as $action) {
                if (! is_string($action) && ! is_int($action) && ! is_float($action)) {
                    return $value;
                }
                $label = trim((string) $action);
                if ($label !== '') {
                    $actions[] = $label;
                }
            }
        }

        $segments = [];
        if (is_string($condition) && trim($condition) !== '') {
            $segments[] = 'Condition: '.trim($condition);
        }
        if ($state === 'none') {
            $segments[] = 'Tidak ada tindakan';
        } elseif ($state === 'performed') {
            $segments[] = 'Maintenance: '.($actions !== [] ? implode(', ', $actions) : 'Tidak ada tindakan');
        }

        return $segments !== [] ? implode('; ', $segments) : $value;
    }

    /** @return array{indexUrl:string,editUrl:?string,approveUrl:?string,deleteUrl:?string} */
    private static function actions(PmExecution $execution): array
    {
        $canReview = $execution->status === 'waiting_review';

        return [
            'indexUrl' => route('pm-review.index'),
            'editUrl' => $canReview ? route('pm-review.edit', $execution->id) : null,
            'approveUrl' => $canReview ? route('pm-review.approve', $execution->id) : null,
            // Eligibility berasal dari service yang sama dengan guard DELETE.
            'deleteUrl' => app(PmReviewService::class)->canDelete($execution)
                ? route('pm-review.destroy', $execution->id)
                : null,
        ];
    }

    /** @return array<string, mixed> */
    private static function filters(array $filters): array
    {
        $sort = (string) ($filters['sort'] ?? '');

        return [
            'search' => (string) ($filters['search'] ?? ''),
            'status' => (string) ($filters['status'] ?? ''),
            'location_id' => (int) ($filters['location_id'] ?? 0),
            'location' => (string) ($filters['location'] ?? ''),
            'start_date' => (string) ($filters['start_date'] ?? ''),
            'end_date' => (string) ($filters['end_date'] ?? ''),
            'sort' => in_array($sort, ['scheduled_date', 'machine_code', 'machine_name', 'operator', 'submitted_at'], true)
                ? $sort
                : '',
            'direction' => ($filters['direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc',
        ];
    }

    /** @return array<string, mixed> */
    private static function media(PmExecutionMedia $media): array
    {
        return [
            'id' => (int) $media->id,
            'fileName' => (string) $media->file_name,
            'fileType' => (string) $media->file_type,
            'mimeType' => $media->mime_type !== null ? (string) $media->mime_type : null,
            'fileSize' => (int) $media->file_size,
            'url' => Storage::disk('public')->url((string) $media->file_path),
            'partNameSnapshot' => $media->part_name_snapshot !== null ? (string) $media->part_name_snapshot : null,
        ];
    }

    /** @return array<string, mixed>|null */
    private static function definitionContext(PmExecutionItem $item): ?array
    {
        $context = $item->definition_context_snapshot;

        return is_array($context) ? $context : null;
    }

    /** @param array<string, mixed>|null $context */
    private static function nestedDescription(?array $context, string $section): ?string
    {
        $description = $context[$section]['description'] ?? null;

        return is_string($description) ? self::trimmed($description) : null;
    }

    private static function trimmed(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
