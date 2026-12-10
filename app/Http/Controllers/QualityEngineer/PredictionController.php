<?php

namespace App\Http\Controllers\QualityEngineer;

use App\Http\Controllers\Controller;
use App\Models\Dataset;
use App\Models\Prediction;
use App\Jobs\RunAiPrediction;
use App\Services\Ai\AiInferenceClient;
use App\Services\Ai\AiServiceException;
use App\Services\Ai\DatasetFeatureExtractor;
use App\Services\DemoPredictionEngine;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Barryvdh\DomPDF\Facade\Pdf;


class PredictionController extends Controller
{
    /**
     * Display prediction history for the authenticated company.
     */
    public function index(Request $request)
    {
        $companyId = $request->user()->company_id;

        abort_unless($companyId, 403);

        $predictions = Prediction::where('company_id', $companyId)
            ->with(['dataset', 'requester'])
            ->latest()
            ->paginate(15);

        return view('quality-engineer.predictions.index', compact('predictions'));
    }

    /**
     * Run a prediction for a validated dataset.
     */
    public function store(
        Request $request,
        int $datasetId,
        DemoPredictionEngine $engine,
        DatasetFeatureExtractor $extractor,
        AiInferenceClient $client
    ) {
        $companyId = $request->user()->company_id;

        abort_unless($companyId, 403);

        $dataset = Dataset::where('company_id', $companyId)
            ->findOrFail($datasetId);

        if ($dataset->validation_status !== 'passed') {
            return back()->with(
                'error',
                'Please validate this dataset successfully before running a prediction.'
            );
        }

        if (config('qualiforge.prediction_mode') === 'ai') {
            return $this->storeAi($request, $dataset, $extractor, $client);
        }

        $startedAt = now();

        $result = $engine->run($dataset);

        $prediction = DB::transaction(function () use (
            $companyId,
            $request,
            $dataset,
            $result,
            $startedAt
        ) {
            return Prediction::create([
                'company_id' => $companyId,
                'dataset_id' => $dataset->id,
                'requested_by' => $request->user()->id,
                'source' => Prediction::SOURCE_DEMO,
                'status' => 'completed',
                'model_version' => $result['model_version'],
                'summary' => $result['summary'],
                'result_payload' => $result['result_payload'],
                'error_details' => null,
                'started_at' => $startedAt,
                'completed_at' => now(),
            ]);
        });

        return redirect()
            ->route('qe.predictions.show', $prediction->id)
            ->with('success', 'Demo prediction completed successfully.');
    }

    /**
     * Queue a real AI prediction. Never falls back to demo output.
     */
    private function storeAi(
        Request $request,
        Dataset $dataset,
        DatasetFeatureExtractor $extractor,
        AiInferenceClient $client
    ) {
        if (! $client->isConfigured()) {
            return back()->with('error', 'The AI prediction service is not configured. Please contact your administrator.');
        }

        // Duplicate protection: one pending AI prediction per dataset.
        $pending = Prediction::where('company_id', $dataset->company_id)
            ->where('dataset_id', $dataset->id)
            ->where('source', Prediction::SOURCE_AI)
            ->whereIn('status', [Prediction::STATUS_QUEUED, Prediction::STATUS_RUNNING])
            ->latest()
            ->first();

        if ($pending) {
            return redirect()
                ->route('qe.predictions.show', $pending->id)
                ->with('success', 'An AI prediction for this dataset is already in progress.');
        }

        try {
            $eligibility = $extractor->eligibility($dataset);
        } catch (AiServiceException $e) {
            return back()->with('error', $e->getMessage());
        }

        if (! $eligibility['eligible']) {
            return back()->with(
                'error',
                'This dataset cannot be analysed by the AI model. Missing required columns: '
                    . implode(', ', $eligibility['missing']) . '.'
            );
        }

        $prediction = Prediction::create([
            'company_id' => $dataset->company_id,
            'dataset_id' => $dataset->id,
            'requested_by' => $request->user()->id,
            'source' => Prediction::SOURCE_AI,
            'status' => Prediction::STATUS_QUEUED,
            'request_id' => (string) Str::uuid(),
        ]);

        RunAiPrediction::dispatch($prediction->id);

        return redirect()
            ->route('qe.predictions.show', $prediction->id)
            ->with('success', 'AI prediction queued. Results will appear here when processing completes.');
    }

    /**
     * Retry a failed AI prediction as a new, auditable prediction record.
     */
    public function retry(Request $request, int $id, AiInferenceClient $client)
    {
        $companyId = $request->user()->company_id;

        abort_unless($companyId, 403);

        $failed = Prediction::where('company_id', $companyId)
            ->where('source', Prediction::SOURCE_AI)
            ->where('status', Prediction::STATUS_FAILED)
            ->findOrFail($id);

        if (! $client->isConfigured()) {
            return back()->with('error', 'The AI prediction service is not configured. Please contact your administrator.');
        }

        $alreadyPending = Prediction::where('company_id', $companyId)
            ->where('dataset_id', $failed->dataset_id)
            ->where('source', Prediction::SOURCE_AI)
            ->whereIn('status', [Prediction::STATUS_QUEUED, Prediction::STATUS_RUNNING])
            ->first();

        if ($alreadyPending) {
            return redirect()->route('qe.predictions.show', $alreadyPending->id);
        }

        $prediction = Prediction::create([
            'company_id' => $companyId,
            'dataset_id' => $failed->dataset_id,
            'requested_by' => $request->user()->id,
            'source' => Prediction::SOURCE_AI,
            'status' => Prediction::STATUS_QUEUED,
            'request_id' => (string) Str::uuid(),
        ]);

        RunAiPrediction::dispatch($prediction->id);

        return redirect()
            ->route('qe.predictions.show', $prediction->id)
            ->with('success', 'AI prediction re-queued as #' . $prediction->id . '.');
    }

    /**
     * Display a prediction belonging to the authenticated company.
     */
    public function show(Request $request, int $id)
    {
        $companyId = $request->user()->company_id;

        abort_unless($companyId, 403);

        $prediction = Prediction::where('company_id', $companyId)
            ->with(['dataset', 'requester'])
            ->findOrFail($id);

        return view('quality-engineer.predictions.show', compact('prediction'));
    }

    public function download(Request $request, int $id)
    {
        $companyId = $request->user()->company_id;

        abort_unless($companyId, 403);

        $prediction = Prediction::where('company_id', $companyId)
            ->with(['dataset', 'requester'])
            ->findOrFail($id);

        $summary = $prediction->summary ?? [];
        $payload = $prediction->result_payload ?? [];

        $pdf = Pdf::loadView(
            'quality-engineer.predictions.pdf',
            compact('prediction', 'summary', 'payload')
        )->setPaper('a4', 'portrait');

        return $pdf->download(
            'prediction-report-' . $prediction->id . '.pdf'
        );
    }
}
