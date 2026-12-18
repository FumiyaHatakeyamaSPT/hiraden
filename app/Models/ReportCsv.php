<?php

namespace App\Models;

use Generator;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;
use SplTempFileObject;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportCsv
{
    private const PAGE_SIZE = 50;

    public static function download(Builder $query, string $kind, ?int $expectedCount): StreamedResponse
    {
        $connection = $query->getModel()->getConnection();
        // The header and data passes must see the same reports and saved equipment settings.
        if ($connection->transactionLevel() === 0 && in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
        $file = $connection->transaction(function () use ($query, $kind, $expectedCount): SplTempFileObject {
            if ($expectedCount !== null) {
                abort_if($query->count() !== $expectedCount, 409, '件数が変わりました。検索し直してください。');
            }
            $columns = [];
            $settings = (clone $query)->select('reports.id', 'reports.date', 'reports.snapshot');
            foreach (self::rows($settings) as $report) {
                foreach (ReportForm::sections($kind, $report->snapshot['settings']) as $key => $group) {
                    foreach ($group['fields'] as $field) {
                        $columns[$key.'_'.$field['key']] = $group['title'].' '.$field['label'];
                    }
                }
            }

            $file = new SplTempFileObject;
            $file->fwrite("\xEF\xBB\xBF");
            self::writeRow($file, ['顧客名', '点検日', '更新者', '状態', ...array_values($columns)]);
            $data = (clone $query)->addSelect('reports.fields');
            foreach (self::rows($data) as $report) {
                $fields = $report->fields;
                $row = [$report->customer, $report->date, $report->editor, $report->complete ? '完了' : '未完了'];
                foreach ($columns as $key => $label) {
                    $row[] = $fields[$key] ?? '';
                }
                self::writeRow($file, $row);
            }
            if (! $file->fflush()) {
                throw new RuntimeException('CSVを一時ファイルに書き込めません。');
            }

            return $file;
        });
        $size = $file->ftell();
        $file->rewind();

        return response()->streamDownload(static fn () => $file->fpassthru(), $kind.'-reports.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8', 'Content-Length' => (string) $size, 'Cache-Control' => 'no-store',
        ]);
    }

    /** @return Generator<int, Report> In the list's order: date descending, then UUID ascending. */
    private static function rows(Builder $query): Generator
    {
        $date = $id = null;
        do {
            $page = clone $query;
            if ($id !== null) {
                $page->where(function (Builder $after) use ($date, $id): void {
                    $after->where('reports.date', '<', $date)->orWhere(function (Builder $sameDate) use ($date, $id): void {
                        $sameDate->where('reports.date', $date)->where('reports.id', '>', $id);
                    });
                });
            }
            $reports = $page->limit(self::PAGE_SIZE)->get();
            foreach ($reports as $report) {
                yield $report;
                $date = $report->date;
                $id = $report->id;
            }
            $full = $reports->count() === self::PAGE_SIZE;
            unset($reports);
        } while ($full);
    }

    private static function writeRow(SplTempFileObject $file, array $row): void
    {
        if (! $file->fputcsv($row, ',', '"', '')) {
            throw new RuntimeException('CSVを一時ファイルに書き込めません。');
        }
    }
}
