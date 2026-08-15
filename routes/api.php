<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\ConversationController;
use App\Http\Controllers\InboxController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\MessageController;
use App\Http\Controllers\TenantController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\TenantProvisioningController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/tenant', [TenantController::class, 'show']);
Route::post('/login', [AuthenticatedSessionController::class, 'store']);

/*
 * Public because the recipient has no account yet — that's the point. The
 * token is the credential, and TenantScope confines the lookup to the
 * subdomain it was issued for.
 */
Route::get('/invitations/token/{token}', [InvitationController::class, 'show']);
Route::post('/invitations/token/{token}/accept', [InvitationController::class, 'accept']);

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user', function (Request $request) {
        return $request->user();
    });

    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy']);

    // Tenant staff.
    Route::get('/inboxes', [InboxController::class, 'index']);
    Route::get('/users', [UserController::class, 'index']);

    Route::get('/conversations', [ConversationController::class, 'index']);
    Route::post('/conversations', [ConversationController::class, 'store']);
    Route::get('/conversations/{conversation}', [ConversationController::class, 'show']);
    Route::patch('/conversations/{conversation}', [ConversationController::class, 'update']);
    Route::post('/conversations/{conversation}/messages', [MessageController::class, 'store']);

    Route::get('/invitations', [InvitationController::class, 'index']);
    Route::post('/invitations', [InvitationController::class, 'store']);
    Route::delete('/invitations/{invitation}', [InvitationController::class, 'destroy']);

    // Platform staff, on the central domain.
    Route::get('/tenants', [TenantProvisioningController::class, 'index']);
    Route::post('/tenants', [TenantProvisioningController::class, 'store']);
});
