<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AccountController;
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
    Route::get('/accounts', [AccountController::class, 'index'])->name('accounts');
    Route::get('/accounts/{account}', [AccountController::class, 'show'])->name('accounts.show')->whereNumber('account');
    Route::get('/kiosk', [KioskController::class, 'index'])->name('kiosk');

    Route::prefix('api/v1')->group(function () {
        Route::get('/transactions/export', [\App\Http\Controllers\Api\V1\TransactionController::class, 'export']);
        // Before the resource, whose PUT transactions/{id} would take it
        Route::put('/transactions/brand', [\App\Http\Controllers\Api\V1\TransactionController::class, 'changeBrand']);
        Route::put('/transactions/account', [\App\Http\Controllers\Api\V1\TransactionController::class, 'changeAccount']);
        Route::apiResource('transactions', \App\Http\Controllers\Api\V1\TransactionController::class)
            ->except(['show']);
        // A leg waiting for its other side: the other account, an account not tracked, or the brand it really was
        Route::post('/transactions/{id}/settle', [\App\Http\Controllers\Api\V1\TransferController::class, 'settle'])->whereNumber('id');
        Route::post('/transfers', [\App\Http\Controllers\Api\V1\TransferController::class, 'store']);
        Route::post('/transfers/link', [\App\Http\Controllers\Api\V1\TransferController::class, 'link']);
        Route::post('/transfers/dismiss', [\App\Http\Controllers\Api\V1\TransferController::class, 'dismiss']);
        Route::put('/transfers/{id}', [\App\Http\Controllers\Api\V1\TransferController::class, 'update'])->whereNumber('id');
        Route::delete('/transfers/{id}', [\App\Http\Controllers\Api\V1\TransferController::class, 'destroy'])->whereNumber('id');
        Route::post('/transfers/{id}/unlink', [\App\Http\Controllers\Api\V1\TransferController::class, 'unlink'])->whereNumber('id');
        Route::get('/brands', [\App\Http\Controllers\Api\V1\BrandController::class, 'index']);
        Route::get('/brands/all', [\App\Http\Controllers\Api\V1\BrandController::class, 'all']);
        Route::post('/brands', [\App\Http\Controllers\Api\V1\BrandController::class, 'store']);
        Route::put('/brands/{id}', [\App\Http\Controllers\Api\V1\BrandController::class, 'update']);
        Route::delete('/brands/{id}', [\App\Http\Controllers\Api\V1\BrandController::class, 'destroy']);
        // A savings or investment brand's history becomes transfers on an account
        Route::get('/brands/{id}/move-to-account/preview', [\App\Http\Controllers\Api\V1\BrandController::class, 'moveToAccountPreview'])->whereNumber('id');
        Route::post('/brands/{id}/move-to-account', [\App\Http\Controllers\Api\V1\BrandController::class, 'moveToAccount'])->whereNumber('id');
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
        Route::get('/accounts', [\App\Http\Controllers\Api\V1\AccountController::class, 'index']);
        Route::get('/accounts/net-worth', [\App\Http\Controllers\Api\V1\AccountController::class, 'netWorth']);
        Route::get('/accounts/past', [\App\Http\Controllers\Api\V1\AccountController::class, 'past']);
        Route::post('/accounts', [\App\Http\Controllers\Api\V1\AccountController::class, 'store']);
        Route::get('/accounts/{id}', [\App\Http\Controllers\Api\V1\AccountController::class, 'show'])->whereNumber('id');
        Route::put('/accounts/{id}', [\App\Http\Controllers\Api\V1\AccountController::class, 'update'])->whereNumber('id');
        Route::delete('/accounts/{id}', [\App\Http\Controllers\Api\V1\AccountController::class, 'destroy'])->whereNumber('id');
        Route::post('/accounts/{id}/close', [\App\Http\Controllers\Api\V1\AccountController::class, 'close'])->whereNumber('id');
        Route::post('/accounts/{id}/reopen', [\App\Http\Controllers\Api\V1\AccountController::class, 'reopen'])->whereNumber('id');
        Route::get('/accounts/{id}/activity', [\App\Http\Controllers\Api\V1\AccountController::class, 'activity'])->whereNumber('id');
        Route::get('/accounts/{id}/series', [\App\Http\Controllers\Api\V1\AccountController::class, 'series'])->whereNumber('id');
        Route::post('/accounts/{id}/checks', [\App\Http\Controllers\Api\V1\AccountController::class, 'addCheck'])->whereNumber('id');
        Route::post('/accounts/{id}/past', [\App\Http\Controllers\Api\V1\AccountController::class, 'assignPast'])->whereNumber('id');
        Route::post('/accounts/{id}/numbers', [\App\Http\Controllers\Api\V1\AccountController::class, 'addNumber'])->whereNumber('id');
        Route::delete('/balance-checks/{id}', [\App\Http\Controllers\Api\V1\AccountController::class, 'destroyCheck'])->whereNumber('id');
        Route::post('/balance-checks/{id}/difference', [\App\Http\Controllers\Api\V1\AccountController::class, 'addCheckDifference'])->whereNumber('id');
        Route::post('/balance-checks/{id}/accept', [\App\Http\Controllers\Api\V1\AccountController::class, 'acceptCheck'])->whereNumber('id');
        Route::get('/currencies', [\App\Http\Controllers\Api\V1\CurrencyController::class, 'index']);
        Route::put('/exchange-rates/{currency}', [\App\Http\Controllers\Api\V1\CurrencyController::class, 'setRate'])->where('currency', '[A-Za-z]{3}');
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
            Route::get('/net-worth', [MetricsController::class, 'netWorth']);
            Route::get('/net-worth-trend', [MetricsController::class, 'netWorthTrend']);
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