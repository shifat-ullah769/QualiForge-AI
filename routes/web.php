<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\UserManagementController;
use App\Http\Controllers\CompanyManagementController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\QualityEngineer\DatasetController;
use App\Http\Controllers\CompanyAdmin\ManufacturingSetupController;
use App\Http\Controllers\CompanyAdmin\UserAssignmentController;
use App\Http\Controllers\QualityEngineer\PredictionController;
use App\Http\Controllers\QualityEngineer\DefectController;
use App\Http\Controllers\QualityEngineer\InspectionController;
use App\Http\Controllers\QualityEngineer\AlertController;
use App\Http\Controllers\QualityEngineer\RootCauseAnalysisController;
use App\Http\Controllers\QualityEngineer\QualityReportController;
use App\Http\Controllers\QualityManager\DatasetOverviewController;
use App\Http\Controllers\QualityManager\PredictionMonitoringController;
use App\Http\Controllers\QualityManager\DefectOversightController;
use App\Http\Controllers\QualityManager\InspectionMonitoringController;
use App\Http\Controllers\QualityManager\QualityAnalyticsController;
use App\Http\Controllers\QualityManager\QualityReportController as QualityManagerReportController;
use App\Http\Controllers\ProductionSupervisor\ProductionMonitoringController;
use App\Http\Controllers\ProductionSupervisor\CorrectiveActionController;
use App\Http\Controllers\ProductionSupervisor\CorrectiveActionEvidenceController;
use App\Http\Controllers\ProductionSupervisor\OperationalIssueController;
use App\Http\Controllers\SubscriptionRequestController;
use App\Http\Controllers\Admin\SubscriptionRequestManagementController;





Route::get('/', function () {
    return view('welcome');
});


