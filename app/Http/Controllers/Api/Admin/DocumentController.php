<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:pdf', 'extensions:pdf', 'max:10240']]);

        $name = Str::uuid().'.pdf';
        $file = $request->file('file');
        if (! $file->storeAs('site-documents', $name, 'local')) {
            return response()->json([
                'success' => false,
                'message' => 'Dokumen belum dapat disimpan.',
            ], 500);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'path' => route('site-document.download', ['document' => $name], absolute: false),
                'name' => $file->getClientOriginalName(),
            ],
        ], 201);
    }

    public function download(string $document): StreamedResponse
    {
        $disk = Storage::disk('local');
        $path = 'site-documents/'.$document;
        abort_unless($disk->exists($path), 404);

        return $disk->download($path, 'dokumen-sekolah.pdf', [
            'Content-Type' => 'application/pdf',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
