<?php

use App\Models\Customer;
use App\Models\ReportSnapshot;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('reports')->select('id')->chunkById(100, function (Collection $batch): void {
            DB::transaction(function () use ($batch): void {
                $reports = DB::table('reports')->whereIn('id', $batch->pluck('id'))->lockForUpdate()->get(['id', 'kind', 'snapshot']);
                foreach ($reports as $report) {
                    $old = json_decode($report->snapshot, true, flags: JSON_THROW_ON_ERROR);
                    $snapshot = ReportSnapshot::forDocument($report->kind, $old);
                    if ($old != $snapshot) {
                        DB::table('reports')->where('id', $report->id)->update(['snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
                    }
                }
            }, 3);
        });

        DB::table('transfers')->where('status', 'approved')->whereNotNull('result')
            ->whereJsonDoesntContain('categories', 'equipment')->eachById(function (object $transfer): void {
                DB::transaction(function () use ($transfer): void {
                    $customer = DB::table('customers')->where('company_id', $transfer->target_company)
                        ->where('id', $transfer->result)->lockForUpdate()->first();
                    // Once B has saved its own settings their origin can no longer be determined.
                    if (! $customer || DB::table('writes')->where('subject', $customer->id)->exists()) {
                        return;
                    }
                    $old = json_decode($customer->settings, true, flags: JSON_THROW_ON_ERROR);
                    $settings = Customer::shareableSettings($old, false);
                    if ($old != $settings) {
                        DB::table('customers')->where('id', $customer->id)->update([
                            'settings' => json_encode($settings, JSON_THROW_ON_ERROR),
                            'version' => $customer->version + 1,
                        ]);
                    }
                }, 3);
            });
    }

    public function down(): void
    {
        // Removed personal data cannot be reconstructed.
    }
};
