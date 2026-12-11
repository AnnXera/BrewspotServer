<?php

use Illuminate\Support\Facades\Route;

use App\Http\Controllers\AuthController;
use App\Http\Controllers\VerificationCodeController;
use App\Http\Controllers\RegistrationController;
use App\Http\Controllers\PasswordSetupController;
use App\Http\Controllers\OwnerManagementController;
use App\Http\Controllers\OwnerProfileController;
use App\Http\Controllers\SubscriptionPlanController;
use App\Http\Controllers\SubscriptionCheckoutController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\SubscriptionCancelController;
use App\Http\Controllers\FeatureController;
use App\Http\Controllers\BranchController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\MenuCategoryController;
use App\Http\Controllers\MenuItemController;
use App\Http\Controllers\MenuAddonController;
use App\Http\Controllers\IngredientController;
use App\Http\Controllers\CategoryBranchController;
use App\Http\Controllers\CafeStaffController;
use App\Http\Controllers\ItemBranchController;
use App\Http\Controllers\BranchStaffController;
use App\Http\Controllers\ManagerAccountController;
use App\Http\Controllers\ManagerDashboardController;
use App\Http\Controllers\PosDeviceController;
use App\Http\Controllers\CashDrawerController;
use App\Http\Controllers\PosFloorPlanController;
use App\Http\Controllers\FloorPlanController;
use App\Http\Controllers\ReservationController;
use App\Http\Controllers\ServingController;
use App\Http\Controllers\ServingOverviewController;
use App\Http\Controllers\SpoilageController;

use App\Http\Controllers\TempUploadController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\UserProfileController;

