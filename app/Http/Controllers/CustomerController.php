<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Report;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerController extends Controller
{
    public function index(Request $r)
    {
        $user = $r->user();
        $today = now('Asia/Tokyo');
        $customers = Customer::visible($user)->orderBy('name')->get();
        $done = Report::whereIn('customer_id', $customers->modelKeys())->whereNull('archived_at')->where('complete', true)->whereBetween('date', [$today->copy()->startOfMonth()->toDateString(), $today->copy()->endOfMonth()->toDateString()])->whereIn('kind', ['monthly', 'annual'])->get(['customer_id', 'kind'])->groupBy('customer_id');

        return ['customers' => $customers->map(function ($c) use ($user, $done, $today) {
            $data = $c->present($user);
            unset($data['settings']);
            $data['status'] = [];
            foreach (['monthly', 'annual'] as $kind) {
                $target = in_array($today->month, $c->settings[$kind.'_months'] ?? [], true);
                $data['status'][$kind] = ! $target ? '対象外' : (($done[$c->id] ?? collect())->contains('kind', $kind) ? '完了' : '未完了');
            }

            return $data;
        })];
    }

    public function access(Request $r)
    {
        $data = $r->validate(['ids' => 'required|array|max:50', 'ids.*' => 'uuid',
            'versions' => 'sometimes|array|max:50', 'versions.*' => 'integer|min:0']);
        $sites = Customer::visible($r->user())->whereIn('customers.id', $data['ids'])->get();
        $reports = Report::whereIn('customer_id', $sites->modelKeys())->whereIn('kind', ['monthly', 'annual'])->whereNull('archived_at')->get(['id', 'customer_id'])->groupBy('customer_id');

        $financial = Report::whereIn('customer_id', $sites->where('company_id', $r->user()->company_id)->modelKeys())
            ->whereIn('kind', ['invoice', 'receipt'])->whereNull('archived_at')->get(['id', 'customer_id'])->groupBy('customer_id');

        return [
            'sites' => $sites->mapWithKeys(function ($site) use ($r, $reports, $data, $financial) {
                $access = ['role' => $site->role($r->user()), 'ids' => ($reports[$site->id] ?? collect())->pluck('id')];
                $version = $data['versions'][$site->id] ?? null;
                $access['financial_ids'] = ($financial[$site->id] ?? collect())->pluck('id');
                if ($version !== null && (int) $version !== $site->version) {
                    $access['customer'] = $site->present($r->user());
                    unset($access['customer']['settings']['billing']);
                }

                return [$site->id => $access];
            })];
    }

    public function show(Request $r, Customer $customer)
    {
        $customer->check($r->user());
        $reports = Report::where('customer_id', $customer->id)->whereNull('archived_at')->latest('date');
        if ($r->user()->company_id !== $customer->company_id) {
            $reports->whereIn('kind', ['monthly', 'annual']);
        }

        return ['customer' => $customer->present($r->user()), 'reports' => $reports->get()->map(fn ($d) => $d->present())];
    }

    public function save(Request $r, string $id)
    {
        $data = $r->validate([
            'name' => 'required|string|max:255',
            'location' => 'nullable|string|max:255',
            'version' => 'required|integer|min:0',
            'token' => 'required|uuid',
            'settings' => 'required|array:monthly_months,annual_months,equipment,test_points,multiplier,annual_tests,meter_method,billing,report_name,capacity,contract_power,generator_capacity,standard_notes,confirmed_day',
            'settings.monthly_months' => 'array',
            'settings.annual_months' => 'array',
            'settings.monthly_months.*' => 'integer|between:1,12',
            'settings.annual_months.*' => 'integer|between:1,12',
            'settings.equipment' => 'array',
            'settings.equipment.*' => 'array:id,name,model,serial,manufacturer,rating,year,phase,capacity,type,count,properties',
            'settings.equipment.*.id' => 'required|uuid|distinct',
            'settings.equipment.*.name' => 'required|string|max:150',
            'settings.multiplier' => 'nullable|numeric',
            'settings.meter_method' => 'in:current,confirmed',
            'settings.equipment.*.properties' => 'array',
            'settings.equipment.*.properties.*' => 'array:id,name,type',
            'settings.equipment.*.properties.*.id' => 'required|uuid',
            'settings.equipment.*.properties.*.type' => 'required|in:number,choice',
            'settings.equipment.*.properties.*.name' => 'required|string|max:100',
            'settings.test_points' => 'array',
            'settings.test_points.*' => 'array:id,kind,name,criterion,setting',
            'settings.test_points.*.id' => 'required|uuid|distinct',
            'settings.test_points.*.kind' => 'required|in:ground,low,high,gr,ocr,lgr,monitor',
            'settings.test_points.*.name' => 'required|string|max:150',
            'settings.test_points.*.criterion' => 'nullable|string|max:150',
            'settings.test_points.*.setting' => 'nullable|string|max:150',
            'settings.annual_tests' => 'array',
            'settings.annual_tests.*' => 'in:ground,low,high,gr,ocr,lgr,monitor',
            'settings.billing' => 'array:addressee,issuer,address,bank,deadline',
            'settings.billing.*' => 'nullable|string|max:255',
            'settings.report_name' => 'nullable|string|max:255',
            'settings.capacity' => 'nullable|numeric',
            'settings.contract_power' => 'nullable|numeric',
            'settings.generator_capacity' => 'nullable|numeric',
            'settings.standard_notes' => 'nullable|string|max:8000',
            'settings.confirmed_day' => 'nullable|integer|between:1,31']);
        $equipmentRules = [];
        foreach (['model', 'serial', 'manufacturer', 'rating', 'year', 'phase', 'capacity', 'type', 'count'] as $field) {
            $equipmentRules['settings.equipment.*.'.$field] = 'nullable|string|max:255';
        }
        $r->validate($equipmentRules);
        $data['version'] = (int) $data['version'];
        foreach (['monthly_months', 'annual_months'] as $key) {
            if (isset($data['settings'][$key])) {
                $data['settings'][$key] = array_map('intval', $data['settings'][$key]);
            }
        }
        $user = $r->user();

        return DB::transaction(function () use ($id, $data, $user) {
            Company::whereKey($user->company_id)->lockForUpdate()->firstOrFail();
            $customer = Customer::lockForUpdate()->find($id);
            if ($customer) {
                $customer->check($user, 'manage');
            }
            $digest = $this->fingerprint($id, $data);
            $prior = $this->replayed($user, $data['token'], $digest);
            if ($prior) {
                abort_unless($customer, 410);

                return ['customer' => $customer->present($user), 'saved_version' => $prior->version];
            }
            if (! $customer) {
                abort_if($data['version'] !== 0, 410);
                $customer = new Customer(['id' => $id, 'company_id' => $user->company_id]);
            } elseif ($customer->version !== $data['version']) {
                return response()->json(['message' => '顧客情報が更新されています。', 'current' => $customer->present($user)], 409);
            }
            $wasNew = ! $customer->exists;
            if (! array_key_exists('billing', $data['settings']) && isset($customer->settings['billing'])) {
                $data['settings']['billing'] = $customer->settings['billing'];
            }
            $customer->fill($data);
            $customer->version = $data['version'] + 1;
            $customer->save();
            if ($wasNew) {
                DB::table('assignments')->insert(['customer_id' => $id, 'user_id' => $user->id, 'role' => 'manager']);
            }
            $this->remember($user, $data['token'], $digest, $id, $customer->version);

            return ['customer' => $customer->present($user), 'saved_version' => $customer->version];
        }, 3);
    }
}
