<?php

namespace App\Providers;

use App\Models\Extracurricular;
use App\Models\Gallery;
use App\Models\KnowledgeBase;
use App\Models\News;
use App\Models\Program;
use App\Models\SchoolProfile;
use App\Models\Spmb;
use App\Models\Teacher;
use App\Observers\ActivityLogObserver;
use App\Services\ImageUploadService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Rate limiter khusus untuk AI Chatbot (NFR-04 & Security Hardening: Anti-Spoofing via IP)
        RateLimiter::for('chatbot', function (Request $request) {
            $tooManyRequests = function (Request $request, array $headers) {
                return response()->json([
                    'success' => false,
                    'message' => 'Terlalu banyak permintaan chat dalam waktu singkat. Silakan tunggu sebentar sebelum mengirim pesan kembali.',
                ], 429, $headers);
            };
            $limits = [Limit::perMinute(60)->by('chat:'.$request->ip())->response($tooManyRequests)];
            if ($request->routeIs('chat.start')) {
                $limits[] = Limit::perMinute(10)->by('start:'.$request->ip())->response($tooManyRequests);
            }

            return $limits;
        });

        foreach ([
            SchoolProfile::class,
            Program::class,
            Extracurricular::class,
            Spmb::class,
            News::class,
            Gallery::class,
            KnowledgeBase::class,
            Teacher::class,
        ] as $loggedModel) {
            $loggedModel::observe(ActivityLogObserver::class);
        }

        $mediaColumns = [
            SchoolProfile::class => 'logo_url',
            Program::class => 'image_url',
            Extracurricular::class => 'image_url',
            Spmb::class => 'brochure_url',
            News::class => 'image_url',
            Gallery::class => 'image_url',
            Teacher::class => 'image',
        ];

        foreach ($mediaColumns as $mediaModel => $column) {
            $mediaModel::updated(function (Model $model) use ($column) {
                if ($model->wasChanged($column)) {
                    app(ImageUploadService::class)->deleteStoredImageWhenUnused($model->getRawOriginal($column));
                }
            });

            $mediaModel::deleted(function (Model $model) use ($column) {
                app(ImageUploadService::class)->deleteStoredImageWhenUnused($model->getAttribute($column));
            });
        }
    }
}
