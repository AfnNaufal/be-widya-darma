<?php

namespace App\Services;

use App\Models\SchoolProfile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SiteContentService
{
    public const CACHE_KEY = 'site_content.all';

    private const DEFAULT_VISION = 'Unggul dalam kepribadian optimal dalam intelektual';

    /** @var array{address: string, email: string, whatsapp: string} */
    private const DEFAULT_CONTACT = [
        'address' => 'Jl. Ketintang No. 147-151, Surabaya',
        'email' => 'smawdsby@gmail.com',
        'whatsapp' => '085921095353',
    ];

    public const SPMB_YEAR = 'spmb.period.year';

    public const SPMB_STATUS = 'spmb.period.status';

    public const SPMB_WAVE = 'spmb.period.wave';

    public const SPMB_SCHEDULE = 'spmb.schedule.rows';

    public const SPMB_DOCUMENTS = 'spmb.documents.items';

    public const VISION = 'profile.vision.quote';

    public const MISSION = [
        ['title' => 'Pembelajaran aktif', 'description' => 'Menyelenggarakan proses pembelajaran yang aktif, efektif dan efisien, serta menyenangkan.'],
        ['title' => 'Pembentukan karakter', 'description' => 'Menanamkan nilai tanggung jawab, disiplin, jujur dan religius.'],
        ['title' => 'Bimbingan dan pendampingan', 'description' => 'Melaksanakan bimbingan dan pendampingan secara efektif dan efisien.'],
        ['title' => 'Pengembangan potensi siswa', 'description' => 'Membantu siswa untuk mengenali potensi dirinya sehingga dapat berkembang secara optimal.'],
    ];

    public function vision(): string
    {
        $siteVision = $this->get([self::VISION])[self::VISION] ?? null;
        if (is_string($siteVision) && trim($siteVision) !== '') {
            return trim($siteVision);
        }

        $profileVision = SchoolProfile::query()->value('vision');
        if (is_string($profileVision) && trim($profileVision) !== '') {
            return trim($profileVision);
        }

        return self::DEFAULT_VISION;
    }

    /** @return list<array{title: string, description: string}> */
    public function missionPoints(): array
    {
        $profileMission = SchoolProfile::query()->value('mission');
        if (! is_string($profileMission) || trim($profileMission) === '') {
            return self::MISSION;
        }

        $lines = preg_split('/\R+/u', trim($profileMission)) ?: [];
        $points = [];

        foreach ($lines as $line) {
            $cleaned = trim((string) preg_replace('/^(?:\d+[\.\)]\s*|[-•*]\s*)/u', '', trim($line)));
            if ($cleaned !== '') {
                $points[] = [
                    'title' => 'Misi '.(count($points) + 1),
                    'description' => $cleaned,
                ];
            }
        }

        return $points !== [] ? $points : self::MISSION;
    }

    public const EDITABLE_KEYS = [
        self::VISION,
        self::SPMB_YEAR,
        self::SPMB_STATUS,
        self::SPMB_WAVE,
        'spmb.hero.customTitle',
        'spmb.hero.inlineImage',
        'spmb.hero.inlineAfterWord',
        'spmb.hero.subtitle',
        'spmb.help.whatsapp',
        'spmb.help.email',
        'spmb.documents.label',
        'spmb.documents.title',
        'spmb.documents.intro',
        self::SPMB_DOCUMENTS,
        'spmb.documents.brochure',
        'spmb.documents.url',
        'spmb.documents.brochureName',
        'spmb.documents.brochureDate',
        self::SPMB_SCHEDULE,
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
        $profile = SchoolProfile::query()->first(['address', 'email', 'phone']);

        return [
            'address' => filled($profile?->address) ? trim((string) $profile->address) : self::DEFAULT_CONTACT['address'],
            'email' => filled($profile?->email) ? trim((string) $profile->email) : self::DEFAULT_CONTACT['email'],
            'whatsapp' => filled($profile?->phone) ? trim((string) $profile->phone) : self::DEFAULT_CONTACT['whatsapp'],
        ];
    }

    public function clearCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * @param  list<string>|null  $keys
     * @return array<string, mixed>
     */
    public function get(?array $keys = null): array
    {
        $all = Cache::remember(self::CACHE_KEY, now()->addMinutes(10), function (): array {
            return DB::table('site_content')
                ->whereIn('key', self::EDITABLE_KEYS)
                ->pluck('value', 'key')
                ->filter(fn (string $value, string $key): bool => in_array($key, self::EDITABLE_KEYS, true))
                ->map(function (string $value, string $key): mixed {
                    $decoded = json_decode($value, flags: JSON_THROW_ON_ERROR);

                    return $key === self::SPMB_SCHEDULE ? self::withoutWaveDiscounts($decoded) : $decoded;
                })
                ->all();
        });

        if ($keys === null) {
            return $all;
        }

        $allowed = array_flip(array_intersect(self::EDITABLE_KEYS, $keys));

        return array_intersect_key($all, $allowed);
    }

    public static function validRequirement(mixed $item): bool
    {
        return is_string($item) && trim($item) !== '' && ! preg_match('/^(?:w{2,}|lorem ipsum.*)$/iu', trim($item));
    }

    public function published(): array
    {
        $data = $this->get();
        $key = 'spmb.requirements.items';
        if (array_key_exists($key, $data)) {
            $data[$key] = array_values(array_map('trim', array_filter((array) $data[$key], self::validRequirement(...))));
        }
        if (isset($data[self::SPMB_STATUS]) || isset($data[self::SPMB_SCHEDULE])) {
            $data[self::SPMB_STATUS] = app(SpmbStatusService::class)->resolve($data);
            if ($data[self::SPMB_STATUS] === SpmbStatusService::CONFIRM) {
                unset($data[self::SPMB_WAVE]);
            }
        }

        return $data;
    }

    public static function withoutWaveDiscounts(mixed $waves): mixed
    {
        if (! is_array($waves)) {
            return $waves;
        }

        return array_map(function (mixed $wave): mixed {
            if ($wave instanceof \stdClass) {
                $wave = clone $wave;
                unset($wave->discount);
            } elseif (is_array($wave)) {
                unset($wave['discount']);
            }

            return $wave;
        }, $waves);
    }
}
