<?php

use App\Http\Controllers\Web\ConnectLoginController;
use Illuminate\Support\Facades\Route;

// Login for connecting AI apps through OAuth. The Vue app does not use this.
Route::get('/login', [ConnectLoginController::class, 'show'])->name('login');
Route::post('/login', [ConnectLoginController::class, 'store'])->middleware('throttle:login');
Route::post('/login/google', [ConnectLoginController::class, 'google'])->middleware('throttle:google-login')->name('login.google');
Route::post('/logout', [ConnectLoginController::class, 'destroy'])->name('logout');
