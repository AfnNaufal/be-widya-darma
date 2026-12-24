<?php

namespace App\Http\Requests\Admin;

use App\Services\SiteContentService;
use App\Services\SpmbStatusService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use JsonException;
use stdClass;

class SiteContentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return ['entries' => ['present', 'array', 'max:300']];
    }

    /**
     * Read the JSON values without converting blank strings to null or objects to arrays.
     *
     * @return array<string, mixed>
     */
    public function entries(): array
    {
        $body = $this->getContent();

        if (! $this->isJson() || strlen($body) > 1_000_000) {
            return [];
        }

        try {
            $decoded = json_decode($body, depth: 12, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return ($decoded->entries ?? null) instanceof stdClass ? (array) $decoded->entries : [];
    }

    /** @return array<int, callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $entries = $this->entries();

                if ($entries === []) {
                    $validator->errors()->add('entries', 'Kirim sedikitnya satu isian konten dalam bentuk objek JSON yang valid.');

                    return;
                }

                foreach ($entries as $key => $value) {
                    if (! in_array($key, SiteContentService::EDITABLE_KEYS, true) || ! $this->validValue($value)) {
                        $validator->errors()->add('entries', 'Kode atau nilai isian konten tidak valid. Periksa ukuran dan struktur isian.');

                        return;
                    }
                }

                foreach (['spmb.documents.label', 'spmb.documents.title', 'spmb.documents.intro'] as $key) {
                    if (isset($entries[$key]) && ! is_string($entries[$key])) {
                        $validator->errors()->add('entries', 'Isi label, judul, dan pengantar dokumen dengan teks.');

                        return;
                    }
                }

                $vision = $entries[SiteContentService::VISION] ?? null;
                if ($vision !== null && (! is_string($vision) || trim($vision) === '' || mb_strlen($vision) > 500 || strip_tags($vision) !== $vision)) {
                    $validator->errors()->add('entries', 'Isi visi dengan teks biasa sepanjang 1 sampai 500 karakter.');

                    return;
                }

                $periodKeys = [SiteContentService::SPMB_YEAR, SiteContentService::SPMB_STATUS, SiteContentService::SPMB_SCHEDULE];
                if (array_intersect($periodKeys, array_keys($entries))) {
                    $combined = array_replace(app(SiteContentService::class)->get($periodKeys), $entries);
                    if (isset($combined[SiteContentService::SPMB_STATUS]) && app(SpmbStatusService::class)->resolve($combined) === SpmbStatusService::CONFIRM) {
                        $validator->errors()->add('entries', 'Periksa status, tahun ajaran dan gelombang. Gunakan periode seperti 01 Jan 2027 - 28 Feb 2027. Gelombang aktif harus mencakup hari ini.');

                        return;
                    }
                }

                $requirements = $entries['spmb.requirements.items'] ?? [];
                if (! is_array($requirements) || ! array_is_list($requirements) || array_filter($requirements, SiteContentService::validRequirement(...)) !== $requirements) {
                    $validator->errors()->add('entries', 'Isi persyaratan dengan teks resmi atau hapus baris yang kosong.');

                    return;
                }

                $documents = $entries[SiteContentService::SPMB_DOCUMENTS] ?? [];
                if (! is_array($documents) || ! array_is_list($documents)
                    || count(array_filter($documents, fn (mixed $item): bool => is_string($item) && trim($item) !== '')) !== count($documents)) {
                    $validator->errors()->add('entries', 'Isi setiap berkas pendaftaran dengan teks yang tidak kosong.');

                    return;
                }

                $headlinePhoto = $entries['spmb.hero.inlineImage'] ?? '';
                if (! is_string($headlinePhoto) || ($headlinePhoto !== '' && ! preg_match(
                    '~^/storage/site-content/[a-z0-9-]+\.webp$~iD', $headlinePhoto,
                ))) {
                    $validator->errors()->add('entries', 'Pilih foto judul SPMB yang telah diunggah.');
                }

                $photoAfterWord = $entries['spmb.hero.inlineAfterWord'] ?? 0;
                if (! is_int($photoAfterWord) || $photoAfterWord < 0) {
                    $validator->errors()->add('entries', 'Pilih posisi foto yang valid di judul SPMB.');
                }

                $announcement = $entries['announcement.popup'] ?? null;
                if ($announcement !== null && ! $this->validAnnouncement($announcement)) {
                    $validator->errors()->add('entries', 'Pengaturan pengumuman tidak valid. Periksa gambar, tautan, dan statusnya.');
                }
            },
        ];
    }

    private function validAnnouncement(mixed $value): bool
    {
        if (! $value instanceof stdClass
            || ! is_bool($value->enabled ?? null)
            || ! is_string($value->image ?? null)
            || ! is_string($value->link ?? null)
            || ! is_string($value->description ?? null)) {
            return false;
        }

        $image = $value->image;
        $link = $value->link;
        $validLink = $link === '' || (
            ! preg_match('/[\x00-\x20\\\\]/', $link)
            && (preg_match('~^/(?!/)~', $link)
                || (preg_match('~^https?://~i', $link) && filter_var($link, FILTER_VALIDATE_URL)))
        );

        return mb_strlen($value->description) <= 300
            && strlen($link) <= 2048
            && $validLink
            && ($image !== ''
                ? preg_match('~^/storage/announcements/[a-z0-9-]+\.webp$~iD', $image) === 1
                : ! $value->enabled);
    }

    private function validKey(int|string $key): bool
    {
        return is_string($key)
            && strlen($key) <= 160
            && preg_match('/^[a-z][a-z0-9_-]*(?:\.[a-z0-9_-]+)*$/iD', $key) === 1
            && array_intersect(explode('.', strtolower($key)), ['__proto__', 'constructor', 'prototype']) === [];
    }

    private function validValue(mixed $value): bool
    {
        if (is_float($value)) {
            return is_finite($value);
        }

        if (is_string($value)) {
            return mb_strlen($value) <= 25_000;
        }

        if (is_array($value) || $value instanceof stdClass) {
            $children = (array) $value;
            if (count($children) > 300) {
                return false;
            }

            foreach ($children as $key => $child) {
                if (($value instanceof stdClass && ! $this->validKey($key)) || ! $this->validValue($child)) {
                    return false;
                }
            }
        }

        return true;
    }
}
