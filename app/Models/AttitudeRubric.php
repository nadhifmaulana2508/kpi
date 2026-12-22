<?php

namespace App\Models;

use App\Models\Concerns\UsesStringId;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttitudeRubric extends Model
{
    use HasFactory;
    use UsesStringId;

    protected $fillable = ['id', 'attitude_criterion_id', 'score', 'label', 'description'];

    protected function casts(): array
    {
        return ['score' => 'integer'];
    }

    public function criterion(): BelongsTo
    {
        return $this->belongsTo(AttitudeCriterion::class, 'attitude_criterion_id');
    }
}
