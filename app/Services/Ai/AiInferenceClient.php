<?php

namespace App\Services\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Thin HTTP client for the private AI inference service.
 * Sends only validated feature records and a correlation id.
 */
class AiInferenceClient
{
    public function isConfigured(): bool
    {
        return filled(config('qualiforge.ai.url')) && filled(config('qualiforge.ai.token'));
    }

    /**
     * @param  array<int, array<string, mixed>>  $records
     */
    public function predict(array $records, string $requestId): array
    {
        $response = $this->send(fn (PendingRequest $http) => $http->post('/api/v1/predict', [
            'request_id' => $requestId,
            'records' => $records,
            // All 9 model features, so dataset-level mean |SHAP| is exact.
            'options' => ['explain' => true, 'top_k_contributions' => 9],
        ]));

        $data = $response->json();

        $this->assertPredictResponse($data, count($records), $requestId);

        return $data;
    }

    public function modelInfo(): array
    {
        $data = $this->send(fn (PendingRequest $http) => $http->get('/api/v1/model-info'))->json();

        if (! is_array($data) || ! isset($data['model_name'], $data['model_version'])) {
            throw new AiServiceException('invalid_response', 'AI service returned malformed model information.');
        }

        return $data;
    }

    public function health(): bool
    {
        if (! $this->isConfigured()) {
            return false;
        }

        try {
            return Http::baseUrl(rtrim(config('qualiforge.ai.url'), '/'))
                ->connectTimeout(3)->timeout(5)
                ->get('/health')->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    private function send(callable $call): Response
    {
        if (! $this->isConfigured()) {
            throw new AiServiceException('not_configured', 'The AI prediction service is not configured.');
        }

        $http = Http::baseUrl(rtrim(config('qualiforge.ai.url'), '/'))
            ->withHeaders(['X-Service-Token' => config('qualiforge.ai.token')])
            ->acceptJson()
            ->connectTimeout(config('qualiforge.ai.connect_timeout'))
            ->timeout(config('qualiforge.ai.timeout'));

        try {
            /** @var Response $response */
            $response = $call($http);
        } catch (ConnectionException $e) {
            $timedOut = str_contains(strtolower($e->getMessage()), 'timed out');

            throw new AiServiceException(
                $timedOut ? 'timeout' : 'unavailable',
                $timedOut ? 'The AI prediction service timed out.' : 'The AI prediction service is unavailable.'
            );
        }

        if ($response->serverError()) {
            throw new AiServiceException('unavailable', 'The AI prediction service returned an error (HTTP '.$response->status().').');
        }

        if ($response->clientError()) {
            $detail = $response->json('detail');
            $context = is_array($detail)
                ? array_intersect_key($detail, array_flip(['code', 'message', 'invalid_count', 'errors']))
                : [];

            throw new AiServiceException(
                'rejected',
                is_array($detail) && isset($detail['message'])
                    ? 'AI service rejected the request: '.$detail['message']
                    : 'AI service rejected the request (HTTP '.$response->status().').',
                $context
            );
        }

        return $response;
    }

    private function assertPredictResponse(mixed $data, int $expected, string $requestId): void
    {
        $fail = fn (string $why) => throw new AiServiceException('invalid_response', 'AI service returned an invalid response: '.$why);

        if (! is_array($data)) {
            $fail('not JSON');
        }

        foreach (['request_id', 'model_name', 'model_version', 'decision_threshold', 'predictions', 'record_count'] as $key) {
            if (! array_key_exists($key, $data)) {
                $fail("missing '{$key}'");
            }
        }

        if ($data['request_id'] !== $requestId) {
            $fail('correlation id mismatch');
        }

        if (! is_array($data['predictions']) || count($data['predictions']) !== $expected || (int) $data['record_count'] !== $expected) {
            $fail('record count mismatch');
        }

        foreach ($data['predictions'] as $p) {
            $prob = $p['failure_probability'] ?? null;

            if (! is_numeric($prob) || $prob < 0 || $prob > 1) {
                $fail('probability out of range');
            }

            if (! in_array($p['predicted_label'] ?? null, ['failure', 'no_failure'], true)) {
                $fail('unknown label');
            }

            if (! in_array($p['risk_band'] ?? null, ['low', 'elevated', 'high'], true)) {
                $fail('unknown risk band');
            }
        }
    }
}
