{{--
    Shared AI prediction result (Quality Engineer + Quality Manager).
    Every number below is read from the stored model output. Nothing is estimated.
    Params: $prediction, $canRetry (bool, QE only)
--}}
@php
    $summary = $prediction->summary ?? [];
    $payload = $prediction->result_payload ?? [];
    $model = $payload['model'] ?? [];
    $bands = $payload['risk_band_counts'] ?? [];
    $hist = $payload['probability_histogram'] ?? [];
    $importance = $payload['feature_importance'] ?? [];
    arsort($importance); // MySQL JSON columns do not keep key order: rank by value here
    $topRecords = $payload['top_risk_records'] ?? [];
    $warnings = $payload['warnings'] ?? [];
    $definitions = $payload['definitions'] ?? [];
    $metrics = $model['test_metrics'] ?? [];
    $error = $prediction->error_details ?? [];
    $canRetry = $canRetry ?? false;

    $featureLabels = [
        'product_type' => 'Product type',
        'air_temperature_k' => 'Air temperature',
        'process_temperature_k' => 'Process temperature',
        'rotational_speed_rpm' => 'Rotational speed',
        'torque_nm' => 'Torque',
        'tool_wear_min' => 'Tool wear',
        'temp_diff_k' => 'Temp. difference',
        'power_w' => 'Mechanical power',
        'strain_nm_min' => 'Tool strain',
    ];
    $label = fn ($f) => $featureLabels[$f] ?? $f;
    $bandTotal = max(1, array_sum($bands));
    $histMax = max(1, ...(count($hist) ? $hist : [1]));
    $impMax = count($importance) ? max(array_values($importance)) : 1;
@endphp

