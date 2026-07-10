<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\PatientController;
use Illuminate\Support\Facades\Route;

// AUTH (public)
Route::prefix('auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login',    [AuthController::class, 'login']);
});

// PATIENTS (protégé par Sanctum)
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout',          [AuthController::class, 'logout']);
    Route::get('/auth/me',               [AuthController::class, 'me']);

    Route::prefix('patients')->group(function () {
        Route::get('/',           [PatientController::class, 'index']);
        Route::get('/{id}',       [PatientController::class, 'show']);
        Route::put('/{id}',       [PatientController::class, 'update']);
        Route::get('/{id}/rdv',   [PatientController::class, 'rendezvous']);
    });
});
