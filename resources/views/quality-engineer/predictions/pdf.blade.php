
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Prediction Report - {{ $prediction->id }}</title>

    <style>
        @page {
            margin: 35px 40px 45px 40px;
        }

        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 11px;
            color: #263238;
            line-height: 1.5;
        }

        .header {
            border-bottom: 3px solid #2563eb;
            padding-bottom: 14px;
            margin-bottom: 20px;
        }

        .brand {
            font-size: 23px;
            font-weight: bold;
            color: #1e3a8a;
        }

        .subtitle {
            color: #64748b;
            font-size: 11px;
        }

        .report-title {
            font-size: 19px;
            font-weight: bold;
            margin-top: 15px;
        }

        .demo-notice {
            background: #fff7ed;
            border: 1px solid #fdba74;
            color: #9a3412;
            padding: 10px;
            margin-bottom: 18px;
            border-radius: 4px;
        }

        .section {
            margin-top: 20px;
            page-break-inside: avoid;
        }

        .section-title {
            font-size: 14px;
            font-weight: bold;
            color: #1e3a8a;
            border-bottom: 1px solid #cbd5e1;
            padding-bottom: 6px;
            margin-bottom: 10px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 10px;
        }

        td,
        th {
            border: 1px solid #e2e8f0;
            padding: 8px;
            text-align: left;
            vertical-align: top;
        }

        th {
            background: #f1f5f9;
            font-weight: bold;
        }

        .label {
            color: #64748b;
            width: 25%;
        }

        .metric-table td {
            width: 25%;
            text-align: center;
            background: #f8fafc;
        }

        .metric-value {
            display: block;
            font-size: 20px;
            font-weight: bold;
            color: #1e40af;
        }

        .metric-label {
            display: block;
            font-size: 9px;
            color: #64748b;
            margin-top: 4px;
        }

        /* Visualization bars */

        table.bar-bg {
            width: 100%;
            height: 12px;
            border-collapse: collapse;
            border: none;
            background: #e2e8f0;
            margin-top: 5px;
            margin-bottom: 12px;
        }

        .bar-bg td {
            border: none;
            padding: 0;
            height: 12px;
        }

        .bar-fill {
            background: #2563eb;
        }

        .defect-fill {
            background: #f97316;
        }

        .recommendation {
            padding: 7px 9px;
            border-left: 3px solid #2563eb;
            background: #f8fafc;
            margin-bottom: 7px;
        }

        .muted {
            color: #64748b;
        }

        .footer {
            margin-top: 25px;
            padding-top: 8px;
            border-top: 1px solid #cbd5e1;
            color: #64748b;
            font-size: 9px;
            text-align: center;
        }
    </style>
</head>

<body>

@php
    $quality = $payload['quality_assessment'] ?? [];
    $defect = $payload['defect_analysis'] ?? [];
    $recommendations = $payload['recommendations'] ?? [];

    $qualityScore = (float) ($summary['quality_score'] ?? 0);
    $defectRate = (float) ($summary['predicted_defect_rate'] ?? 0);

    $defectRecords = (int) ($summary['predicted_defect_records'] ?? 0);
    $totalRecords = (int) ($summary['total_records'] ?? 0);

    $qualityScore = max(0, min(100, $qualityScore));
    $defectRate = max(0, min(100, $defectRate));

    $isDemo = $prediction->isDemo();
    $isAi = $prediction->isAi();
@endphp

<div class="header">
    <div class="brand">QualiForge AI</div>
    <div class="subtitle">
        Manufacturing Quality Intelligence Platform
    </div>
    <div class="report-title">
        Individual Prediction Report
    </div>
    <div class="subtitle">
        Prediction ID: #{{ $prediction->id }}
    </div>
</div>

@if($isDemo)
    <div class="demo-notice">
        <strong>DEMO MODE:</strong>
        {{ $payload['notice'] ?? 'These are illustrative demo results, not actual AI predictions.' }}
    </div>
@endif

<!-- 1. Prediction Information -->

