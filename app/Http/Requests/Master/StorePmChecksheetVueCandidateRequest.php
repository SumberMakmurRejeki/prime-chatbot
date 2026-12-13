<?php

namespace App\Http\Requests\Master;

class StorePmChecksheetVueCandidateRequest extends StorePmChecksheetRequest
{
    protected $redirectRoute = 'master-checksheet.create';

    // Hanya kandidat Vue yang boleh menulis Standard contextual; form Blade
    // tetap memakai kontrak Action legacy.
    protected function supportsContextualStandards(): bool
    {
        return in_array(config('app.env'), ['local', 'testing', 'qa'], true);
    }

    protected function requiresActiveActionIds(): bool
    {
        return true;
    }
}
