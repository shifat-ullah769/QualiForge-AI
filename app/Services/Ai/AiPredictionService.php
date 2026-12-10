<?php

namespace App\Services\Ai;

use App\Models\Prediction;
use Illuminate\Support\Facades\Log;

/**
 * Runs a real AI prediction for a dataset and persists the outcome.
 *
 * All numbers stored here are computed from the model's actual outputs.
 * Nothing is estimated, padded or substituted when the service fails.
 */
class AiPredictionService
{
    public function __construct(
        private readonly AiInferenceClient $client,
        private readonly DatasetFeatureExtractor $extractor,
    ) {}

    public function run(Prediction $prediction): Prediction
    {
        $prediction->loadMissing('dataset');
        $dataset = $prediction->dataset;

        $prediction->forceFill([
            'status' => Prediction::STATUS_RUNNING,
            'started_at' => $prediction->started_at ?? now(),
            'error_details' => null,
        ])->save();

        $wallStart = microtime(true);

        $extracted = $this->extractor->extract($dataset, (int) config('qualiforge.ai.max_records'));
        $records = $extracted['records'];

        if ($records === []) {
            throw new AiServiceException('rejected', 'No valid records could be extracted from the dataset for the model.', [
                'skipped' => $extracted['skipped'],
                'skipped_examples' => $extracted['skipped_examples'],
            ]);
        }

        $modelCard = $this->client->modelInfo();

        $batchSize = max(1, min(5000, (int) config('qualiforge.ai.batch_size')));
        $results = [];
        $warnings = [];
        $serviceMs = 0.0;
        $model = null;

        foreach (array_chunk($records, $batchSize) as $i => $batch) {
            $response = $this->client->predict($batch, $prediction->request_id.'-'.$i);
            $serviceMs += (float) ($response['processing_time_ms'] ?? 0);
            $warnings = array_merge($warnings, $response['warnings'] ?? []);

            $model ??= [
                'name' => $response['model_name'],
                'version' => $response['model_version'],
                'threshold' => (float) $response['decision_threshold'],
                'contribution_units' => $response['contribution_units'] ?? null,
            ];

            if ($model['version'] !== $response['model_version']) {
                throw new AiServiceException('invalid_response', 'Model version changed during the prediction run; please retry.');
            }

            foreach ($response['predictions'] as $p) {
                $results[] = $p;
            }
        }

        [$summary, $payload] = $this->aggregate($results, $extracted, $model, $modelCard, $this->mergeWarnings($warnings));

        $prediction->forceFill([
            'status' => Prediction::STATUS_COMPLETED,
            'model_name' => $model['name'],
            'model_version' => $model['version'],
            'summary' => $summary,
            'result_payload' => $payload,
            'error_details' => null,
            'processing_time_ms' => (int) round((microtime(true) - $wallStart) * 1000),
            'completed_at' => now(),
        ])->save();

        Log::info('AI prediction completed', [
            'prediction_id' => $prediction->id,
            'company_id' => $prediction->company_id,
            'records' => count($results),
            'model_version' => $model['version'],
            'service_ms' => round($serviceMs, 1),
        ]);

        return $prediction;
    }

    /**
     * Batch responses each report "N record(s) have …"; sum N per message.
     */
    private function mergeWarnings(array $warnings): array
    {
        $counts = [];
        $other = [];

        foreach ($warnings as $w) {
            if (preg_match('/^(\d+) record\(s\) (.+)$/', $w, $m)) {
                $counts[$m[2]] = ($counts[$m[2]] ?? 0) + (int) $m[1];
            } else {
                $other[] = $w;
            }
        }

        $merged = [];
        foreach ($counts as $rest => $n) {
            $merged[] = "{$n} record(s) {$rest}";
        }

        return array_values(array_unique(array_merge($merged, $other)));
    }

