<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Customer;
use App\Models\InspectionPdf;
use App\Models\Report;
use App\Models\ReportExportSlots;
use App\Models\ReportForm;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ReportController extends Controller
{
    public function save(Request $r, Customer $customer, string $id)
    {
        $data = $r->validate([
            'kind' => ['required', Rule::in(Report::kinds())],
            'date' => 'required|date_format:Y-m-d',
            'fields' => 'present|array',
            'complete' => 'required|boolean',
            'version' => 'required|integer|min:0',
            'token' => 'required|uuid']);
        $data['version'] = (int) $data['version'];
        $user = $r->user();

        return DB::transaction(function () use ($user, $customer, $data, $id) {
            $customer = Customer::lockForUpdate()->findOrFail($customer->id);
            $customer->check($user, 'write');
            $financial = Report::financial($data['kind']);
            abort_if($financial && $user->company_id !== $customer->company_id, 403);
            $report = Report::lockForUpdate()->find($id);
            if ($report) {
                abort_unless($report->customer_id === $customer->id && $report->kind === $data['kind'] && ! $report->archived_at, 404);
                abort_if($report->copied, 403);
            }
            $digest = $this->fingerprint($customer->id.$id, $data);
            $prior = $this->replayed($user, $data['token'], $digest);
            if ($prior) {
                abort_unless($report, 410);

                return ['report' => $report->present(), 'saved_version' => $prior->version];
            }
            if ($report && $report->version !== $data['version']) {
                if ($report->updated_by !== $user->id) {
                    $recipient = User::find($report->updated_by);
                    if ($recipient?->active && $customer->role($recipient)) {
                        $this->notify($recipient->email, '報告書の同時編集', '同じ報告書に別の変更があります。ログインして内容を確認してください。');
                    }
                }

                return response()->json(['message' => '別の更新があります。項目ごとに採用する内容を選んでください。', 'current' => $report->present()], 409);
            }
            abort_if(! $report && $data['version'] !== 0, 410);
            $before = $report?->toArray();
            $report ??= new Report(['id' => $id, 'customer_id' => $customer->id, 'kind' => $data['kind']]);
            $snapshot = $report->snapshot ?? [
                'customer' => $customer->name,
                'company' => Company::findOrFail($user->company_id)->name,
                'inspector' => $user->name,
                'profile' => ['affiliation' => $user->profile['affiliation'] ?? null],
                'settings' => $customer->settings,
            ];
            if ($report->kind === 'monthly') {
                $frozen = $report->complete && isset($snapshot['previous']);
                $previous = $frozen ? null : Report::where('customer_id', $customer->id)->where('id', '!=', $id)->where('kind', 'monthly')->whereNull('archived_at')->where('date', '<', $data['date'])->orderByDesc('date')->orderByDesc('id')->first();
                $method = $snapshot['settings']['meter_method'] ?? 'confirmed';
                $values = [];
                $usage = [];
                foreach (['all', 'active', 'reactive', 'demand'] as $metric) {
                    $key = $method.'_'.$metric;
                    $old = $frozen ? ($snapshot['previous']['values'][$metric] ?? null) : ($previous?->fields[$key] ?? null);
                    $new = $data['fields'][$key] ?? null;
                    $values[$metric] = $old;
                    if ($metric !== 'demand' && is_numeric($new) && is_numeric($old)) {
                        $usage[$metric] = number_format(((float) $new - (float) $old) * ($snapshot['settings']['multiplier'] ?? 1), 2, '.', '');
                    }
                }
                $snapshot['previous'] = ['date' => $frozen ? $snapshot['previous']['date'] : $previous?->date, 'values' => $values];
                $snapshot['usage'] = $usage;
            }
            $fields = ReportForm::validateFields($report->kind, $snapshot['settings'], $data['fields']);
            $report->fill([
                'fields' => $fields,
                'snapshot' => $snapshot,
                'date' => $data['date'],
                'complete' => $data['complete'],
                'updated_by' => $user->id]);
            $report->version = $data['version'] + 1;
            $report->save();
            if ($before) {
                $this->record($user, 'report.update', $id, ['before' => $before, 'after' => $report->toArray()]);
            }
            $this->remember($user, $data['token'], $digest, $id, $report->version);

            return ['report' => $report->present(), 'saved_version' => $report->version];
        }, 3);
    }

    public function pdf(Request $r, Report $report, string $part = 'main')
    {
        $customer = Customer::findOrFail($report->customer_id);
        $customer->check($r->user());
        abort_if($report->archived_at || (Report::financial($report->kind) && $customer->company_id !== $r->user()->company_id), 404);
        abort_unless(in_array($part, $report->kind === 'annual' ? ['machines', 'tests'] : ['main'], true), 404);
        if ($r->has('version') && (string) $report->version !== $r->query('version')) {
            abort(409, '登録内容が更新されました。報告書を開き直して変更内容を確認してください。');
        }

        $pdf = ReportExportSlots::run(fn () => (new InspectionPdf($report, $part))->render());

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$report->kind.'-'.$report->date.'.pdf"',
            'Cache-Control' => 'private, no-store']);
    }
}
