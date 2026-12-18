<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Report;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PDOException;
use RuntimeException;
use Tests\TestCase;

class DatabaseErrorLoggingTest extends TestCase
{
    use RefreshDatabase;

    private string $logFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logFile = tempnam(sys_get_temp_dir(), 'inspection-log-test-');
        config([
            'app.debug' => false,
            'logging.default' => 'diagnostic-test',
            'logging.channels.diagnostic-test' => ['driver' => 'single', 'path' => $this->logFile],
        ]);
    }

    protected function tearDown(): void
    {
        Log::forgetChannel('diagnostic-test');
        unlink($this->logFile);
        parent::tearDown();
    }

    public function test_a_failed_report_save_logs_the_action_and_error_codes_without_business_data(): void
    {
        $user = User::factory()->create(['admin' => true]);
        $customer = Customer::factory()->create(['company_id' => $user->company_id, 'name' => 'SYNTHETIC-CUSTOMER-ALPHA']);
        $this->actingAs($user)->withSession(['expires' => time() + 3600, 'version' => $user->auth_version, 'epoch' => $user->session_epoch])
            ->withHeader('X-Inspection-Account', $user->company_id.'/'.$user->id);
        $reportId = (string) Str::uuid();
        Report::creating(static function (Report $report): void {
            $report->date = null;
        });

        $this->putJson("/api/customers/{$customer->id}/reports/$reportId", [
            'token' => (string) Str::uuid(), 'version' => 0, 'kind' => 'monthly', 'date' => '2026-11-25',
            'fields' => ['notes_notes' => 'SYNTHETIC-INSPECTION-NOTE'], 'complete' => false,
        ])->assertInternalServerError();

        $this->assertDatabaseMissing('reports', ['id' => $reportId]);
        $log = file_get_contents($this->logFile);
        $this->assertMatchesRegularExpression('/^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\].*\.ERROR:/', $log);
        $this->assertStringContainsString('ReportController@save', $log);
        $this->assertStringContainsString('"sql_operation":"INSERT"', $log);
        $this->assertStringContainsString('"error_type":"QueryException"', $log);
        $this->assertStringContainsString('"sqlstate":"23000"', $log);
        $this->assertMatchesRegularExpression('/"driver_code":\d+/', $log);
        foreach ([$customer->name, 'SYNTHETIC-INSPECTION-NOTE', $reportId, 'insert into', '[stacktrace]'] as $privateValue) {
            $this->assertStringNotContainsStringIgnoringCase($privateValue, $log);
        }
    }

    public function test_driver_and_wrapper_messages_cannot_reintroduce_private_values(): void
    {
        $driver = new PDOException('SYNTHETIC-DRIVER-VALUE');
        $driver->errorInfo = ['22001', 1406, 'SYNTHETIC-DRIVER-DETAIL'];
        $query = new QueryException('mysql', 'update reports set fields = ? /* SYNTHETIC-SQL-LITERAL */', ['SYNTHETIC-BINDING'], $driver);
        report(new RuntimeException('SYNTHETIC-WRAPPER', previous: $query));

        $log = file_get_contents($this->logFile);
        $this->assertStringContainsString('"sql_operation":"UPDATE"', $log);
        $this->assertStringContainsString('"sqlstate":"22001"', $log);
        $this->assertStringContainsString('"driver_code":1406', $log);
        $this->assertStringNotContainsString('SYNTHETIC-', $log);
        $this->assertSame(1, substr_count($log, '.ERROR:'));
    }

    public function test_all_sql_connections_mask_bindings_and_existing_reporting_rules_are_preserved(): void
    {
        foreach (config('database.connections') as $connection) {
            $this->assertTrue($connection['mask_bindings_in_exception_messages']);
        }
        report(new UniqueConstraintViolationException('sqlite', 'insert into users values (?)', ['SYNTHETIC-DUPLICATE'], new PDOException));
        $this->assertSame('', file_get_contents($this->logFile));
        report(new RuntimeException('ordinary non-database error'));
        $this->assertStringContainsString('ordinary non-database error', file_get_contents($this->logFile));
    }
}
