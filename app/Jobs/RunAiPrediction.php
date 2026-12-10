<?php

namespace App\Jobs;

use App\Models\Prediction;
use App\Services\Ai\AiPredictionService;
use App\Services\Ai\AiServiceException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs one AI prediction in the background.
 *
 * Transient service failures (unavailable/timeout) are retried with backoff.
 * Anything else fails immediately. On final failure the prediction is marked
 * "failed" with a safe error description – it is never replaced by demo data.
 */
class RunAiPrediction implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 600;

    public int $uniqueFor = 900;

    public function __construct(public readonly int $predictionId) {}

    public function uniqueId(): string
    {
        return (string) $this->predictionId;
    }

    public function backoff(): array
    {
        return [15, 60];
    }

    public function handle(AiPredictionService $service): void
    {
        $prediction = Prediction::find($this->predictionId);

        // Deleted, already finished, or not an AI prediction: nothing to do.
        if (! $prediction || ! $prediction->isAi() || ! $prediction->isPending()) {
            return;
        }

        try {
            $service->run($prediction);
        } catch (AiServiceException $e) {
            if ($e->isRetryable() && $this->attempts() < $this->tries) {
                $prediction->forceFill([
                    'status' => Prediction::STATUS_QUEUED,
                    'error_details' => $e->toErrorDetails() + ['attempt' => $this->attempts(), 'will_retry' => true],
                ])->save();

                $this->release($this->backoff()[$this->attempts() - 1] ?? 60);

                return;
            }

            $this->markFailed($prediction, $e->toErrorDetails());
        }
    }

    public function failed(?Throwable $e): void
    {
        $prediction = Prediction::find($this->predictionId);

        if ($prediction && $prediction->isPending()) {
            Log::error('AI prediction job failed', [
                'prediction_id' => $this->predictionId,
                'error' => $e ? get_class($e) : null,
            ]);

            $this->markFailed($prediction, [
                'code' => 'internal_error',
                'message' => 'The prediction could not be completed due to an internal error.',
            ]);
        }
    }

    private function markFailed(Prediction $prediction, array $details): void
    {
        $prediction->forceFill([
            'status' => Prediction::STATUS_FAILED,
            'error_details' => $details,
            'completed_at' => now(),
        ])->save();

        Log::warning('AI prediction failed', [
            'prediction_id' => $prediction->id,
            'company_id' => $prediction->company_id,
            'code' => $details['code'] ?? null,
        ]);
    }
}
