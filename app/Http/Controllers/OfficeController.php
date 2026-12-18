<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Report;
use App\Models\ReportCsv;
use App\Models\ReportExportSlots;
use App\Models\ReportForm;
use App\Models\ReportSnapshot;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class OfficeController extends Controller
{
    public function invoices(Request $r): LengthAwarePaginator
    {
        $user = $r->user();
        abort_unless($user->admin, 403);
        $filters = $r->validate([
            'customer' => 'nullable|string|max:255',
            'person' => 'nullable|string|max:255',
            'page' => 'nullable|integer|min:1',
        ]);
        $query = Report::join('customers', 'customers.id', '=', 'reports.customer_id')
            ->join('users', 'users.id', '=', 'reports.updated_by')
            ->where('customers.company_id', $user->company_id)
            ->whereNull('customers.archived_at')->whereNull('reports.archived_at')->where('reports.kind', 'invoice');
        foreach (['customer' => 'customers.name', 'person' => 'users.name'] as $key => $column) {
            if ($r->filled($key)) {
                $query->where($column, 'like', '%'.$filters[$key].'%');
            }
        }

        return $query->orderByDesc('reports.date')->orderBy('reports.id')
            ->paginate(30, ['reports.id', 'reports.customer_id', 'reports.date', 'reports.fields', 'customers.name as customer', 'users.name as editor'])
            ->through(static function (Report $invoice): array {
                $fields = $invoice->fields ?? [];

                return [
                    ...$invoice->only(['id', 'customer_id', 'date', 'customer', 'editor']),
                    'subject' => $fields['common_subject'] ?? '',
                    'total' => ReportForm::totals('invoice', $fields['lines'] ?? [])['total'],
                ];
            });
    }

    public function billingSettings(Request $r): LengthAwarePaginator
    {
        $user = $r->user();
        abort_unless($user->admin, 403);
        $filters = $r->validate([
            'customer' => 'nullable|string|max:255',
            'person' => 'nullable|string|max:255',
            'page' => 'nullable|integer|min:1',
        ]);
        $query = Customer::where('company_id', $user->company_id)->whereNull('archived_at');
        $employees = DB::table('assignments')->join('users', 'users.id', '=', 'assignments.user_id')
            ->where('users.company_id', $user->company_id)->where('users.active', true);
        if ($r->filled('customer')) {
            $query->where('name', 'like', '%'.$filters['customer'].'%');
        }
        if ($r->filled('person')) {
            $query->whereIn('id', (clone $employees)->where('users.name', 'like', '%'.$filters['person'].'%')->select('assignments.customer_id'));
        }

        $customers = $query->orderBy('name')->orderBy('id')->paginate(30, ['id', 'name', 'settings']);
        $names = $employees->whereIn('assignments.customer_id', $customers->getCollection()->modelKeys())
            ->orderBy('users.name')->get(['assignments.customer_id', 'users.name'])->groupBy('customer_id');

        return $customers->through(static fn (Customer $customer): array => [
            ...$customer->only(['id', 'name']),
            'people' => $names->get($customer->id, collect())->pluck('name')->all(),
            'billing' => Arr::only($customer->settings['billing'] ?? [], ['addressee', 'issuer', 'address', 'bank', 'deadline']),
        ]);
    }

    public function archive(Request $r)
    {
        $user = $r->user();
        abort_unless($user->admin, 403);
        $customers = Customer::where('company_id', $user->company_id);

        return ['customers' => (clone $customers)->whereNotNull('archived_at')->get(['id', 'name', 'archived_at']),
            'reports' => Report::join('customers', 'customers.id', '=', 'reports.customer_id')->where('customers.company_id', $user->company_id)->whereNull('customers.archived_at')->whereNotNull('reports.archived_at')->get(['reports.id', 'customers.name', 'reports.date', 'reports.kind'])];
    }

    public function archiveAction(Request $r, string $type, string $id)
    {
        $user = $r->user();
        abort_unless($user->admin, 403);
        $r->validate(['action' => 'required|in:archive,restore,purge']);

        return DB::transaction(function () use ($user, $type, $id, $r) {
            $cid = $type === 'customer' ? $id : Report::whereKey($id)->value('customer_id');
            $customer = Customer::where('company_id', $user->company_id)->lockForUpdate()->findOrFail($cid);
            $entry = $type === 'customer' ? $customer : Report::where('customer_id', $cid)->lockForUpdate()->findOrFail($id);
            if ($type !== 'customer') {
                abort_if($customer->archived_at, 409, '先に顧客を復元してください。');
            }
            $archive = $r->action === 'archive';
            abort_unless($archive === ($entry->archived_at === null), 409);
            if ($r->action === 'purge') {
                if ($type === 'customer') {
                    DB::table('transfers')->where(['customer_id' => $cid, 'status' => 'pending'])
                        ->update(['status' => 'cancelled', 'updated_at' => now()]);
                }
                $reportIds = $type === 'customer' ? Report::where('customer_id', $cid)->select('id') : [$id];
                DB::table('changes')->where('event', 'report.update')->whereIn('subject', $reportIds)->delete();
                $entry->delete();
            } else {
                $entry->archived_at = $archive ? now() : null;
                $entry->increment('version');
                $entry->save();
                if ($type === 'customer') {
                    $related = Report::where('customer_id', $cid);
                    if ($archive) {
                        $related->whereNull('archived_at');
                    } else {
                        $related->where('parent_archived', true);
                    }
                    $related->update(['archived_at' => $entry->archived_at, 'parent_archived' => $archive, 'version' => DB::raw('version + 1')]);
                    if ($archive) {
                        DB::table('assignments')->where('customer_id', $cid)->whereIn('user_id', User::where('company_id', '!=', $user->company_id)->select('id'))->delete();
                    }
                }
            }
            $this->record($user, $type.'.'.$r->action, $id);

            return ['ok' => true];
        }, 3);
    }

    public function reports(Request $r)
    {
        $user = $r->user();
        abort_unless($user->admin, 403);
        $r->validate([
            'kind' => 'required|in:monthly,annual',
            'scope' => 'nullable|in:filtered,all',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
            'customer' => 'nullable|string|max:255',
            'person' => 'nullable|string|max:255',
            'count' => 'nullable|integer|min:0']);
        $base = Report::join('customers', 'reports.customer_id', '=', 'customers.id')->join('users', 'users.id', '=', 'reports.updated_by')->whereIn('customers.id', Customer::visible($user)->select('customers.id'))->whereNull('reports.archived_at')->where('reports.kind', $r->kind);
        $query = clone $base;
        if ($r->scope !== 'all') {
            foreach (['customer' => 'customers.name', 'person' => 'users.name'] as $param => $column) {
                if ($r->filled($param)) {
                    $query->where($column, 'like', '%'.$r->input($param).'%');
                }
            }
            if ($r->filled('from')) {
                $query->where('date', '>=', $r->input('from'));
            }
            if ($r->filled('to')) {
                $query->where('date', '<=', $r->input('to'));
            }
        }
        $query->select('reports.id', 'reports.customer_id', 'reports.kind', 'reports.date', 'reports.complete', 'customers.name as customer', 'users.name as editor')->orderByDesc('reports.date')->orderBy('reports.id');
        if (! $r->boolean('csv')) {
            $columns = ReportForm::tableColumns($r->kind);
            $rows = (clone $query)->addSelect('reports.fields', 'reports.snapshot')->paginate(30)
                ->through(static function (Report $report) use ($columns): array {
                    $snapshot = ReportSnapshot::forDocument($report->kind, $report->snapshot ?? []);

                    return [
                        ...$report->only(['id', 'customer_id', 'kind', 'date', 'complete', 'customer', 'editor']),
                        'inspector' => $snapshot['inspector'] ?? null,
                        'values' => ReportForm::tableValues($report->kind, $snapshot['settings'], $report->fields ?? [], $columns),
                    ];
                });

            return ['rows' => $rows, 'columns' => $columns, 'filtered' => $rows->total(), 'all' => $base->count()];
        }

        return ReportExportSlots::run(fn () => ReportCsv::download(
            $query, $r->kind, $r->filled('count') ? $r->integer('count') : null
        ));
    }
}
