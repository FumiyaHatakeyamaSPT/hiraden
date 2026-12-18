<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class TransferHistoryMigrationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_upgrade_recovers_only_known_historical_names_and_preserves_pending_requests(): void
    {
        $migration = require database_path('migrations/2026_11_25_072006_snapshot_transfer_history.php');
        $migration->down();
        $owner = User::factory()->create(['admin' => true]);
        $recipient = User::factory()->create(['admin' => true]);
        $site = Customer::factory()->create(['company_id' => $owner->company_id, 'name' => '現在の送付元の顧客名']);
        $copy = Customer::factory()->create(['company_id' => $recipient->company_id, 'name' => '引継ぎ時の顧客名']);
        $edited = Customer::factory()->create(['company_id' => $recipient->company_id, 'name' => '受取側で変更した顧客名']);
        DB::table('writes')->insert(['user_id' => $recipient->id, 'token' => (string) Str::uuid(),
            'digest' => str_repeat('a', 64), 'subject' => $edited->id, 'version' => 2]);
        $past = now()->subDay();
        DB::table('companies')->where('id', $owner->company_id)->update(['updated_at' => $past->copy()->subDay()]);
        $base = ['customer_id' => $site->id, 'source_company' => $owner->company_id, 'target_company' => $recipient->company_id,
            'recipient' => $recipient->id, 'categories' => '["basic"]', 'created_at' => $past, 'updated_at' => $past];
        $known = DB::table('transfers')->insertGetId([...$base, 'status' => 'approved', 'result' => $copy->id]);
        $unknown = DB::table('transfers')->insertGetId([...$base, 'status' => 'approved', 'result' => $edited->id]);
        $pending = DB::table('transfers')->insertGetId([...$base, 'status' => 'pending']);

        $migration->up();
        $this->assertDatabaseHas('transfers', ['id' => $known, 'customer_name' => $copy->name,
            'source_name' => $owner->identity()['company'], 'target_name' => null, 'recipient_name' => null]);
        $this->assertDatabaseHas('transfers', ['id' => $unknown, 'customer_name' => null, 'result' => $edited->id]);
        $this->assertDatabaseHas('transfers', ['id' => $pending, 'status' => 'pending',
            'customer_name' => $site->name, 'recipient_name' => $recipient->name]);
    }
}
