<?php

use App\Http\Controllers\Api\Admin\DocumentController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/documents/{document}', [DocumentController::class, 'download'])
    ->where('document', '[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\.pdf')
    ->withoutMiddleware('web')
    ->name('site-document.download');

// Melayani file gambar hasil kompresi WebP dari storage publik agar langsung tampil di halaman publik
// meskipun perintah `php artisan storage:link` belum dijalankan di komputer lokal.
Route::get('/storage/{path}', function (string $path) {
    if (! Storage::disk('public')->exists($path)) {
        abort(404);
    }

    $headers = [
        'Cache-Control' => 'public, max-age=31536000',
        'Access-Control-Allow-Origin' => '*',
    ];

    if (str_ends_with(strtolower($path), '.webp')) {
        $headers['Content-Type'] = 'image/webp';
    }

    return Storage::disk('public')->response($path, null, $headers);
})->where('path', '.*')->withoutMiddleware('web')->name('storage.local');
