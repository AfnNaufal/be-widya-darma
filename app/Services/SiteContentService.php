<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class SiteContentService
{
    public const SPMB_YEAR = 'spmb.period.year';

    public const SPMB_STATUS = 'spmb.period.status';

    public const SPMB_WAVE = 'spmb.period.wave';

    public const EDITABLE_KEYS = [
        self::SPMB_YEAR,
        self::SPMB_STATUS,
        self::SPMB_WAVE,
        'spmb.hero.customTitle',
        'spmb.hero.subtitle',
        'spmb.fees.registration',
        'spmb.help.whatsapp',
        'spmb.help.email',
        'spmb.documents.brochure',
        'spmb.documents.url',
        'spmb.documents.brochureName',
        'spmb.documents.brochureDate',
        'spmb.schedule.rows',
        'spmb.requirements.items',
        'spmb.workflow.steps',
        'publikasi.collage.layout',
        'publikasi.collage.overrides',
        'announcement.popup',
    ];

    public const SCHOOL_NAME = 'SMA Widya Darma';

    /** @return array{address: string, email: string, whatsapp: string} */
    public function schoolContact(): array
    {
        return [
            'address' => 'Jl. Ketintang No. 147-151, Surabaya',
            'email' => 'smawdsby@gmail.com',
            'whatsapp' => '085921095353',
        ];
    }

    /**
     * @param  list<string>|null  $keys
     * @return array<string, mixed>
     */
    public function get(?array $keys = null): array
    {
        $allowed = $keys === null ? self::EDITABLE_KEYS : array_intersect(self::EDITABLE_KEYS, $keys);

        return DB::table('site_content')
            ->whereIn('key', $allowed)
            ->pluck('value', 'key')
            ->filter(fn (string $value, string $key): bool => in_array($key, $allowed, true))
            ->map(fn (string $value) => json_decode($value, flags: JSON_THROW_ON_ERROR))
            ->all();
    }
}