<div class="section">
    <div class="section-title">
        1. Prediction Information
    </div>

    <table>
        <tr>
            <td class="label">Prediction ID</td>
            <td>#{{ $prediction->id }}</td>
            <td class="label">Status</td>
            <td>{{ ucfirst($prediction->status ?? 'N/A') }}</td>
        </tr>

        <tr>
            <td class="label">Dataset</td>
            <td>{{ $prediction->dataset->name ?? 'N/A' }}</td>
            <td class="label">Model Version</td>
            <td>{{ $prediction->model_version ?? 'N/A' }}</td>
        </tr>

        <tr>
            <td class="label">Requested By</td>
            <td>{{ $prediction->requester->name ?? 'N/A' }}</td>
            <td class="label">Generated At</td>
            <td>{{ now()->format('d M Y, h:i A') }}</td>
        </tr>

        <tr>
            <td class="label">Started At</td>
            <td>{{ $prediction->started_at ?? 'N/A' }}</td>
            <td class="label">Completed At</td>
            <td>{{ $prediction->completed_at ?? 'N/A' }}</td>
        </tr>
    </table>
</div>

<!-- 2. Prediction Summary -->

<div class="section">
    <div class="section-title">
        2. Prediction Summary
    </div>

    <table class="metric-table">
        <tr>
            <td>
                <span class="metric-value">
                    {{ number_format($qualityScore, 1) }}%
                </span>
                <span class="metric-label">Quality Score</span>
            </td>

            <td>
                <span class="metric-value">
                    {{ number_format($defectRate, 1) }}%
                </span>
                <span class="metric-label">Predicted Defect Rate</span>
            </td>

            <td>
                <span class="metric-value">
                    {{ $defectRecords }}
                </span>
                <span class="metric-label">Predicted Defect Records</span>
            </td>

            <td>
                <span class="metric-value">
                    {{ $totalRecords }}
                </span>
                <span class="metric-label">Total Dataset Records</span>
            </td>
        </tr>
    </table>
</div>

@if($isAi)
@php
    $aiModel = $payload['model'] ?? [];
    $aiBands = $payload['risk_band_counts'] ?? [];
    $aiBandTotal = max(1, array_sum($aiBands));
    $aiImportance = $payload['feature_importance'] ?? [];
    arsort($aiImportance); // MySQL JSON columns do not keep key order: rank by value here
    $aiImpMax = count($aiImportance) ? max(array_values($aiImportance)) : 1;
    $aiTop = array_slice($payload['top_risk_records'] ?? [], 0, 10);
    $aiError = $prediction->error_details ?? [];
@endphp

<div class="section">
    <div class="section-title">3. AI Model Output</div>
    @if($prediction->status !== 'completed')
        <p><strong>Status: {{ ucfirst($prediction->status) }}.</strong>
            {{ $prediction->status === 'failed' ? ($aiError['message'] ?? 'The prediction did not complete.') . ' No results were generated.' : 'Results are not available yet.' }}</p>
    @else
    <table>
        <tr><td class="label">Source</td><td>AI model ({{ $aiModel['algorithm'] ?? 'n/a' }})</td>
            <td class="label">Model</td><td>{{ $prediction->model_name }} v{{ $prediction->model_version }}</td></tr>
        <tr><td class="label">Records analysed</td><td>{{ $summary['total_records'] ?? 0 }} ({{ $summary['skipped_records'] ?? 0 }} skipped)</td>
            <td class="label">Decision threshold</td><td>{{ isset($aiModel['threshold']) ? number_format($aiModel['threshold'], 3) : 'n/a' }}</td></tr>
        <tr><td class="label">Mean failure probability</td><td>{{ number_format(100 * (float) ($summary['mean_failure_probability'] ?? 0), 2) }}%</td>
            <td class="label">Dataset risk level</td><td>{{ ucfirst($summary['risk_level'] ?? 'n/a') }}</td></tr>
    </table>

    <p><strong>Records by risk band</strong></p>
    <table>
        @foreach(['high' => 'High', 'elevated' => 'Elevated', 'low' => 'Low'] as $band => $bandLabel)
            @php $c = (int) ($aiBands[$band] ?? 0); $w = round(100 * $c / $aiBandTotal, 1); @endphp
            <tr><td class="label" width="22%">{{ $bandLabel }}</td>
                <td><table class="bar-bg"><tr><td class="defect-fill" width="{{ max(0.5, $w) }}%"></td><td width="{{ 100 - max(0.5, $w) }}%"></td></tr></table></td>
                <td width="18%">{{ $c }} ({{ $w }}%)</td></tr>
        @endforeach
    </table>
    @endif
</div>

