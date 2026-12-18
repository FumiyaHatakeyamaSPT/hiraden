<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Report;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use ZipArchive;

class BackupRecoveryTest extends TestCase
{
    use DatabaseMigrations;

    private string $directory;

    private string $backups;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/inspection-recovery-test-'.Str::uuid();
        $this->backups = $this->directory.'/backups';
        File::makeDirectory($this->backups, 0700, true);
        File::makeDirectory($this->directory.'/attachments', 0700);
        config(['inspection.backup_path' => $this->backups, 'inspection.backup_key' => Str::random(40),
            'inspection.attachments_path' => $this->directory.'/attachments']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_only_interrupted_work_is_removed_after_the_active_backup_releases_its_lock(): void
    {
        $legacy = $this->backups.'/.'.Str::uuid();
        $unrelated = $this->backups.'/.'.Str::uuid();
        foreach ([$legacy, $unrelated] as $path) {
            File::makeDirectory($path, 0700);
            File::put($path.'/database.sql', 'synthetic');
        }
        File::put($unrelated.'/keep.txt', 'keep');
        $previous = $this->backups.'/inspection-'.now('Asia/Tokyo')->subDay()->toDateString().'.zip';
        File::put($previous, 'previous encrypted archive fixture');
        symlink($unrelated, $this->backups.'/.inspection-backup-'.Str::uuid());
        $child = new Process([PHP_BINARY, '-r', <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            config(['inspection.backup_path' => $argv[1], 'inspection.attachments_path' => $argv[2], 'inspection.backup_key' => str_repeat('t', 32)]);
            Illuminate\Support\Facades\DB::listen(static function ($query): void {
                if (str_starts_with($query->sql, 'VACUUM INTO ')) {
                    echo "dump ready\n";
                    flush();
                    sleep(30);
                }
            });
            exit(Illuminate\Support\Facades\Artisan::call('inspection:backup'));
            PHP, $this->backups, $this->directory.'/attachments'], base_path(), ['APP_ENV' => 'testing', 'APP_CONFIG_CACHE' => $this->directory.'/config.php',
            'DB_URL' => '', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:',
            'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array', 'INSPECTION_BACKUP_PATH' => $this->backups,
        ]);
        $child->start();
        try {
            $this->assertTrue($child->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'dump ready')), $child->getErrorOutput());
            $dumps = glob($this->backups.'/.inspection-backup-*/database.sqlite');
            $this->assertCount(1, $dumps);
            $work = dirname($dumps[0]);
            $this->artisan('inspection:backup --cleanup-legacy')->assertFailed();
            $this->assertFileExists($dumps[0]);
            $this->assertFileExists($legacy.'/database.sql');
            $child->signal(9);
        } finally {
            $child->stop(0);
        }
        $this->assertFileExists($dumps[0]);
        $this->artisan('inspection:backup')->assertSuccessful();
        $this->assertDirectoryDoesNotExist($work);
        $this->assertFileExists($legacy.'/database.sql');
        $this->artisan('inspection:backup --cleanup-legacy')->assertSuccessful();
        $this->assertDirectoryDoesNotExist($legacy);
        $this->assertSame('synthetic', File::get($unrelated.'/database.sql'));
        $this->assertFileExists($unrelated.'/keep.txt');
        $this->assertSame('previous encrypted archive fixture', File::get($previous));
    }

    public function test_a_restored_backup_invalidates_logins_and_codes_and_preserves_business_data(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('This round trip restores a SQLite backup into a second isolated database.');
        }
        $user = User::factory()->create(['admin' => true]);
        $mfaUser = User::factory()->create();
        $mfa = new Google2FA;
        $secret = $mfa->generateSecretKey();
        $mfaUser->forceFill(['mfa_secret' => $secret])->save();
        $disabled = User::factory()->create(['active' => false]);
        $site = Customer::factory()->create(['company_id' => $user->company_id]);
        $report = Report::factory()->create(['customer_id' => $site->id, 'updated_by' => $user->id, 'fields' => ['common_subject' => '復旧テスト']]);
        File::put($this->directory.'/attachments/test.txt', '点検の添付');
        $credentials = ['login_id' => $user->login_id, 'password' => 'test-password'];
        $this->postJson('/api/login', $credentials)->assertOk();
        $oldEpoch = session('epoch');
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $user->id, 'payload' => 'fixture', 'last_activity' => time()]);
        DB::table('users')->where('id', $user->id)->update(['password_reset_sent_at' => now()]);
        foreach (['password', 'email'] as $kind) {
            DB::table('challenges')->insert(['kind' => $kind, 'user_id' => $user->id, 'digest' => Hash::make('123456'),
                'destination' => $kind === 'email' ? 'new@example.test' : $user->email, 'expires' => now()->addMinutes(5)]);
        }
        $this->artisan('inspection:backup')->assertSuccessful();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->backups.'/inspection-'.now('Asia/Tokyo')->toDateString().'.zip'));
        $this->assertSame(ZipArchive::EM_AES_256, $zip->statName('database.sqlite')['encryption_method']);
        $zip->setPassword(config('inspection.backup_key'));
        $restored = $this->directory.'/restored.sqlite';
        File::put($restored, $zip->getFromName('database.sqlite'));
        $this->assertSame('点検の添付', $zip->getFromName('attachments/test.txt'));
        $zip->close();

        $original = DB::getDefaultConnection();
        config(['database.connections.recovered' => [...config('database.connections.sqlite'), 'url' => null, 'database' => $restored]]);
        DB::setDefaultConnection('recovered');
        try {
            $this->assertDatabaseCount('challenges', 2);
            $this->assertDatabaseCount('sessions', 1);
            $this->artisan('inspection:finalize-restore')->assertSuccessful();
            $this->assertDatabaseEmpty('challenges');
            $this->assertDatabaseEmpty('sessions');
            $this->assertNull(User::findOrFail($user->id)->password_reset_sent_at);
            $this->assertNotSame($disabled->session_epoch, User::findOrFail($disabled->id)->session_epoch);
            $this->assertSame($report->fields, Report::findOrFail($report->id)->fields);
            $this->assertSame($site->name, Customer::findOrFail($site->id)->name);

            $restoredUser = User::findOrFail($user->id);
            $this->actingAs($restoredUser)->getJson('/api/session')->assertUnauthorized();
            $this->withSession(['epoch' => $oldEpoch, 'version' => $restoredUser->auth_version])->getJson('/api/session')->assertUnauthorized();
            $this->withSession(['epoch' => null])->getJson('/api/session')->assertUnauthorized();
            $this->postJson('/api/verify/password', ['login_id' => $user->login_id, 'code' => '123456', 'password' => 'new-test-password'])->assertUnprocessable();
            $this->postJson('/api/login', $credentials)->assertOk();
            $this->getJson('/api/session')->assertOk();
            $this->withHeader('X-Inspection-Account', $user->company_id.'/'.$user->id)
                ->postJson('/api/email/email', ['login_id' => $user->login_id, 'code' => '123456', 'current_password' => 'test-password'])->assertUnprocessable();
            $this->postJson('/api/reset', ['login_id' => $user->login_id])->assertOk();
            $this->assertDatabaseHas('challenges', ['user_id' => $user->id, 'kind' => 'password']);
            $previousEpoch = session('epoch');
            $this->artisan('inspection:finalize-restore')->assertSuccessful();
            $this->assertNotSame($previousEpoch, User::findOrFail($user->id)->session_epoch);
            $restoredMfa = User::findOrFail($mfaUser->id);
            $this->assertSame($secret, $restoredMfa->mfa_secret);
            Auth::forgetGuards();
            $this->flushSession();
            $this->postJson('/api/login', ['login_id' => $mfaUser->login_id, 'password' => 'test-password', 'code' => $mfa->getCurrentOtp($secret)])->assertUnprocessable();
            $next = $restoredMfa->mfa_counter + 1;
            $this->assertSame($next, $mfa->verifyKeyNewer($secret, $mfa->oathTotp($secret, $next), $restoredMfa->mfa_counter, User::MFA_WINDOW, $next));
        } finally {
            DB::setDefaultConnection($original);
            DB::purge('recovered');
        }
        $this->assertDatabaseCount('challenges', 2);
        $this->assertDatabaseCount('sessions', 1);
        $this->assertSame($oldEpoch, User::findOrFail($user->id)->session_epoch);
    }

    public function test_incomplete_restore_finalization_rolls_back_and_can_be_retried_for_legacy_sessions(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Uses a SQLite trigger to simulate a storage failure.');
        }
        $user = User::factory()->create();
        $user->forceFill(['session_epoch' => null])->save();
        $this->actingAs($user)->withSession(['version' => $user->auth_version, 'expires' => time() + 3600])->getJson('/api/session')->assertOk();
        DB::table('sessions')->insert(['id' => 'legacy', 'payload' => 'dummy', 'last_activity' => time()]);
        DB::table('challenges')->insert(['user_id' => $user->id, 'kind' => 'password', 'digest' => 'dummy',
            'destination' => $user->email, 'expires' => now()->addMinutes(5)]);
        DB::statement("CREATE TRIGGER fail_session_cleanup BEFORE DELETE ON sessions BEGIN SELECT RAISE(ABORT, 'test failure'); END");
        try {
            Artisan::call('inspection:finalize-restore');
            $this->fail('A failed cleanup must not report a completed restore.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('test failure', $exception->getMessage());
        }
        $this->assertNull($user->fresh()->session_epoch);
        $this->assertSame($user->auth_version, $user->fresh()->auth_version);
        $this->assertDatabaseCount('challenges', 1);
        $this->assertDatabaseCount('sessions', 1);

        DB::statement('DROP TRIGGER fail_session_cleanup');
        $this->artisan('inspection:finalize-restore')->assertSuccessful();
        $this->actingAs($user->fresh())->getJson('/api/session')->assertUnauthorized();
        $this->assertDatabaseEmpty('challenges');
        $this->assertDatabaseEmpty('sessions');
    }
}
