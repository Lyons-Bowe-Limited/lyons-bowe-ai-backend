<?php

use App\Http\Controllers\AiConversationController;
use App\Http\Controllers\AiPlaygroundController;
use App\Http\Controllers\Api\V1\EnquiryAnswerController;
use App\Http\Controllers\Api\V1\EnquiryController;
use App\Http\Controllers\Api\V1\Internal\EnquiryController as InternalEnquiryController;
use App\Http\Controllers\Api\V1\Internal\MyWorkEnquiryController;
use App\Http\Controllers\Api\V1\Internal\StaffNotificationController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\StaffAuthController;
use App\Http\Controllers\StaffBroadcastAuthController;
use App\Http\Controllers\StaffInvitationController;
use App\Http\Controllers\StaffManagementController;
use App\Http\Controllers\StaffRoleController;
use App\Http\Controllers\StaffUserCountsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public authentication routes
|--------------------------------------------------------------------------
*/

Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);

Route::prefix('staff/invitations')
    ->middleware('throttle:staff-invitations')
    ->group(function () {
        Route::post('/validate', [StaffInvitationController::class, 'validateInvitation']);
        Route::post('/accept', [StaffInvitationController::class, 'accept']);
    });

Route::post('/staff/auth/login', [StaffAuthController::class, 'login'])
    ->middleware('throttle:staff-login');

Route::prefix('staff/auth')
    ->middleware(['auth:staff_sanctum', 'staff.active'])
    ->group(function () {
        Route::get('/me', [StaffAuthController::class, 'me']);
        Route::post('/logout', [StaffAuthController::class, 'logout'])->name('staff.auth.logout');
    });

/*
|--------------------------------------------------------------------------
| Password reset routes
|--------------------------------------------------------------------------
*/

Route::post(
    '/forgot-password',
    [AuthController::class, 'forgotPassword']
);

Route::post(
    '/reset-password',
    [AuthController::class, 'resetPassword']
);

/*
|--------------------------------------------------------------------------
| Email verification routes
|--------------------------------------------------------------------------
*/

Route::get(
    '/email/verify/{id}/{hash}',
    [AuthController::class, 'verify']
)->name('verification.verify');

Route::post(
    '/email/verification-notification',
    [AuthController::class, 'resendVerification']
)
    ->middleware('auth:sanctum')
    ->name('verification.send');

/*
|--------------------------------------------------------------------------
| Staff routes
|--------------------------------------------------------------------------
*/

