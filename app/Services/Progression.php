<?php

namespace App\Services;

use App\Enums\ExerciseMeasurement;
use App\Enums\LoadType;
use App\Enums\WorkoutType;
use App\Models\WorkoutSession;

/**
 * Durcit la séance type après une séance réussie.
 * Course (ressenti ≤ 2, tous les cycles faits) : +1 cycle au fractionné, +2 min aux phases de course.
 * Muscu (ressenti ≤ 3, toutes les séries au haut de la fourchette) : +1 palier de charge, sinon +1 rép (+5 s pour un gainage).
 */
class Progression
{
    public const EASY_RPE = 2;

    /** @return array{changes: list<string>, exercises: list<array<string,mixed>>, segments: list<array<string,mixed>>}|null */
    public static function for(WorkoutSession $session): ?array
    {
        $workout = $session->workout;
        if (! $workout || $workout->archived_at) {
            return null;
        }
        $exercises = $workout->exercises()->with('exercise')->get();
        $segments = RunMetrics::tree($workout);
        $changes = [];
        $fmt = fn (float $x) => rtrim(rtrim(number_format($x, 1, ',', ''), '0'), ',');

        if ($session->type === WorkoutType::Run) {
            $run = $session->run;
            if (! $run || ($session->perceived_effort ?? 5) > self::EASY_RPE || $run->cycles_completed < $run->cycles_planned) {
                return null;
            }
            foreach ($segments as &$s) {
                if ($s['kind'] === 'repeat' && $s['repeat_count'] < 20) {
                    $changes[] = 'Fractionné : '.++$s['repeat_count'].' cycles au lieu de '.($s['repeat_count'] - 1);
                } elseif ($s['kind'] === 'run') {
                    $s['duration_min'] += 2;
                    $changes[] = "{$s['label']} : {$fmt($s['duration_min'])} min (+2)";
                }
            }
            unset($s);
        }

        if ($session->type === WorkoutType::Strength && ($session->perceived_effort ?? 0) > self::EASY_RPE + 1) {
            return null;
        }
        $profile = $session->user->profile;
        $done = $session->exercises()->with('sets')->get()->keyBy('exercise_id');
        $rows = [];
        foreach ($exercises as $we) {
            $row = $we->only('exercise_id', 'sets', 'reps_min', 'reps_max', 'target_weight_kg', 'rest_seconds', 'notes');
            $sets = $done->get($we->exercise_id)?->sets->where('is_completed', true);
            if ($session->type === WorkoutType::Strength && $sets && $sets->count() >= $we->sets
                && $sets->every(fn ($x) => $x->reps >= $we->reps_max)) {
                $type = $we->exercise->load_type;
                $next = $sets->max('weight_kg') + $profile->weight_step_kg;
                $max = $profile->maxLoadFor($type);
                if ($type !== LoadType::Bodyweight && $max !== null && $next <= $max) {
                    $row['target_weight_kg'] = $next;
                    $changes[] = "{$we->exercise->name} : {$fmt($next)} kg (+{$fmt($profile->weight_step_kg)})";
                } elseif ($we->reps_max < 600) {
                    $step = $we->exercise->measurement === ExerciseMeasurement::Time ? 5 : 1;
                    $row['reps_min'] += $step;
                    $row['reps_max'] = min(600, $row['reps_max'] + $step);
                    $unit = $step === 5 ? ' s' : ' rép.';
                    $changes[] = "{$we->exercise->name} : {$row['reps_min']}–{$row['reps_max']}{$unit} (+{$step})";
                }
            }
            $rows[] = $row;
        }

        return $changes ? ['changes' => $changes, 'exercises' => $rows, 'segments' => $segments] : null;
    }

    public static function apply(WorkoutSession $session): bool
    {
        $plan = self::for($session);
        $plan && WorkoutWriter::sync($session->workout, $plan['exercises'], $plan['segments']);

        return (bool) $plan;
    }
}
