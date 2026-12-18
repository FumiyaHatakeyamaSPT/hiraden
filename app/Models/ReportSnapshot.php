<?php

namespace App\Models;

use Illuminate\Support\Arr;

class ReportSnapshot
{
    public static function forDocument(string $kind, array $snapshot): array
    {
        $result = Arr::only($snapshot, ['customer', 'company', 'inspector']);
        $result['settings'] = [];
        $settings = $snapshot['settings'] ?? [];

        if ($kind === 'monthly') {
            $result['settings'] = Arr::only($settings, [
                'report_name', 'capacity', 'generator_capacity', 'contract_power', 'multiplier', 'confirmed_day', 'meter_method',
            ]);
            foreach ($settings['equipment'] ?? [] as $item) {
                if (($item['type'] ?? null) === 'transformer') {
                    $result['settings']['equipment'][] = Arr::only($item, ['id', 'type', 'name', 'model', 'serial', 'phase', 'capacity', 'count']);
                }
            }
            $result['profile'] = Arr::only($snapshot['profile'] ?? [], ['affiliation']);
            if (isset($snapshot['previous'])) {
                $result['previous'] = [
                    'date' => $snapshot['previous']['date'] ?? null,
                    'values' => Arr::only($snapshot['previous']['values'] ?? [], ['all', 'active', 'reactive', 'demand']),
                ];
            }
            if (isset($snapshot['usage'])) {
                $result['usage'] = Arr::only($snapshot['usage'], ['all', 'active', 'reactive']);
            }
        } elseif ($kind === 'annual') {
            $result['settings']['annual_tests'] = array_values($settings['annual_tests'] ?? []);
            foreach ($settings['equipment'] ?? [] as $item) {
                $machine = Arr::only($item, ['id', 'name', 'model', 'serial', 'rating', 'manufacturer', 'year']);
                foreach ($item['properties'] ?? [] as $property) {
                    $machine['properties'][] = Arr::only($property, ['id', 'name', 'type']);
                }
                $result['settings']['equipment'][] = $machine;
            }
            foreach ($settings['test_points'] ?? [] as $point) {
                if (in_array($point['kind'], $settings['annual_tests'] ?? [], true)) {
                    $result['settings']['test_points'][] = Arr::only($point, ['id', 'kind', 'name', 'criterion', 'setting']);
                }
            }
        }

        return $result;
    }
}