// Employees tab, registers and today's servings of one branch. Mounted under /owner and /manager,
// always behind `branch.access`, which resolves {branchUuid} for the controller.
$branchScopedRoutes = function () {
    // This branch's activity log, plus cafe-wide menu changes (?from=&to=&category=&role=&search=)
    Route::get('/activity-logs', [\App\Http\Controllers\BranchActivityLogController::class, 'index']);

    // Read-only cafe hours: the dashboard's "Open now" and reservation time slots. Not plan-gated.
    Route::get('/opening-hours', [\App\Http\Controllers\CafeOpeningHourController::class, 'branch']);

    Route::middleware('plan.feature:staff_management')->group(function () {
        Route::get('/staff', [BranchStaffController::class, 'index']);
        Route::get('/staff/stats', [BranchStaffController::class, 'stats']); // before {userUuid}
        Route::post('/staff', [BranchStaffController::class, 'store']);
        Route::get('/staff/{userUuid}', [BranchStaffController::class, 'show']);
        Route::patch('/staff/{userUuid}', [BranchStaffController::class, 'update']);
        Route::put('/staff/{userUuid}/schedule', [BranchStaffController::class, 'updateSchedule']);
        Route::post('/staff/{userUuid}/terminate', [BranchStaffController::class, 'terminate']);
        Route::put('/staff/{userUuid}/pin', [BranchStaffController::class, 'setPin']); // set / reset / unlock
    });

    Route::middleware('plan.feature:pos_system')->group(function () {
        Route::get('/pos-devices', [PosDeviceController::class, 'index']);
        Route::delete('/pos-devices/{deviceUuid}', [PosDeviceController::class, 'destroy']);

        // Cash drawers: each register's counts and differences, and the handover setting
        Route::get('/cash-drawers', [CashDrawerController::class, 'index']);
        Route::put('/cash-drawers/settings', [CashDrawerController::class, 'updateSettings']); // before {sessionUuid}
        Route::get('/cash-drawers/today', [CashDrawerController::class, 'today']); // before {sessionUuid}
        Route::get('/cash-drawers/{sessionUuid}', [CashDrawerController::class, 'show']);
    });

    // Today's servings (current day only, app timezone)
    Route::middleware('plan.feature:menu_management')->group(function () {
        Route::get('/servings', [ServingController::class, 'index']);
        Route::get('/servings/available-items', [ServingController::class, 'availableItems']); // before {servingUuid}
        Route::get('/servings/categories', [ServingOverviewController::class, 'categories']);
        Route::get('/servings/categories/{categoryUuid}/items', [ServingOverviewController::class, 'categoryItems']);
        Route::put('/servings/categories/{categoryUuid}/items', [ServingController::class, 'saveCategoryItems']);
        Route::get('/servings/ingredients-used', [ServingOverviewController::class, 'ingredientsUsed']);
        Route::get('/servings/log', [ServingOverviewController::class, 'log']);
        Route::get('/servings/log/{lineUuid}/ingredients', [ServingOverviewController::class, 'logIngredients']);
        Route::get('/servings/spoilage', [SpoilageController::class, 'index']);
        Route::post('/servings/spoilage/{logUuid}/void', [SpoilageController::class, 'void']);
        Route::post('/servings', [ServingController::class, 'store']);
        Route::patch('/servings/{servingUuid}', [ServingController::class, 'update']);
        Route::delete('/servings/{servingUuid}', [ServingController::class, 'destroy']);
    });

    // Floor plans, tables and reservations (the `reservations` plan feature)
    Route::middleware('plan.feature:reservations')->group(function () {
        Route::get('/floor-plans/assets', [FloorPlanController::class, 'assets']); // before {planUuid}
        Route::get('/floor-plans', [FloorPlanController::class, 'index']);
        Route::post('/floor-plans', [FloorPlanController::class, 'store']);
        Route::get('/floor-plans/{planUuid}', [FloorPlanController::class, 'show']);
        Route::patch('/floor-plans/{planUuid}', [FloorPlanController::class, 'update']);
        Route::delete('/floor-plans/{planUuid}', [FloorPlanController::class, 'destroy']);
        Route::post('/floor-plans/{planUuid}/activate', [FloorPlanController::class, 'activate']);   // show on the register
        Route::post('/floor-plans/{planUuid}/deactivate', [FloorPlanController::class, 'deactivate']); // hide from the register
        Route::put('/floor-plans/{planUuid}/layout', [FloorPlanController::class, 'saveLayout']);
        Route::patch('/tables/{tableUuid}/status', [FloorPlanController::class, 'tableStatus']);

        Route::get('/reservations', [ReservationController::class, 'index']);
        Route::post('/reservations', [ReservationController::class, 'store']);
        Route::get('/reservations/{reservationUuid}', [ReservationController::class, 'show']);
        Route::patch('/reservations/{reservationUuid}', [ReservationController::class, 'update']);
        Route::post('/reservations/{reservationUuid}/status', [ReservationController::class, 'updateStatus']);
    });
};

// Public routes
Route::prefix('auth')->group(function () {
    Route::post('/send-code', [VerificationCodeController::class, 'sendCode']); // registration email verification code
    Route::post('/resend-code', [VerificationCodeController::class, 'resendCode']); // resend registration email verification code
    Route::post('/verify-code', [VerificationCodeController::class, 'verifyCode']); // registration email verification code
    Route::post('/register/{uuid}', [RegistrationController::class, 'register']);
    Route::get('/register/{uuid}/previous-application', [RegistrationController::class, 'previousApplication']); // prefill when resubmitting a rejected application
    Route::post('/validate-registration-step/{uuid?}', [RegistrationController::class, 'validateStep']);
    Route::get('/application/{uuid}', [RegistrationController::class, 'showApplication']); // view submitted application details
    Route::post('/application/{uuid}/resubmit', [RegistrationController::class, 'resubmit'])->middleware('throttle:10,1'); // edit a rejected application from its page, no OTP

    Route::get('/setup-password/{uuid}', [PasswordSetupController::class, 'show']); // check password setup link status
    Route::post('/setup-password/{uuid}', [PasswordSetupController::class, 'setup']); // set password for cafe owner

    Route::post('/login', [AuthController::class, 'login']); // login 2FA code
    Route::post('/resend-login-code', [AuthController::class, 'resendLoginCode']); // resend login 2FA code
    Route::post('/verify-login-code', [AuthController::class, 'verifyLoginCode']); // login 2FA code
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword']); // reset/temporary password request
});

