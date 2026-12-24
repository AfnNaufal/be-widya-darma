<?php

namespace App\Services;

class SpmbStatusService
{
    public const CONFIRM = 'Jadwal perlu konfirmasi';

    private const OPEN = ['aktif', 'buka', 'dibuka', 'sedang dibuka', 'pendaftaran dibuka', 'pendaftaran sedang dibuka', 'sedang berjalan', 'open'];

    private function day(string $text, string $defaultYear): ?string
    {
        if (! preg_match('/^(\d{1,2})\s+([a-z]+)(?:\s+(\d{4}))?$/i', trim($text), $parts)) {
            return null;
        }
        $months = ['jan', 'feb', 'mar', 'apr', 'mei', 'jun', 'jul', 'agu', 'sep', 'okt', 'nov', 'des'];
        $index = array_search(substr(strtolower($parts[2]), 0, 3), $months, true);
        $year = (int) ($parts[3] ?? $defaultYear);
        if ($index === false || ! checkdate($index + 1, (int) $parts[1], $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $index + 1, $parts[1]);
    }

    public function range(string $period): ?array
    {
        $dates = preg_split('/\s*[-\x{2013}\x{2014}]\s*/u', trim($period));
        if (! $dates || count($dates) > 2) {
            return null;
        }
        $end = $this->day(end($dates), '');
        $start = $end ? $this->day($dates[0], substr($end, 0, 4)) : null;

        return $start && $start <= $end ? [$start, $end] : null;
    }

    public function resolve(array $content): string
    {
        $raw = $content[SiteContentService::SPMB_STATUS] ?? '';
        $status = is_string($raw) ? strtolower(trim($raw, " .!\t\n\r")) : '';
        $year = $content[SiteContentService::SPMB_YEAR] ?? '';
        $waves = $content[SiteContentService::SPMB_SCHEDULE] ?? [];
        $open = in_array($status, self::OPEN, true);
        if (! is_array($waves) || ! is_string($year) || ! preg_match('~^\d{4}/\d{4}$~D', $year)) {
            return self::CONFIRM;
        }
        $today = now('Asia/Jakarta')->toDateString();
        $active = false;
        foreach ($waves as $wave) {
            $wave = (array) $wave;
            if (! is_string($wave['status'] ?? null) || ! is_string($wave['date'] ?? null)) {
                return self::CONFIRM;
            }
            $state = strtolower(trim($wave['status'], " .!\t\n\r"));
            $range = $this->range($wave['date']);
            if (! $range || array_diff([substr($range[0], 0, 4), substr($range[1], 0, 4)], explode('/', $year))) {
                return self::CONFIRM;
            }
            if (in_array($state, self::OPEN, true)) {
                if (! $open || $today < $range[0] || $today > $range[1]) {
                    return self::CONFIRM;
                }
                $active = true;
            } elseif ($state === 'segera dibuka') {
                if ($today >= $range[0]) {
                    return self::CONFIRM;
                }
            } elseif ($state !== 'ditutup') {
                return self::CONFIRM;
            }
        }
        if ($open) {
            return $active ? 'Buka' : self::CONFIRM;
        }

        return in_array($status, ['ditutup', 'segera dibuka'], true) ? trim($raw) : self::CONFIRM;
    }
}
