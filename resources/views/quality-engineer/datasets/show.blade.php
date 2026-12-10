<x-app-layout>
    <div class="qf-dataset-details-page">
        <style>
            .qf-dataset-details-page {
                min-height: 100vh;
                padding: 32px;
                background: #07111f;
                color: #e5edf7;
            }

            .qf-details-container {
                max-width: 1150px;
                margin: 0 auto;
            }

            .qf-details-header {
                display: flex;
                justify-content: space-between;
                align-items: center;
                gap: 16px;
                flex-wrap: wrap;
                margin-bottom: 26px;
            }

            .qf-details-header h1 {
                margin: 0 0 7px;
                color: #f8fafc;
                font-size: 27px;
                font-weight: 700;
            }

            .qf-details-header p {
                margin: 0;
                color: #94a3b8;
                font-size: 13px;
            }

            .qf-details-back {
                color: #22d3ee;
                text-decoration: none;
                font-size: 13px;
                font-weight: 600;
            }

            .qf-details-back:hover {
                color: #67e8f9;
            }

            .qf-details-card {
                padding: 24px;
                margin-bottom: 20px;
                background: #101d2e;
                border: 1px solid #1e334a;
                border-radius: 14px;
            }

            .qf-details-card h2 {
                margin: 0 0 20px;
                padding-bottom: 14px;
                border-bottom: 1px solid #1e334a;
                color: #f1f5f9;
                font-size: 16px;
                font-weight: 650;
            }

            .qf-details-grid {
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 22px 30px;
            }

            .qf-details-field label {
                display: block;
                margin-bottom: 7px;
                color: #64748b;
                font-size: 11px;
                font-weight: 700;
                letter-spacing: 0.6px;
                text-transform: uppercase;
            }

            .qf-details-field p {
                margin: 0;
                color: #e2e8f0;
                font-size: 14px;
                overflow-wrap: anywhere;
            }

            .qf-details-status {
                display: inline-block;
                padding: 6px 11px;
                border-radius: 20px;
                font-size: 11px;
                font-weight: 650;
                text-transform: capitalize;
            }

            .qf-details-status.uploaded,
            .qf-details-status.pending {
                color: #67e8f9;
                background: rgba(8, 145, 178, 0.15);
            }

            .qf-details-status.validated,
            .qf-details-status.passed {
                color: #86efac;
                background: rgba(22, 163, 74, 0.15);
            }

            .qf-details-status.failed,
            .qf-details-status.error {
                color: #fca5a5;
                background: rgba(220, 38, 38, 0.15);
            }

            .qf-details-errors {
                padding: 16px;
                border-radius: 9px;
                background: rgba(220, 38, 38, 0.08);
                border: 1px solid rgba(220, 38, 38, 0.25);
                color: #fca5a5;
                font-size: 13px;
            }

            .qf-details-errors ul {
                margin: 10px 0 0;
                padding-left: 20px;
            }

            .qf-details-empty {
                color: #94a3b8;
                font-size: 13px;
            }


            .qf-validate-form {
                margin-top: 24px;
                padding-top: 20px;
                border-top: 1px solid #1e334a;
            }

            .qf-validate-button {
                padding: 11px 20px;
                border: none;
                border-radius: 8px;
                background: linear-gradient(135deg, #0891b2, #06b6d4);
                color: #ffffff;
                font-size: 13px;
                font-weight: 700;
                cursor: pointer;
                transition: 0.2s ease;
            }

            .qf-validate-button:hover {
                background: linear-gradient(135deg, #0e7490, #0891b2);
                transform: translateY(-1px);
            }

            .qf-validate-button:disabled {
                opacity: 0.6;
                cursor: not-allowed;
            }

            .qf-details-flash {
                padding: 13px 16px;
                margin-bottom: 20px;
                border-radius: 9px;
                font-size: 13px;
            }

            .qf-details-flash.success {
                background: rgba(22, 163, 74, .12);
                border: 1px solid rgba(22, 163, 74, .3);
                color: #86efac;
            }

            .qf-details-flash.error {
                background: rgba(220, 38, 38, .1);
                border: 1px solid rgba(220, 38, 38, .3);
                color: #fca5a5;
            }

            @media (max-width: 640px) {
                .qf-dataset-details-page {
                    padding: 20px 12px;
                }

                .qf-details-grid {
                    grid-template-columns: 1fr;
                    gap: 18px;
                }

                .qf-details-card {
                    padding: 18px;
                }
            }
        </style>

        <div class="qf-details-container">

            <div class="qf-details-header">
                <div>
                    <h1>Dataset Details</h1>
                    <p>Review the uploaded dataset information and current status.</p>
                </div>

                <a href="{{ route('qe.datasets.index') }}" class="qf-details-back">
                    ← Back to Datasets
                </a>
            </div>

            @if (session('success'))
                <div class="qf-details-flash success" role="status">{{ session('success') }}</div>
            @endif

            @if (session('error'))
                <div class="qf-details-flash error" role="alert">{{ session('error') }}</div>
            @endif

            <div class="qf-details-card">
                <h2>Dataset Information</h2>

                <div class="qf-details-grid">
                    <div class="qf-details-field">
                        <label>Dataset Name</label>
                        <p>{{ $dataset->name }}</p>
                    </div>

                    <div class="qf-details-field">
                        <label>Original Filename</label>
                        <p>{{ $dataset->original_filename }}</p>
                    </div>

                    <div class="qf-details-field">
                        <label>File Type</label>
                        <p>{{ strtoupper($dataset->file_extension) }}</p>
                    </div>

                    <div class="qf-details-field">
                        <label>File Size</label>
                        <p>
                            @if ($dataset->file_size_bytes < 1048576)
                                {{ number_format($dataset->file_size_bytes / 1024, 2) }} KB
                                @else
                                {{ number_format($dataset->file_size_bytes / 1048576, 2) }} MB
                                @endif
                                </p>
                    </div>

                    <div class="qf-details-field">
                        <label>Uploaded By</label>
                        <p>{{ $dataset->uploader?->name ?? 'Unknown' }}</p>
                    </div>

                    <div class="qf-details-field">
                        <label>Upload Date</label>
                        <p>{{ $dataset->created_at?->format('d M Y, h:i A') ?? '—' }}</p>
                    </div>
                </div>
            </div>

            <div class="qf-details-card">
                <h2>Production Information</h2>

                <div class="qf-details-grid">
                    <div class="qf-details-field">
                        <label>Factory</label>
                        <p>{{ $dataset->factory?->name ?? 'Not assigned' }}</p>
                    </div>

                    <div class="qf-details-field">
                        <label>Production Line</label>
                        <p>{{ $dataset->productionLine?->name ?? 'Not assigned' }}</p>
                    </div>

                    <div class="qf-details-field">
                        <label>Machine</label>
                        <p>{{ $dataset->machine?->name ?? 'Not assigned' }}</p>
                    </div>
                </div>
            </div>

            <div class="qf-details-card">
                <h2>Dataset Processing Status</h2>

                <div class="qf-details-grid">
                    <div class="qf-details-field">
                        <label>Upload Status</label>
                        @php
                        $uploadStatus = strtolower($dataset->status ?? 'unknown');
                        @endphp
                        <p>
                            <span class="qf-details-status {{ $uploadStatus }}">
                                {{ str_replace('_', ' ', $uploadStatus) }}
                            </span>
                        </p>
                    </div>

                    <div class="qf-details-field">
                        <label>Validation Status</label>
                        @php
                        $validationStatus = strtolower($dataset->validation_status ?? 'pending');
                        @endphp
                        <p>
                            <span class="qf-details-status {{ $validationStatus }}">
                                {{ str_replace('_', ' ', $validationStatus) }}
                            </span>
                        </p>
                    </div>

                    <div class="qf-details-field">
                        <label>Row Count</label>
                        <p>{{ $dataset->row_count ?? 'Not processed yet' }}</p>
                    </div>

                    <div class="qf-details-field">
                        <label>Column Count</label>
                        <p>{{ $dataset->column_count ?? 'Not processed yet' }}</p>
                    </div>

                    <div class="qf-details-field">
                        <label>Last Validated</label>
                        <p>{{ $dataset->validated_at?->format('d M Y, h:i A') ?? 'Not validated yet' }}</p>
                    </div>


                    @if ($dataset->validation_status !== 'passed')
                    <form
                        action="{{ route('qe.datasets.validate', $dataset->id) }}"
                        method="POST"
                        class="qf-validate-form"
                        onsubmit="return confirm('Are you sure you want to validate this dataset?')">
                        @csrf

                        <button type="submit" class="qf-validate-button">
                            Validate Dataset
                        </button>
                    </form>
                    @else
                    <div class="qf-validate-form">
                        <span class="qf-details-status passed">
                            Dataset Validation Completed
                        </span>
                    </div>
                    @endif
                </div>
                @if ($dataset->validation_status === 'passed')
                <form
                    action="{{ route('qe.predictions.store', $dataset->id) }}"
                    method="POST"
                    class="qf-validate-form"
                    onsubmit="return confirm('Are you sure you want to run prediction on this dataset?')">
                    @csrf

                    <button type="submit" class="qf-validate-button">
                        {{ config('qualiforge.prediction_mode') === 'ai' ? 'Run AI Prediction' : 'Run Demo Prediction' }}
                    </button>
                </form>
                @endif
            </div>

            @if (!empty($dataset->validation_errors))
            <div class="qf-details-card">
                <h2>Validation Messages</h2>

                <div class="qf-details-errors">
                    <strong>Recorded validation information</strong>

                    <ul>
                        @foreach ($dataset->validation_errors as $field => $errors)
                        @if (is_array($errors))
                        @foreach ($errors as $error)
                        <li>
                            <strong>{{ ucfirst($field) }}:</strong>
                            {{ $error }}
                        </li>
                        @endforeach
                        @else
                        <li>{{ $errors }}</li>
                        @endif
                        @endforeach
                    </ul>
                </div>
            </div>
            @else
            <div class="qf-details-card">
                <h2>Validation Messages</h2>
                <p class="qf-details-empty">
                    No validation messages have been recorded.
                </p>
            </div>
            @endif

        </div>
    </div>
</x-app-layout>