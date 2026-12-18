<?php

namespace App\Models;

use Mpdf\Mpdf;

class InspectionPdf
{
    private const MM = 25.4 / 72;

    private Mpdf $pdf;

    private array $extraTransformers = [];

    private array $printed = [];

    private array $appendix = [];

    private array $sections;

    private array $fields;

    private array $snapshot;

    public function __construct(private Report $report, private string $part)
    {
        $this->pdf = new Mpdf([
            'tempDir' => storage_path('framework/cache/mpdf'),
            'default_font' => 'sun-exta',
            'margin_bottom' => 13,
            'margin_footer' => Report::financial($report->kind) ? 11 : 9,
        ]);
        $this->fields = $report->fields;
        $this->snapshot = $report->snapshot;
        $this->sections = ReportForm::sections($report->kind, $this->snapshot['settings']);
    }

    public function render(): string
    {
        $kind = $this->report->kind;
        $form = $kind === 'annual' ? $this->part : $kind;
        $this->pdf->setSourceFile(resource_path('forms/'.$form.'.pdf'));
        $template = $this->pdf->importPage(1);
        $this->pdf->SetAutoPageBreak(false, 0);
        if (Report::financial($kind)) {
            $this->financial($template);
        } elseif ($kind === 'monthly') {
            $this->monthly($template);
        } elseif ($form === 'machines') {
            $this->machines($template);
        } else {
            $this->tests($template);
        }
        foreach ($this->sections as $section => $group) {
            if ($kind === 'annual' && ! in_array($section, ['common', 'notes']) && (($this->part === 'machines') !== str_starts_with($section, 'eq_'))) {
                continue;
            }
            foreach ($group['fields'] as $field) {
                $key = $section.'_'.$field['key'];
                $value = $this->fields[$key] ?? '';
                if (! isset($this->printed[$key]) && (string) $value !== '') {
                    $this->appendix[] = [$group['title'].'　'.$field['label'], (string) $value.' '.($field['unit'] ?? '')];
                }
            }
        }
        if ($this->extraTransformers) {
            $this->pdf->SetAutoPageBreak(true, 16);
            $this->pdf->AddPage('L');
            $columns = $this->sections['eq_'.$this->extraTransformers[0]['id']]['fields'];
            $this->pdf->WriteHTML(view('pdf-transformers', [
                'equipment' => $this->extraTransformers,
                'columns' => $columns,
                'fields' => $this->fields,
                'report' => $this->report])->render());
        }
        if ($this->appendix) {
            $this->pdf->SetAutoPageBreak(true, Report::financial($kind) ? 18 : 16);
            $this->pdf->AddPage();
            $this->pdf->WriteHTML(view('pdf-appendix', ['rows' => $this->appendix, 'report' => $this->report])->render());
        }

        return $this->pdf->Output('', 'S');
    }

    private function page($template): void
    {
        $this->pdf->AddPage();
        $this->pdf->useTemplate($template, 0, 0, 210, 297);
        $this->box(52, 813, 485, $this->snapshot['customer'].'　'.$this->report->date.'　'.$this->snapshot['company'].'　'.$this->snapshot['inspector'], '帳票の対象', 7);
    }

    /** Coordinates are points from the top-left of the original A4 form. */
    private function box(float $x, float $y, float $width, mixed $value, string $label = '', float $font = 9, bool $reuseAppendix = false): void
    {
        $value = (string) $value;
        if ($value === '') {
            return;
        }
        $this->pdf->SetFont('sun-exta', '', $font);
        $available = $width * self::MM - 1.4;
        if (strpbrk($value, "\r\n") !== false || $this->pdf->GetStringWidth($value) > $available) {
            $entry = [$label ?: '記載事項', $value];
            $index = $reuseAppendix ? array_search($entry, $this->appendix, true) : false;
            if ($index === false) {
                $index = count($this->appendix);
                $this->appendix[] = $entry;
            }
            $value = '別紙 '.($index + 1);
            $this->pdf->SetFont('sun-exta', '', min($font, 7));
        }
        $this->pdf->SetXY($x * self::MM, $y * self::MM);
        $this->pdf->Cell($width * self::MM, 4, $value, 0, 0, 'C');
    }

    private function field(string $key, float $x, float $y, float $width): void
    {
        $this->printed[$key] = true;
        $label = $key;
        foreach ($this->sections as $prefix => $group) {
            foreach ($group['fields'] as $field) {
                if ($prefix.'_'.$field['key'] === $key) {
                    $label = $group['title'].'　'.$field['label'];
                    break 2;
                }
            }
        }
        $this->box($x, $y, $width, $this->fields[$key] ?? null, $label, reuseAppendix: $key === 'finance_addressee');
    }

