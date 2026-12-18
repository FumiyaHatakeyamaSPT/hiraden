<?php

namespace App\Http\Controllers;

use App\Jobs\SendAccountNotice;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Report;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SharingController extends Controller
{
    public function people(Request $r, Customer $customer)
    {
        $customer->check($r->user(), 'manage');
        $users = DB::table('users')->join('companies', 'companies.id', '=', 'users.company_id');
        $columns = ['users.id', 'users.name', 'users.login_id', 'companies.name as company', 'users.company_id'];
        if ($r->filled('login_id')) {
            return ['match' => (clone $users)->where(['users.login_id' => $r->input('login_id'), 'users.active' => true])->first($columns)];
        }

        return [
            'assigned' => (clone $users)->join('assignments', 'assignments.user_id', '=', 'users.id')->where('customer_id', $customer->id)->get([...$columns, 'role']),
            'connections' => (clone $users)->join('connections', 'connections.user_id', '=', 'users.id')->where('connections.company_id', $customer->company_id)->where('active', true)->get($columns)];
    }

    public function assign(Request $r, Customer $customer)
    {
        $r->validate(['login_id' => 'required|string|max:80', 'role' => ['required', Rule::in(['viewer', 'editor', 'manager', 'remove'])]]);

        return DB::transaction(function () use ($r, $customer) {
            Company::whereKey($customer->company_id)->lockForUpdate()->firstOrFail();
            $customer = Customer::lockForUpdate()->findOrFail($customer->id);
            $customer->check($r->user(), 'manage');
            $target = User::where(['login_id' => $r->login_id, 'active' => true])->lockForUpdate()->firstOrFail();
            $external = $target->company_id !== $customer->company_id;
            abort_if($external && $r->role === 'manager', 422, '社外へ付与できる権限は閲覧者と記入者です。');
            $key = ['customer_id' => $customer->id, 'user_id' => $target->id];
            $old = DB::table('assignments')->where($key)->value('role');
            if ($old === 'manager' && $r->role !== 'manager') {
                abort_unless(DB::table('assignments')->join('users', 'users.id', '=', 'user_id')->where([
                    'customer_id' => $customer->id,
                    'role' => 'manager',
                    'active' => true])->where('user_id', '!=', $target->id)->exists(), 422, '最後の顧客管理者は解除できません。');
            }
            if ($r->role === 'remove') {
                DB::table('assignments')->where($key)->delete();
            } else {
                DB::table('assignments')->updateOrInsert($key, ['role' => $r->role]);
                if ($external) {
                    DB::table('connections')->insertOrIgnore(['company_id' => $customer->company_id, 'user_id' => $target->id]);
                    if (! $old) {
                        SendAccountNotice::dispatch($target->id, '顧客の共有が開始されました', "顧客を開く\n".url('/').'#/customer/'.$customer->id."\nログインしてご確認ください。");
                    }
                }
            }
            $this->record($r->user(), 'assignment', $customer->id, ['target' => $target->id, 'from' => $old, 'to' => $r->role]);

            return ['ok' => true];
        }, 3);
    }

    public function requestTransfer(Request $r, Customer $customer)
    {
        $customer->check($r->user(), 'office');
        $r->validate([
            'login_id' => 'required|string|max:80',
            'categories' => 'required|array|min:1',
            'categories.*' => ['distinct', Rule::in(['basic', 'equipment', ...Report::kinds()])]]);
        abort_unless(in_array('basic', $r->categories, true), 422, '基本情報は引継ぎに必須です。');
        abort_if(in_array('monthly', $r->categories) !== in_array('annual', $r->categories), 422, '報告書は月次・年次をまとめて選択してください。');

        return DB::transaction(function () use ($customer, $r) {
            $customer = Customer::lockForUpdate()->findOrFail($customer->id);
            $customer->check($r->user(), 'office');
            $target = User::where(['login_id' => $r->login_id, 'active' => true])->firstOrFail();
            abort_if($target->company_id === $customer->company_id, 422, '別会社の利用者を指定してください。');
            abort_if(DB::table('transfers')->where([
                'customer_id' => $customer->id,
                'target_company' => $target->company_id,
                'status' => 'pending'])->exists(), 409, '承認待ちの申請があります。');
            $id = DB::table('transfers')->insertGetId([
                'customer_id' => $customer->id,
                'source_company' => $customer->company_id,
                'target_company' => $target->company_id,
                'recipient' => $target->id,
                ...$this->transferNames($customer, $target),
                'categories' => json_encode($r->categories),
                'created_at' => now(),
                'updated_at' => now()]);
            foreach (User::where(['company_id' => $target->company_id, 'active' => true, 'admin' => true])->get() as $admin) {
                SendAccountNotice::dispatch($admin->id, '顧客引継ぎの申請', "会社管理から申請を確認してください。\n".url('/').'#/office');
            }

            return ['id' => $id];
        });
    }

    public function transfers(Request $r)
    {
        $user = $r->user();
        abort_unless($user->admin, 403);

        return DB::table('transfers')
            ->where('source_company', $user->company_id)->orWhere('target_company', $user->company_id)
            ->orderByDesc('id')
            ->get(['id', 'customer_name', 'source_company', 'target_company', 'source_name as source',
                'target_name as target', 'recipient_name', 'categories', 'status', 'result']);
    }

    /** @return array{customer_name: string, source_name: string, target_name: string, recipient_name: string} */
    private function transferNames(Customer $source, User $target): array
    {
        $companies = Company::whereKey([$source->company_id, $target->company_id])->pluck('name', 'id');

        return [
            'customer_name' => $source->name,
            'source_name' => $companies[$source->company_id],
            'target_name' => $companies[$target->company_id],
            'recipient_name' => $target->name,
        ];
    }

    public function decide(Request $r, int $id)
    {
        $user = $r->user();
        abort_unless($user->admin, 403);
        $r->validate(['action' => 'required|in:approve,cancel']);

        return DB::transaction(function () use ($user, $r, $id) {
            $user = User::lockForUpdate()->findOrFail($user->id);
            abort_unless($user->active && $user->admin, 403);
            $request = DB::table('transfers')->where('id', $id)->lockForUpdate()->firstOrFail();
            $approve = $r->action === 'approve';
            abort_unless(($approve ? $request->target_company : $request->source_company) === $user->company_id, 403);
            if ($approve && $request->status === 'approved') {
                return ['id' => $request->result];
            }
            abort_unless($request->status === 'pending', 409);
            $source = Customer::lockForUpdate()->findOrFail($request->customer_id);
            abort_unless($source->company_id === $request->source_company, 409);
            if (! $approve) {
                DB::table('transfers')->where('id', $id)->update(['status' => 'cancelled', 'updated_at' => now()]);

                return ['ok' => true];
            }
            abort_if($source->archived_at, 409, '元の顧客がアーカイブされています。');
            $target = User::where(['id' => $request->recipient, 'company_id' => $user->company_id, 'active' => true])->lockForUpdate()->firstOrFail();
            $cats = json_decode($request->categories, true);
            $name = $source->name;
            $settings = Customer::shareableSettings($source->settings, in_array('equipment', $cats, true));
            $copy = Customer::create(['name' => $name, 'location' => $source->location, 'settings' => $settings, 'company_id' => $target->company_id]);
            DB::table('assignments')->insert(['customer_id' => $copy->id, 'user_id' => $target->id, 'role' => 'manager']);
            Report::where('customer_id', $source->id)->whereNull('archived_at')->whereIn('kind', $cats)->where(fn ($q) => $q->where('complete', true)->orWhereIn('kind', ['invoice', 'receipt']))->eachById(function (Report $old) use ($copy, $user) {
                $new = $old->replicate();
                $new->id = (string) Str::uuid();
                $new->customer_id = $copy->id;
                $new->updated_by = $user->id;
                $new->copied = true;
                $new->version = 1;
                $new->save();
            });
            DB::table('assignments')->where('customer_id', $source->id)->whereIn('user_id', User::where('company_id', '!=', $source->company_id)->select('id'))->delete();
            DB::table('transfers')->where('id', $id)->update([
                ...$this->transferNames($source, $target),
                'result' => $copy->id,
                'status' => 'approved',
                'updated_at' => now(),
            ]);
            $this->record($user, 'transfer.accept', (string) $id, ['source' => $source->id, 'copy' => $copy->id]);

            return ['id' => $copy->id];
        }, 3);
    }
}
