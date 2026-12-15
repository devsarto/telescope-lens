<?php

namespace DevSarto\TelescopeLens\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use DevSarto\TelescopeLens\Support\EmbeddingAvailability;
use DevSarto\TelescopeLens\TelescopeLens;

class LensPageController extends Controller
{
    public function __invoke(Request $request): View
    {
        $telescopePath  = config('telescope.path', 'telescope');
        $lensPrefix     = config('telescope-lens.route.prefix', 'telescope-lens');

        // Determine if vector/AI search is configured so the SPA can render
        // the AI pill in a disabled state with a tooltip when not available.
        $aiAvailable = EmbeddingAvailability::configured();

        return view('telescope-lens::lens-page', [
            'telescope_path'  => '/' . ltrim($telescopePath, '/'),
            'lens_prefix'     => '/' . ltrim($lensPrefix, '/'),
            'ai_available'    => $aiAvailable,
            'issues_enabled'  => (bool) config('telescope-lens.issues.enabled', true),
            'lens_version'    => TelescopeLens::VERSION,
            // For "Assign to me": the same identity the activity history records.
            'lens_user'       => (string) (request()->user()?->email ?? request()->user()?->name ?? ''),
        ]);
    }
}
