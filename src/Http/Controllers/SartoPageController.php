<?php

namespace DevSarto\TelescopeSarto\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;

class SartoPageController extends Controller
{
    public function __invoke(Request $request): View
    {
        $telescopePath  = config('telescope.path', 'telescope');
        $sartoPrefix    = config('telescope-sarto.route.prefix', 'telescope-sarto');

        // Determine if vector/AI search is configured so the SPA can render
        // the AI pill in a disabled state with a tooltip when not available.
        $embeddingProvider = config('telescope-sarto.embedding.provider', 'auto');
        $vectorStore       = config('telescope-sarto.vector_store', 'qdrant');
        $aiAvailable       = $embeddingProvider !== 'none' && $embeddingProvider !== '';

        return view('telescope-sarto::sarto-page', [
            'telescope_path'  => '/' . ltrim($telescopePath, '/'),
            'sarto_prefix'    => '/' . ltrim($sartoPrefix, '/'),
            'ai_available'    => $aiAvailable,
        ]);
    }
}
