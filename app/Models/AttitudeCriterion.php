<?php

namespace App\Models;

use App\Models\Concerns\UsesStringId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AttitudeCriterion extends Model
{
    use HasFactory;
    use UsesStringId;

    protected $fillable = ['id', 'code', 'legacy_key', 'name', 'definition', 'sort_order', 'is_active'];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function rubrics(): HasMany
    {
        return $this->hasMany(AttitudeRubric::class)->orderBy('score');
    }
}
