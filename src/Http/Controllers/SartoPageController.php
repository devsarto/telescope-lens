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

        return view('telescope-sarto::sarto-page', [
            'telescope_path'  => '/' . ltrim($telescopePath, '/'),
            'sarto_prefix'    => '/' . ltrim($sartoPrefix, '/'),
        ]);
    }
}
