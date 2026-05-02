<?php

namespace DevSarto\TelescopeLens\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;

class LensPageController extends Controller
{
    public function __invoke(Request $request): View
    {
        $telescopePath  = config('telescope.path', 'telescope');
        $sartoPrefix    = config('telescope-lens.route.prefix', 'telescope-lens');

        // Determine if vector/AI search is configured so the SPA can render
        // the AI pill in a disabled state with a tooltip when not available.
        $embeddingProvider = config('telescope-lens.embedding.provider', 'auto');
        $vectorStore       = config('telescope-lens.vector_store', 'qdrant');
        $aiAvailable       = $embeddingProvider !== 'none' && $embeddingProvider !== '';

        return view('telescope-lens::sarto-page', [
            'telescope_path'  => '/' . ltrim($telescopePath, '/'),
            'sarto_prefix'    => '/' . ltrim($sartoPrefix, '/'),
            'ai_available'    => $aiAvailable,
        ]);
    }
}
