<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class SiteContentService
{
    public const SPMB_YEAR = 'spmb.period.year';

    public const SPMB_STATUS = 'spmb.period.status';

    public const SPMB_WAVE = 'spmb.period.wave';

    /** @return array{address: string, email: string, whatsapp: string} */
    public function schoolContact(): array
    {
        $content = $this->get(['contact.address', 'contact.email', 'contact.whatsapp']);
        $values = array_filter($content, fn ($value) => is_string($value) && trim($value) !== '');

        return [
            'address' => $values['contact.address'] ?? 'Jl. Ketintang No. 147-151, Surabaya',
            'email' => $values['contact.email'] ?? 'smawdsby@gmail.com',
            'whatsapp' => $values['contact.whatsapp'] ?? '085921095353',
        ];
    }

    /**
     * @param  list<string>|null  $keys
     * @return array<string, mixed>
     */
    public function get(?array $keys = null): array
    {
        return DB::table('site_content')
            ->when($keys !== null, fn ($query) => $query->whereIn('key', $keys))
            ->pluck('value', 'key')
            ->map(fn (string $value) => json_decode($value, flags: JSON_THROW_ON_ERROR))
            ->all();
    }
}