<style>
    .qf-ai { display: grid; gap: 18px; margin-top: 18px; color: #e5edf7; }
    .qf-ai-card { background: #0d1b2e; border: 1px solid #1d3352; border-radius: 14px; padding: 20px; }
    .qf-ai-card h2 { font-size: 17px; font-weight: 700; margin: 0 0 14px; color: #f1f6fc; }
    .qf-ai-card h3 { font-size: 13px; font-weight: 600; margin: 0 0 10px; color: #b9c8dc; }
    .qf-ai-source { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; padding: 12px 16px;
        border-radius: 12px; background: rgba(34, 197, 94, .08); border: 1px solid rgba(34, 197, 94, .35); font-size: 13px; }
    .qf-ai-badge { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: 11px; font-weight: 700; letter-spacing: .04em; }
    .qf-ai-badge.ai { background: #14532d; color: #bbf7d0; }
    .qf-ai-badge.low { background: #13324f; color: #a8d1ff; }
    .qf-ai-badge.elevated, .qf-ai-badge.medium { background: #4a3710; color: #fde68a; }
    .qf-ai-badge.high { background: #5b1d1d; color: #fecaca; }
    .qf-ai-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
    .qf-ai-metric { background: #0a1626; border: 1px solid #1d3352; border-radius: 12px; padding: 14px; }
    .qf-ai-metric span { display: block; font-size: 12px; color: #8ea3bd; }
    .qf-ai-metric strong { display: block; font-size: 24px; margin: 4px 0; color: #fff; }
    .qf-ai-metric small { font-size: 11px; color: #7f93ab; }
    .qf-ai-two { display: grid; grid-template-columns: 1fr 1fr; gap: 18px; }
    .qf-ai-hbar { display: grid; grid-template-columns: 140px 1fr 70px; gap: 8px; align-items: center; font-size: 12px; margin-bottom: 7px; }
    .qf-ai-track { background: #13243b; border-radius: 6px; height: 12px; overflow: hidden; }
    .qf-ai-fill { height: 100%; border-radius: 6px; background: #4f8cf0; }
    .qf-ai-fill.low { background: #4f8cf0; } .qf-ai-fill.elevated { background: #e0a526; } .qf-ai-fill.high { background: #e05252; }
    .qf-ai-hist { display: flex; align-items: flex-end; gap: 4px; height: 140px; padding-top: 8px; border-bottom: 1px solid #284466; }
    .qf-ai-hist div { flex: 1; background: #4f8cf0; border-radius: 4px 4px 0 0; min-height: 1px; position: relative; }
    .qf-ai-hist div span { position: absolute; top: -16px; left: 0; right: 0; text-align: center; font-size: 10px; color: #b9c8dc; }
    .qf-ai-hist-x { display: flex; gap: 4px; font-size: 10px; color: #7f93ab; margin-top: 4px; }
    .qf-ai-hist-x span { flex: 1; text-align: center; }
    .qf-ai-table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
    .qf-ai-table th { text-align: left; color: #8ea3bd; font-weight: 600; padding: 8px; border-bottom: 1px solid #1d3352; }
    .qf-ai-table td { padding: 8px; border-bottom: 1px solid #132741; vertical-align: top; }
    .qf-ai-note { font-size: 12px; color: #9fb2c9; line-height: 1.55; }
    .qf-ai-warn { background: rgba(224, 165, 38, .08); border: 1px solid rgba(224, 165, 38, .4); border-radius: 12px; padding: 12px 16px; font-size: 13px; }
    .qf-ai-error { background: rgba(224, 82, 82, .08); border: 1px solid rgba(224, 82, 82, .45); border-radius: 12px; padding: 16px; }
    .qf-ai-pending { background: rgba(79, 140, 240, .08); border: 1px solid rgba(79, 140, 240, .4); border-radius: 12px; padding: 16px; }
    .qf-ai-btn { display: inline-block; margin-top: 10px; padding: 8px 14px; border-radius: 9px; background: #2563eb; color: #fff; border: 0; font-weight: 600; cursor: pointer; }
    .qf-ai ul { margin: 0; padding-left: 18px; }
    @media (max-width: 900px) { .qf-ai-grid { grid-template-columns: repeat(2, 1fr); } .qf-ai-two { grid-template-columns: 1fr; } }
    @media print { .qf-ai-btn { display: none; } .qf-ai-card { break-inside: avoid; } }
</style>

<div class="qf-ai">
    <div class="qf-ai-source">
        <span class="qf-ai-badge ai">AI MODEL PREDICTION</span>
        <span>Source: trained machine-learning model{{ !empty($model['algorithm']) ? ' (' . e($model['algorithm']) . ')' : '' }}</span>
        @if ($prediction->model_name)
            <span>· {{ $prediction->model_name }} v{{ $prediction->model_version }}</span>
        @endif
        <span>· Status: <strong>{{ ucfirst($prediction->status) }}</strong></span>
    </div>

    @if ($prediction->isPending())
        <div class="qf-ai-pending" role="status">
            <strong>Prediction {{ $prediction->status === 'running' ? 'is running' : 'is queued' }}.</strong>
            <div class="qf-ai-note">This page refreshes automatically. Results are stored only after the model has scored every record.</div>
            @if (!empty($error['will_retry']))
                <div class="qf-ai-note" style="margin-top:6px">Previous attempt: {{ $error['message'] ?? 'temporary service error' }} — retrying automatically.</div>
            @endif
        </div>
        <script>setTimeout(function () { window.location.reload(); }, 5000);</script>
    @elseif ($prediction->status === 'failed')
        <div class="qf-ai-error" role="alert">
            <strong>The AI prediction did not complete.</strong>
            <div class="qf-ai-note" style="margin-top:6px">{{ $error['message'] ?? 'Unknown error.' }}</div>
            @if (!empty($error['details']['missing_columns']))
                <div class="qf-ai-note">Missing columns: {{ implode(', ', $error['details']['missing_columns']) }}</div>
            @endif
            @if (!empty($error['details']['errors']))
                <ul class="qf-ai-note" style="margin-top:6px">
                    @foreach (array_slice($error['details']['errors'], 0, 5) as $rowError)
                        <li>Record {{ $rowError['record_ref'] ?? ($rowError['index'] ?? '?') }}: {{ implode('; ', $rowError['errors'] ?? []) }}</li>
                    @endforeach
                </ul>
            @endif
            <div class="qf-ai-note" style="margin-top:6px">No results were generated, and no substitute values are shown.</div>
            @if ($canRetry)
                <form method="POST" action="{{ route('qe.predictions.retry', $prediction->id) }}">
                    @csrf
                    <button type="submit" class="qf-ai-btn">Retry AI Prediction</button>
                </form>
            @endif
        </div>
    @else
        <div class="qf-ai-card">
            <h2>AI Prediction Summary</h2>
            <div class="qf-ai-grid">
                <div class="qf-ai-metric">
                    <span>Records analysed</span>
                    <strong>{{ number_format($summary['total_records'] ?? 0) }}</strong>
                    <small>{{ number_format($summary['skipped_records'] ?? 0) }} skipped of {{ number_format($summary['dataset_rows'] ?? 0) }} rows</small>
                </div>
                <div class="qf-ai-metric">
                    <span>Predicted failure records</span>
                    <strong>{{ number_format($summary['predicted_defect_records'] ?? 0) }}</strong>
                    <small>{{ number_format((float) ($summary['predicted_defect_rate'] ?? 0), 2) }}% of analysed records</small>
                </div>
                <div class="qf-ai-metric">
                    <span>Mean failure probability</span>
                    <strong>{{ number_format(100 * (float) ($summary['mean_failure_probability'] ?? 0), 2) }}%</strong>
                    <small>Quality score {{ number_format((float) ($summary['quality_score'] ?? 0), 2) }}%</small>
                </div>
                <div class="qf-ai-metric">
                    <span>Dataset risk level</span>
                    <strong><span class="qf-ai-badge {{ $summary['risk_level'] ?? 'low' }}">{{ strtoupper($summary['risk_level'] ?? '—') }}</span></strong>
                    <small>Rule-based on predicted failure rate</small>
                </div>
            </div>
        </div>

        <div class="qf-ai-two">
            <div class="qf-ai-card">
                <h3>Records by risk band</h3>
                @foreach (['high' => 'High (≥ threshold)', 'elevated' => 'Elevated', 'low' => 'Low'] as $band => $bandLabel)
                    @php $count = (int) ($bands[$band] ?? 0); @endphp
                    <div class="qf-ai-hbar">
                        <span>{{ $bandLabel }}</span>
                        <div class="qf-ai-track"><div class="qf-ai-fill {{ $band }}" style="width: {{ round(100 * $count / $bandTotal, 2) }}%"></div></div>
                        <span>{{ number_format($count) }} ({{ number_format(100 * $count / $bandTotal, 1) }}%)</span>
                    </div>
                @endforeach
                <p class="qf-ai-note">Decision threshold: {{ isset($model['threshold']) ? number_format($model['threshold'], 3) : '—' }}</p>
            </div>

            <div class="qf-ai-card">
                <h3>Distribution of predicted failure probability</h3>
                <div class="qf-ai-hist" aria-label="Probability histogram">
                    @foreach ($hist as $count)
                        <div style="height: {{ round(100 * $count / $histMax, 2) }}%"><span>{{ $count }}</span></div>
                    @endforeach
                </div>
                <div class="qf-ai-hist-x">
                    @foreach (range(0, 9) as $i)<span>{{ $i * 10 }}–{{ ($i + 1) * 10 }}%</span>@endforeach
                </div>
            </div>
        </div>

        @if (count($importance))
            <div class="qf-ai-card">
                <h3>What drove the predictions (mean absolute SHAP contribution, this dataset)</h3>
                @foreach ($importance as $feature => $value)
                    <div class="qf-ai-hbar">
                        <span>{{ $label($feature) }}</span>
                        <div class="qf-ai-track"><div class="qf-ai-fill" style="width: {{ $impMax > 0 ? round(100 * $value / $impMax, 2) : 0 }}%"></div></div>
                        <span>{{ number_format($value, 3) }}</span>
                    </div>
                @endforeach
                <p class="qf-ai-note">These values describe how the model used each input (log-odds units). They show association within the model, not proven causes.</p>
            </div>
        @endif

        @if (count($topRecords))
            <div class="qf-ai-card">
                <h3>Highest-risk records</h3>
                <div style="overflow-x:auto">
                    <table class="qf-ai-table">
                        <thead>
                            <tr><th>Record</th><th>Failure probability</th><th>Prediction</th><th>Risk band</th><th>Main factors (↑ raises / ↓ lowers risk)</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($topRecords as $rec)
                                <tr>
                                    <td>{{ $rec['record_ref'] }}</td>
                                    <td>{{ number_format(100 * $rec['failure_probability'], 2) }}%</td>
                                    <td>{{ $rec['predicted_label'] === 'failure' ? 'Failure' : 'No failure' }}</td>
                                    <td><span class="qf-ai-badge {{ $rec['risk_band'] }}">{{ strtoupper($rec['risk_band']) }}</span></td>
                                    <td>
                                        @foreach ($rec['top_contributions'] ?? [] as $c)
                                            {{ $label($c['feature']) }} {{ $c['contribution'] >= 0 ? '↑' : '↓' }}@if (!$loop->last), @endif
                                        @endforeach
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        @if (count($warnings))
            <div class="qf-ai-warn">
                <strong>Warnings</strong>
                <ul>@foreach ($warnings as $w)<li>{{ $w }}</li>@endforeach</ul>
            </div>
        @endif

        <div class="qf-ai-card">
            <h3>Model information and limitations</h3>
            <div class="qf-ai-note">
                Model: {{ $prediction->model_name }} v{{ $prediction->model_version }}
                @if (!empty($model['trained_on'])) · Trained on: {{ $model['trained_on'] }} @endif
                · Processing time: {{ $prediction->processing_time_ms !== null ? number_format($prediction->processing_time_ms) . ' ms' : '—' }}
            </div>
            @if (count($metrics))
                <div class="qf-ai-note" style="margin-top:6px">
                    Held-out test performance:
                    precision {{ $metrics['precision'] ?? '—' }}, recall {{ $metrics['recall'] ?? '—' }}, F1 {{ $metrics['f1'] ?? '—' }},
                    ROC-AUC {{ $metrics['roc_auc'] ?? '—' }}, PR-AUC {{ $metrics['pr_auc'] ?? '—' }}.
                </div>
            @endif
            @if (!empty($model['limitations']))
                <ul class="qf-ai-note" style="margin-top:8px">@foreach ($model['limitations'] as $l)<li>{{ $l }}</li>@endforeach</ul>
            @endif
            @if (count($definitions))
                <details class="qf-ai-note" style="margin-top:8px">
                    <summary>How these figures are defined</summary>
                    <ul>@foreach ($definitions as $k => $d)<li><strong>{{ str_replace('_', ' ', $k) }}:</strong> {{ $d }}</li>@endforeach</ul>
                </details>
            @endif
        </div>
    @endif
</div>
