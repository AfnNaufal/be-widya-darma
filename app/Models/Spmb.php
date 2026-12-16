<?php

namespace App\Models;

use App\Services\SiteContentService;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Spmb extends Model
{
    use HasFactory;

    protected $table = 'spmb';

    protected $primaryKey = 'spmb_id';

    protected $fillable = [
        'admin_id',
        'academic_year',
        'status_label',
        'headline',
        'subheadline',
        'contact_phone',
        'contact_email',
        'brochure_url',
        'brochure_file_name',
        'brochure_uploaded_at',
        'description',
        'requirements',
        'schedule',
        'waves',
        'steps',
        'faq',
        'start_date',
        'end_date',
        'is_active',
    ];

    protected $hidden = ['registration_fee', 'legacy_registration_fee'];

    protected function waves(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => SiteContentService::withoutWaveDiscounts($this->fromJson($value)),
            set: fn (?array $value) => $value === null ? null : $this->castAttributeAsJson(
                'waves', SiteContentService::withoutWaveDiscounts($value),
            ),
        );
    }

    protected function faq(): Attribute
    {
        return Attribute::make(
            get: function (?string $value): ?array {
                $items = $this->fromJson($value);

                if ($items === null) {
                    return null;
                }

                return array_values(array_filter($items, fn ($item): bool => ! preg_match(
                    '/\b(?:biaya|beasiswa|diskon|spp|uang pangkal|uang gedung)\b/iu',
                    (string) ($item['question'] ?? ''),
                )));
            },
            set: fn (?array $value) => $value === null ? null : $this->castAttributeAsJson('faq', $value),
        );
    }

    protected function casts(): array
    {
        return [
            'steps' => 'array',
            'start_date' => 'date',
            'end_date' => 'date',
            'is_active' => 'boolean',
        ];
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'admin_id', 'admin_id');
    }
}
