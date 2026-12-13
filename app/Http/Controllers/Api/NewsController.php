<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\News;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NewsController extends Controller
{
    /**
     * Mengambil daftar berita / kegiatan publik terbaru.
     * Mendukung filter ?category= (misal: Berita, Jurnal, Karya, Prestasi, Ekstrakurikuler).
     */
    public function index(Request $request): JsonResponse
    {
        $query = News::with(['galleries' => fn ($q) => $q->orderBy('sort_order')])
            ->withCount('visits')
            ->published();

        if ($request->filled('category') && strtolower((string) $request->query('category')) !== 'semua') {
            $query->where('category', $request->string('category'));
        }

        $news = $query->orderByDesc('published_at')
            ->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 12));

        return response()->json([
            'success' => true,
            'data' => $news,
        ]);
    }

    /**
     * Mengambil detail satu berita / kegiatan berdasarkan slug.
     */
    public function show(string $slug): JsonResponse
    {
        $news = News::with(['galleries' => fn ($q) => $q->orderBy('sort_order')])
            ->withCount('visits')
            ->published()
            ->where('slug', $slug)
            ->firstOrFail();

        return response()->json([
            'success' => true,
            'data' => $news,
        ]);
    }
}