@if($prediction->status === 'completed')
<div class="section">
    <div class="section-title">4. Main Drivers (mean |SHAP|, this dataset)</div>
    <table>
        @foreach($aiImportance as $feature => $value)
            @php $w = $aiImpMax > 0 ? round(100 * $value / $aiImpMax, 1) : 0; @endphp
            <tr><td class="label" width="28%">{{ $feature }}</td>
                <td><table class="bar-bg"><tr><td class="bar-fill" width="{{ max(0.5, $w) }}%"></td><td width="{{ 100 - max(0.5, $w) }}%"></td></tr></table></td>
                <td width="14%">{{ number_format($value, 3) }}</td></tr>
        @endforeach
    </table>
    <p class="muted">Contributions describe model behaviour (association), not proven causes.</p>
</div>

<div class="section">
    <div class="section-title">5. Highest-Risk Records</div>
    <table>
        <tr><td class="label">Record</td><td class="label">Failure probability</td><td class="label">Prediction</td><td class="label">Risk band</td></tr>
        @foreach($aiTop as $rec)
            <tr><td>{{ $rec['record_ref'] }}</td><td>{{ number_format(100 * $rec['failure_probability'], 2) }}%</td>
                <td>{{ $rec['predicted_label'] === 'failure' ? 'Failure' : 'No failure' }}</td><td>{{ ucfirst($rec['risk_band']) }}</td></tr>
        @endforeach
    </table>
    @foreach($payload['warnings'] ?? [] as $w)
        <p class="muted">Warning: {{ $w }}</p>
    @endforeach
    @foreach($aiModel['limitations'] ?? [] as $l)
        <p class="muted">Limitation: {{ $l }}</p>
    @endforeach
</div>
@endif
@else
<!-- 3. Quality Assessment -->

<div class="section">
    <div class="section-title">
        3. Quality Assessment
    </div>

    <table>
        <tr>
            <td class="label">Classification</td>
            <td>{{ $quality['classification'] ?? 'N/A' }}</td>
        </tr>

        <tr>
            <td class="label">Risk Level</td>
            <td>{{ $quality['risk_level'] ?? 'N/A' }}</td>
        </tr>

        <tr>
            <td class="label">Quality Score</td>
            <td>{{ number_format($qualityScore, 1) }}%</td>
        </tr>
    </table>

    <p>
        <strong>Quality Score Visualization</strong>
    </p>

    <table class="bar-bg">
        <tr>
            <td class="bar-fill" width="{{ $qualityScore }}%"></td>
            <td width="{{ 100 - $qualityScore }}%"></td>
        </tr>
    </table>

    <p>
        <strong>Predicted Defect Rate Visualization</strong>
    </p>

    <table class="bar-bg">
        <tr>
            <td class="defect-fill" width="{{ $defectRate }}%"></td>
            <td width="{{ 100 - $defectRate }}%"></td>
        </tr>
    </table>
</div>

<!-- 4. Defect Analysis -->

<div class="section">
    <div class="section-title">
        4. Defect Analysis
    </div>

    <table>
        <tr>
            <td class="label">Predicted Defect Rate</td>
            <td>
                {{ number_format((float) ($defect['defect_rate'] ?? $defectRate), 2) }}%
            </td>
        </tr>

        <tr>
            <td class="label">Predicted Defect Records</td>
            <td>
                {{ $defect['defect_records'] ?? $defectRecords }}
            </td>
        </tr>

        <tr>
            <td class="label">Total Records</td>
            <td>{{ $totalRecords }}</td>
        </tr>
    </table>
</div>

<!-- 5. Recommendations -->

<div class="section">
    <div class="section-title">
        5. Recommendations
    </div>

    @forelse($recommendations as $recommendation)
        <div class="recommendation">
            {{ $recommendation }}
        </div>
    @empty
        <p class="muted">
            No recommendations available.
        </p>
    @endforelse
</div>

@endif

<!-- 6. Report Notes -->

<div class="section">
    <div class="section-title">
        6. Report Notes
    </div>

    <p>
        This report presents the recorded output of Prediction
        #{{ $prediction->id }} based on the selected dataset.
    </p>

    @if($isDemo)
        <p>
            <strong>Important:</strong>
            This report contains illustrative demo output.
            It must not be interpreted as a real machine learning
            prediction or used as the basis for actual manufacturing
            quality decisions.
        </p>
    @endif
</div>

<div class="footer">
    QualiForge AI | Individual Prediction Report |
    Prediction #{{ $prediction->id }}
</div>

</body>
</html>
