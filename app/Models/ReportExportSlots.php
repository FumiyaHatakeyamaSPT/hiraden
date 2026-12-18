<?php

namespace App\Models;

use Closure;
use RuntimeException;

class ReportExportSlots
{
    public static function run(Closure $generate): mixed
    {
        $limit = max(1, (int) config('inspection.export_concurrency'));
        for ($slot = 0; $slot < $limit; $slot++) {
            $handle = fopen(storage_path("framework/report-export-{$slot}.lock"), 'c');
            if ($handle === false) {
                throw new RuntimeException('帳票出力用のロックを開けません。');
            }
            try {
                if (flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                    return $generate();
                }
                if (! $wouldBlock) {
                    throw new RuntimeException('帳票出力用のロックを取得できません。');
                }
            } finally {
                fclose($handle);
            }
        }

        abort(503, '帳票の出力が混み合っています。少し時間をおいてもう一度お試しください。', ['Retry-After' => '5']);
    }
}