Route::prefix('staff')
    ->middleware(['auth:staff_sanctum', 'staff.active'])
    ->group(function () {

        Route::post('/broadcasting/auth', StaffBroadcastAuthController::class)->name('staff.broadcasting.auth');

        Route::prefix('enquiries')->group(function () {
            Route::get('/', [InternalEnquiryController::class, 'index'])->middleware('staff.permission:enquiries.view');
            Route::get('/counts', [InternalEnquiryController::class, 'counts'])->middleware('staff.permission:enquiries.view');
            // Detail authorises global view OR own-work permission and matching assignment.
            Route::get('/{enquiry}', [InternalEnquiryController::class, 'show'])->whereUuid('enquiry');
            Route::patch('/{enquiry}/assignment', [InternalEnquiryController::class, 'assign'])
                ->whereUuid('enquiry')->middleware(['staff.permission:enquiries.view', 'staff.permission:enquiries.assign']);
            Route::patch('/{enquiry}/priority', [InternalEnquiryController::class, 'changePriority'])
                ->whereUuid('enquiry')->middleware(['staff.permission:enquiries.view', 'staff.permission:enquiries.prioritise']);
            Route::patch('/{enquiry}/classification', [InternalEnquiryController::class, 'correctClassification'])
                ->whereUuid('enquiry')->middleware(['staff.permission:enquiries.view', 'staff.permission:enquiries.classify']);
        });

        Route::prefix('my-work')->middleware('staff.permission:work.view-own')->group(function () {
            Route::get('/enquiries', [MyWorkEnquiryController::class, 'index']);
            Route::get('/counts', [MyWorkEnquiryController::class, 'counts']);
        });

        Route::prefix('notifications')->group(function () {
            Route::get('/', [StaffNotificationController::class, 'index']);
            Route::get('/unread-count', [StaffNotificationController::class, 'unreadCount']);
            Route::patch('/read-all', [StaffNotificationController::class, 'readAll']);
            Route::patch('/{notification}/read', [StaffNotificationController::class, 'read'])->whereUuid('notification');
        });

        Route::get('/roles', [StaffRoleController::class, 'index'])
            ->middleware('staff.permission:roles.manage');

        Route::put('/users/{staffUser}/role', [StaffRoleController::class, 'update'])
            ->middleware('staff.permission:roles.manage');

        // Staff management — listing and viewing staff accounts.
        Route::get('/users', [StaffManagementController::class, 'index'])
            ->middleware('staff.permission:team.view');

        Route::get('/users/counts', StaffUserCountsController::class)
            ->middleware('staff.permission:team.view');

        Route::get('/users/{staffUser}', [StaffManagementController::class, 'show'])
            ->middleware('staff.permission:team.view');

        // Only staff with team.manage can deactivate accounts.
        Route::patch('/users/{staffUser}/deactivate', [StaffManagementController::class, 'deactivate'])
            ->middleware('staff.permission:team.manage');

        // Super Admin permission required to reactivate staff accounts.
        Route::patch('/users/{staffUser}/reactivate', [StaffManagementController::class, 'reactivate'])
            ->middleware('staff.permission:team.manage');

        // Only staff with team.manage permission can invite staff members.
        Route::post('/invitations', [StaffInvitationController::class, 'store'])
            ->middleware('staff.permission:team.manage');
    });

/*
|--------------------------------------------------------------------------
| Protected routes
|--------------------------------------------------------------------------
*/

Route::middleware('auth:sanctum')->group(function () {
    /*
    |--------------------------------------------------------------------------
    | Authentication and user routes
    |--------------------------------------------------------------------------
    */

    Route::post('/logout', [AuthController::class, 'logout']);

    Route::get('/user', [AuthController::class, 'user']);

    Route::put(
        '/user/profile',
        [AuthController::class, 'updateProfile']
    );

    Route::put(
        '/user/password',
        [AuthController::class, 'updatePassword']
    );

    Route::post(
        '/user/profile-image',
        [AuthController::class, 'uploadProfileImage']
    );

    /*
    |--------------------------------------------------------------------------
    | AI conversation routes
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/ai/conversations',
        [AiConversationController::class, 'index']
    );

    Route::get(
        '/ai/conversations/starred',
        [AiConversationController::class, 'starred']
    );

    Route::patch(
        '/ai/conversations/{uuid}/star',
        [AiConversationController::class, 'updateStar']
    );

    Route::get(
        '/ai/conversations/{uuid}',
        [AiConversationController::class, 'show']
    );

    /*
    |--------------------------------------------------------------------------
    | AI playground routes
    |--------------------------------------------------------------------------
    */

    Route::post(
        '/ai/playground/chat',
        [AiPlaygroundController::class, 'chat']
    );

    /*
    |--------------------------------------------------------------------------
    | Enquiry workflow routes
    |--------------------------------------------------------------------------
    */

    Route::prefix('v1')->group(function () {
        Route::post(
            '/enquiries',
            [EnquiryController::class, 'store']
        );

        Route::get(
            '/enquiries/{enquiry}',
            [EnquiryController::class, 'show']
        );

        Route::post(
            '/enquiries/{enquiry}/answers',
            [EnquiryAnswerController::class, 'store']
        );
    });

    /*
    |--------------------------------------------------------------------------
    | Authentication test route
    |--------------------------------------------------------------------------
    */

    Route::get('/test', function () {
        return response()->json([
            'message' => 'Authenticated successfully',
        ]);
    });

});
