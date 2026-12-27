<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BillAccountController;
use App\Http\Controllers\Api\BillEntryController;
use App\Http\Controllers\Api\BudgetController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\EmailVerificationController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\SocialAuthController;
use App\Http\Controllers\Api\TransactionController;
use Illuminate\Support\Facades\Route;

// Public routes
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('/auth/google', [SocialAuthController::class, 'google'])->middleware('throttle:google-login');
Route::post('/email/verify-code', [EmailVerificationController::class, 'verify'])->middleware('throttle:email-code');
Route::post('/email/resend-code', [EmailVerificationController::class, 'resend'])->middleware('throttle:email-code');
Route::post('/forgot-password', [PasswordResetController::class, 'send'])->middleware('throttle:email-code');
Route::post('/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:email-code');

// Protected routes
Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    // Auth routes
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/logout-all', [AuthController::class, 'logoutAll']);

    // Profile routes
    Route::patch('/me', [ProfileController::class, 'update']);
    Route::put('/me/password', [ProfileController::class, 'changePassword'])->middleware('throttle:password-check');
    Route::post('/me/email', [ProfileController::class, 'requestEmail'])->middleware('throttle:password-check');
    Route::post('/me/email/confirm', [ProfileController::class, 'confirmEmail'])->middleware('throttle:email-code');

    // Account routes
    Route::apiResource('accounts', AccountController::class);
    Route::get('/accounts-summary', [AccountController::class, 'summary']);

    // Category routes
    Route::apiResource('categories', CategoryController::class);

    // Contact routes
    Route::apiResource('contacts', ContactController::class);
    Route::get('/contacts-summary', [ContactController::class, 'summary']);

    // Transaction routes
    Route::apiResource('transactions', TransactionController::class);
    Route::get('/transactions-statistics', [TransactionController::class, 'statistics']);
    Route::get('/transactions-spending-by-category', [TransactionController::class, 'spendingByCategory']);

    // Budget Routes
    Route::apiResource('budgets', BudgetController::class);

    // Monthly bill routes
    Route::apiResource('bill-accounts', BillAccountController::class);
    Route::post('/bill-accounts/{bill_account}/rates', [BillAccountController::class, 'setRate']);
    Route::get('/bill-accounts/{bill_account}/settlement', [BillAccountController::class, 'settlement']);
    Route::post('/bill-accounts/{bill_account}/settle', [BillAccountController::class, 'settle']);
    Route::apiResource('bill-accounts.entries', BillEntryController::class)->only(['index', 'store']);
    Route::apiResource('bill-entries', BillEntryController::class)->only(['update', 'destroy']);
});
