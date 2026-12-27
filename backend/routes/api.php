<?php

use App\Http\Controllers\Api\V1\AdminUserController;
use App\Http\Controllers\Api\V1\AiController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\FinanceController;
use App\Http\Controllers\Api\V1\FuelLogController;
use App\Http\Controllers\Api\V1\GuideController;
use App\Http\Controllers\Api\V1\InvestmentController;
use App\Http\Controllers\Api\V1\MaintenanceLogController;
use App\Http\Controllers\Api\V1\MaintenanceRuleController;
use App\Http\Controllers\Api\V1\MonthlyPaymentController;
use App\Http\Controllers\Api\V1\RewardsController;
use App\Http\Controllers\Api\V1\ScheduleController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Controllers\Api\V1\TelegramWebhookController;
use App\Http\Controllers\Api\V1\TireLogController;
use App\Http\Controllers\Api\V1\VehicleCatalogController;
use App\Http\Controllers\Api\V1\VehicleController;
use App\Http\Controllers\Api\V1\VehicleDocumentController;
use App\Http\Controllers\Api\V1\VehicleExpenseController;
use App\Http\Controllers\Api\V1\VehicleIntegrationController;
use App\Http\Controllers\Api\V1\VehicleIntelligenceController;
use App\Http\Controllers\Api\V1\VehicleNotificationController;
use App\Http\Controllers\Api\V1\VehicleSpecController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/health', fn () => response()->json([
        'status' => 'ok',
        'version' => 'v2',
    ]));

    Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:register');
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword'])
        ->middleware(['throttle:password-reset', 'throttle:password-reset-ip']);
    Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])
        ->middleware(['throttle:password-reset', 'throttle:password-reset-ip']);
    Route::post('/telegram/webhook', TelegramWebhookController::class);

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::delete('/auth/account', [AuthController::class, 'destroyAccount']);

        Route::get('/settings', [SettingsController::class, 'show']);
        Route::patch('/settings', [SettingsController::class, 'update']);

        Route::get('/guides', [GuideController::class, 'index']);
        Route::post('/guides/{module}/complete', [GuideController::class, 'complete']);
        Route::post('/guides/{module}/skip', [GuideController::class, 'skip']);

        Route::prefix('finance')->middleware('module:finance')->group(function (): void {
            Route::get('/dashboard', [FinanceController::class, 'dashboard']);
            Route::get('/recommendations', [FinanceController::class, 'recommendations']);

            Route::get('/investments', [InvestmentController::class, 'index']);
            Route::post('/investments', [InvestmentController::class, 'store']);
            Route::patch('/investments/{investmentId}', [InvestmentController::class, 'update']);
            Route::delete('/investments/{investmentId}', [InvestmentController::class, 'destroy']);

            Route::get('/debts', [FinanceController::class, 'debts']);
            Route::post('/debts', [FinanceController::class, 'storeDebt']);
            Route::get('/debts/projection', [FinanceController::class, 'projection']);
            Route::patch('/debts/{debtId}', [FinanceController::class, 'updateDebt']);
            Route::delete('/debts/{debtId}', [FinanceController::class, 'destroyDebt']);
            Route::patch('/debts/{debtId}/close-protocol', [FinanceController::class, 'closeProtocol']);

            Route::get('/transactions', [FinanceController::class, 'transactions']);
            Route::post('/transactions', [FinanceController::class, 'storeTransaction']);

            Route::post('/accounts', [FinanceController::class, 'storeAccount']);
            Route::post('/budgets', [FinanceController::class, 'storeBudget']);

            Route::get('/payment-methods', [MonthlyPaymentController::class, 'paymentMethods']);
            Route::post('/recurring-payments', [MonthlyPaymentController::class, 'storeRecurringPayment']);
            Route::patch('/recurring-payments/{templateId}', [MonthlyPaymentController::class, 'updateRecurringPayment']);
            Route::delete('/recurring-payments/{templateId}', [MonthlyPaymentController::class, 'destroyRecurringPayment']);
            Route::get('/monthly-check', [MonthlyPaymentController::class, 'check']);
            Route::post('/monthly-check/{templateId}/pay', [MonthlyPaymentController::class, 'payRecurring']);
            Route::post('/installment-plans/{planId}/pay', [MonthlyPaymentController::class, 'payInstallment']);
        });

        Route::prefix('ai/guides')->middleware('throttle:ai')->group(function (): void {
            Route::post('/auto', [AiController::class, 'autoGuide'])->middleware('module:auto');
            Route::post('/calendar', [AiController::class, 'calendarGuide'])->middleware('module:calendar');
        });

        Route::prefix('ai')->middleware(['throttle:ai', 'module:finance'])->group(function (): void {
            Route::post('/onboarding/chat', [AiController::class, 'chat']);
            Route::post('/onboarding/analyze', [AiController::class, 'analyze']);
            Route::post('/onboarding/commit', [AiController::class, 'commit']);
            Route::post('/guide/extract', [AiController::class, 'guideExtract']);
            Route::post('/guide/recommend', [AiController::class, 'guideRecommend']);
            Route::post('/assistant', [AiController::class, 'assistant']);
            Route::get('/assistant/history', [AiController::class, 'assistantHistory']);
            Route::get('/history', [AiController::class, 'history']);
        });

        Route::prefix('schedule')->middleware('module:calendar')->group(function (): void {
            Route::get('/week-template', [ScheduleController::class, 'weekTemplate']);
            Route::post('/week-template', [ScheduleController::class, 'updateWeekTemplate']);
            Route::get('/daily/{date}', [ScheduleController::class, 'daily']);
            Route::post('/daily/{taskId}/toggle-check', [ScheduleController::class, 'toggleCheck']);
            Route::get('/pillars', [ScheduleController::class, 'pillars']);
            Route::post('/pillars', [ScheduleController::class, 'storePillar']);
        });

        Route::prefix('rewards')->middleware('module:calendar')->group(function (): void {
            Route::get('/catalog', [RewardsController::class, 'catalog']);
            Route::post('/redeem/{rewardId}', [RewardsController::class, 'redeem']);
        });

        Route::prefix('admin')
            ->middleware('super_admin')
            ->group(function (): void {
                Route::get('/users', [AdminUserController::class, 'index']);
                Route::post('/users', [AdminUserController::class, 'store']);
                Route::get('/users/{user}', [AdminUserController::class, 'show']);
                Route::patch('/users/{user}', [AdminUserController::class, 'update']);
                Route::post('/users/{user}/reset-password', [AdminUserController::class, 'resetPassword']);
                Route::post('/users/{user}/toggle-active', [AdminUserController::class, 'toggleActive']);
                Route::delete('/users/{user}', [AdminUserController::class, 'destroy']);
            });

        Route::prefix('integrations')->middleware('module:auto')->group(function (): void {
            Route::get('/telegram', [VehicleIntegrationController::class, 'telegramStatus']);
            Route::post('/telegram/link', [VehicleIntegrationController::class, 'telegramLink']);
            Route::delete('/telegram/link', [VehicleIntegrationController::class, 'telegramUnlink']);
        });

        Route::prefix('vehicles')->middleware('module:auto')->group(function (): void {
            Route::get('/', [VehicleController::class, 'index']);
            Route::post('/', [VehicleController::class, 'store']);
            Route::get('/pico-placa-cities', [VehicleIntegrationController::class, 'picoPlacaCities']);
            Route::post('/receipts/scan', [VehicleIntegrationController::class, 'scanReceipt'])
                ->middleware('throttle:ai');
            Route::get('/{vehicleId}', [VehicleController::class, 'show']);
            Route::patch('/{vehicleId}', [VehicleController::class, 'update']);
            Route::delete('/{vehicleId}', [VehicleController::class, 'destroy']);
            Route::post('/{vehicleId}/odometer-correction', [VehicleController::class, 'correctOdometer']);
            Route::post('/{vehicleId}/catalog', [VehicleController::class, 'applyCatalog']);
            Route::get('/{vehicleId}/prediction', [VehicleIntelligenceController::class, 'prediction']);
            Route::get('/{vehicleId}/checklist', [VehicleIntelligenceController::class, 'checklist']);
            Route::get('/{vehicleId}/history-pdf', [VehicleIntelligenceController::class, 'historyPdf']);
            Route::get('/{vehicleId}/pico-y-placa', [VehicleIntegrationController::class, 'picoPlacaStatus']);
            Route::post('/{vehicleId}/history-pdf/email', [VehicleIntegrationController::class, 'emailHistoryPdf'])
                ->middleware('throttle:ai');

            Route::get('/{vehicleId}/specs', [VehicleSpecController::class, 'index']);
            Route::post('/{vehicleId}/specs', [VehicleSpecController::class, 'store']);
            Route::patch('/{vehicleId}/specs/{specId}', [VehicleSpecController::class, 'update']);
            Route::delete('/{vehicleId}/specs/{specId}', [VehicleSpecController::class, 'destroy']);

            Route::get('/{vehicleId}/fuel-logs', [FuelLogController::class, 'index']);
            Route::post('/{vehicleId}/fuel-logs', [FuelLogController::class, 'store']);
            Route::patch('/{vehicleId}/fuel-logs/{fuelLogId}', [FuelLogController::class, 'update']);
            Route::delete('/{vehicleId}/fuel-logs/{fuelLogId}', [FuelLogController::class, 'destroy']);

            Route::get('/{vehicleId}/maintenance-logs', [MaintenanceLogController::class, 'index']);
            Route::post('/{vehicleId}/maintenance-logs', [MaintenanceLogController::class, 'store']);
            Route::patch('/{vehicleId}/maintenance-logs/{maintenanceLogId}', [MaintenanceLogController::class, 'update']);
            Route::delete('/{vehicleId}/maintenance-logs/{maintenanceLogId}', [MaintenanceLogController::class, 'destroy']);
            Route::get('/{vehicleId}/maintenance-logs/{maintenanceLogId}/attachment', [MaintenanceLogController::class, 'downloadAttachment']);

            Route::get('/{vehicleId}/maintenance-rules', [MaintenanceRuleController::class, 'index']);
            Route::post('/{vehicleId}/maintenance-rules', [MaintenanceRuleController::class, 'store']);
            Route::patch('/{vehicleId}/maintenance-rules/{ruleId}', [MaintenanceRuleController::class, 'update']);
            Route::delete('/{vehicleId}/maintenance-rules/{ruleId}', [MaintenanceRuleController::class, 'destroy']);

            Route::get('/{vehicleId}/documents', [VehicleDocumentController::class, 'index']);
            Route::post('/{vehicleId}/documents', [VehicleDocumentController::class, 'store']);
            Route::patch('/{vehicleId}/documents/{documentId}', [VehicleDocumentController::class, 'update']);
            Route::delete('/{vehicleId}/documents/{documentId}', [VehicleDocumentController::class, 'destroy']);
            Route::get('/{vehicleId}/documents/{documentId}/file', [VehicleDocumentController::class, 'download']);

            Route::get('/{vehicleId}/tire-logs', [TireLogController::class, 'index']);
            Route::post('/{vehicleId}/tire-logs', [TireLogController::class, 'store']);
            Route::patch('/{vehicleId}/tire-logs/{tireLogId}', [TireLogController::class, 'update']);
            Route::delete('/{vehicleId}/tire-logs/{tireLogId}', [TireLogController::class, 'destroy']);

            Route::get('/{vehicleId}/expenses', [VehicleExpenseController::class, 'index']);
            Route::post('/{vehicleId}/expenses', [VehicleExpenseController::class, 'store']);
            Route::patch('/{vehicleId}/expenses/{expenseId}', [VehicleExpenseController::class, 'update']);
            Route::delete('/{vehicleId}/expenses/{expenseId}', [VehicleExpenseController::class, 'destroy']);
        });

        Route::prefix('vehicle-catalog')->middleware('module:auto')->group(function (): void {
            Route::get('/', [VehicleCatalogController::class, 'index']);
            Route::get('/{catalogModelId}', [VehicleCatalogController::class, 'show']);
        });

        Route::prefix('notifications')->group(function (): void {
            Route::get('/', [VehicleNotificationController::class, 'index']);
            Route::post('/read-all', [VehicleNotificationController::class, 'markAllRead']);
            Route::post('/{notificationId}/read', [VehicleNotificationController::class, 'markRead']);
        });
    });
});
