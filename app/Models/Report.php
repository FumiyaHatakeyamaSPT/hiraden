<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Report extends Model
{
    use HasFactory,HasUuids;

    protected $fillable = ['id', 'customer_id', 'kind', 'date', 'fields', 'snapshot', 'complete', 'updated_by'];

    protected function casts(): array
    {
        return [
            'fields' => 'array',
            'snapshot' => 'array',
            'complete' => 'boolean',
            'copied' => 'boolean',
            'parent_archived' => 'boolean',
            'archived_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::saving(function (Report $report): void {
            if (isset($report->kind, $report->snapshot)) {
                $report->snapshot = ReportSnapshot::forDocument($report->kind, $report->snapshot);
            }
        });
    }

    public function attributesToArray(): array
    {
        $attributes = parent::attributesToArray();
        if (isset($attributes['snapshot'])) {
            $attributes['snapshot'] = ReportSnapshot::forDocument($attributes['kind'] ?? '', $attributes['snapshot']);
        }

        return $attributes;
    }

    public static function kinds(): array
    {
        return ['monthly', 'annual', 'invoice', 'receipt'];
    }

    public static function financial(string $kind): bool
    {
        return in_array($kind, ['invoice', 'receipt'], true);
    }

    public function present(): array
    {
        return [...$this->toArray(), 'editor' => User::whereKey($this->updated_by)->value('name')];
    }
}
