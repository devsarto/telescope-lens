<?php

namespace ShehabEltawel\TelescopeAI\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use ShehabEltawel\TelescopeAI\Services\LLMAdapter;
use ShehabEltawel\TelescopeAI\Services\QdrantService;

class SearchController extends Controller
{
    /**
     * Search Telescope entries using LLM and Qdrant.
     *
     * @param Request $request
     * @param LLMAdapter $llm
     * @param QdrantService $qdrant
     * @return JsonResponse
     */
    public function __construct()
    {
        $this->middleware('auth'); // Use your preferred guard if needed
    }

    public function search(Request $request, LLMAdapter $llm, QdrantService $qdrant): JsonResponse
    {
        $ip = $request->ip();
        $key = 'telescope-ai:search:' . $ip;
        if (!RateLimiter::attempt($key, 100, fn () => true, 60)) {
            return response()->json(['error' => 'Rate limit exceeded'], 429);
        }

        $query = $request->query('q');
        if (!$query) {
            return response()->json(['error' => 'Missing query'], 400);
        }

        $filters = $llm->queryToFilters($query);
        try {
            $uuids = $qdrant->search([], $filters); // []: vector not used for pure filter
            if (empty($uuids)) {
                return response()->json([]);
            }
            $entries = DB::table('telescope_entries')->whereIn('uuid', $uuids)->get();
            return response()->json($entries);
        } catch (\Throwable $e) {
            // Fallback to SQL search
            $sql = DB::table('telescope_entries');
            foreach ($filters as $k => $v) {
                $sql->where($k, $v);
            }
            $entries = $sql->limit(10)->get();
            return response()->json($entries);
        }
    }
}