/*
|--------------------------------------------------------------------------
| Authenticated Application Routes
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'active', 'absolute'])->group(function () {

    /*
    |--------------------------------------------------------------------------
    | Dashboard
    |--------------------------------------------------------------------------
    */

    Route::get('/dashboard', [DashboardController::class, 'index'])
        ->middleware('verified')
        ->name('dashboard');


    /*
|--------------------------------------------------------------------------
| Quality Engineer 
|--------------------------------------------------------------------------
*/

    Route::middleware('role:quality_engineer')->prefix('qe')->name('qe.')->group(function () {

        Route::get('/datasets', [DatasetController::class, 'index'])
            ->name('datasets.index');

        Route::get('/datasets/create', [DatasetController::class, 'create'])
            ->name('datasets.create');

        Route::post('/datasets', [DatasetController::class, 'store'])
            ->name('datasets.store');

        Route::get('/datasets/{id}', [DatasetController::class, 'show'])
            ->whereNumber('id')
            ->name('datasets.show');

        Route::post('/datasets/{id}/validate', [DatasetController::class, 'validate'])
            ->whereNumber('id')
            ->name('datasets.validate');

        // Prediction Management
        Route::get('/predictions', [PredictionController::class, 'index'])
            ->name('predictions.index');

        Route::post('/datasets/{datasetId}/predict', [PredictionController::class, 'store'])
            ->whereNumber('datasetId')
            ->middleware('throttle:10,1')
            ->name('predictions.store');

        Route::get('/predictions/{id}', [PredictionController::class, 'show'])
            ->whereNumber('id')
            ->name('predictions.show');

        Route::get('/predictions/{id}/pdf', [PredictionController::class, 'download'])
            ->whereNumber('id')
            ->name('predictions.pdf');

        Route::post('/predictions/{id}/retry', [PredictionController::class, 'retry'])
            ->whereNumber('id')
            ->middleware('throttle:10,1')
            ->name('predictions.retry');

        // Defect Management
        Route::get('/defects', [DefectController::class, 'index'])
            ->name('defects.index');

        Route::get('/defects/create', [DefectController::class, 'create'])
            ->name('defects.create');

        Route::post('/defects', [DefectController::class, 'store'])
            ->name('defects.store');

        Route::get('/defects/{id}', [DefectController::class, 'show'])
            ->whereNumber('id')
            ->name('defects.show');

        Route::put('/defects/{id}', [DefectController::class, 'update'])
            ->whereNumber('id')
            ->name('defects.update');


        // Quality Alerts
        Route::get('/alerts', [AlertController::class, 'index'])
            ->name('alerts.index');

        // Root Cause Analysis
        Route::get('/root-cause-analysis', [RootCauseAnalysisController::class, 'index'])
            ->name('root-cause-analysis.index');

        // Quality Reports
        Route::get('/reports', [QualityReportController::class, 'index'])
            ->name('reports.index');

        Route::get('/reports/pdf', [QualityReportController::class, 'download'])
            ->name('reports.pdf');


        // Inspection Management
        Route::get('/inspections', [InspectionController::class, 'index'])
            ->name('inspections.index');

        Route::get('/inspections/create', [InspectionController::class, 'create'])
            ->name('inspections.create');

        Route::post('/inspections', [InspectionController::class, 'store'])
            ->name('inspections.store');

        Route::get('/inspections/{id}', [InspectionController::class, 'show'])
            ->whereNumber('id')
            ->name('inspections.show');

        Route::put('/inspections/{id}', [InspectionController::class, 'update'])
            ->whereNumber('id')
            ->name('inspections.update');
    });

    /*
    |--------------------------------------------------------------------------
    | Quality Manager 
    |--------------------------------------------------------------------------
    */

    Route::middleware('role:quality_manager')
        ->prefix('qm')
        ->name('qm.')
        ->group(function () {

            // Dataset Overview
            Route::get('/datasets', [DatasetOverviewController::class, 'index'])
                ->name('datasets.index');

            Route::get('/datasets/{id}', [DatasetOverviewController::class, 'show'])
                ->whereNumber('id')
                ->name('datasets.show');

            // Prediction Monitoring - Read Only
            Route::get('/predictions', [PredictionMonitoringController::class, 'index'])
                ->name('predictions.index');

            Route::get('/predictions/{id}', [PredictionMonitoringController::class, 'show'])
                ->whereNumber('id')
                ->name('predictions.show');

            // Defect Oversight - Read Only
            Route::get('/defects', [DefectOversightController::class, 'index'])
                ->name('defects.index');

            Route::get('/defects/{id}', [DefectOversightController::class, 'show'])
                ->whereNumber('id')
                ->name('defects.show');


            // Inspection Monitoring - Read Only
            Route::get('/inspections', [InspectionMonitoringController::class, 'index'])
                ->name('inspections.index');

            Route::get('/inspections/{id}', [InspectionMonitoringController::class, 'show'])
                ->whereNumber('id')
                ->name('inspections.show');

            Route::get('/analytics', [QualityAnalyticsController::class, 'index'])
                ->name('analytics.index');


            Route::get('/reports', [QualityManagerReportController::class, 'index'])
                ->name('reports.index');

            Route::get('/reports/download', [QualityManagerReportController::class, 'download'])
                ->name('reports.download');
        });




    /*
|--------------------------------------------------------------------------
| Production Supervisor - Production Monitoring
|--------------------------------------------------------------------------
*/

    Route::middleware('role:production_supervisor')
        ->prefix('production-supervisor')
        ->name('production-supervisor.')
        ->group(function () {

            // Production & Machine Monitoring
            Route::get('/monitoring', [ProductionMonitoringController::class, 'index'])
                ->name('monitoring.index');

            // Corrective Action Register
            Route::get('/corrective-actions', [CorrectiveActionController::class, 'index'])
                ->name('corrective-actions.index');

            Route::get('/corrective-actions/create', [CorrectiveActionController::class, 'create'])
                ->name('corrective-actions.create');

            Route::post('/corrective-actions', [CorrectiveActionController::class, 'store'])
                ->name('corrective-actions.store');

            Route::patch(
                '/corrective-actions/{correctiveAction}/execution',
                [CorrectiveActionController::class, 'updateExecution']
            )->name('corrective-actions.execution.update');


            Route::post(
                '/corrective-actions/{correctiveAction}/evidence',
                [CorrectiveActionEvidenceController::class, 'store']
            )->name('corrective-actions.evidence.store');

            Route::get(
                '/corrective-action-evidence/{evidence}/download',
                [CorrectiveActionEvidenceController::class, 'download']
            )->name('corrective-actions.evidence.download');

            Route::delete(
                '/corrective-action-evidence/{evidence}',
                [CorrectiveActionEvidenceController::class, 'destroy']
            )->name('corrective-actions.evidence.destroy');


            // Operational Issues
            Route::get('/operational-issues', [OperationalIssueController::class, 'index'])
                ->name('operational-issues.index');

            Route::get('/operational-issues/create', [OperationalIssueController::class, 'create'])
                ->name('operational-issues.create');

            Route::post('/operational-issues', [OperationalIssueController::class, 'store'])
                ->name('operational-issues.store');

            Route::patch('/operational-issues/{operationalIssue}/status', [OperationalIssueController::class, 'updateStatus'])
                ->name('operational-issues.status.update');
        });




    /*
    |--------------------------------------------------------------------------
    | User Management
    |--------------------------------------------------------------------------
    */

    Route::middleware('role:system_administrator,company_administrator')->group(function () {

        Route::get('/users', [UserManagementController::class, 'index'])
            ->name('users.index');

        Route::get('/users/create', [UserManagementController::class, 'create'])
            ->name('users.create');

        Route::post('/users', [UserManagementController::class, 'store'])
            ->name('users.store');

        Route::get('/users/{user}/edit', [UserManagementController::class, 'edit'])
            ->name('users.edit');

        Route::put('/users/{user}', [UserManagementController::class, 'update'])
            ->name('users.update');

        Route::patch('/users/{user}/toggle-status', [UserManagementController::class, 'toggleStatus'])
            ->name('users.toggle-status');

        Route::delete('/users/{user}', [UserManagementController::class, 'destroy'])
            ->name('users.destroy');
    });


    /*
    |--------------------------------------------------------------------------
    | Company Management - System Admin + Company Admin
    |--------------------------------------------------------------------------
    */

    Route::middleware('role:system_administrator,company_administrator')->group(function () {

        Route::get('/companies', [CompanyManagementController::class, 'index'])
            ->name('companies.index');

        /*
        |--------------------------------------------------------------------------
        | IMPORTANT:
        | /companies/create must come BEFORE /companies/{company}
        |--------------------------------------------------------------------------
        */

        Route::get('/companies/create', [CompanyManagementController::class, 'create'])
            ->middleware('role:system_administrator')
            ->name('companies.create');

        Route::post('/companies', [CompanyManagementController::class, 'store'])
            ->middleware('role:system_administrator')
            ->name('companies.store');

        Route::get('/companies/{company}', [CompanyManagementController::class, 'show'])
            ->name('companies.show');

        Route::get('/companies/{company}/edit', [CompanyManagementController::class, 'edit'])
            ->name('companies.edit');

        Route::put('/companies/{company}', [CompanyManagementController::class, 'update'])
            ->name('companies.update');

        Route::patch('/companies/{company}/toggle-status', [CompanyManagementController::class, 'toggleStatus'])
            ->middleware('role:system_administrator')
            ->name('companies.toggle-status');
    });




    /*
|--------------------------------------------------------------------------
| System Administrator - Subscription Requests
|--------------------------------------------------------------------------
*/

    Route::middleware('role:system_administrator')
        ->prefix('admin/subscription-requests')
        ->name('admin.subscription-requests.')
        ->group(function () {

            Route::get('/', [SubscriptionRequestManagementController::class, 'index'])
                ->name('index');

            Route::get('/{id}', [SubscriptionRequestManagementController::class, 'show'])
                ->whereNumber('id')
                ->name('show');


            Route::patch('/{id}/status', [
                SubscriptionRequestManagementController::class,
                'updateStatus'
            ])->whereNumber('id')->name('status.update');

            Route::post('/{id}/notes', [
                SubscriptionRequestManagementController::class,
                'storeNote'
            ])->whereNumber('id')->name('notes.store');

            Route::patch('/{id}/notes/{noteId}', [
                SubscriptionRequestManagementController::class,
                'updateNote'
            ])->whereNumber('id')->whereNumber('noteId')->name('notes.update');

            Route::delete('/{id}/notes/{noteId}', [
                SubscriptionRequestManagementController::class,
                'destroyNote'
            ])->whereNumber('id')->whereNumber('noteId')->name('notes.destroy');
        });


    /*
|--------------------------------------------------------------------------
| Company Administrator - Manufacturing Setup
|--------------------------------------------------------------------------
*/

    Route::middleware('role:company_administrator')
        ->prefix('company-admin')
        ->name('company-admin.')
        ->group(function () {

            Route::get('/manufacturing', [ManufacturingSetupController::class, 'index'])
                ->name('manufacturing.index');

            Route::post('/factories', [ManufacturingSetupController::class, 'storeFactory'])
                ->name('factories.store');

            Route::post('/production-lines', [ManufacturingSetupController::class, 'storeProductionLine'])
                ->name('production-lines.store');

            Route::post('/machines', [ManufacturingSetupController::class, 'storeMachine'])
                ->name('machines.store');

            Route::get('/assignments', [UserAssignmentController::class, 'index'])
                ->name('assignments.index');

            Route::post('/assignments', [UserAssignmentController::class, 'store'])
                ->name('assignments.store');

            Route::patch('/assignments/{id}/end', [UserAssignmentController::class, 'end'])
                ->whereNumber('id')
                ->name('assignments.end');

            Route::patch('/machines/{id}/toggle-status', [ManufacturingSetupController::class, 'toggleMachineStatus'])
                ->whereNumber('id')
                ->name('machines.toggle-status');

            Route::patch('/machines/{id}/rename', [ManufacturingSetupController::class, 'renameMachine'])
                ->whereNumber('id')
                ->name('machines.rename');
        });

    /*
    |--------------------------------------------------------------------------
    | Profile
    |--------------------------------------------------------------------------
    */

    Route::get('/profile', [ProfileController::class, 'edit'])
        ->name('profile.edit');

    Route::patch('/profile', [ProfileController::class, 'update'])
        ->name('profile.update');

    Route::delete('/profile', [ProfileController::class, 'destroy'])
        ->name('profile.destroy');

    Route::delete('/profile/photo', [ProfileController::class, 'deletePhoto'])
        ->name('profile.photo.delete');
});


/*
|--------------------------------------------------------------------------
| Public Subscription Requests
|--------------------------------------------------------------------------
*/

Route::middleware('throttle:5,10')->group(function () {
    Route::get('/request-subscription', [SubscriptionRequestController::class, 'create'])
        ->name('subscription-requests.create');

    Route::post('/request-subscription', [SubscriptionRequestController::class, 'store'])
        ->name('subscription-requests.store');
});

/*
|--------------------------------------------------------------------------
| Authentication Routes
|--------------------------------------------------------------------------
*/

require __DIR__ . '/auth.php';