    private function monthly($template): void
    {
        $r = $this->report;
        $cfg = $this->snapshot['settings'];
        $this->page($template);
        $this->pdf->SetFillColor(255, 255, 255);
        $this->pdf->Rect(291 * self::MM, 101 * self::MM, 71 * self::MM, 15 * self::MM, 'F');
        $this->box(76, 116, 165, $cfg['report_name'] ?? $this->snapshot['customer'], '顧客名');
        $this->box(368, 131, 125, $this->snapshot['inspector'], '点検者');
        $this->box(365, 100, 130, $this->snapshot['profile']['affiliation'] ?? '', '所属');
        foreach (['capacity' => [119, 45], 'generator_capacity' => [264, 46], 'contract_power' => [389, 45]] as $k => [$x,$w]) {
            $this->box($x, 166, $w, $cfg[$k] ?? null);
        }
        $this->box(130, 201, 140, $r->date);
        $this->field('visit_weather', 420, 201, 38);
        $this->field('visit_inside', 485, 201, 37);
        $this->box(313, 201, 31, substr($this->fields['visit_enter'] ?? '', 11, 2));
        $this->box(355, 201, 30, substr($this->fields['visit_enter'] ?? '', 14, 2));
        foreach ([
            'rs' => [128, 41],
            'st' => [170, 42],
            'tr' => [213, 42],
            'r' => [297, 41],
            's' => [339, 41],
            't' => [382, 41],
            'power' => [426, 37],
            'factor' => [476, 39]] as $key => [$x,$w]) {
            $this->field('panel_'.$key, $x, 240, $w);
        }
        $this->box(122, 254, 39, $cfg['multiplier'] ?? 1);
        $this->box(197, 254, 48, $cfg['confirmed_day'] ?? null);
        foreach (['all', 'active', 'reactive', 'demand'] as $i => $metric) {
            $y = 270 + 15.4 * $i;
            $this->field('confirmed_'.$metric, 165, $y, 81);
            $this->field('current_'.$metric, 249, $y, 81);
            $this->box(335, $y, 79, $this->snapshot['previous']['values'][$metric] ?? null);
            $this->box(422, $y, 66, $this->snapshot['usage'][$metric] ?? null);
        }
        $col = [0, 1, 2, 3, 4, 5, 6, 8, 9, 11, 14, 15, 16, 17, 21, 24, 7, 10, 12, 13, 18, 19, 20, 22, 23, 25];
        foreach ($col as $i => $column) {
            $this->field('inspection_item'.$i, 86 + $column * 17, 583, 16);
        }
        $machines = array_values(array_filter($cfg['equipment'] ?? [], fn ($eq) => ($eq['type'] ?? '') === 'transformer'));
        foreach ($machines as $i => $eq) {
            if ($i >= 6) {
                $this->extraTransformers[] = $eq;
                $prefix = 'eq_'.$eq['id'];
                foreach ($this->sections[$prefix]['fields'] as $field) {
                    $this->printed[$prefix.'_'.$field['key']] = true;
                }

                continue;
            }
            $y = 376 + $i * 15.4;
            foreach (['name' => [86, 67], 'phase' => [156, 23], 'capacity' => [181, 31], 'count' => [211, 18]] as $k => [$x,$w]) {
                $this->box($x, $y, $w, $eq[$k] ?? null, $eq['name']);
            }
            foreach ([
                'temperature' => [226, 31],
                'rs' => [260, 31],
                'st' => [293, 31],
                'tr' => [326, 30],
                'r' => [359, 30],
                's' => [392, 30],
                't' => [425, 30],
                'leakage' => [497, 31]] as $k => [$x,$w]) {
                $this->field('eq_'.$eq['id'].'_'.$k, $x, $y, $w);
            }
        }
        $this->field('notes_notes', 88, 625, 432);
    }

    private function machines($template): void
    {
        $machines = $this->snapshot['settings']['equipment'] ?? [];
        foreach (array_chunk($machines, 11) ?: [[]] as $chunk) {
            $this->page($template);
            foreach ($chunk as $i => $eq) {
                $top = 84 + $i * 60;
                foreach ([
                    'name' => [55, 50],
                    'rating' => [107, 186],
                    'manufacturer' => [296, 58],
                    'model' => [356, 58],
                    'serial' => [416, 58],
                    'year' => [476, 58]] as $k => [$x,$w]) {
                    $this->box($x, $top, $w, $eq[$k] ?? null, $k, 8);
                }
                $prefix = 'eq_'.$eq['id'];
                foreach (array_slice($this->sections[$prefix]['fields'], 0, 6) as $j => $prop) {
                    $x = 56 + 160 * ($j % 3);
                    $y = $top + 30 + 15 * intdiv($j, 3);
                    $this->box($x, $y, 116, $prop['label'], '点検特性', 8);
                    $this->field($prefix.'_'.$prop['key'], $x + 120, $y, 37);
                }
            }
        }
    }

