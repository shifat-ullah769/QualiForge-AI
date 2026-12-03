<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Prediction mode
    |--------------------------------------------------------------------------
    |
    | "ai"   - predictions are produced by the trained model in the AI
    |          inference service (asynchronously, through the queue).
    | "demo" - the legacy DemoPredictionEngine produces clearly-labelled
    |          illustrative results. Demo results are never shown as AI.
    |
    | There is no automatic fallback from "ai" to "demo".
    |
    */

    'prediction_mode' => env('PREDICTION_MODE', 'ai'),

    'ai' => [
        // Private URL of the inference service, e.g. http://ai-service:8000
        'url' => env('AI_SERVICE_URL'),

        // Shared secret sent as X-Service-Token. Required in "ai" mode.
        'token' => env('AI_SERVICE_TOKEN'),

        'timeout' => (int) env('AI_SERVICE_TIMEOUT', 60),
        'connect_timeout' => (int) env('AI_SERVICE_CONNECT_TIMEOUT', 5),

        // Records per request to the inference service (service max 5000).
        'batch_size' => (int) env('AI_BATCH_SIZE', 2000),

        // Upper bound on records processed for one dataset.
        'max_records' => (int) env('AI_MAX_RECORDS', 100000),

        // Number of highest-risk records kept in the stored result.
        'top_records' => 20,

        // Dataset-level risk level from the % of records predicted to fail.
        // Business rule defaults; adjust per customer agreement.
        'risk_level_low_below_pct' => (float) env('AI_RISK_LOW_BELOW_PCT', 2.0),
        'risk_level_high_at_or_above_pct' => (float) env('AI_RISK_HIGH_AT_OR_ABOVE_PCT', 5.0),
    ],

];
