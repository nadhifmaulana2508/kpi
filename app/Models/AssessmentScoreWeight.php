<?php

namespace App\Models;

use App\Models\Concerns\UsesStringId;
use Database\Factories\AssessmentScoreWeightFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssessmentScoreWeight extends Model
{
    /** @use HasFactory<AssessmentScoreWeightFactory> */
    use HasFactory;

    use UsesStringId;

    protected $fillable = ['id', 'kpi_percent', 'attitude_percent', 'updated_by_employee_id'];

    protected function casts(): array
    {
        return [
            'kpi_percent' => 'integer',
            'attitude_percent' => 'integer',
        ];
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'updated_by_employee_id');
    }
}