    private function aggregate(array $results, array $extracted, array $model, array $modelCard, array $warnings): array
    {
        $n = count($results);
        $failures = 0;
        $probSum = 0.0;
        $bands = ['low' => 0, 'elevated' => 0, 'high' => 0];
        $histogram = array_fill(0, 10, 0);
        $contribSum = [];

        foreach ($results as $r) {
            $p = (float) $r['failure_probability'];
            $probSum += $p;
            $bands[$r['risk_band']]++;
            $histogram[min(9, (int) floor($p * 10))]++;

            if ($r['predicted_label'] === 'failure') {
                $failures++;
            }

            foreach ($r['top_contributions'] ?? [] as $c) {
                $contribSum[$c['feature']] = ($contribSum[$c['feature']] ?? 0) + abs((float) $c['contribution']);
            }
        }

        $rate = $n ? round(100 * $failures / $n, 2) : 0.0;
        $meanP = $n ? $probSum / $n : 0.0;

        $low = (float) config('qualiforge.ai.risk_level_low_below_pct');
        $high = (float) config('qualiforge.ai.risk_level_high_at_or_above_pct');
        $riskLevel = $rate >= $high ? 'high' : ($rate < $low ? 'low' : 'medium');

        $importance = [];
        foreach ($contribSum as $feature => $sum) {
            $importance[$feature] = round($sum / max(1, $n), 5);
        }
        arsort($importance);

        usort($results, fn ($a, $b) => $b['failure_probability'] <=> $a['failure_probability']);
        $top = array_map(fn ($r) => [
            'record_ref' => $r['record_ref'],
            'failure_probability' => round((float) $r['failure_probability'], 4),
            'predicted_label' => $r['predicted_label'],
            'risk_band' => $r['risk_band'],
            'top_contributions' => array_slice($r['top_contributions'] ?? [], 0, 3),
        ], array_slice($results, 0, (int) config('qualiforge.ai.top_records', 20)));

        if ($extracted['skipped'] > 0) {
            $warnings[] = "{$extracted['skipped']} row(s) were skipped because they did not meet the model's input requirements.";
        }

        if ($extracted['truncated']) {
            $warnings[] = 'The dataset exceeded the maximum record limit; only the first '.config('qualiforge.ai.max_records').' rows were analysed.';
        }

        $summary = [
            'prediction_type' => 'process_failure_risk',
            'total_records' => $n,
            'dataset_rows' => $extracted['total_rows'],
            'skipped_records' => $extracted['skipped'],
            'predicted_defect_records' => $failures,
            'predicted_defect_rate' => $rate,
            'mean_failure_probability' => round($meanP, 5),
            'quality_score' => round(100 * (1 - $meanP), 2),
            'risk_level' => $riskLevel,
        ];

        $payload = [
            'demo_mode' => false,
            'source' => Prediction::SOURCE_AI,
            'definitions' => [
                'predicted_defect_records' => 'Records whose predicted failure probability is at or above the model decision threshold.',
                'predicted_defect_rate' => 'Predicted failure records as a percentage of analysed records.',
                'quality_score' => '100 × (1 − mean predicted failure probability): the expected share of records without failure.',
                'risk_level' => "Dataset rule: low if predicted failure rate < {$low}%, high if ≥ {$high}%, otherwise medium.",
                'risk_band' => 'Per record: high ≥ threshold, elevated ≥ half the threshold, otherwise low.',
            ],
            'model' => $model + [
                'algorithm' => $modelCard['algorithm'] ?? null,
                'test_metrics' => array_intersect_key($modelCard['test_metrics'] ?? [], array_flip(['precision', 'recall', 'f1', 'roc_auc', 'pr_auc', 'brier'])),
                'trained_on' => data_get($modelCard, 'data_source.origin_dataset'),
                'limitations' => $modelCard['limitations'] ?? [],
            ],
            'risk_band_counts' => $bands,
            'probability_histogram' => $histogram,
            'feature_importance' => $importance,
            'top_risk_records' => $top,
            'skipped_examples' => $extracted['skipped_examples'],
            'warnings' => array_values(array_unique($warnings)),
        ];

        return [$summary, $payload];
    }
}