    private function tests($template): void
    {
        $cfg = $this->snapshot['settings'];
        $this->page($template);
        $layout = [
            'ground' => [103, 15, 6, ['value' => [426, 69], 'result' => [502, 31]]],
            'low' => [227, 15, 1, ['result' => [497, 36]]],
            'high' => [344, 15, 5, ['value' => [287, 68], 'second' => [357, 68], 'ratio' => [427, 68], 'result' => [498, 36]]],
            'gr' => [478, 15, 2, [
                'test' => [268, 28],
                'phase' => [298, 28],
                'sog' => [328, 28],
                'current' => [357, 38],
                'voltage' => [397, 38],
                'inertia' => [437, 28],
                'time' => [467, 38],
                'result' => [507, 27]]],
            'ocr' => [568, 15, 4, [
                'start' => [308, 38],
                'delay' => [348, 38],
                'interlock' => [388, 38],
                'instant' => [428, 38],
                'time' => [468, 38],
                'result' => [507, 27]]],
            'lgr' => [674, 15, 4, ['current' => [338, 126], 'test' => [467, 38], 'result' => [507, 27]]],
            'monitor' => [779, 15, 2, [
                'c1' => [238, 48],
                'c2' => [288, 48],
                'c3' => [338, 48],
                'c4' => [388, 48],
                'test' => [439, 48],
                'result' => [490, 43]]],
        ];
        foreach ($cfg['annual_tests'] ?? [] as $kind) {
            [$top,$step,$limit,$fields] = $layout[$kind];
            $points = array_values(array_filter($cfg['test_points'] ?? [], fn ($p) => $p['kind'] === $kind)) ?: [['id' => null, 'name' => '']];
            foreach ($points as $i => $point) {
                if ($i >= $limit) {
                    continue;
                }
                $prefix = $point['id'] ? 'pt_'.$point['id'] : $kind;
                $y = $top + $step * $i;
                $this->box(59, $y, $kind === 'ground' ? 222 : 85, $point['name'], '測定箇所');
                if ($kind === 'ground') {
                    $this->box(357, $y, 67, $point['criterion'] ?? '', '判定基準');
                } elseif (! empty($point['setting'])) {
                    $this->appendix[] = [$point['name'].' 整定値', $point['setting']];
                }
                foreach ($fields as $key => [$x,$w]) {
                    $this->field($prefix.'_'.$key, $x, $y, $w);
                }
                if ($kind === 'low') {
                    for ($j = 1; $j <= 3; $j++) {
                        $this->field($prefix.'_memo'.$j, 91, 252 + 15 * $j, 436);
                    }
                }
            }
        }
    }

    private function financial($template): void
    {
        $r = $this->report;
        $reference = trim((string) ($this->fields['common_reference'] ?? ''));
        $this->pdf->SetFont('sun-exta', '', 7);
        if ($reference === '' || strpbrk($reference, "\r\n") !== false || $this->pdf->GetStringWidth($reference) > 140) {
            $reference = $r->id;
        }
        $this->pdf->SetHTMLFooter('<div style="font-family:sun-exta; font-size:7pt; text-align:center; margin:0">帳票番号　'.e($reference).'　　 {PAGENO} / {nbpg}</div>');
        $invoice = $r->kind === 'invoice';
        $lines = $this->fields['lines'] ?? [];
        $totals = ReportForm::totals($r->kind, $lines);
        $pageCount = max(1, (int) ceil(count($lines) / 12));
        $this->printed['lines'] = true;
        for ($index = 0; $index < $pageCount; $index++) {
            $this->page($template);
            $this->field('common_reference', $invoice ? 464 : 451, $invoice ? 54 : 94, 113);
            $this->box($invoice ? 464 : 451, $invoice ? 78 : 120, 113, $r->date);
            $this->field('finance_addressee', 20, $invoice ? 117 : 91, 221);
            $this->field('common_subject', $invoice ? 19 : 83, $invoice ? 170 : 153, $invoice ? 550 : 222);
            $this->field('finance_issuer', 378, $invoice ? 226 : 168, 195);
            $this->field('finance_address', 378, $invoice ? 257 : 207, 195);
            if ($invoice) {
                $this->field('finance_deadline', 91, 266, 235);
                $this->field('finance_bank', 91, 288, 235);
            }
            $this->box(115, $invoice ? 221 : 199, 165, $totals['total'].' 円');
            foreach (array_values(array_slice($lines, $index * 12, 12)) as $i => $line) {
                $y = ($invoice ? 440 : 362) + 17.5 * $i;
                $this->box(17, $y, 32, $index * 12 + $i + 1);
                $this->box(51, $y, $invoice ? 257 : 259, $line['name'], '明細 '.($index * 12 + $i + 1));
                $this->box(315, $y, 61, $line['quantity']);
                $this->box(381, $y, 94, $line['price']);
                $this->box(480, $y, 94, ReportForm::formatted(ReportForm::amount($line)));
            }
            if ($index === $pageCount - 1) {
                if ($invoice) {
                    foreach (['subtotal' => 314, 'tax' => 380, 'total' => 447] as $k => $x) {
                        $this->box($x, 394, 64, $totals[$k]);
                    }
                    $this->box(479, 650, 95, $totals['total']);
                } else {
                    foreach (['subtotal', 'tax', 'total'] as $j => $k) {
                        $this->box(383, 571 + 17.5 * $j, 191, $totals[$k]);
                    }
                }
            }
        }
    }
}
