<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Prediction extends Model
{
    public const SOURCE_DEMO = 'demo';
    public const SOURCE_AI = 'ai';

    public const STATUS_QUEUED = 'queued';
    public const STATUS_RUNNING = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'company_id',
        'dataset_id',
        'requested_by',
        'source',
        'status',
        'model_name',
        'model_version',
        'result_payload',
        'summary',
        'error_details',
        'processing_time_ms',
        'request_id',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'result_payload' => 'array',
            'summary' => 'array',
            'error_details' => 'array',
            'processing_time_ms' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function isAi(): bool
    {
        return $this->source === self::SOURCE_AI;
    }

    /**
     * Demo if flagged as demo by either the column or the legacy payload flag.
     */
    public function isDemo(): bool
    {
        return $this->source !== self::SOURCE_AI
            || (bool) data_get($this->result_payload, 'demo_mode', false);
    }

    public function isPending(): bool
    {
        return in_array($this->status, [self::STATUS_QUEUED, self::STATUS_RUNNING], true);
    }

    public function sourceLabel(): string
    {
        return $this->isAi() ? 'AI Model' : 'Demo (illustrative)';
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function dataset(): BelongsTo
    {
        return $this->belongsTo(Dataset::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
