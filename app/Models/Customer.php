<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class Customer extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = ['id', 'name', 'location', 'company_id', 'settings'];

    protected function casts(): array
    {
        return ['settings' => 'array', 'archived_at' => 'datetime'];
    }

    public function scopeVisible(Builder $query, User $user): Builder
    {
        return $query->whereNull('archived_at')->where(function ($q) use ($user) {
            $q->whereIn('customers.id', DB::table('assignments')->where('user_id', $user->id)->select('customer_id'));
            if ($user->admin) {
                $q->orWhere('customers.company_id', $user->company_id)->orWhereIn('customers.id', DB::table('assignments')->join('users', 'users.id', '=', 'assignments.user_id')->where('users.company_id', $user->company_id)->where('active', true)->select('customer_id'));
            }
        });
    }

    public function ownedAdmin(User $user): bool
    {
        return $user->admin && $user->company_id === $this->company_id;
    }

    public function role(User $user): ?string
    {
        if ($this->archived_at || ! $user->active) {
            return null;
        }
        if ($this->ownedAdmin($user)) {
            return 'manager';
        }
        $role = DB::table('assignments')->where(['customer_id' => $this->id, 'user_id' => $user->id])->value('role');
        if ($role) {
            return $role;
        }

        return $user->admin && static::visible($user)->whereKey($this->id)->exists() ? 'viewer' : null;
    }

    public function check(User $user, string $action = 'view'): void
    {
        $role = $this->role($user);
        abort_unless($role, 404);
        abort_if($action === 'manage' && $role !== 'manager', 403);
        abort_if($action === 'write' && $role === 'viewer', 403);
        abort_if($action === 'office' && ! $this->ownedAdmin($user), 403);
    }

    public function present(User $user): array
    {
        $data = $this->toArray();
        if ($user->company_id !== $this->company_id) {
            $data['settings'] = self::shareableSettings($data['settings'], true);
        }

        return [...$data, 'role' => $this->role($user), 'owned' => $user->company_id === $this->company_id];
    }

    public static function shareableSettings(array $settings, bool $includeEquipment): array
    {
        $basic = ['monthly_months', 'annual_months'];
        $equipment = ['equipment', 'test_points', 'annual_tests', 'multiplier', 'meter_method', 'confirmed_day',
            'report_name', 'capacity', 'contract_power', 'generator_capacity', 'standard_notes'];

        return Arr::only($settings, $includeEquipment ? [...$basic, ...$equipment] : $basic);
    }
}
