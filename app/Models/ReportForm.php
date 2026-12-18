<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ReportForm
{
    private static function catalog(): array
    {
        static $catalog = null;

        return $catalog ??= json_decode(file_get_contents(public_path('inspection-fields.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    public static function sections(string $kind, array $settings): array
    {
        $catalog = self::catalog();
        $result = ['common' => $catalog['common']];
        if (Report::financial($kind)) {
            return $result + ['finance' => $catalog['finance']];
        }
        if ($kind === 'monthly') {
            foreach (['visit', 'current', 'confirmed', 'panel', 'inspection'] as $key) {
                $result[$key] = $catalog[$key];
            }
        }
        foreach ($settings['equipment'] ?? [] as $device) {
            if ($kind === 'monthly' && ($device['type'] ?? '') !== 'transformer') {
                continue;
            }
            $key = 'eq_'.$device['id'];
            $result[$key] = $catalog[$kind === 'annual' ? 'machine' : 'transformer'];
            if ($kind === 'annual' && ! empty($device['properties'])) {
                $result[$key]['fields'] = array_map(fn ($p) => [
                    'key' => 'p_'.$p['id'],
                    'label' => $p['name'],
                    'type' => $p['type']], $device['properties']);
            }
            $result[$key]['title'] = implode('　', array_filter([$device['name'], $device['model'] ?? '', $device['serial'] ?? '']));
        }
        if ($kind === 'annual') {
            foreach ($settings['annual_tests'] ?? [] as $key) {
                $points = array_filter($settings['test_points'] ?? [], fn ($point) => $point['kind'] === $key);
                if (! $points) {
                    $result[$key] = $catalog[$key];
                }
                foreach ($points as $point) {
                    $group = $catalog[$key];
                    $group['title'] = implode('　', array_filter([$group['title'], $point['name'], $point['setting'] ?? null, $point['criterion'] ?? null]));
                    $result['pt_'.$point['id']] = $group;
                }
            }
        }

        return $result + ['notes' => $catalog['notes']];
    }

    public static function tableColumns(string $kind): array
    {
        $catalog = self::catalog();
        $sections = $kind === 'monthly'
            ? ['common', 'visit', 'current', 'confirmed', 'panel', 'equipment', 'inspection', 'notes']
            : ['common', 'equipment', 'ground', 'low', 'high', 'gr', 'ocr', 'lgr', 'monitor', 'notes'];
        $columns = [];
        foreach ($sections as $section) {
            if ($section === 'equipment') {
                $columns[$section] = $catalog[$kind === 'monthly' ? 'transformer' : 'machine']['title'];
            } elseif ($kind === 'annual' && ! in_array($section, ['common', 'notes'], true)) {
                $columns[$section] = $catalog[$section]['title'];
            } else {
                foreach ($catalog[$section]['fields'] as $field) {
                    $prefix = in_array($section, ['current', 'confirmed', 'panel'], true) ? $catalog[$section]['title'].' ' : '';
                    $columns[$section.'_'.$field['key']] = $prefix.self::fieldLabel($field);
                }
            }
        }

        return $columns;
    }

    public static function tableValues(string $kind, array $settings, array $fields, array $columns): array
    {
        $points = array_column($settings['test_points'] ?? [], 'kind', 'id');
        $values = [];
        foreach (self::sections($kind, $settings) as $section => $group) {
            $column = match (true) {
                str_starts_with($section, 'eq_') => 'equipment',
                str_starts_with($section, 'pt_') => $points[substr($section, 3)] ?? '',
                default => $section,
            };
            $transformer = $kind === 'monthly' && $column === 'equipment';
            $readings = [];
            foreach ($group['fields'] as $field) {
                $key = $section.'_'.$field['key'];
                $value = $fields[$key] ?? null;
                if (! is_scalar($value) || $value === '') {
                    continue;
                }
                if ($field['type'] === 'datetime-local') {
                    $value = str_replace('T', ' ', (string) $value);
                }
                if (isset($columns[$key])) {
                    $values[$key] = $value;
                } elseif (isset($columns[$column])) {
                    $reading = ['label' => self::fieldLabel($field), 'value' => $value];
                    $readings[] = $transformer ? ['key' => $field['key']] + $reading : $reading;
                }
            }
            if ($transformer || $readings !== []) {
                $values[$column][] = ['title' => $column === $section ? '' : $group['title'], 'readings' => $readings];
            }
        }

        return $values;
    }

    private static function fieldLabel(array $field): string
    {
        return isset($field['unit']) ? $field['label'].'（'.$field['unit'].'）' : $field['label'];
    }

    public static function validateFields(string $kind, array $settings, array $fields): array
    {
        $rules = [];
        foreach (self::sections($kind, $settings) as $section => $group) {
            foreach ($group['fields'] as $field) {
                $rule = match ($field['type']) {
                    'number' => ['nullable', 'numeric', 'regex:/^-?\d{1,15}(\.\d{1,10})?$/'],'choice' => ['nullable', Rule::in(['━', '○', '△', '×'])],'datetime-local' => ['nullable', 'date_format:Y-m-d\TH:i'],default => ['nullable', 'string', 'max:32000']
                };
                $rules[$section.'_'.$field['key']] = $rule;
            }
        }
        if (Report::financial($kind)) {
            $rules['lines'] = ['present', 'array', 'list'];
            $rules['lines.*'] = ['array:name,quantity,price'];
            $rules['lines.*.name'] = 'required|string|max:255';
            $rules['lines.*.quantity'] = ['required', 'numeric', 'regex:/^-?\d{1,12}(\.\d{1,6})?$/'];
            $rules['lines.*.price'] = ['required', 'numeric', 'regex:/^-?\d{1,12}(\.\d{1,6})?$/'];
            if ($kind === 'receipt') {
                $rules['lines'][] = 'max:12';
            }
        }
        abort_if(array_diff(array_keys($fields), array_keys($rules)), 422, '設定に含まれない点検項目があります。対象設備を確認してください。');

        return Validator::make($fields, $rules, [
            'lines.max' => '領収書の明細は:max件まで入力できます。',
        ])->validate();
    }

    public static function amount(array $line): BigDecimal
    {
        return BigDecimal::of((string) $line['quantity'])->multipliedBy((string) $line['price']);
    }

    public static function formatted(BigDecimal $n): string
    {
        return (string) $n->toScale(3, RoundingMode::HalfUp)->strippedOfTrailingZeros();
    }

    public static function totals(string $kind, array $lines): array
    {
        $sum = BigDecimal::of(0);
        foreach ($lines as $line) {
            $sum = $sum->plus(self::amount($line));
        }
        if ($kind === 'receipt') {
            $tax = $sum->dividedBy(10, 0, RoundingMode::Ceiling);

            return ['subtotal' => self::formatted($sum), 'tax' => (string) $tax, 'total' => (string) $sum->plus($tax)->toScale(0, RoundingMode::Ceiling)];
        }

        return [
            'subtotal' => (string) $sum->multipliedBy(10)->dividedBy(11, 3, RoundingMode::HalfUp)->strippedOfTrailingZeros(),
            'tax' => (string) $sum->dividedBy(11, 3, RoundingMode::HalfUp)->strippedOfTrailingZeros(),
            'total' => self::formatted($sum)];
    }
}
