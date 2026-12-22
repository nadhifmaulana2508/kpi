<?php

namespace App\Services;

use App\Models\AssessmentScoreWeight;
use App\Models\AttitudeCriterion;
use App\Models\PerformanceContract;
use Illuminate\Database\Eloquent\Collection;

class DemoScoreCalculator
{
    private const MIN_VALID_WEIGHT = 0.7;

    private const CAP_A = 100.0;

    private ?Collection $attitudeCriteriaCache = null;

    private ?AssessmentScoreWeight $assessmentScoreWeightCache = null;

    public function recalculate(PerformanceContract $contract): array
    {
        return $this->calculate($contract, true);
    }

    public function calculate(PerformanceContract $contract, bool $persist = false): array
    {
        abort_unless($contract->demo_only, 409, 'Rumus ini hanya berlaku untuk kontrak penilaian.');

        $contract->loadMissing('items');
        $items = $contract->items;
        $totalWeight = 0.0;
        $validWeight = 0.0;
        $weightedScore = 0.0;
        $pendingCount = 0;
        $itemScores = [];

        foreach ($items as $item) {
            $weight = (float) $item->weight;
            $totalWeight += $weight;
            $score = null;
            $isComplete = false;

            if ($item->state === 'NOT_APPLICABLE' && filled($item->reason)) {
                $isComplete = true;
            } elseif ($item->state === 'VALID' && $item->actual !== null && $this->hasEvidence($item->evidence)) {
                $score = $this->scoreItem(
                    $item->score_type,
                    (float) $item->target,
                    (float) $item->actual,
                );
                $isComplete = $score !== null;
            }

            if ($isComplete && $score !== null) {
                $validWeight += $weight;
                $weightedScore += $score * $weight;
            } elseif (! $isComplete) {
                $pendingCount++;
            }

            $itemScores[$item->id] = $score;
            if ($persist && $item->score !== $score) {
                $item->forceFill(['score' => $score])->save();
            }
        }

        $validWeightsSumToOne = abs($totalWeight - 1.0) < 0.000001;
        $kpiScore = null;
        $message = null;

        if (! $validWeightsSumToOne) {
            $message = 'Total bobot penilaian harus 100%.';
        } elseif ($pendingCount > 0) {
            $message = $pendingCount.' KPI belum lengkap.';
        } elseif ($validWeight < self::MIN_VALID_WEIGHT) {
            $message = 'Bobot data valid kurang dari 70%.';
        } elseif ($validWeight > 0) {
            $kpiScore = round($weightedScore / $validWeight, 3);
        }

        $ratings = data_get($contract->behavior_evaluation, 'ratings', []);
        $criteria = $this->attitudeCriteria();
        $attitudeComplete = $criteria->isNotEmpty();
        $attitudeTotal = 0;
        $attitudeMaximum = 0;

        foreach ($criteria as $criterion) {
            $maximum = (int) $criterion->rubrics->max('score');
            $rating = $ratings[$criterion->code] ?? null;
            $attitudeMaximum += $maximum;

            if (! array_key_exists($criterion->code, $ratings)
                || ! $criterion->rubrics->contains(fn ($rubric): bool => (int) $rubric->score === (int) $rating)) {
                $attitudeComplete = false;

                continue;
            }

            $attitudeTotal += (int) $rating;
        }

        $legacyCriteria = $criteria->filter(fn (AttitudeCriterion $criterion): bool => filled($criterion->legacy_key));
        $legacyComplete = $legacyCriteria->isNotEmpty();
        $legacyTotal = 0;
        $legacyMaximum = 0;

        foreach ($legacyCriteria as $criterion) {
            $legacyKey = $criterion->legacy_key;
            $maximum = (int) $criterion->rubrics->max('score');
            $rating = $ratings[$legacyKey] ?? null;
            $legacyMaximum += $maximum;

            if (! array_key_exists($legacyKey, $ratings)
                || ! $criterion->rubrics->contains(fn ($rubric): bool => (int) $rubric->score === (int) $rating)) {
                $legacyComplete = false;

                continue;
            }

            $legacyTotal += (int) $rating;
        }

        $behaviorScore = $attitudeComplete && $attitudeMaximum > 0
            ? round($attitudeTotal / $attitudeMaximum * 100, 2)
            : ($legacyComplete && $legacyMaximum > 0 ? round($legacyTotal / $legacyMaximum * 100, 2) : null);
        $weights = $this->assessmentScoreWeightCache ??= AssessmentScoreWeight::query()->firstOrCreate(
            ['id' => 'GLOBAL'],
            ['kpi_percent' => 70, 'attitude_percent' => 30],
        );
        $finalScore = $kpiScore !== null && $behaviorScore !== null
            ? round(
                $kpiScore * ((int) $weights->kpi_percent / 100)
                + $behaviorScore * ((int) $weights->attitude_percent / 100),
                2,
            )
            : null;
        $rating = match (true) {
            $finalScore === null => null,
            $finalScore > 100 => 'A',
            $finalScore >= 91 => 'B',
            $finalScore >= 81 => 'C',
            $finalScore >= 70 => 'D',
            default => 'E',
        };
        $ratingLabel = match ($rating) {
            'A' => 'MEMUASKAN',
            'B' => 'BAIK',
            'C' => 'CUKUP',
            'D' => 'KURANG',
            'E' => 'SANGAT KURANG',
            default => null,
        };

        return [
            'kpi_score' => $kpiScore,
            'behavior_score' => $behaviorScore,
            'final_score' => $finalScore,
            'rating' => $rating,
            'rating_label' => $ratingLabel,
            'valid_weight' => round($validWeight, 4),
            'total_weight' => round($totalWeight, 4),
            'pending_items' => $pendingCount,
            'formula_version' => $contract->cycle?->formula_version ?? 'demo-prototype-v1',
            'demo_only' => true,
            'message' => $message ?? ($behaviorScore === null
                ? 'Nilai sikap belum lengkap.'
                : "Nilai akhir memakai bobot KPI {$weights->kpi_percent}% dan sikap {$weights->attitude_percent}%."),
            'item_scores' => $itemScores,
        ];
    }

    private function hasEvidence(?array $evidence): bool
    {
        return is_array($evidence) && collect($evidence)->contains(
            fn ($item) => is_array($item) && filled($item['label'] ?? null) && filled($item['reference'] ?? null),
        );
    }

    private function attitudeCriteria(): Collection
    {
        return $this->attitudeCriteriaCache ??= AttitudeCriterion::query()
            ->active()
            ->with('rubrics')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    private function scoreItem(string $type, float $target, float $actual): ?float
    {
        if (! in_array($type, ['A', 'Q', 'L', 'Z'], true)) {
            return null;
        }

        if ($type === 'Z') {
            if ($target !== 0.0 || $actual < 0 || floor($actual) !== $actual) {
                return null;
            }

            return $actual === 0.0 ? 100.0 : 0.0;
        }

        if ($target <= 0) {
            return null;
        }

        if (in_array($type, ['Q', 'L'], true) && ($actual < 0 || $actual > 100 || $target > 100)) {
            return null;
        }

        $raw = $type === 'L'
            ? 100 * (2 - $actual / $target)
            : 100 * $actual / $target;
        $cap = $type === 'A' ? self::CAP_A : 100.0;

        return round(max(0.0, min($cap, $raw)), 3);
    }
}
