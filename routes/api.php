<?php

use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\BusinessHoursController;
use App\Http\Controllers\CannedResponseController;
use App\Http\Controllers\ConversationController;
use App\Http\Controllers\ConversationSearchController;
use App\Http\Controllers\InboundMailController;
use App\Http\Controllers\InboxController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\MessageController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SignaturePreviewController;
use App\Http\Controllers\TagController;
use App\Http\Controllers\TaggingController;
use App\Http\Controllers\TenantController;
use App\Http\Controllers\TenantProfileController;
use App\Http\Controllers\TenantProvisioningController;
use App\Http\Controllers\UserController;
use App\Http\Middleware\VerifyInboundMailSecret;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/tenant', [TenantController::class, 'show']);

/*
 * Inbound mail. Necessarily on the central domain and unauthenticated: a
 * provider posts every tenant's mail to one URL and knows nothing about
 * subdomains, so the tenant is discovered from the recipient address inside
 * the job. Guarded by a shared secret instead of a session.
 */
Route::post('/mail/inbound', [InboundMailController::class, 'store'])
    ->middleware(VerifyInboundMailSecret::class);
Route::post('/login', [AuthenticatedSessionController::class, 'store']);

/*
 * Public because the recipient has no account yet: that's the point. The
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

    // Your own notifications. No {user} in the path for the same reason as
    // the profile route: the subject is whoever holds the session.
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/read', [NotificationController::class, 'readAll']);

    // Your own details. No {user} in the path: the subject is the session, so
    // there is nobody else this could be pointed at.
    Route::patch('/profile', [ProfileController::class, 'update']);

    // Tenant staff.
    Route::get('/inboxes', [InboxController::class, 'index']);
    Route::get('/users', [UserController::class, 'index']);
    // Readable by any agent: knowing whether the desk is open is not an
    // administrative question. Changing the hours is, below.
    Route::get('/business-hours', [BusinessHoursController::class, 'show']);
    // Same split, same reason: knowing the company's support number is not an
    // administrative act, publishing a different one is.
    Route::get('/tenant/profile', [TenantProfileController::class, 'show']);

    // Canned responses are an agent's own tool. The policy decides who may
    // change which: shared ones are the tenant's voice, personal ones are
    // their author's, so there is no admin-only grouping here.
    // Tags. Creating is deliberately open to any agent: the vocabulary is
    // free-form and merge is what keeps it tidy, while renaming, merging and
    // deleting are curation and go through the policy.
    Route::get('/tags', [TagController::class, 'index']);
    Route::post('/tags', [TagController::class, 'store']);
    Route::patch('/tags/{tag}', [TagController::class, 'update']);
    Route::delete('/tags/{tag}', [TagController::class, 'destroy']);
    Route::post('/tags/{tag}/merge', [TagController::class, 'merge']);

    Route::post('/conversations/{conversation}/tags', [TaggingController::class, 'storeOnConversation']);
    Route::delete('/conversations/{conversation}/tags/{tag}', [TaggingController::class, 'destroyOnConversation']);
    Route::post('/contacts/{contact}/tags', [TaggingController::class, 'storeOnContact']);
    Route::delete('/contacts/{contact}/tags/{tag}', [TaggingController::class, 'destroyOnContact']);

    Route::get('/canned-responses', [CannedResponseController::class, 'index']);
    Route::get('/canned-responses/placeholders', [CannedResponseController::class, 'placeholders']);
    Route::post('/canned-responses', [CannedResponseController::class, 'store']);
    Route::patch('/canned-responses/{cannedResponse}', [CannedResponseController::class, 'update']);
    Route::delete('/canned-responses/{cannedResponse}', [CannedResponseController::class, 'destroy']);
    Route::post('/canned-responses/{cannedResponse}/promote', [CannedResponseController::class, 'promote']);
    Route::get(
        '/conversations/{conversation}/canned-responses/{cannedResponse}',
        [CannedResponseController::class, 'render']
    );

    // Administration. Each is guarded by its policy rather than by a
    // middleware on the group, because the rules differ per target: see
    // UserPolicy for the one rule they all come from.
    Route::patch('/users/{user}', [UserController::class, 'update']);
    Route::post('/users/{user}/deactivate', [UserController::class, 'deactivate']);
    Route::post('/users/{user}/reactivate', [UserController::class, 'reactivate']);

    Route::put('/business-hours', [BusinessHoursController::class, 'update']);
    Route::put('/tenant/profile', [TenantProfileController::class, 'update']);

    // Read-only by design: the table is written by the actions it records, and
    // there is no endpoint that can amend or remove an entry.
    Route::get('/audit-log', [AuditLogController::class, 'index']);

    Route::post('/inboxes', [InboxController::class, 'store']);
    Route::patch('/inboxes/{inbox}', [InboxController::class, 'update']);
    Route::delete('/inboxes/{inbox}', [InboxController::class, 'destroy']);

    // Before the {conversation} route so 'search' isn't taken for an id.
    Route::get('/conversations/search', ConversationSearchController::class);
    Route::get('/conversations', [ConversationController::class, 'index']);
    Route::get('/conversations/{conversation}', [ConversationController::class, 'show']);
    Route::patch('/conversations/{conversation}', [ConversationController::class, 'update']);
    // Other open threads from the same contact: the signal that makes merging
    // discoverable without making it automatic.
    Route::get('/conversations/{conversation}/siblings', [ConversationController::class, 'siblings']);
    Route::post('/conversations/{conversation}/merge', [ConversationController::class, 'merge']);

    // Their own endpoints rather than a status on PATCH, because a snooze is
    // two columns that must move together: a status without a wake time is a
    // conversation that leaves the queue and never returns.
    Route::post('/conversations/{conversation}/snooze', [ConversationController::class, 'snooze']);
    Route::delete('/conversations/{conversation}/snooze', [ConversationController::class, 'wake']);
    Route::post('/conversations/{conversation}/messages', [MessageController::class, 'store']);
    // What the composer will append, already rendered. Behind the same
    // authorization as replying, since that is the only thing it is for.
    Route::get('/conversations/{conversation}/signature', SignaturePreviewController::class);
    Route::get('/attachments/{attachment}', AttachmentController::class);

    Route::get('/invitations', [InvitationController::class, 'index']);
    Route::post('/invitations', [InvitationController::class, 'store']);
    Route::delete('/invitations/{invitation}', [InvitationController::class, 'destroy']);

    // Platform staff, on the central domain.
    Route::get('/tenants', [TenantProvisioningController::class, 'index']);
    Route::post('/tenants', [TenantProvisioningController::class, 'store']);
});
