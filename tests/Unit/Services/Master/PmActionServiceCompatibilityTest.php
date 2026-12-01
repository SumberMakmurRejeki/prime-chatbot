<?php

namespace Tests\Unit\Services\Master;

use App\Services\Auth\ActivityLogService;
use App\Services\Master\PmActionService;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Kontrak kompatibilitas pilihan Action multiple terhadap snapshot beku.
 *
 * Test ini melindungi caller Master Checksheet, PM Executor dan PM Review:
 * identitas dinormalisasi sebelum dibandingkan, dan teks yang dikembalikan
 * selalu berasal dari snapshot sehingga perubahan katalog tidak mengubah histori.
 */
class PmActionServiceCompatibilityTest extends TestCase
{
    private PmActionService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new PmActionService($this->createStub(ActivityLogService::class));
    }

    public function test_normalized_duplicate_labels_are_rejected(): void
    {
        $this->assertFalse($this->service->hasUniqueLabelIdentities(['Ganti Oli', '  ganti   oli ']));
        $this->assertFalse($this->service->hasUniqueLabelIdentities(['OK', 'OK']));
    }

    public function test_unique_and_empty_label_lists_are_evaluated_without_side_effects(): void
    {
        $this->assertTrue($this->service->hasUniqueLabelIdentities([]));
        $this->assertTrue($this->service->hasUniqueLabelIdentities(['OK', 'NG', 'GANTI OLI']));
        $this->assertFalse($this->service->hasUniqueLabelIdentities(['']));
    }

    public function test_non_string_label_is_rejected_instead_of_coerced(): void
    {
        $this->assertFalse($this->service->hasUniqueLabelIdentities(['OK', 42]));
    }

    public function test_frozen_choices_are_ordered_by_snapshot_position_not_submission_order(): void
    {
        $rows = $this->service->resolveFrozenChoices(
            ['OK', 'TAMBAH OLI', 'LUBRIKASI'],
            ['lubrikasi', 'ok'],
            'execution_action.7',
        );

        $this->assertSame(
            [
                [
                    'selected_label_snapshot' => 'OK',
                    'selected_label_identity_hash' => hash('sha256', 'OK'),
                    'option_position_snapshot' => 1,
                ],
                [
                    'selected_label_snapshot' => 'LUBRIKASI',
                    'selected_label_identity_hash' => hash('sha256', 'LUBRIKASI'),
                    'option_position_snapshot' => 3,
                ],
            ],
            $rows,
        );
    }

    public function test_returned_labels_keep_frozen_text_when_catalog_changes(): void
    {
        $rows = $this->service->resolveFrozenChoices(['Ganti Oli'], ['GANTI OLI'], 'items.3.action_value');

        $this->assertSame('Ganti Oli', $rows[0]['selected_label_snapshot']);
        $this->assertSame(hash('sha256', 'GANTI OLI'), $rows[0]['selected_label_identity_hash']);
        $this->assertSame(1, $rows[0]['option_position_snapshot']);
    }

    public function test_ambiguous_frozen_snapshot_rejects_the_duplicated_identity(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('tidak unik atau tidak ada dalam snapshot');

        $this->service->resolveFrozenChoices(['OK', 'OK', 'NG'], ['OK'], 'execution_action.9');
    }

    public function test_unknown_duplicate_or_empty_submission_produces_validation_errors(): void
    {
        $cases = [
            [[], 'Action multiple memerlukan array pilihan tidak kosong.'],
            [['ASING'], 'Pilihan Action multiple tidak unik atau tidak ada dalam snapshot.'],
            [['OK', 'ok'], 'Pilihan Action multiple tidak unik atau tidak ada dalam snapshot.'],
            [[''], 'Pilihan Action multiple tidak valid.'],
            [[null], 'Pilihan Action multiple tidak valid.'],
        ];

        foreach ($cases as [$submitted, $message]) {
            try {
                $this->service->resolveFrozenChoices(['OK', 'NG'], $submitted, 'execution_action.4');
                $this->fail('Pilihan tidak valid seharusnya ditolak: '.json_encode($submitted));
            } catch (ValidationException $exception) {
                $this->assertSame($message, $exception->validator->errors()->first('execution_action.4'));
            }
        }
    }

    public function test_non_array_submission_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Action multiple memerlukan array pilihan tidak kosong.');

        $this->service->resolveFrozenChoices(['OK'], 'OK', 'items.1.action_value');
    }
}
