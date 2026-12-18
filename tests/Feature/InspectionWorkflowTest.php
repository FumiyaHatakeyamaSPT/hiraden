<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Report;
use App\Models\ReportExportSlots;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Mpdf\Mpdf;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfReader\PdfReader;
use SplTempFileObject;
use Tests\TestCase;

class InspectionWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $recipient;

    private Customer $site;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->owner = User::factory()->create(['admin' => true]);
        $this->recipient = User::factory()->create(['admin' => true, 'email' => $this->owner->email]);
        $this->site = Customer::factory()->create(['company_id' => $this->owner->company_id]);
        DB::table('assignments')->insert(['customer_id' => $this->site->id, 'user_id' => $this->owner->id, 'role' => 'manager']);
        $this->asUser($this->owner);
    }

    private function asUser(User $user): void
    {
        $this->actingAs($user)->withSession(['expires' => time() + 172800, 'version' => $user->auth_version, 'epoch' => $user->session_epoch])->withHeader('X-Inspection-Account', $user->company_id.'/'.$user->id);
    }

    private function saveReport(string $kind = 'monthly', bool $complete = false): Report
    {
        $id = (string) Str::uuid();
        $fields = Report::financial($kind) ? ['lines' => [['name' => '保守点検', 'quantity' => 1, 'price' => 1100]]] : ['common_subject' => '点検', 'notes_notes' => '0'];
        $this->putJson("/api/customers/{$this->site->id}/reports/$id", ['token' => (string) Str::uuid(), 'date' => '2026-11-23', 'version' => 0, 'kind' => $kind, 'fields' => $fields, 'complete' => $complete])->assertOk();

        return Report::findOrFail($id);
    }

    public function test_invoice_management_lists_only_active_documents_and_billing_settings_from_the_owning_company(): void
    {
        $this->owner->update(['name' => '試験担当者']);
        $this->site->update(['name' => '検証工場', 'settings' => ['billing' => ['issuer' => '自社の請求元', 'bank' => '試験用口座']]]);
        $invoice = $this->saveReport('invoice');
        $invoice->update(['fields' => [
            'common_subject' => '電気設備保安点検', 'finance_bank' => '帳票の振込先',
            'lines' => [
                ['name' => '試験明細', 'quantity' => '2', 'price' => '125.75'],
                ['name' => '端数', 'quantity' => '1.25', 'price' => '0.25'],
            ],
        ]]);
        $archived = $this->saveReport('invoice');
        $this->postJson('/api/archive/report/'.$archived->id, ['action' => 'archive'])->assertOk();
        $this->saveReport('receipt');

        $shared = Customer::factory()->create(['company_id' => $this->recipient->company_id, 'name' => '社外工場']);
        Report::factory()->create(['customer_id' => $shared->id, 'updated_by' => $this->recipient->id, 'kind' => 'invoice']);
        DB::table('assignments')->insert(['customer_id' => $shared->id, 'user_id' => $this->owner->id, 'role' => 'viewer']);

        $invoices = '/api/office/invoices';
        $settings = '/api/office/billing-settings';
        $this->getJson($invoices)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $invoice->id)
            ->assertJsonPath('data.0.subject', '電気設備保安点検')->assertJsonPath('data.0.total', '251.813')
            ->assertJsonMissingPath('data.0.fields')->assertJsonMissingPath('data.0.snapshot');
        $this->getJson($invoices.'?customer='.urlencode(' 検証工場 '))->assertOk()->assertJsonPath('total', 1);
        $this->getJson($invoices.'?person='.urlencode('試験担当'))->assertOk()->assertJsonPath('total', 1);
        $this->getJson($invoices.'?customer='.urlencode('社外工場'))->assertOk()->assertJsonPath('total', 0);
        $this->getJson($settings.'?person='.urlencode('試験担当'))->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $this->site->id)
            ->assertJsonPath('data.0.people.0', '試験担当者')->assertJsonPath('data.0.billing.issuer', '自社の請求元')
            ->assertJsonMissingPath('data.0.settings');
        $this->getJson($settings.'?customer='.urlencode('社外工場'))->assertOk()->assertJsonPath('total', 0);

        $this->asUser(User::factory()->create(['company_id' => $this->owner->company_id]));
        $this->getJson($invoices)->assertForbidden();
        $this->getJson($settings)->assertForbidden();
    }

    public function test_report_management_displays_readings_from_the_saved_form_only(): void
    {
        $monthly = $this->saveReport('monthly', true);
        $annual = $this->saveReport('annual');
        $transformers = array_map(fn ($number) => [
            'id' => (string) Str::uuid(), 'type' => 'transformer', 'name' => '点検当時の変圧器'.$number.'号機',
        ], range(1, 7));
        $point = (string) Str::uuid();
        DB::table('reports')->where('id', $monthly->id)->update([
            'fields' => json_encode([
                'visit_enter' => '2026-11-23T09:15', 'visit_weather' => '晴れ', 'current_all' => 0,
                'eq_'.$transformers[1]['id'].'_leakage' => '3.1',
                'eq_'.$transformers[6]['id'].'_rs' => 0,
                'finance_bank' => '表示対象外',
            ]),
            'snapshot' => json_encode(['inspector' => '点検担当', 'settings' => ['equipment' => $transformers]]),
        ]);
        DB::table('reports')->where('id', $annual->id)->update([
            'fields' => json_encode(['pt_'.$point.'_value' => '0.6', 'pt_'.$point.'_result' => '○', 'ocr_start' => '2']),
            'snapshot' => json_encode(['settings' => ['annual_tests' => ['ground'], 'test_points' => [
                ['id' => $point, 'kind' => 'ground', 'name' => 'A種接地'],
            ]]]),
        ]);

        $this->getJson('/api/reports?kind=monthly')->assertOk()
            ->assertJsonPath('columns.visit_weather', '天候')
            ->assertJsonPath('rows.data.0.inspector', '点検担当')
            ->assertJsonPath('rows.data.0.values.visit_enter', '2026-11-23 09:15')
            ->assertJsonPath('rows.data.0.values.visit_weather', '晴れ')
            ->assertJsonPath('rows.data.0.values.current_all', 0)
            ->assertJsonCount(7, 'rows.data.0.values.equipment')
            ->assertJsonPath('rows.data.0.values.equipment.0.title', '点検当時の変圧器1号機')
            ->assertJsonPath('rows.data.0.values.equipment.0.readings', [])
            ->assertJsonPath('rows.data.0.values.equipment.1.readings.0.key', 'leakage')
            ->assertJsonPath('rows.data.0.values.equipment.1.readings.0.value', '3.1')
            ->assertJsonPath('rows.data.0.values.equipment.6.readings.0.key', 'rs')
            ->assertJsonPath('rows.data.0.values.equipment.6.readings.0.value', 0)
            ->assertJsonMissingPath('rows.data.0.values.finance_bank')
            ->assertJsonMissingPath('rows.data.0.fields')
            ->assertJsonMissingPath('rows.data.0.snapshot');
        $this->getJson('/api/reports?kind=annual')->assertOk()
            ->assertJsonPath('columns.ground', '接地抵抗')
            ->assertJsonPath('rows.data.0.values.ground.0.title', '接地抵抗　A種接地')
            ->assertJsonPath('rows.data.0.values.ground.0.readings.0.value', '0.6')
            ->assertJsonPath('rows.data.0.values.ground.0.readings.1.value', '○')
            ->assertJsonMissingPath('rows.data.0.values.ocr');

        $this->asUser($this->recipient);
        $this->getJson('/api/reports?kind=annual')->assertOk()->assertJsonCount(0, 'rows.data');
    }

    public function test_only_a_company_admin_can_update_the_company_accounts_and_document_fields(): void
    {
        $legacy = array_fill_keys(['registration', 'postal', 'address', 'phone', 'emergency', 'fax', 'email'], '旧データ');
        $profile = ['business' => 'テスト事業者', 'affiliation' => 'テスト団体'];
        $worker = User::factory()->create(['company_id' => $this->owner->company_id, 'profile' => $profile + $legacy]);
        $url = '/api/accounts/'.$worker->id;
        $this->asUser($worker);
        $this->getJson('/api/session')->assertOk()
            ->assertJsonPath('user.profile', $profile)
            ->assertJsonPath('user.email', $worker->email);
        $update = ['name' => '変更後の氏名', 'login_id' => 'updated-worker', 'profile' => ['business' => '変更後']];
        foreach ($update as $key => $value) {
            $this->patchJson($url, [$key => $value])->assertForbidden();
        }
        $this->getJson('/api/accounts')->assertForbidden();

        $this->asUser($this->recipient);
        $this->patchJson($url, $update)->assertForbidden();
        $this->assertEquals($profile + $legacy, $worker->fresh()->profile);
        $this->assertSame($worker->name, $worker->fresh()->name);
        $this->assertSame($worker->login_id, $worker->fresh()->login_id);

        $this->asUser($this->owner);
        $listed = collect($this->getJson('/api/accounts')->assertOk()->json())->firstWhere('id', $worker->id);
        $this->assertSame($profile, $listed['profile']);
        foreach ($legacy as $key => $value) {
            $this->patchJson($url, ['profile' => [$key => $value]])->assertUnprocessable()->assertJsonValidationErrors('profile');
        }
        $this->patchJson($url, $update)->assertOk();
        $this->asUser($worker->fresh());
        $this->getJson('/api/session')->assertOk()
            ->assertJsonPath('user.name', $update['name'])
            ->assertJsonPath('user.login_id', $update['login_id'])
            ->assertJsonPath('user.profile', ['business' => '変更後', 'affiliation' => 'テスト団体'])
            ->assertJsonPath('user.email', $worker->email);
        $this->assertSame('旧データ', $worker->fresh()->profile['email']);
    }

    public function test_provisioning_guards_screen_and_creation_and_allows_shared_addresses(): void
    {
        Mail::spy();
        $registration = ['company' => '新しい会社', 'name' => '新管理者', 'email' => $this->owner->email, 'login_id' => 'new-admin'];
        config(['inspection.public_registration' => false, 'inspection.provision_password' => null]);
        $this->get('/provision')->assertNotFound();
        $this->head('/provision')->assertNotFound();
        $this->post('/provision', $registration)->assertNotFound();
        config(['inspection.provision_password' => 'demo-maintenance-password']);
        $this->get('/provision')->assertUnauthorized();
        $this->head('/provision')->assertUnauthorized();
        $this->post('/provision', $registration)->assertUnauthorized();

        $this->withBasicAuth('maintenance', 'demo-maintenance-password');
        $this->get('/provision')->assertOk()->assertSee('会社を登録');
        $this->head('/provision')->assertOk()->assertContent('');
        $this->assertDatabaseMissing('companies', ['name' => $registration['company']]);
        $this->assertDatabaseMissing('users', ['login_id' => $registration['login_id']]);
        Mail::shouldNotHaveReceived('raw');

        $this->post('/provision', $registration)->assertOk()->assertSee('会社を登録しました。');
        $this->assertDatabaseHas('companies', ['name' => $registration['company']]);
        $this->assertDatabaseHas('users', ['admin' => true, 'login_id' => 'new-admin', 'email' => $this->owner->email]);
        Mail::shouldHaveReceived('raw')->once();
    }

    public function test_customer_registration_is_scoped_and_retries_are_idempotent(): void
    {
        $user = User::factory()->create(['company_id' => $this->owner->company_id]);
        $this->asUser($user);
        $id = (string) Str::uuid();
        $body = ['name' => '新規現場', 'location' => '横浜', 'version' => 0, 'token' => (string) Str::uuid(), 'settings' => ['monthly_months' => [1]]];
        $this->putJson('/api/customers/'.$id, $body)->assertOk()->assertJsonPath('customer.role', 'manager');
        $this->putJson('/api/customers/'.$id, $body)->assertOk();
        $this->assertSame(1, Customer::find($id)->version);
        $this->asUser($this->recipient);
        $this->getJson('/api/customers/'.$id)->assertNotFound();
        $this->getJson('/api/customers')->assertJsonCount(0, 'customers');
        $this->putJson('/api/customers/'.$id, $body)->assertNotFound();
    }

    public function test_retrying_a_new_financial_document_registers_it_only_once(): void
    {
        foreach (['invoice', 'receipt'] as $kind) {
            $id = (string) Str::uuid();
            $url = "/api/customers/{$this->site->id}/reports/$id";
            $data = [
                'kind' => $kind,
                'date' => '2026-06-01',
                'fields' => ['lines' => [['name' => 'テスト作業', 'quantity' => 2, 'price' => 100]]],
                'version' => 0,
                'token' => (string) Str::uuid(),
                'complete' => false,
            ];

            $this->putJson($url, $data)->assertOk()->assertJsonPath('report.version', 1);
            $this->putJson($url, $data)->assertOk()->assertJsonPath('report.id', $id)->assertJsonPath('report.version', 1);
            $this->assertSame(1, Report::where('customer_id', $this->site->id)->where('kind', $kind)->count());
        }
    }

    public function test_conflicting_writes_and_equipment_snapshot_are_preserved(): void
    {
        $report = $this->saveReport('monthly', true);
        $this->site->update(['settings' => ['multiplier' => 12]]);
        $url = "/api/customers/{$this->site->id}/reports/{$report->id}";
        $data = ['kind' => 'monthly', 'date' => '2026-11-22', 'fields' => ['current_all' => '0.00', 'visit_weather' => '雨'], 'token' => (string) Str::uuid(), 'version' => 0, 'complete' => true];
        $this->putJson($url, $data)->assertConflict()->assertJsonPath('current.editor', $this->owner->name);
        $data['version'] = 1;
        $this->putJson($url, $data)->assertOk()->assertJsonPath('report.fields.current_all', '0.00')->assertJsonMissingPath('report.snapshot.settings.multiplier');
        $this->putJson($url, $data)->assertOk()->assertJsonPath('report.version', 2);
        $this->assertDatabaseHas('changes', ['event' => 'report.update', 'subject' => $report->id]);
    }

    public function test_report_pdf_requires_the_reviewed_version_when_one_is_requested(): void
    {
        $report = $this->saveReport('monthly');
        $url = '/api/reports/'.$report->id.'/pdf/main';
        $this->get($url.'?version=1')->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $changes = [
            'kind' => 'monthly',
            'version' => 1,
            'token' => (string) Str::uuid(),
            'date' => $report->date,
            'complete' => true,
            'fields' => ['common_subject' => '再点検'],
        ];
        $this->putJson('/api/customers/'.$this->site->id.'/reports/'.$report->id, $changes)->assertOk();
        $this->getJson($url.'?version=1')->assertConflict();
        $this->get($url.'?version=2')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_external_editor_and_inherited_viewer_lose_access_after_revocation(): void
    {
        $doc = $this->saveReport('invoice');
        $this->saveReport('monthly');
        $staff = User::factory()->create(['company_id' => $this->recipient->company_id]);
        $url = '/api/customers/'.$this->site->id;
        $this->postJson($url.'/people', ['login_id' => $staff->login_id, 'role' => 'editor'])->assertOk();
        $this->asUser($staff);
        $this->getJson($url)->assertOk()->assertJsonPath('customer.role', 'editor')->assertJsonCount(1, 'reports');
        $this->getJson('/api/reports/'.$doc->id.'/pdf/main')->assertNotFound();
        $this->asUser($this->recipient);
        $this->getJson($url)->assertJsonPath('customer.role', 'viewer');
        $this->asUser($this->owner);
        $this->postJson($url.'/people', ['login_id' => $staff->login_id, 'role' => 'remove'])->assertOk();
        $this->asUser($this->recipient);
        $this->getJson($url)->assertNotFound();
    }

    public function test_transfer_always_requires_basic_copies_selected_finished_documents_once(): void
    {
        $this->saveReport('annual', true);
        $this->saveReport('monthly');
        $this->saveReport('invoice');
        $this->saveReport('receipt');
        $url = '/api/customers/'.$this->site->id;
        $this->postJson($url.'/people', ['login_id' => $this->recipient->login_id, 'role' => 'viewer'])->assertOk();
        $this->postJson($url.'/transfers', ['login_id' => $this->recipient->login_id, 'categories' => ['invoice']])->assertUnprocessable();
        $request = $this->postJson($url.'/transfers', ['login_id' => $this->recipient->login_id, 'categories' => ['basic', 'monthly', 'annual', 'invoice']])->assertOk()->json('id');
        $this->asUser($this->recipient);
        $copy = $this->postJson('/api/transfers/'.$request, ['action' => 'approve'])->assertOk()->json('id');
        $this->postJson('/api/transfers/'.$request, ['action' => 'approve'])->assertOk()->assertJsonPath('id', $copy);
        $this->getJson($url)->assertNotFound();
        $this->getJson('/api/customers/'.$copy)->assertOk()->assertJsonCount(2, 'reports')->assertJsonPath('customer.name', $this->site->name);
        $doc = Report::where('customer_id', $copy)->where('kind', 'annual')->firstOrFail();
        $this->putJson("/api/customers/$copy/reports/{$doc->id}", ['token' => (string) Str::uuid(), 'version' => 1, 'kind' => 'annual', 'fields' => [], 'complete' => true, 'date' => '2026-11-23'])->assertForbidden();
        $this->asUser($this->owner);
        $this->postJson('/api/archive/customer/'.$this->site->id, ['action' => 'archive'])->assertOk();
        $this->postJson('/api/archive/customer/'.$this->site->id, ['action' => 'purge'])->assertOk();
        $this->assertDatabaseHas('reports', ['id' => $doc->id, 'copied' => true]);
    }

    public function test_approved_transfer_keeps_its_own_names_after_edits_retries_and_purges(): void
    {
        $sourceUrl = '/api/customers/'.$this->site->id;
        $request = $this->postJson($sourceUrl.'/transfers', ['login_id' => $this->recipient->login_id, 'categories' => ['basic']])
            ->assertOk()->json('id');
        $nameAtRequest = $this->site->name;
        $this->site->update(['name' => '承認時の現場']);
        $this->recipient->update(['name' => '承認時の担当']);
        Company::whereKey($this->owner->company_id)->update(['name' => '承認時の送付会社']);
        Company::whereKey($this->recipient->company_id)->update(['name' => '承認時の受取会社']);
        $this->asUser($this->recipient);
        $this->getJson('/api/transfers')->assertOk()->assertJsonPath('0.customer_name', $nameAtRequest);
        $copy = $this->postJson('/api/transfers/'.$request, ['action' => 'approve'])->assertOk()->json('id');
        $this->assertNotSame($this->site->id, $copy);
        $this->site->update(['name' => '送付元の新しい現場名']);
        $this->getJson('/api/customers/'.$copy)->assertOk()->assertJsonPath('customer.name', '承認時の現場');
        $this->putJson('/api/customers/'.$copy, ['name' => '受取側の新しい現場名', 'settings' => ['capacity' => 10],
            'version' => 1, 'token' => (string) Str::uuid()])->assertOk();
        $this->recipient->update(['name' => '現在の担当']);
        Company::whereKey($this->owner->company_id)->update(['name' => '現在の送付会社']);
        Company::whereKey($this->recipient->company_id)->update(['name' => '現在の受取会社']);
        $this->postJson('/api/transfers/'.$request, ['action' => 'approve'])->assertOk()->assertJsonPath('id', $copy);
        $expected = ['id' => $request, 'customer_name' => '承認時の現場', 'source' => '承認時の送付会社',
            'target' => '承認時の受取会社', 'recipient_name' => '承認時の担当', 'status' => 'approved'];
        $this->getJson('/api/transfers')->assertOk()->assertJsonFragment($expected);

        $this->asUser($this->owner);
        $this->getJson($sourceUrl)->assertOk()->assertJsonPath('customer.name', '送付元の新しい現場名');
        $this->postJson('/api/archive/customer/'.$this->site->id, ['action' => 'archive'])->assertOk();
        $this->postJson('/api/archive/customer/'.$this->site->id, ['action' => 'purge'])->assertOk();
        $this->getJson('/api/transfers')->assertOk()->assertJsonFragment($expected);
        $this->asUser($this->recipient);
        $this->getJson('/api/customers/'.$copy)->assertOk()->assertJsonPath('customer.name', '受取側の新しい現場名');
        $this->postJson('/api/archive/customer/'.$copy, ['action' => 'archive'])->assertOk();
        $this->postJson('/api/archive/customer/'.$copy, ['action' => 'purge'])->assertOk();
        $this->getJson('/api/transfers')->assertOk()->assertJsonFragment($expected);
        $this->asUser(User::factory()->create(['admin' => true]));
        $this->getJson('/api/transfers')->assertOk()->assertExactJson([]);
    }

    public function test_cancelled_and_unfinished_transfers_keep_request_names_after_source_purge(): void
    {
        $url = '/api/customers/'.$this->site->id.'/transfers';
        $payload = ['login_id' => $this->recipient->login_id, 'categories' => ['basic']];
        $cancelled = $this->postJson($url, $payload)->assertOk()->json('id');
        $nameAtRequest = $this->site->name;
        $this->site->update(['name' => '再申請時の現場']);
        $this->postJson('/api/transfers/'.$cancelled, ['action' => 'cancel'])->assertOk();
        $pending = $this->postJson($url, $payload)->assertOk()->json('id');
        $this->site->update(['name' => '削除直前の名称']);
        $archive = '/api/archive/customer/'.$this->site->id;
        $this->postJson($archive, ['action' => 'archive'])->assertOk();
        $this->postJson($archive, ['action' => 'purge'])->assertOk();
        $this->asUser($this->recipient);
        $this->getJson('/api/transfers')->assertOk()->assertJsonCount(2)
            ->assertJsonFragment(['id' => $cancelled, 'customer_name' => $nameAtRequest, 'status' => 'cancelled'])
            ->assertJsonFragment(['id' => $pending, 'customer_name' => '再申請時の現場', 'status' => 'cancelled']);
        $this->postJson('/api/transfers/'.$pending, ['action' => 'approve'])->assertConflict();
        $this->getJson('/api/customers')->assertOk()->assertJsonCount(0, 'customers');
    }

    public function test_archive_restore_keeps_previously_archived_documents_and_revokes_external_sharing(): void
    {
        $invoice = $this->saveReport('invoice');
        $monthly = $this->saveReport();
        $url = '/api/archive/customer/'.$this->site->id;
        $this->postJson('/api/customers/'.$this->site->id.'/people', ['login_id' => $this->recipient->login_id, 'role' => 'viewer'])->assertOk();
        $this->postJson('/api/archive/report/'.$invoice->id, ['action' => 'archive'])->assertOk();
        $this->postJson($url, ['action' => 'archive'])->assertOk();
        $this->getJson('/api/customers/'.$this->site->id)->assertNotFound();
        $this->postJson($url, ['action' => 'restore'])->assertOk();
        $this->assertNull($monthly->fresh()->archived_at);
        $this->assertNotNull($invoice->fresh()->archived_at);
        $this->asUser($this->recipient);
        $this->getJson('/api/customers/'.$this->site->id)->assertNotFound();
        $this->postJson($url, ['action' => 'archive'])->assertNotFound();
    }

    public function test_financial_transfer_copies_only_the_selected_document_and_basic_settings(): void
    {
        $this->owner->update(['profile' => ['emergency' => 'private contact']]);
        $settings = ['monthly_months' => [11], 'annual_months' => [3], 'capacity' => 500,
            'equipment' => [['id' => (string) Str::uuid(), 'name' => '保護機器', 'serial' => 'private serial']],
            'test_points' => [['id' => (string) Str::uuid(), 'kind' => 'ground', 'name' => '測定箇所']],
            'billing' => ['bank' => 'billing master'], 'standard_notes' => 'internal template'];
        $this->site->update(['settings' => $settings]);
        $storedSettings = $this->site->fresh()->settings;
        $invoice = $this->saveReport('invoice');
        $receipt = $this->saveReport('receipt');
        $rawSnapshot = fn (Report $report) => json_decode(DB::table('reports')->where('id', $report->id)->value('snapshot'), true);
        $expected = ['customer' => $this->site->name, 'inspector' => $this->owner->name, 'company' => $this->owner->identity()['company'], 'settings' => []];
        $this->assertEquals($expected, $rawSnapshot($invoice));
        $this->assertEquals($expected, $rawSnapshot($receipt));
        // Simulate a document stored by the old application before the data migration.
        DB::table('reports')->where('id', $invoice->id)->update(['snapshot' => json_encode([
            ...$expected, 'profile' => $this->owner->profile, 'settings' => $settings,
        ])]);
        $url = '/api/customers/'.$this->site->id;
        $request = $this->postJson($url.'/transfers', ['login_id' => $this->recipient->login_id, 'categories' => ['basic', 'invoice']])->assertOk()->json('id');
        $this->asUser($this->recipient);
        $id = $this->postJson('/api/transfers/'.$request, ['action' => 'approve'])->assertOk()->json('id');
        $copy = $this->getJson('/api/customers/'.$id)->assertOk()->assertJsonCount(1, 'reports')
            ->assertJsonPath('reports.0.fields.lines.0.price', 1100)->json();
        $this->assertEquals(['monthly_months' => [11], 'annual_months' => [3]], $copy['customer']['settings']);
        $this->assertEquals($expected, $copy['reports'][0]['snapshot']);
        $this->assertEquals($expected, $rawSnapshot(Report::findOrFail($copy['reports'][0]['id'])));
        $this->get('/api/reports/'.$copy['reports'][0]['id'].'/pdf/main')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame($storedSettings, $this->site->fresh()->settings);
    }

    public function test_shared_legacy_inspections_return_only_their_historical_form_data(): void
    {
        $monthly = $this->saveReport('monthly', true);
        $annual = $this->saveReport('annual', true);
        $transformer = ['id' => (string) Str::uuid(), 'type' => 'transformer', 'name' => '変圧器', 'serial' => 'TR-01', 'phase' => '3'];
        $machine = ['id' => (string) Str::uuid(), 'type' => 'machine', 'name' => '遮断器', 'manufacturer' => '製造者'];
        $old = ['customer' => '点検当時の名称', 'company' => '点検会社', 'inspector' => '点検担当',
            'profile' => ['affiliation' => '所属団体', 'emergency' => 'private contact', 'address' => 'private address'],
            'settings' => ['equipment' => [$transformer, $machine], 'meter_method' => 'current', 'multiplier' => 2,
                'annual_tests' => ['ground'], 'test_points' => [
                    ['id' => (string) Str::uuid(), 'kind' => 'ground', 'name' => '有効な箇所'],
                    ['id' => (string) Str::uuid(), 'kind' => 'low', 'name' => '選択外の箇所']],
                'standard_notes' => 'internal template'],
            'previous' => ['date' => '2026-10-23', 'values' => ['all' => '0.00']], 'usage' => ['all' => '2.00']];
        DB::table('reports')->whereIn('id', [$monthly->id, $annual->id])->update(['snapshot' => json_encode($old)]);
        $url = '/api/customers/'.$this->site->id;
        $this->postJson($url.'/people', ['login_id' => $this->recipient->login_id, 'role' => 'editor'])->assertOk();
        $this->asUser($this->recipient);
        $reports = collect($this->getJson($url)->assertOk()->json('reports'))->keyBy('kind');
        $snapshot = $reports['monthly']['snapshot'];
        $this->assertSame(['affiliation' => '所属団体'], $snapshot['profile']);
        $this->assertSame([$transformer], $snapshot['settings']['equipment']);
        $this->assertSame('0.00', $snapshot['previous']['values']['all']);
        $this->assertSame('2.00', $snapshot['usage']['all']);
        $this->assertArrayNotHasKey('standard_notes', $snapshot['settings']);
        $this->assertArrayNotHasKey('profile', $reports['annual']['snapshot']);
        $this->assertCount(2, $reports['annual']['snapshot']['settings']['equipment']);
        $this->assertCount(1, $reports['annual']['snapshot']['settings']['test_points']);
        $this->getJson('/api/reports?kind=monthly')->assertOk()->assertJsonMissingPath('rows.data.0.snapshot')->assertJsonMissingPath('rows.data.0.fields');
        $payload = ['kind' => 'monthly', 'date' => $monthly->date, 'fields' => ['current_all' => '0'], 'version' => 0, 'token' => (string) Str::uuid(), 'complete' => true];
        $this->putJson($url.'/reports/'.$monthly->id, $payload)->assertConflict()->assertJsonMissingPath('current.snapshot.profile.emergency');
        $payload['version'] = 1;
        $this->putJson($url.'/reports/'.$monthly->id, $payload)->assertOk()->assertJsonMissingPath('report.snapshot.profile.emergency');
        $this->putJson($url.'/reports/'.$monthly->id, $payload)->assertOk()->assertJsonPath('report.version', 2)->assertJsonMissingPath('report.snapshot.profile.emergency');

        $this->asUser($this->owner);
        $this->site->update(['settings' => ['equipment' => [$machine], 'billing' => ['bank' => 'private bank']]]);
        $request = $this->postJson($url.'/transfers', ['login_id' => $this->recipient->login_id, 'categories' => ['basic', 'equipment', 'monthly', 'annual']])->assertOk()->json('id');
        $this->asUser($this->recipient);
        $id = $this->postJson('/api/transfers/'.$request, ['action' => 'approve'])->assertOk()->json('id');
        $copy = $this->getJson('/api/customers/'.$id)->assertOk()->assertJsonCount(2, 'reports')->json();
        $this->assertSame(['equipment' => [$machine]], $copy['customer']['settings']);
        $copiedAnnual = collect($copy['reports'])->firstWhere('kind', 'annual');
        $this->assertSame('点検当時の名称', $copiedAnnual['snapshot']['customer']);
        $this->assertCount(2, $copiedAnnual['snapshot']['settings']['equipment']);
        $this->assertArrayNotHasKey('profile', $copiedAnnual['snapshot']);
        $this->get('/api/reports/'.$copiedAnnual['id'].'/pdf/machines')->assertOk();
    }

    public function test_privacy_migration_minimizes_archived_documents_and_preserves_recipient_edits(): void
    {
        $receipt = $this->saveReport('receipt');
        $original = ['customer' => '発行時の名称', 'company' => '発行会社', 'inspector' => '担当',
            'profile' => ['emergency' => 'private contact'], 'settings' => ['capacity' => 200]];
        DB::table('reports')->where('id', $receipt->id)->update(['snapshot' => json_encode($original), 'archived_at' => now()]);
        $settings = ['monthly_months' => [11], 'capacity' => 200];
        $customerUrl = '/api/customers/'.$this->site->id;
        $copies = [];
        foreach ([false, true] as $edited) {
            $this->asUser($this->owner);
            $transfer = $this->postJson($customerUrl.'/transfers', ['categories' => ['basic'], 'login_id' => $this->recipient->login_id])->assertOk()->json('id');
            $this->asUser($this->recipient);
            $id = $this->postJson('/api/transfers/'.$transfer, ['action' => 'approve'])->assertOk()->json('id');
            DB::table('customers')->where('id', $id)->update(['settings' => json_encode($settings)]);
            if ($edited) {
                $this->putJson('/api/customers/'.$id, ['name' => 'B社の現場', 'settings' => ['capacity' => 350],
                    'version' => 1, 'token' => (string) Str::uuid()])->assertOk();
            }
            $copies[] = $id;
        }
        $migration = require database_path('migrations/2026_11_24_083541_minimize_inspection_document_snapshots.php');
        $migration->up();
        $migration->up();
        $raw = json_decode(DB::table('reports')->where('id', $receipt->id)->value('snapshot'), true);
        $this->assertEquals(['customer' => '発行時の名称', 'company' => '発行会社', 'inspector' => '担当', 'settings' => []], $raw);
        $this->assertSame(1, $receipt->fresh()->version);
        $this->assertEquals(['monthly_months' => [11]], Customer::findOrFail($copies[0])->settings);
        $this->assertSame(2, Customer::findOrFail($copies[0])->version);
        $this->assertEquals(['capacity' => 350], Customer::findOrFail($copies[1])->settings);
        $access = $this->getJson('/api/access?'.http_build_query(['ids' => $copies, 'versions' => [$copies[0] => 1, $copies[1] => 2]]))->assertOk()->json('sites');
        $this->assertEquals(['monthly_months' => [11]], $access[$copies[0]]['customer']['settings']);
        $this->assertArrayNotHasKey('customer', $access[$copies[1]]);
    }

    public function test_account_expiration_last_manager_and_password_reset(): void
    {
        $this->withSession(['expires' => time() - 1])->getJson('/api/session')->assertUnauthorized();
        $this->asUser($this->owner);
        $this->patchJson('/api/accounts/'.$this->owner->id, ['admin' => false])->assertUnprocessable();
        $this->postJson('/api/customers/'.$this->site->id.'/people', ['role' => 'viewer', 'login_id' => $this->owner->login_id])->assertUnprocessable();
        DB::table('challenges')->insert(['kind' => 'password', 'user_id' => $this->owner->id, 'digest' => Hash::make('123456'), 'destination' => $this->owner->email, 'expires' => now()->addMinutes(5)]);
        $reset = ['login_id' => $this->owner->login_id, 'password' => 'new-password-here', 'code' => '123456'];
        $this->postJson('/api/verify/password', $reset)->assertOk();
        $this->postJson('/api/verify/password', $reset)->assertUnprocessable();
        $this->assertTrue(Hash::check('test-password', $this->recipient->fresh()->password));
        $this->assertNotEquals($this->owner->auth_version, $this->owner->fresh()->auth_version);
    }

    public function test_csv_counts_and_invoice_pdf_for_more_than_twelve_lines(): void
    {
        $this->saveReport();
        $this->getJson('/api/reports?kind=monthly&customer=unmatched')->assertOk()->assertJsonPath('filtered', 0)->assertJsonPath('all', 1);
        $response = $this->get('/api/reports?kind=monthly&scope=all&customer=unmatched&csv=1&count=1')->assertOk();
        $this->assertStringContainsString($this->site->name, $response->streamedContent());
        $invoice = $this->saveReport('invoice');
        $lines = array_map(fn (int $n) => ['quantity' => 2, 'price' => 1100, 'name' => sprintf('ITEM-%02d', $n)], range(1, 28));
        $this->putJson('/api/customers/'.$this->site->id.'/reports/'.$invoice->id, ['kind' => 'invoice', 'version' => 1, 'token' => (string) Str::uuid(), 'date' => '2026-11-23', 'complete' => false, 'fields' => ['lines' => $lines]])->assertOk();
        $res = $this->get('/api/reports/'.$invoice->id.'/pdf/main')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $res->getContent());
        $reader = new PdfReader(new PdfParser(StreamReader::createByString($res->getContent())));
        $this->assertSame(3, $reader->getPageCount());
        foreach (array_chunk($lines, 12) as $i => $pageLines) {
            $page = $reader->getPage($i + 1)->getContentStream();
            foreach ($pageLines as $line) {
                $this->assertStringContainsString(mb_convert_encoding($line['name'], 'UTF-16BE', 'UTF-8'), $page);
            }
        }
    }

    public function test_financial_document_line_limits_and_pdf_footers_including_the_appendix(): void
    {
        $addresseePrefix = '株式会社架空電気設備総合サービス';
        $longAddressee = $addresseePrefix.str_repeat(' 電気設備管理センター', 6);
        $encode = static fn (string $text): string => mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');

        foreach (['invoice', 'receipt'] as $kind) {
            $id = (string) Str::uuid();
            $url = '/api/customers/'.$this->site->id.'/reports/'.$id;
            $reference = strtoupper($kind).'-TEST';
            $lines = array_map(
                fn (int $number): array => ['name' => sprintf('DEMO-LINE-%02d', $number), 'quantity' => 1, 'price' => $kind === 'invoice' ? 1100 : 1000],
                range(1, 13),
            );
            $payload = [
                'kind' => $kind, 'version' => 0, 'token' => (string) Str::uuid(), 'date' => '2026-12-16', 'complete' => false,
                'fields' => ['lines' => array_slice($lines, 0, 12), 'finance_addressee' => '架空電気工場'],
            ];
            $this->putJson($url, $payload)->assertOk()->assertJsonCount(12, 'report.fields.lines');
            $firstPdf = $this->get("/api/reports/$id/pdf/main")->assertOk()->getContent();
            $reader = new PdfReader(new PdfParser(StreamReader::createByString($firstPdf)));
            $this->assertSame(1, $reader->getPageCount());
            $page = $reader->getPage(1)->getContentStream();
            $this->assertStringContainsString($encode('架空電気工場'), $page);
            $this->assertStringContainsString($encode('帳票番号　'.$id), $page);
            $this->assertStringContainsString($encode('1 / 1'), $page);

            $payload['version'] = 1;
            $payload['token'] = (string) Str::uuid();
            $payload['fields'] = [
                'lines' => $lines,
                'finance_addressee' => $longAddressee,
                'common_reference' => $reference,
            ];
            if ($kind === 'receipt') {
                $this->putJson($url, $payload)->assertUnprocessable()
                    ->assertJsonPath('errors.lines.0', '領収書の明細は12件まで入力できます。');
                $payload['fields']['lines'] = array_slice($lines, 0, 12);
            }
            $payload['fields']['lines'][0]['name'] .= str_repeat(' 他の別紙項目を保持', 6);
            $this->putJson($url, $payload)->assertOk()->assertJsonCount($kind === 'invoice' ? 13 : 12, 'report.fields.lines');
            $pdf = $this->get("/api/reports/$id/pdf/main")->assertOk()->getContent();
            $reader = new PdfReader(new PdfParser(StreamReader::createByString($pdf)));
            $pages = $kind === 'invoice' ? 3 : 2;
            $this->assertSame($pages, $reader->getPageCount());
            foreach (range(1, $pages) as $number) {
                $page = $reader->getPage($number)->getContentStream();
                $this->assertStringContainsString($encode('帳票番号　'.$reference), $page);
                $this->assertStringContainsString($encode("$number / $pages"), $page);
                if ($number < $pages) {
                    $this->assertStringContainsString($encode('別紙 1'), $page);
                    $this->assertStringNotContainsString($encode($addresseePrefix), $page);
                } else {
                    $this->assertSame(1, substr_count($page, $encode($addresseePrefix)));
                    $this->assertStringContainsString($encode('他の別紙項目を保持'), $page);
                }
            }
            $lastDetailPage = $reader->getPage($pages - 1)->getContentStream();
            $this->assertStringContainsString($encode($kind === 'invoice' ? 'DEMO-LINE-13' : 'DEMO-LINE-12'), $lastDetailPage);
            $this->assertStringContainsString($encode($kind === 'invoice' ? '14300 円' : '13200 円'), $lastDetailPage);
        }
    }

    public function test_csv_preserves_order_scope_and_historical_columns_across_batches(): void
    {
        $this->site->update(['name' => '対象工場']);
        $device = (string) Str::uuid();
        $report = ['customer_id' => $this->site->id, 'updated_by' => $this->owner->id, 'date' => '2026-11-23'];
        $note = str_repeat('点検', 4000).",\"済\"\n";
        foreach (range(116, 1) as $n) {
            $reference = sprintf('R-%03d', $n);
            $settings = $n === 36 ? ['equipment' => [['id' => $device, 'name' => '旧設備', 'type' => 'transformer']]] : [];
            $fields = ['common_reference' => $reference, 'notes_notes' => $note];
            if ($n === 36) {
                $fields['eq_'.$device.'_rs'] = 0;
            }
            Report::factory()->create([
                ...$report, 'id' => sprintf('00000000-0000-4000-8000-%012d', $n),
                'date' => $n > 36 ? '2026-11-23' : '2026-11-22',
                'snapshot' => ['settings' => $settings], 'fields' => $fields,
            ]);
        }
        $otherSite = Customer::factory()->create(['name' => '別の管理現場', 'company_id' => $this->owner->company_id]);
        Report::factory()->create([...$report, 'customer_id' => $otherSite->id, 'fields' => ['common_reference' => '別現場']]);
        Report::factory()->create([...$report, 'customer_id' => Customer::factory()->create(['company_id' => $this->recipient->company_id])->id]);
        Report::factory()->create([...$report, 'archived_at' => now()]);
        Report::factory()->create([...$report, 'kind' => 'annual']);

        $url = '/api/reports?kind=monthly&csv=1&customer='.urlencode('対象工場');
        $this->getJson($url.'&scope=filtered&count=115')->assertConflict();
        $response = $this->get($url.'&scope=filtered&count=116')->assertOk();
        $csv = $response->streamedContent();
        $response->assertHeader('Content-Length', (string) strlen($csv));
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $file = new SplTempFileObject;
        $file->fwrite(substr($csv, 3));
        $file->rewind();
        $headers = $file->fgetcsv(',', '"', '');
        $refIndex = array_search('基本情報 管理番号', $headers, true);
        $noteIndex = array_search('記事 共通記事', $headers, true);
        $deviceIndex = array_search('旧設備 R–S線間電圧', $headers, true);
        $this->assertIsInt($refIndex);
        $this->assertIsInt($noteIndex);
        $this->assertIsInt($deviceIndex);
        foreach ([...range(37, 116), ...range(1, 36)] as $n) {
            $row = $file->fgetcsv(',', '"', '');
            $this->assertSame(sprintf('R-%03d', $n), $row[$refIndex]);
            $this->assertSame($note, $row[$noteIndex]);
            $this->assertSame($n === 36 ? '0' : '', $row[$deviceIndex]);
        }
        $this->assertFalse($file->fgetcsv(',', '"', ''));
        $all = $this->get($url.'&scope=all&count=117')->assertOk()->streamedContent();
        $this->assertStringContainsString('別現場', $all);
        $empty = $this->get($url.'&scope=filtered&count=0&from=2026-12-01')->assertOk()->streamedContent();
        $this->assertSame("\xEF\xBB\xBF顧客名,点検日,更新者,状態\n", $empty);
    }

    public function test_csv_and_pdf_share_capacity_and_normal_requests_continue(): void
    {
        config(['inspection.export_concurrency' => 2]);
        $report = $this->saveReport();
        $csv = '/api/reports?kind=monthly&csv=1';
        $pdf = '/api/reports/'.$report->id.'/pdf/main';
        ReportExportSlots::run(function () use ($csv, $pdf): void {
            $this->getJson($csv.'&count=0')->assertConflict();
            $this->get($csv.'&count=1')->assertOk();
            ReportExportSlots::run(function () use ($csv, $pdf): void {
                foreach ([$csv, $pdf] as $url) {
                    $this->getJson($url)->assertServiceUnavailable()->assertHeader('Retry-After', '5')
                        ->assertJsonPath('message', '帳票の出力が混み合っています。少し時間をおいてもう一度お試しください。');
                }
                $this->getJson('/api/reports?kind=monthly')->assertOk()->assertJsonPath('all', 1);
                $this->getJson('/api/customers')->assertOk();
            });
            $this->get($pdf)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        });
    }

    public function test_seventh_transformer_persists_zero_and_has_a_pdf_appendix(): void
    {
        $equipment = [];
        for ($n = 1; $n <= 7; $n++) {
            $equipment[] = ['type' => 'transformer', 'id' => (string) Str::uuid(), 'name' => '動力変圧器'.$n, 'capacity' => '200'];
        }
        $url = '/api/customers/'.$this->site->id;
        $this->putJson($url, ['name' => '工場', 'settings' => ['equipment' => $equipment], 'token' => (string) Str::uuid(), 'version' => 1])->assertOk()->assertJsonCount(7, 'customer.settings.equipment');
        $reportId = (string) Str::uuid();
        $key = 'eq_'.$equipment[6]['id'].'_rs';
        $this->putJson("$url/reports/$reportId", ['kind' => 'monthly', 'version' => 0, 'date' => '2026-11-23', 'token' => (string) Str::uuid(), 'complete' => true, 'fields' => [$key => '0.00']])->assertOk()->assertJsonPath('report.fields.'.$key, '0.00');
        $pdf = $this->get('/api/reports/'.$reportId.'/pdf/main')->assertOk()->getContent();
        $reader = new Mpdf(['tempDir' => storage_path('framework/cache/mpdf')]);
        $source = StreamReader::createByString($pdf);
        $this->assertSame(2, $reader->setSourceFile($source));
    }

    public function test_old_login_name_cannot_be_assigned_to_another_account(): void
    {
        $old = $this->owner->login_id;
        $this->patchJson('/api/accounts/'.$this->owner->id, ['login_id' => 'renamed-owner'])->assertOk();
        $this->postJson('/api/accounts', ['name' => '新しい担当者', 'email' => $this->owner->email, 'login_id' => $old])->assertUnprocessable();
        $this->postJson('/api/login', ['login_id' => $old, 'password' => 'test-password'])->assertUnprocessable();
        $this->postJson('/api/login', ['login_id' => 'renamed-owner', 'password' => 'test-password'])->assertOk()->assertJsonPath('user.id', $this->owner->id);
    }

    public function test_offline_permission_refresh_removes_archived_reports_and_other_companies(): void
    {
        $report = $this->saveReport();
        $url = '/api/access?ids[]='.$this->site->id;
        $this->getJson($url)->assertJsonPath('sites.'.$this->site->id.'.ids.0', $report->id);
        $this->postJson('/api/archive/report/'.$report->id, ['action' => 'archive'])->assertOk();
        $this->getJson($url)->assertJsonCount(0, 'sites.'.$this->site->id.'.ids');
        $this->asUser($this->recipient);
        $this->getJson($url)->assertJsonCount(0, 'sites');
    }

    public function test_current_account_header_and_expired_session_cannot_write(): void
    {
        $url = '/api/archive/customer/'.$this->site->id;
        $this->withHeader('X-Inspection-Account', 'another/account')->postJson($url, ['action' => 'archive'])->assertConflict();
        $this->asUser($this->owner);
        $this->withSession(['expires' => time() - 1])->postJson($url, ['action' => 'archive'])->assertUnauthorized();
        $this->assertNull($this->site->fresh()->archived_at);
    }
}
