<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Http\Requests\Master\StorePmActionPresetRequest;
use App\Http\Requests\Master\UpdatePmActionPresetRequest;
use App\Models\PmActionPreset;
use App\Services\Master\PmActionPresetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PmActionPresetController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $presets = PmActionPreset::query()
            ->with(['actions' => fn ($query) => $query->orderByPivot('position')])
            ->when($request->boolean('condition_only'), fn ($query) => $query->where('is_active', true)
                ->whereHas('actions', fn ($actions) => $actions->where('pm_actions.category', 'condition'))
                ->whereDoesntHave('actions', fn ($actions) => $actions->where('pm_actions.category', '!=', 'condition')))
            ->when($request->filled('search'), fn ($query) => $query->where('preset_name', 'like', '%'.$request->string('search').'%'))
            // preset_name sudah unik; id menjadi tie-breaker deterministik bila keunikan itu kelak dilonggarkan.
            ->orderBy('preset_name')
            ->orderBy('id')
            // Halaman Preset memakai parameter sendiri agar independen dari `page` Daftar Action.
            ->paginate(10, ['*'], 'preset_page')
            ->through(fn (PmActionPreset $preset): array => [
                'id' => $preset->id,
                'preset_name' => $preset->preset_name,
                'description' => $preset->description,
                'is_active' => (bool) $preset->is_active,
                'actions' => $preset->actions->map(fn ($action): array => [
                    'id' => $action->id,
                    'action_label' => $action->action_label,
                    'category' => $action->category,
                    'semantic_code' => $action->pivot->semantic_code,
                    'is_active' => (bool) $action->is_active,
                ])->all(),
            ]);

        return response()->json($presets);
    }

    public function store(StorePmActionPresetRequest $request, PmActionPresetService $service): RedirectResponse
    {
        $service->create($request, $request->validated());

        return back()->with('flash_success', 'Preset Action berhasil dibuat.');
    }

    public function update(UpdatePmActionPresetRequest $request, PmActionPreset $preset, PmActionPresetService $service): RedirectResponse
    {
        $service->update($request, $preset, $request->validated());

        return back()->with('flash_success', 'Preset Action berhasil diperbarui.');
    }

    public function toggle(Request $request, PmActionPreset $preset, PmActionPresetService $service): RedirectResponse
    {
        try {
            $service->toggle($request, $preset);
        } catch (ValidationException $exception) {
            return back()->with('flash_error', $exception->getMessage())->withErrors($exception->errors());
        }

        return back()->with('flash_success', 'Status Preset Action berhasil diperbarui.');
    }
}
