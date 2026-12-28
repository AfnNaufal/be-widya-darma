<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SiteContentRequest;
use App\Services\SiteContentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class SiteContentController extends Controller
{
    public function __construct(private readonly SiteContentService $siteContent) {}

    public function show(): JsonResponse
    {
        $data = request()->is('api/admin/*') ? $this->siteContent->get() : $this->siteContent->published();
        if (request()->boolean('include_profile')) {
            $data[SiteContentService::VISION] ??= $this->siteContent->vision();
            $data['profile.mission.points'] = $this->siteContent->missionPoints();
        }

        return response()->json([
            'success' => true,
            'data' => (object) $data,
        ]);
    }

    public function update(SiteContentRequest $request): JsonResponse
    {
        $entries = $request->entries();
        ksort($entries);

        DB::transaction(function () use ($entries) {
            $rows = [];
            $resetKeys = [];
            $now = now();

            foreach ($entries as $key => $value) {
                if ($value === null) {
                    $resetKeys[] = $key;

                    continue;
                }

                if ($key === SiteContentService::SPMB_SCHEDULE) {
                    $value = SiteContentService::withoutWaveDiscounts($value);
                }

                $rows[] = [
                    'key' => $key,
                    'value' => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if ($resetKeys !== []) {
                DB::table('site_content')->whereIn('key', $resetKeys)->delete();
            }

            if ($rows !== []) {
                DB::table('site_content')->upsert($rows, 'key', ['value', 'updated_at']);
            }
        }, attempts: 3);

        $this->siteContent->clearCache();

        return $this->show();
    }
}
