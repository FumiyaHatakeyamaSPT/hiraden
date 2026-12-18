<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transfers', function (Blueprint $table): void {
            $table->dropForeign(['customer_id']);
            $table->uuid('customer_id')->nullable()->change();
            $table->foreign('customer_id')->references('id')->on('customers')->nullOnDelete();
            $table->string('customer_name')->nullable();
            $table->string('source_name')->nullable();
            $table->string('target_name')->nullable();
            $table->string('recipient_name')->nullable();
        });

        DB::transaction(function (): void {
            DB::table('transfers')->update([
                'customer_name' => $this->knownName('customers', 'customer_id')->whereColumn('customers.company_id', 'transfers.source_company'),
                'source_name' => $this->knownName('companies', 'source_company'),
                'target_name' => $this->knownName('companies', 'target_company'),
                'recipient_name' => $this->knownName('users', 'recipient')->whereColumn('users.company_id', 'transfers.target_company'),
            ]);

            // A copy created by approval has no customer write until someone saves it independently.
            $unchangedCopy = DB::table('customers')->select('name')
                ->whereColumn('customers.id', 'transfers.result')
                ->whereColumn('customers.company_id', 'transfers.target_company')
                ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('writes')->whereColumn('writes.subject', 'customers.id'));
            DB::table('transfers')->where('status', 'approved')->whereNull('customer_name')
                ->update(['customer_name' => $unchangedCopy]);
        });
    }

    private function knownName(string $table, string $reference): Builder
    {
        // A later edit, even in the same second, makes a historical label uncertain.
        return DB::table($table)->select('name')->whereColumn("$table.id", "transfers.$reference")
            ->where(fn (Builder $q) => $q->where('transfers.status', 'pending')
                ->orWhereColumn("$table.updated_at", '<', DB::raw("case when transfers.status = 'approved' then transfers.updated_at else transfers.created_at end")));
    }

    public function down(): void
    {
        if (DB::table('transfers')->whereNull('customer_id')->exists()) {
            throw new RuntimeException('元の顧客が完全削除された引継ぎ履歴があるため、旧スキーマに戻せません。');
        }

        Schema::table('transfers', function (Blueprint $table): void {
            $table->dropForeign(['customer_id']);
            $table->uuid('customer_id')->nullable(false)->change();
            $table->foreign('customer_id')->references('id')->on('customers')->cascadeOnDelete();
            $table->dropColumn(['customer_name', 'source_name', 'target_name', 'recipient_name']);
        });
    }
};
