<?php

use App\Http\Controllers\Api\V1\AdminUserController;
use App\Http\Controllers\Api\V1\AiController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\FinanceController;
use App\Http\Controllers\Api\V1\InvestmentController;
use App\Http\Controllers\Api\V1\MonthlyPaymentController;
use App\Http\Controllers\Api\V1\RewardsController;
use App\Http\Controllers\Api\V1\ScheduleController;
use App\Http\Controllers\Api\V1\SettingsController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/health', fn () => response()->json([
        'status' => 'ok',
        'version' => 'v2',
    ]));

    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::post('/auth/login', [AuthController::class, 'login']);

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);

        Route::get('/settings', [SettingsController::class, 'show']);
        Route::patch('/settings', [SettingsController::class, 'update']);

        Route::prefix('finance')->group(function (): void {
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

        Route::prefix('ai')->group(function (): void {
            Route::post('/onboarding/chat', [AiController::class, 'chat']);
            Route::post('/onboarding/analyze', [AiController::class, 'analyze']);
            Route::post('/onboarding/commit', [AiController::class, 'commit']);
            Route::post('/guide/extract', [AiController::class, 'guideExtract']);
            Route::post('/guide/recommend', [AiController::class, 'guideRecommend']);
            Route::post('/assistant', [AiController::class, 'assistant']);
            Route::get('/assistant/history', [AiController::class, 'assistantHistory']);
            Route::get('/history', [AiController::class, 'history']);
        });

        Route::prefix('schedule')->group(function (): void {
            Route::get('/week-template', [ScheduleController::class, 'weekTemplate']);
            Route::post('/week-template', [ScheduleController::class, 'updateWeekTemplate']);
            Route::get('/daily/{date}', [ScheduleController::class, 'daily']);
            Route::post('/daily/{taskId}/toggle-check', [ScheduleController::class, 'toggleCheck']);
            Route::get('/pillars', [ScheduleController::class, 'pillars']);
            Route::post('/pillars', [ScheduleController::class, 'storePillar']);
        });

        Route::prefix('rewards')->group(function (): void {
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
    });
});