Route::post('/upload/temp', [TempUploadController::class, 'upload']);


// Authenticated routes
Route::middleware('auth:sanctum')->group(function () use ($branchScopedRoutes) {

    Route::post('/auth/logout', [AuthController::class, 'logout']);

    // Authenticated user profile, photo, and password management
    Route::get('/user/profile', [UserProfileController::class, 'show']);
    Route::put('/user/profile', [UserProfileController::class, 'update']);
    Route::post('/user/profile-photo', [UserProfileController::class, 'uploadPhoto']);
    Route::delete('/user/profile-photo', [UserProfileController::class, 'deletePhoto']);
    Route::put('/user/change-password', [UserProfileController::class, 'changePassword']);
    Route::put('/user/pin', [UserProfileController::class, 'updatePin'])->middleware('role:Cafe Owner,Manager'); // register PIN for void/refund approval

    // Which plan features the signed-in user's cafe can use (owner, manager or staff)
    Route::get('/plan-access', [\App\Http\Controllers\PlanAccessController::class, 'show']);

    // In-app notifications (navbar bell) for the signed-in user
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead']);

    // Admin only
    Route::middleware('role:Admin')->prefix('admin')->group(function () {
        Route::get('/owners/stats', [OwnerManagementController::class, 'stats']); //get the total number of cafe owners for each status
        Route::get('/owners', [OwnerManagementController::class, 'index']); //list all cafe owners and show only firstname, lastname, status
        Route::get('/owners/{uuid}', [OwnerManagementController::class, 'show']); //get cafe, branch, status of cafe owner
        Route::patch('/owners/{uuid}/status', [OwnerManagementController::class, 'updateStatus']); //update status of cafe, branch and send email notification to cafe owner

        Route::get('/approvals', [OwnerManagementController::class, 'approvals']); //get approval list for the cafe owner with status pending_approval (filtered by status parameter)
        Route::get('/approvals/stats', [OwnerManagementController::class, 'approvalStats']);
        Route::get('/owners/{uuid}/application-history', [OwnerManagementController::class, 'applicationHistory']);
        Route::get('/approvals/{uuid}/snapshot', [OwnerManagementController::class, 'approvalSnapshot']);

        Route::get('/features', [FeatureController::class, 'index']); // list all system features
        Route::get('/features/active', [FeatureController::class, 'active']); // list only active features
        Route::post('/features', [FeatureController::class, 'store']); // create feature
        Route::patch('/features/{uuid}', [FeatureController::class, 'update']); // update feature
        Route::delete('/features/{uuid}', [FeatureController::class, 'destroy']); // delete feature

        Route::get('/subscription-plans', [SubscriptionPlanController::class, 'index']); // list all subscription plans
        Route::get('/subscription-plans/{uuid}', [SubscriptionPlanController::class, 'show']); // get subscription plan by uuid
        Route::post('/subscription-plans/create', [SubscriptionPlanController::class, 'store']); // create subscription plan
        Route::patch('/subscription-plans/{uuid}/update', [SubscriptionPlanController::class, 'update']); // update subscription plan by uuid
        Route::delete('/subscription-plans/{uuid}/delete', [SubscriptionPlanController::class, 'destroy']); // delete subscription plan by uuid
        Route::patch('/subscription-plans/{uuid}/restore', [SubscriptionPlanController::class, 'restore']); // restore subscription plan by uuid

        Route::get('/subscribers', [SubscriptionController::class, 'subscribers']); // admin - get all subscribers
        Route::get('/owners/{uuid}/subscription-history', [SubscriptionController::class, 'ownerHistory']); // admin - get owner's subscription history
        Route::get('/payments', [PaymentController::class, 'index']); // admin - global payment history

        Route::patch('/branches/{uuid}/status', [OwnerManagementController::class, 'updateBranchStatus']); //approve/reject a single branch (owner already active)

        // Cafe name changes (Approval Status > Cafe Updates)
        Route::get('/cafe-updates', [\App\Http\Controllers\CafeUpdateController::class, 'index']);
        Route::get('/cafe-updates/stats', [\App\Http\Controllers\CafeUpdateController::class, 'stats']); // before {uuid}
        Route::get('/cafe-updates/{uuid}', [\App\Http\Controllers\CafeUpdateController::class, 'show']);
        Route::patch('/cafe-updates/{uuid}/status', [\App\Http\Controllers\CafeUpdateController::class, 'review']); // approve / reject
    });

    // Cafe Owner only
    Route::middleware('role:Cafe Owner')->prefix('owner')->group(function () use ($branchScopedRoutes) {
        Route::get('/profile', [OwnerProfileController::class, 'profile']);
        Route::post('/welcome/dismiss', [OwnerProfileController::class, 'dismissWelcome']); // first-login welcome modal seen
        Route::get('/dashboard-stats', [\App\Http\Controllers\OwnerDashboardController::class, 'stats'])->middleware('subscription.active'); // totals + income series, all branches; needs a running subscription
        Route::get('/cash-drawers/summary', [CashDrawerController::class, 'ownerSummary'])->middleware(['subscription.active', 'plan.feature:pos_system']); // cash on hand per branch, today's cash out and differences
        Route::get('/cafes', [OwnerProfileController::class, 'cafes']);
        Route::get('/low-stock-threshold', [OwnerProfileController::class, 'lowStockThreshold']);
        Route::put('/low-stock-threshold', [OwnerProfileController::class, 'updateLowStockThreshold']);
        Route::get('/opening-hours', [\App\Http\Controllers\CafeOpeningHourController::class, 'index']);
        Route::put('/opening-hours', [\App\Http\Controllers\CafeOpeningHourController::class, 'update']);
        Route::get('/branches', [OwnerProfileController::class, 'branches']);
        Route::get('/branches/{uuid}', [OwnerProfileController::class, 'branch']);

        Route::get('/subscription-plans', [SubscriptionPlanController::class, 'ownerIndex']);
        Route::get('/subscription-plans/{uuid}', [SubscriptionPlanController::class, 'ownerShow']);

        Route::get('/subscription/current', [OwnerProfileController::class, 'currentPlan']);
        Route::get('/subscription/history', [OwnerProfileController::class, 'planHistory']);

        Route::post('/subscriptions/checkout', [SubscriptionCheckoutController::class, 'store']);
        Route::post('/subscriptions/schedule-change', [SubscriptionCheckoutController::class, 'schedule']);
        Route::post('/subscriptions/cancel', [SubscriptionCancelController::class, 'cancel']);
        Route::post('/subscriptions/cancel-plan', [SubscriptionCheckoutController::class, 'cancelPlan']); // cancel current (at period end) or next plan
        Route::post('/subscriptions/resume', [SubscriptionCheckoutController::class, 'resume']); // undo a cancellation

        Route::post('/branches', [BranchController::class, 'store']); // add side branch
        Route::post('/branches/check-contact', [BranchController::class, 'checkContact']); // email/phone availability for the add-branch form
        Route::patch('/branches/{uuid}', [BranchController::class, 'update']); // edit branch details + toggle status
        Route::delete('/branches/{uuid}', [BranchController::class, 'destroy']); // soft-delete branch (withdraws a pending one)
        Route::post('/branches/{uuid}/resubmit', [BranchController::class, 'resubmit']); // edit a rejected side branch and send it back for review

        // Cafe name change: latest request + branches needing a COR, send one, cancel one
        Route::get('/cafe-name-change', [\App\Http\Controllers\CafeUpdateController::class, 'overview']);
        Route::post('/cafe-name-change', [\App\Http\Controllers\CafeUpdateController::class, 'submit'])->middleware('throttle:10,1');
        Route::delete('/cafe-name-change/{uuid}', [\App\Http\Controllers\CafeUpdateController::class, 'withdraw']);

        // Branch address change: the new address plus the updated COR showing it
        Route::get('/branches/{uuid}/address-change', [\App\Http\Controllers\CafeUpdateController::class, 'addressOverview']);
        Route::post('/branches/{uuid}/address-change', [\App\Http\Controllers\CafeUpdateController::class, 'submitAddress'])->middleware('throttle:10,1');
        Route::delete('/branches/{uuid}/address-change/{requestUuid}', [\App\Http\Controllers\CafeUpdateController::class, 'withdrawAddress']);

        // Feature-Gated: Staff Management
        Route::middleware('plan.feature:staff_management')->group(function () {
            Route::get('/staff', [CafeStaffController::class, 'index']);
            Route::post('/staff', [CafeStaffController::class, 'store']);
            Route::delete('/staff/{uuid}', [CafeStaffController::class, 'destroy']); // terminate at all branches
        });

        // Branch-scoped employees + registers (same endpoints as the manager dashboard)
        Route::prefix('branches/{branchUuid}')->middleware('branch.access')->group($branchScopedRoutes);

        // Audit log of staff sign-ins, register unlocks and servings changes (?from=&to=&branch=&category=&role=&search=)
        Route::get('/activity-logs', [\App\Http\Controllers\OwnerActivityLogController::class, 'index']);

        // Feature-Gated: Analytics (one call per tab; ?from=&to=&branch=)
        Route::middleware('plan.feature:advanced_analytics')->prefix('analytics')->group(function () {
            Route::get('/sales', [\App\Http\Controllers\OwnerAnalyticsController::class, 'sales']);
            Route::get('/transactions', [\App\Http\Controllers\OwnerAnalyticsController::class, 'transactions']);
            Route::get('/transactions/{uuid}', [\App\Http\Controllers\OwnerAnalyticsController::class, 'transaction']);
            Route::get('/menu', [\App\Http\Controllers\OwnerAnalyticsController::class, 'menu']);
            Route::get('/branches', [\App\Http\Controllers\OwnerAnalyticsController::class, 'branches']);
            Route::get('/operations', [\App\Http\Controllers\OwnerAnalyticsController::class, 'operations']);
            Route::get('/cash', [CashDrawerController::class, 'ownerAnalytics'])->middleware('plan.feature:pos_system'); // cash in, out and counted over the range
        });

        // Feature-Gated: Menu Management. Owners can still view the menu without the feature or
        // after the subscription lapses; only adding, editing and deleting are blocked.
        Route::middleware('plan.feature:menu_management,writes')->group(function () {
            Route::get('/menu-categories', [MenuCategoryController::class, 'index']);
            Route::post('/menu-categories', [MenuCategoryController::class, 'store']);
            Route::patch('/menu-categories/{uuid}', [MenuCategoryController::class, 'update']);
            Route::delete('/menu-categories/{uuid}', [MenuCategoryController::class, 'destroy']);

            Route::get('/ingredients', [IngredientController::class, 'index']); // picker + Ingredients page
            Route::post('/ingredients', [IngredientController::class, 'store']);
            Route::patch('/ingredients/{uuid}', [IngredientController::class, 'update']); // rename, unit, retire/restore
            Route::delete('/ingredients/{uuid}', [IngredientController::class, 'destroy']); // only while unused

            Route::get('/menu-items', [MenuItemController::class, 'index']);
            Route::get('/menu-items/{uuid}', [MenuItemController::class, 'show']);
            Route::post('/menu-items', [MenuItemController::class, 'store']);
            Route::patch('/menu-items/{uuid}', [MenuItemController::class, 'update']);
            Route::delete('/menu-items/{uuid}', [MenuItemController::class, 'destroy']);

            Route::get('/menu-addons', [MenuAddonController::class, 'index']);
            Route::post('/menu-addons', [MenuAddonController::class, 'store']);
            Route::patch('/menu-addons/{uuid}', [MenuAddonController::class, 'update']);
            Route::delete('/menu-addons/{uuid}', [MenuAddonController::class, 'destroy']);

            Route::get('/menu-categories/{uuid}/branches', [CategoryBranchController::class, 'index']);
            Route::get('/menu-categories/{uuid}/branches-status', [CategoryBranchController::class, 'status']);
            Route::patch('/menu-categories/{categoryUuid}/branches/{branchUuid}', [CategoryBranchController::class, 'update']);

            Route::get('/menu-items/{uuid}/branches-status', [ItemBranchController::class, 'status']);
            Route::patch('/menu-items/{itemUuid}/branches/{branchUuid}', [ItemBranchController::class, 'update']);
        });
    });

    // Manager only
    Route::middleware('role:Manager')->prefix('manager')->group(function () use ($branchScopedRoutes) {
        Route::get('/branches', [ManagerAccountController::class, 'branches']); // the manager's one assigned branch
        Route::get('/branches/{branchUuid}', [ManagerAccountController::class, 'branch'])->middleware('branch.access'); // Cafe Management
        Route::put('/pin', [ManagerAccountController::class, 'updatePin']); // own PIN for void/refund approval

        // Manager Dashboard stats & transactions: hidden while the cafe has no running subscription
        Route::middleware(['branch.access', 'subscription.active'])->group(function () {
            Route::get('/branches/{branchUuid}/dashboard-stats', [ManagerDashboardController::class, 'stats']);
            Route::get('/branches/{branchUuid}/transactions', [ManagerDashboardController::class, 'transactions']);
            Route::get('/branches/{branchUuid}/transactions/{transactionUuid}', [ManagerDashboardController::class, 'transaction']);
            Route::get('/branches/{branchUuid}/transaction-log', [ManagerDashboardController::class, 'transactionLog']);
            Route::get('/branches/{branchUuid}/transaction-log/{transactionUuid}', [ManagerDashboardController::class, 'transactionLogReceipt']);
        });

        // Only branches with an active assignment (enforced by branch.access).
        // Managers can manage cashiers only (enforced in BranchStaffService).
        Route::prefix('branches/{branchUuid}')->middleware('branch.access')->group($branchScopedRoutes);
    });

    // POS register
    Route::prefix('pos')->group(function () {
        // One-time setup: an owner/manager signs in on the device and registers it.
        Route::middleware(['role:Cafe Owner,Manager', 'plan.feature:pos_system'])->group(function () {
            Route::get('/setup/branches', [PosDeviceController::class, 'setupBranches']);
            Route::post('/setup', [PosDeviceController::class, 'register']);
        });

        // Device token only. Branch comes from the token, never the request.
        // Always available, so a closed register can still show its status, lock and unregister.
        Route::middleware('pos.device')->prefix('device')->group(function () {
            Route::get('/', [PosDeviceController::class, 'current']); // includes opening-hours status
            Route::delete('/', [PosDeviceController::class, 'unregister']);
            Route::post('/lock', [PosDeviceController::class, 'lock']);

            // Cash drawer state and closing also work after closing time: nobody is signed in
            // then, so whoever counts gives their own name and PIN.
            Route::get('/cash-drawer', [CashDrawerController::class, 'state']);
            Route::get('/approving-managers', [PosDeviceController::class, 'approvingManagers']); // also for approving an after-hours count
            Route::post('/cash-drawer/close', [CashDrawerController::class, 'close'])->middleware('throttle:pos-unlock')->name('pos.cash-drawer.close');
        });

        // Everything else only during the cafe's opening hours (pos.open).
        Route::middleware(['pos.device', 'pos.open'])->prefix('device')->group(function () {
            Route::get('/staff', [PosDeviceController::class, 'staff']); // lock-screen names
            Route::post('/staff/{userUuid}/unlock', [PosDeviceController::class, 'unlock'])->middleware('throttle:pos-unlock');
            Route::post('/staff/{userUuid}/change-pin', [PosDeviceController::class, 'changePin'])->middleware('throttle:pos-unlock'); // replace temporary PIN
            Route::get('/menu', [PosDeviceController::class, 'menu']);
            Route::post('/checkout', [PosDeviceController::class, 'checkout']);
            Route::get('/spoilage', [SpoilageController::class, 'deviceIndex']);
            Route::post('/spoilage', [SpoilageController::class, 'deviceStore'])->middleware('throttle:pos-unlock'); // manager PIN
            Route::get('/transactions', [PosDeviceController::class, 'transactions']);
            Route::get('/transactions/{transactionUuid}', [PosDeviceController::class, 'transaction']);
            Route::post('/transactions/{transactionUuid}/refund', [PosDeviceController::class, 'refund'])->middleware('throttle:pos-unlock');
            Route::post('/transactions/{transactionUuid}/void', [PosDeviceController::class, 'void'])->middleware('throttle:pos-unlock');
            Route::post('/cash-drawer/open', [CashDrawerController::class, 'open'])->name('pos.cash-drawer.open');
            Route::post('/cash-drawer/take-over', [CashDrawerController::class, 'takeOver'])->middleware('throttle:pos-unlock')->name('pos.cash-drawer.take-over');
            Route::post('/cash-drawer/movements', [CashDrawerController::class, 'movement'])->middleware('throttle:pos-unlock')->name('pos.cash-drawer.movements'); // manager PIN for cash out
        });

        // Floor plan on the register: needs the cafe's `reservations` feature and an unlocked register.
        Route::middleware(['pos.device', 'pos.open', 'plan.feature:reservations'])->prefix('device')->group(function () {
            Route::get('/floor-plan', [PosFloorPlanController::class, 'floorPlan']);
            Route::patch('/tables/{tableUuid}/status', [PosFloorPlanController::class, 'tableStatus']);
            Route::get('/reservations', [PosFloorPlanController::class, 'reservations']);
            Route::patch('/reservations/{reservationUuid}/status', [PosFloorPlanController::class, 'reservationStatus']);
        });
    });

    // Cashier only
    Route::middleware('role:Cashier')->prefix('cashier')->group(function () {
        //
    });

    // Admin and Cafe Owner shared
    Route::middleware('role:Admin,Cafe Owner')->group(function () {
        Route::get('/documents/user/{userDocId}/{side?}', [DocumentController::class, 'userDocument']);
        Route::get('/documents/cafe/{cafeDocId}', [DocumentController::class, 'cafeDocument']);
        Route::get('/documents/branch/{branchDocId}', [DocumentController::class, 'branchDocument']);
        Route::get('/documents/cafe-update/{requestDocId}', [DocumentController::class, 'cafeUpdateDocument']);
    });

    // Public Webhooks (Moved outside auth middleware)
});

