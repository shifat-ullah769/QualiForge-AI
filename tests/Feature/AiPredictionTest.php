<?php

namespace Tests\Feature;

use App\Jobs\RunAiPrediction;
use App\Models\Company;
use App\Models\Dataset;
use App\Models\Prediction;
use App\Models\User;
use App\Services\Ai\AiPredictionService;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Laravel <-> AI service integration. The AI service is always faked here;
 * ordinary tests never depend on a live model service.
 */
class AiPredictionTest extends TestCase
{
    use RefreshDatabase;

    private const CSV = "UDI,Product ID,Type,Air temperature [K],Process temperature [K],Rotational speed [rpm],Torque [Nm],Tool wear [min],Machine failure,TWF\n"
        . "1,M1,M,298.1,308.6,1551,42.8,0,0,0\n"
        . "2,L2,L,298.2,308.7,1408,46.3,3,0,0\n"
        . "3,H3,H,298.1,308.5,1250,68.4,210,1,0\n"
        . "4,L4,X,298.2,308.6,1433,39.5,7,0,0\n"; // invalid product type -> skipped

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        config([
            'qualiforge.prediction_mode' => 'ai',
            'qualiforge.ai.url' => 'http://ai-service.test',
            'qualiforge.ai.token' => 'secret-token',
            'queue.default' => 'sync',
        ]);
    }

    // ------------------------------------------------------------ helpers

    private function company(string $code): Company
    {
        return Company::create(['name' => "Company {$code}", 'code' => $code, 'country' => 'Bangladesh', 'is_active' => true]);
    }

    private function user(Company $company, UserRole $role): User
    {
        return User::create([
            'name' => $role->value,
            'email' => uniqid($role->value) . '@example.com',
            'password' => 'password',
            'role' => $role,
            'company_id' => $company->id,
            'is_active' => true,
        ]);
    }

    private function dataset(Company $company, User $user, string $csv = self::CSV): Dataset
    {
        $path = "datasets/company-{$company->id}/" . uniqid() . '.csv';
        Storage::disk('local')->put($path, $csv);

        return Dataset::create([
            'company_id' => $company->id,
            'uploaded_by' => $user->id,
            'name' => 'Line A batch',
            'original_filename' => 'data.csv',
            'stored_path' => $path,
            'disk' => 'local',
            'file_extension' => 'csv',
            'mime_type' => 'text/csv',
            'file_size_bytes' => strlen($csv),
            'status' => 'uploaded',
            'validation_status' => 'passed',
            'row_count' => 4,
            'column_count' => 10,
        ]);
    }

    private function fakeService(?array $predictOverride = null, int $predictStatus = 200): void
    {
        Http::fake([
            'ai-service.test/api/v1/model-info' => Http::response([
                'model_name' => 'qualiforge-failure-risk', 'model_version' => '1.0.0', 'algorithm' => 'lightgbm',
                'test_metrics' => ['precision' => 0.8, 'recall' => 0.7, 'f1' => 0.75, 'roc_auc' => 0.97, 'pr_auc' => 0.8],
                'limitations' => ['Example limitation'], 'data_source' => ['origin_dataset' => 'AI4I 2020'],
            ]),
            'ai-service.test/api/v1/predict' => function ($request) use ($predictOverride, $predictStatus) {
                if ($predictOverride !== null) {
                    return Http::response($predictOverride, $predictStatus);
                }

                $records = $request['records'];
                $preds = [];

                foreach ($records as $i => $r) {
                    $p = $r['torque_nm'] > 60 ? 0.91 : 0.02;
                    $preds[] = [
                        'index' => $i, 'record_ref' => $r['record_ref'], 'failure_probability' => $p,
                        'predicted_label' => $p >= 0.5 ? 'failure' : 'no_failure',
                        'risk_band' => $p >= 0.5 ? 'high' : 'low',
                        'top_contributions' => [['feature' => 'torque_nm', 'contribution' => $p >= 0.5 ? 2.0 : -0.5]],
                    ];
                }

                return Http::response([
                    'request_id' => $request['request_id'], 'prediction_id' => 'x', 'model_name' => 'qualiforge-failure-risk',
                    'model_version' => '1.0.0', 'decision_threshold' => 0.5, 'predicted_at' => now()->toIso8601String(),
                    'processing_time_ms' => 3.2, 'record_count' => count($records), 'predictions' => $preds,
                    'contribution_units' => 'log_odds_shap', 'warnings' => [],
                ]);
            },
        ]);
    }

    // -------------------------------------------------------------- tests

    public function test_successful_ai_prediction_is_persisted_with_real_outputs(): void
    {
        $this->fakeService();
        $company = $this->company('A1');
        $qe = $this->user($company, UserRole::QUALITY_ENGINEER);
        $dataset = $this->dataset($company, $qe);

        $response = $this->actingAs($qe)->post(route('qe.predictions.store', $dataset->id));

        $prediction = Prediction::firstOrFail();
        $response->assertRedirect(route('qe.predictions.show', $prediction->id));

        $this->assertSame('ai', $prediction->source);
        $this->assertSame('completed', $prediction->status);
        $this->assertSame('qualiforge-failure-risk', $prediction->model_name);
        $this->assertSame('1.0.0', $prediction->model_version);
        $this->assertFalse($prediction->isDemo());
        $this->assertSame(3, $prediction->summary['total_records']);
        $this->assertSame(1, $prediction->summary['skipped_records']);
        $this->assertSame(1, $prediction->summary['predicted_defect_records']);
        $this->assertEqualsWithDelta(33.33, $prediction->summary['predicted_defect_rate'], 0.01);
        $this->assertEqualsCanonicalizing(['low' => 2, 'elevated' => 0, 'high' => 1], $prediction->result_payload['risk_band_counts']); // key order is DB-specific (MySQL JSON)
        $this->assertSame('3', $prediction->result_payload['top_risk_records'][0]['record_ref']);
        $this->assertNotNull($prediction->request_id);

        // Only validated features + correlation id are sent; no leakage columns.
        Http::assertSent(function ($request) {
            if (! str_ends_with($request->url(), '/api/v1/predict')) {
                return true;
            }

            $keys = array_keys($request['records'][0]);
            sort($keys);

            return $request->hasHeader('X-Service-Token', 'secret-token')
                && $keys === ['air_temperature_k', 'process_temperature_k', 'product_type', 'record_ref', 'rotational_speed_rpm', 'tool_wear_min', 'torque_nm'];
        });

        $this->actingAs($qe)->get(route('qe.predictions.show', $prediction->id))
            ->assertOk()->assertSee('AI MODEL PREDICTION')->assertDontSee('DEMO MODE');
        $this->actingAs($qe)->get(route('qe.predictions.pdf', $prediction->id))->assertOk();
        $this->actingAs($qe)->get(route('qe.predictions.index'))->assertOk()->assertSee('AI Model');
    }

    public function test_service_unavailable_is_retried_then_failed_without_fake_results(): void
    {
        $this->fakeService(['detail' => 'down'], 503);
        $company = $this->company('A2');
        $qe = $this->user($company, UserRole::QUALITY_ENGINEER);
        $dataset = $this->dataset($company, $qe);

        Queue::fake();
        $this->actingAs($qe)->post(route('qe.predictions.store', $dataset->id));
        Queue::assertPushed(RunAiPrediction::class);

        $prediction = Prediction::firstOrFail();
        $job = new RunAiPrediction($prediction->id);

        $job->handle(app(AiPredictionService::class)); // attempt 1: transient -> back to queued
        $prediction->refresh();
        $this->assertSame('queued', $prediction->status);
        $this->assertTrue($prediction->error_details['will_retry']);

        $job->tries = 1; // simulate final attempt
        $job->handle(app(AiPredictionService::class));
        $prediction->refresh();

        $this->assertSame('failed', $prediction->status);
        $this->assertSame('unavailable', $prediction->error_details['code']);
        $this->assertNull($prediction->summary);
        $this->assertNull($prediction->result_payload);

        $this->actingAs($qe)->get(route('qe.predictions.show', $prediction->id))
            ->assertOk()->assertSee('did not complete')->assertSee('Retry AI Prediction');
    }

    public function test_timeout_marks_prediction_failed(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));
        $company = $this->company('A3');
        $qe = $this->user($company, UserRole::QUALITY_ENGINEER);
        $dataset = $this->dataset($company, $qe);

        Queue::fake();
        $this->actingAs($qe)->post(route('qe.predictions.store', $dataset->id));
        $prediction = Prediction::firstOrFail();

        $job = new RunAiPrediction($prediction->id);
        $job->tries = 1;
        $job->handle(app(AiPredictionService::class));

        $this->assertSame('timeout', $prediction->refresh()->error_details['code']);
        $this->assertSame('failed', $prediction->status);
    }

    public function test_invalid_ai_response_is_rejected(): void
    {
        $this->fakeService([
            'request_id' => 'wrong', 'model_name' => 'm', 'model_version' => '1', 'decision_threshold' => 0.5,
            'record_count' => 1, 'predictions' => [['failure_probability' => 1.7, 'predicted_label' => 'failure', 'risk_band' => 'high']],
        ]);
        $company = $this->company('A4');
        $qe = $this->user($company, UserRole::QUALITY_ENGINEER);
        $dataset = $this->dataset($company, $qe);

        $this->actingAs($qe)->post(route('qe.predictions.store', $dataset->id));

        $prediction = Prediction::firstOrFail();
        $this->assertSame('failed', $prediction->status);
        $this->assertSame('invalid_response', $prediction->error_details['code']);
        $this->assertNull($prediction->summary);
    }

    public function test_dataset_without_model_columns_is_refused(): void
    {
        $this->fakeService();
        $company = $this->company('A5');
        $qe = $this->user($company, UserRole::QUALITY_ENGINEER);
        $dataset = $this->dataset($company, $qe, "production_date,batch_number,defect_quantity\n2026-01-01,B1,3\n");

        $this->actingAs($qe)->from(route('qe.datasets.show', $dataset->id))
            ->post(route('qe.predictions.store', $dataset->id))
            ->assertRedirect(route('qe.datasets.show', $dataset->id))
            ->assertSessionHas('error');

        $this->assertSame(0, Prediction::count());
        Http::assertNothingSent();
    }

    public function test_unconfigured_service_creates_nothing(): void
    {
        config(['qualiforge.ai.url' => null]);
        $company = $this->company('A6');
        $qe = $this->user($company, UserRole::QUALITY_ENGINEER);
        $dataset = $this->dataset($company, $qe);

        $this->actingAs($qe)->post(route('qe.predictions.store', $dataset->id))->assertSessionHas('error');
        $this->assertSame(0, Prediction::count());
    }

    public function test_demo_mode_is_labelled_demo(): void
    {
        config(['qualiforge.prediction_mode' => 'demo']);
        Http::fake();
        $company = $this->company('A7');
        $qe = $this->user($company, UserRole::QUALITY_ENGINEER);
        $dataset = $this->dataset($company, $qe);

        $this->actingAs($qe)->post(route('qe.predictions.store', $dataset->id));

        $prediction = Prediction::firstOrFail();
        $this->assertSame('demo', $prediction->source);
        $this->assertTrue($prediction->isDemo());
        Http::assertNothingSent();

        $this->actingAs($qe)->get(route('qe.predictions.show', $prediction->id))
            ->assertOk()->assertSee('DEMO MODE')->assertDontSee('AI MODEL PREDICTION');
    }

    public function test_duplicate_pending_request_is_not_duplicated(): void
    {
        $this->fakeService();
        $company = $this->company('A8');
        $qe = $this->user($company, UserRole::QUALITY_ENGINEER);
        $dataset = $this->dataset($company, $qe);

        Queue::fake();
        $this->actingAs($qe)->post(route('qe.predictions.store', $dataset->id));
        $first = Prediction::firstOrFail();
        $this->actingAs($qe)->post(route('qe.predictions.store', $dataset->id))
            ->assertRedirect(route('qe.predictions.show', $first->id));

        $this->assertSame(1, Prediction::count());
        Queue::assertPushed(RunAiPrediction::class, 1);
    }

    public function test_failed_prediction_can_be_retried_as_new_record(): void
    {
        $this->fakeService();
        $company = $this->company('A9');
        $qe = $this->user($company, UserRole::QUALITY_ENGINEER);
        $dataset = $this->dataset($company, $qe);

        $failed = Prediction::create([
            'company_id' => $company->id, 'dataset_id' => $dataset->id, 'requested_by' => $qe->id,
            'source' => 'ai', 'status' => 'failed', 'error_details' => ['code' => 'unavailable'],
        ]);

        $this->actingAs($qe)->post(route('qe.predictions.retry', $failed->id));

        $this->assertSame(2, Prediction::count());
        $this->assertSame('failed', $failed->refresh()->status); // audit trail preserved
        $this->assertSame('completed', Prediction::latest('id')->first()->status);
    }

    public function test_cross_company_isolation(): void
    {
        $this->fakeService();
        $companyA = $this->company('B1');
        $companyB = $this->company('B2');
        $qeA = $this->user($companyA, UserRole::QUALITY_ENGINEER);
        $qeB = $this->user($companyB, UserRole::QUALITY_ENGINEER);
        $qmB = $this->user($companyB, UserRole::QUALITY_MANAGER);
        $dataset = $this->dataset($companyA, $qeA);

        $this->actingAs($qeA)->post(route('qe.predictions.store', $dataset->id));
        $prediction = Prediction::firstOrFail();

        $this->actingAs($qeB)->post(route('qe.predictions.store', $dataset->id))->assertNotFound();
        $this->actingAs($qeB)->get(route('qe.predictions.show', $prediction->id))->assertNotFound();
        $this->actingAs($qeB)->get(route('qe.predictions.pdf', $prediction->id))->assertNotFound();
        $this->actingAs($qmB)->get(route('qm.predictions.show', $prediction->id))->assertNotFound();
        $this->assertSame(1, Prediction::count());
    }

    public function test_role_permissions(): void
    {
        $this->fakeService();
        $company = $this->company('C1');
        $qe = $this->user($company, UserRole::QUALITY_ENGINEER);
        $qm = $this->user($company, UserRole::QUALITY_MANAGER);
        $ps = $this->user($company, UserRole::PRODUCTION_SUPERVISOR);
        $dataset = $this->dataset($company, $qe);

        $this->actingAs($qe)->post(route('qe.predictions.store', $dataset->id));
        $prediction = Prediction::firstOrFail();

        // Quality Manager: read-only monitoring
        $this->actingAs($qm)->get(route('qm.predictions.show', $prediction->id))->assertOk()->assertSee('AI MODEL PREDICTION')->assertDontSee('Retry AI Prediction');
        $this->actingAs($qm)->get(route('qm.predictions.index'))->assertOk();
        $this->actingAs($qm)->get(route('qm.analytics.index'))->assertOk()->assertSee('AI Prediction Insights');
        $this->actingAs($qm)->get(route('qm.reports.index'))->assertOk();
        $this->actingAs($qm)->post(route('qe.predictions.store', $dataset->id))->assertForbidden();

        // Production Supervisor: no AI access
        $this->actingAs($ps)->get(route('qe.predictions.show', $prediction->id))->assertForbidden();
        $this->actingAs($ps)->get(route('qm.predictions.index'))->assertForbidden();
        $this->actingAs($ps)->post(route('qe.predictions.store', $dataset->id))->assertForbidden();

        $this->assertSame(1, Prediction::count());
    }
}
