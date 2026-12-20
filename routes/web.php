<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\BrandController;
use App\Http\Controllers\BudgetController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\InsightsController;
use App\Http\Controllers\KioskController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Api\V1\MetricsController;

Route::redirect('/dashboard', '/');

Route::middleware(['auth'])->group(function () {
    Route::get('/', [HomeController::class, 'index'])->name('home');
    Route::get('/insights', [InsightsController::class, 'index'])->name('insights');
    Route::get('/budgets', [BudgetController::class, 'index'])->name('budgets');

    Route::get('/transactions', [TransactionController::class, 'index'])->name('transactions');
    Route::get('/brands', [BrandController::class, 'index'])->name('brands');
    Route::get('/categories', [CategoryController::class, 'index'])->name('categories');
    Route::get('/settings', [SettingsController::class, 'index'])->name('settings');
    Route::get('/kiosk', [KioskController::class, 'index'])->name('kiosk');

    Route::prefix('api/v1')->group(function () {
        Route::get('/transactions/export', [\App\Http\Controllers\Api\V1\TransactionController::class, 'export']);
        Route::apiResource('transactions', \App\Http\Controllers\Api\V1\TransactionController::class)
            ->except(['show']);
        Route::get('/brands', [\App\Http\Controllers\Api\V1\BrandController::class, 'index']);
        Route::get('/brands/all', [\App\Http\Controllers\Api\V1\BrandController::class, 'all']);
        Route::post('/brands', [\App\Http\Controllers\Api\V1\BrandController::class, 'store']);
        Route::put('/brands/{id}', [\App\Http\Controllers\Api\V1\BrandController::class, 'update']);
        Route::delete('/brands/{id}', [\App\Http\Controllers\Api\V1\BrandController::class, 'destroy']);
        Route::get('/sms', [\App\Http\Controllers\Api\V1\SmsController::class, 'index']);
        Route::post('/sms', [\App\Http\Controllers\Api\V1\SmsController::class, 'store']);
        Route::put('/sms/{id}', [\App\Http\Controllers\Api\V1\SmsController::class, 'update']);
        Route::delete('/sms/{id}', [\App\Http\Controllers\Api\V1\SmsController::class, 'destroy']);
        Route::get('/categories/all', [\App\Http\Controllers\Api\V1\CategoryController::class, 'all']);
        Route::post('/categories', [\App\Http\Controllers\Api\V1\CategoryController::class, 'store']);
        Route::put('/categories/{id}', [\App\Http\Controllers\Api\V1\CategoryController::class, 'update']);
        Route::delete('/categories/{id}', [\App\Http\Controllers\Api\V1\CategoryController::class, 'destroy']);
        Route::get('/budgets', [\App\Http\Controllers\Api\V1\BudgetController::class, 'index']);
        Route::get('/budgets/history', [\App\Http\Controllers\Api\V1\BudgetController::class, 'history']);
        Route::get('/budgets/{id}/detail', [\App\Http\Controllers\Api\V1\BudgetController::class, 'detail'])->whereNumber('id');
        Route::post('/budgets', [\App\Http\Controllers\Api\V1\BudgetController::class, 'store']);
        Route::put('/budgets/{id}', [\App\Http\Controllers\Api\V1\BudgetController::class, 'update'])->whereNumber('id');
        Route::delete('/budgets/{id}', [\App\Http\Controllers\Api\V1\BudgetController::class, 'destroy'])->whereNumber('id');
        Route::get('/goals', [\App\Http\Controllers\Api\V1\GoalController::class, 'index']);
        Route::get('/goals/balance', [\App\Http\Controllers\Api\V1\GoalController::class, 'balance']);
        Route::get('/goals/{id}/detail', [\App\Http\Controllers\Api\V1\GoalController::class, 'detail'])->whereNumber('id');
        Route::post('/goals', [\App\Http\Controllers\Api\V1\GoalController::class, 'store']);
        Route::put('/goals/{id}', [\App\Http\Controllers\Api\V1\GoalController::class, 'update'])->whereNumber('id');
        Route::delete('/goals/{id}', [\App\Http\Controllers\Api\V1\GoalController::class, 'destroy'])->whereNumber('id');
        Route::put('/user/profile', [\App\Http\Controllers\Api\V1\UserController::class, 'updateProfile']);
        Route::get('/kiosk', [\App\Http\Controllers\Api\V1\KioskController::class, 'index']);
        Route::middleware('throttle:kiosk-ask')->group(function () {
            Route::post('/kiosk/transcribe', [\App\Http\Controllers\Api\V1\KioskController::class, 'transcribe']);
            Route::post('/kiosk/ask', [\App\Http\Controllers\Api\V1\KioskController::class, 'ask']);
        });
        Route::get('/kiosk/speech/{id}', [\App\Http\Controllers\Api\V1\KioskController::class, 'speech'])->whereUuid('id');
        Route::get('/home', [\App\Http\Controllers\Api\V1\HomeController::class, 'index']);
        Route::post('/home/dismissals', [\App\Http\Controllers\Api\V1\HomeController::class, 'dismiss']);
        Route::get('/ai/apps', [\App\Http\Controllers\Api\V1\AiAppController::class, 'index']);
        Route::delete('/ai/apps/{id}', [\App\Http\Controllers\Api\V1\AiAppController::class, 'destroy'])->whereUuid('id');
        Route::get('/ai/changes', [\App\Http\Controllers\Api\V1\AiChangeController::class, 'index']);
        Route::post('/ai/changes/{group}/undo', [\App\Http\Controllers\Api\V1\AiChangeController::class, 'undo'])->whereUuid('group');

        Route::prefix('metrics')->group(function () {
            Route::get('/total-income', [MetricsController::class, 'totalIncome']);
            Route::get('/total-expenses', [MetricsController::class, 'totalExpenses']);
            Route::get('/total-savings', [MetricsController::class, 'totalSavings']);
            Route::get('/total-investment', [MetricsController::class, 'totalInvestment']);
            Route::get('/total-cash', [MetricsController::class, 'totalCash']);
            Route::get('/net-worth', [MetricsController::class, 'netWorth']);
            Route::get('/net-worth-trend', [MetricsController::class, 'netWorthTrend']);
            Route::get('/total-income-trend', [MetricsController::class, 'totalIncomeTrend']);
            Route::get('/total-expenses-trend', [MetricsController::class, 'totalExpensesTrend']);
            Route::get('/category-trend', [MetricsController::class, 'categoryTrend']);
            Route::get('/category-daily-trend', [MetricsController::class, 'categoryDailyTrend']);
            Route::get('/brand-trend', [MetricsController::class, 'brandTrend']);
            Route::get('/brand-change-rate', [MetricsController::class, 'brandChangeRate']);
            Route::get('/expenses-by-category', [MetricsController::class, 'expensesByCategory']);
            Route::get('/income-by-category', [MetricsController::class, 'incomeByCategory']);
            Route::get('/spending-by-brand', [MetricsController::class, 'spendingByBrand']);
            Route::get('/transactions-count', [MetricsController::class, 'transactionsCount']);
            Route::get('/transactions-by-category', [MetricsController::class, 'transactionsByCategory']);
            Route::get('/transactions-by-brand', [MetricsController::class, 'transactionsByBrand']);
            Route::get('/highest-transaction', [MetricsController::class, 'highestTransaction']);
            Route::get('/lowest-transaction', [MetricsController::class, 'lowestTransaction']);
            Route::get('/average-transaction', [MetricsController::class, 'averageTransaction']);
            Route::get('/transactions-std-dev', [MetricsController::class, 'transactionsStdDev']);
            Route::get('/brand-stats', [MetricsController::class, 'brandStats']);
            Route::get('/category-stats', [MetricsController::class, 'categoryStats']);
            Route::get('/circle-pack', [MetricsController::class, 'circlePack']);
            Route::get('/income-allocation', [MetricsController::class, 'incomeAllocation']);
            Route::get('/category-breakdown', [MetricsController::class, 'categoryBreakdown']);
            Route::get('/top-brands', [MetricsController::class, 'topBrands']);
            Route::get('/spending-over-time', [MetricsController::class, 'spendingOverTime']);
        });
    });

    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
});

Route::middleware(['guest'])->group(function () {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');

    Route::post('/login', [AuthenticatedSessionController::class, 'store']);
});