Route::get('/branch-picture/{uuid}', [DocumentController::class, 'branchPicture']);
Route::get('/user-photo/{uuid}', [UserProfileController::class, 'photo']);

Route::post('/webhooks/paymongo', [\App\Http\Controllers\PayMongoWebhookController::class, 'handle']);

// PayMongo's cancel_url. The owner's browser is redirected here with no API token, so it must sit
// outside auth:sanctum (inside, Laravel answered with a "Route [login] not defined" error page).
// The link is signed per checkout (SubscriptionCheckoutService), so only that checkout can be closed.
Route::get('/payment/cancel', [SubscriptionCancelController::class, 'handleGetCancel'])->name('payment.cancel');
// CI deploy hook: run pending migrations on hosts without SSH (see deploy/hostinger/README.md).
Route::post('/deploy/migrate', function (\Illuminate\Http\Request $request) {
    $token = config('app.deploy_token');
    abort_unless($token && hash_equals($token, (string) $request->header('X-Deploy-Token')), 404);

    // A failing migration throws; report it (and the migrations that did run) instead of the
    // generic "Server Error" page, so the CI log shows what broke. Only the token holder sees it.
    try {
        $code = \Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
        $output = \Illuminate\Support\Facades\Artisan::output();
    } catch (\Throwable $e) {
        $code = 1;
        $output = \Illuminate\Support\Facades\Artisan::output()
            . PHP_EOL . get_class($e) . ': ' . $e->getMessage() . PHP_EOL;
    }

    return response($output, $code === 0 ? 200 : 500)
        ->header('Content-Type', 'text/plain');
});
