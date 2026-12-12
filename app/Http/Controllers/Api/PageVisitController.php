<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PageVisit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PageVisitController extends Controller
{
    /**
     * Mencatat kunjungan halaman publik (misal: /, /profil, /guru, /spmb, /publikasi, /tanya-ai).
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'page_path' => ['required', 'string', 'max:255'],
            'news_id' => ['nullable', 'integer', 'exists:news,news_id'],
            'visitor_id' => ['nullable', 'string', 'max:100', 'regex:/^[a-zA-Z0-9_-]+$/'],
        ]);

        $normalizedPath = '/'.ltrim(trim($validated['page_path']), '/');
        $rawIdentifier = $validated['visitor_id']
            ?? (($request->ip() ?? 'unknown').'|'.($request->userAgent() ?? 'none'));
        $visitorHash = hash('sha256', $rawIdentifier);

        $visit = PageVisit::create([
            'news_id' => $validated['news_id'] ?? null,
            'page_path' => $normalizedPath,
            'visitor_hash' => $visitorHash,
            'visited_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'data' => $visit,
        ], 201);
    }
}
