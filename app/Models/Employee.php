<?php

namespace App\Models;

use App\Models\Concerns\UsesStringId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;

class Employee extends Authenticatable
{
    use UsesStringId;

    protected $table = 'employees';

    protected $fillable = ['id', 'display_name', 'demo_only', 'active'];

    protected function casts(): array
    {
        return [
            'demo_only' => 'boolean',
            'active' => 'boolean',
        ];
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(Assignment::class);
    }

    public function activeAssignment(): HasOne
    {
        $today = now()->toDateString();

        return $this->hasOne(Assignment::class)
            ->where('is_primary', true)
            ->whereDate('starts_at', '<=', $today)
            ->where(function (Builder $query) use ($today) {
                $query->whereNull('ends_at')->orWhereDate('ends_at', '>=', $today);
            })
            ->ofMany(['starts_at' => 'max', 'id' => 'max'], function (Builder $query) use ($today) {
                $query->where('is_primary', true)
                    ->whereDate('starts_at', '<=', $today)
                    ->where(function (Builder $query) use ($today) {
                        $query->whereNull('ends_at')->orWhereDate('ends_at', '>=', $today);
                    });
            });
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(PerformanceContract::class);
    }

    public function reviewQueue(): HasMany
    {
        return $this->hasMany(PerformanceContract::class, 'reviewer_employee_id');
    }

    public function ssoIdentities(): HasMany
    {
        return $this->hasMany(SsoIdentity::class);
    }

    public function roleGrants(): HasMany
    {
        return $this->hasMany(EmployeeRoleGrant::class);
    }
}
