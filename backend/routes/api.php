<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BackupController;
use App\Http\Controllers\Api\V1\BranchController;
use App\Http\Controllers\Api\V1\CashSessionController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\ExpenseCategoryController;
use App\Http\Controllers\Api\V1\ExpenseController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\LicenseController;
use App\Http\Controllers\Api\V1\Modules\CafeModuleController;
use App\Http\Controllers\Api\V1\Modules\FashionModuleController;
use App\Http\Controllers\Api\V1\Modules\ServiceModuleController;
use App\Http\Controllers\Api\V1\PosController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\PublicCafeMenuController;
use App\Http\Controllers\Api\V1\PurchaseOrderController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\ReturnController;
use App\Http\Controllers\Api\V1\StoreSettingController;
use App\Http\Controllers\Api\V1\SuperAdmin\AppVersionController;
use App\Http\Controllers\Api\V1\SuperAdmin\LicenseManagementController;
use App\Http\Controllers\Api\V1\SuperAdmin\PlanController;
use App\Http\Controllers\Api\V1\SuperAdmin\SuperAdminDashboardController;
use App\Http\Controllers\Api\V1\SuperAdmin\TenantManagementController;
use App\Http\Controllers\Api\V1\SupplierController;
use App\Http\Controllers\Api\V1\SyncController;
use App\Http\Controllers\Api\V1\TransactionController;
use App\Http\Controllers\Api\V1\UnitController;
use App\Http\Controllers\Api\V1\UserController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // Public auth dengan rate limiting ketat
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::post('/auth/pin-login', [AuthController::class, 'pinLogin'])->middleware('throttle:10,1');
    Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
    Route::post('/auth/register/request-otp', [AuthController::class, 'requestRegisterOtp'])->middleware('throttle:10,1');
    Route::post('/auth/register/resend-otp', [AuthController::class, 'resendRegisterOtp'])->middleware('throttle:10,1');
    Route::post('/auth/register/verify-otp', [AuthController::class, 'verifyRegisterOtp'])->middleware('throttle:15,1');

    // Public Digital Menu & Self-Order per Meja (tanpa login, terisolasi eksklusif via qr_token / public_order_token)
    Route::prefix('public')->group(function () {
        Route::get('/menu/{qrToken}', [PublicCafeMenuController::class, 'show'])
            ->where('qrToken', '[A-Za-z0-9\-_]+')
            ->middleware('throttle:60,1');
        Route::post('/menu/{qrToken}/orders', [PublicCafeMenuController::class, 'storeOrder'])
            ->where('qrToken', '[A-Za-z0-9\-_]+')
            ->middleware('throttle:20,1');
        Route::post('/orders/{publicOrderToken}/payment-proof', [PublicCafeMenuController::class, 'uploadPaymentProof'])
            ->where('publicOrderToken', '[A-Za-z0-9\-_]+')
            ->middleware('throttle:20,1');
        Route::get('/orders/{publicOrderToken}/status', [PublicCafeMenuController::class, 'orderStatus'])
            ->where('publicOrderToken', '[A-Za-z0-9\-_]+')
            ->middleware('throttle:60,1');
    });

    Route::middleware(['auth:sanctum', 'tenant', 'licensed'])->group(function () {
        // Auth & Session
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::post('/auth/verify-pin', [AuthController::class, 'verifyPin'])->middleware('throttle:10,1');
        Route::get('/auth/branch-staff', [AuthController::class, 'branchStaff']);
        Route::post('/auth/change-pin', [AuthController::class, 'changePin'])->middleware('throttle:10,1');

        // App Version, Tenant License & Full Data Backup (selalu dapat diakses saat lisensi kedaluwarsa; aktivasi, lepas perangkat & backup ketat hanya Owner)
        Route::get('/app/version', [AppVersionController::class, 'latest']);
        Route::get('/licenses/status', [LicenseController::class, 'status']);
        Route::post('/licenses/activate', [LicenseController::class, 'activate'])
            ->middleware(['role:owner,license_activate', 'throttle:10,1']);
        Route::post('/licenses/validate', [LicenseController::class, 'validateLicense']);
        Route::delete('/licenses/devices/{activation}', [LicenseController::class, 'unbindDevice'])
            ->middleware('role:owner,device_unbind')
            ->whereNumber('activation');
        Route::get('/exports/backup', [BackupController::class, 'download'])
            ->middleware('role:owner,backup');

        // Store Settings, Logo & Business Presets
        Route::get('/store', [StoreSettingController::class, 'show'])
            ->middleware('permission:settings.view');
        Route::post('/store/logo', [StoreSettingController::class, 'uploadLogo'])
            ->middleware('permission:settings.update');
        Route::delete('/store/logo', [StoreSettingController::class, 'deleteLogo'])
            ->middleware('permission:settings.update');
        Route::post('/store/qris', [StoreSettingController::class, 'uploadQris'])
            ->middleware('permission:settings.update');
        Route::delete('/store/qris', [StoreSettingController::class, 'deleteQris'])
            ->middleware('permission:settings.update');
        Route::get('/settings/store', [StoreSettingController::class, 'show'])
            ->middleware('permission:settings.view');
        Route::put('/settings/store', [StoreSettingController::class, 'update'])
            ->middleware('permission:settings.update');
        Route::post('/settings/business-preset', [StoreSettingController::class, 'applyBusinessPreset'])
            ->middleware('permission:settings.update');

        // Branches
        Route::get('/branches', [BranchController::class, 'index'])
            ->middleware('permission:branches.manage');
        Route::post('/branches', [BranchController::class, 'store'])
            ->middleware('permission:branches.manage');
        Route::put('/branches/{branch}', [BranchController::class, 'update'])
            ->middleware('permission:branches.manage');

        // Staff / Users
        Route::get('/users', [UserController::class, 'index'])
            ->middleware('permission:users.manage');
        Route::post('/users', [UserController::class, 'store'])
            ->middleware('permission:users.manage');
        Route::put('/users/{id}', [UserController::class, 'update'])
            ->middleware('permission:users.manage');

        // Dashboard
        Route::get('/dashboard/summary', [DashboardController::class, 'summary'])
            ->middleware('permission:dashboard.view');

        // Categories & Units
        Route::apiResource('/categories', CategoryController::class)->except(['show'])
            ->middleware('permission:products.manage');
        Route::get('/units', [UnitController::class, 'index']);
        Route::post('/units', [UnitController::class, 'store'])
            ->middleware('permission:products.manage');

        // Products
        Route::get('/products/barcode/{code}', [ProductController::class, 'findByBarcode']);
        Route::apiResource('/products', ProductController::class)
            ->middleware('permission:products.manage');

        // Inventory & Stock Opname
        Route::middleware('permission:inventory.manage')->prefix('inventory')->group(function () {
            Route::get('/stocks', [InventoryController::class, 'stocks']);
            Route::get('/movements', [InventoryController::class, 'movements']);
            Route::post('/movements', [InventoryController::class, 'recordMovement']);
            Route::get('/stock-opnames', [InventoryController::class, 'opnames']);
            Route::post('/stock-opnames', [InventoryController::class, 'storeOpname']);
            Route::get('/stock-opnames/{opname}', [InventoryController::class, 'showOpname'])->whereNumber('opname');
            Route::put('/stock-opnames/{opname}/items', [InventoryController::class, 'updateOpnameItems'])->whereNumber('opname');
            Route::post('/stock-opnames/{opname}/submit', [InventoryController::class, 'submitOpname'])->whereNumber('opname');
            Route::post('/stock-opnames/{opname}/approve', [InventoryController::class, 'approveOpname'])
                ->whereNumber('opname')
                ->middleware('role:owner,opname_approve');
            Route::post('/stock-opnames/{opname}/reject', [InventoryController::class, 'rejectOpname'])
                ->whereNumber('opname')
                ->middleware('role:owner,opname_approve');
            Route::post('/stock-opnames/{opname}/cancel', [InventoryController::class, 'cancelOpname'])->whereNumber('opname');
            Route::post('/stock-opnames/{opname}/finalize', [InventoryController::class, 'finalizeOpname'])
                ->whereNumber('opname')
                ->middleware('role:owner,opname_approve');
        });

        // Customers
        Route::apiResource('/customers', CustomerController::class)->except(['show'])
            ->middleware('permission:customers.manage');

        // Suppliers & Purchase Orders
        Route::apiResource('/suppliers', SupplierController::class)->except(['show'])
            ->middleware('permission:suppliers.manage');
        Route::get('/purchases', [PurchaseOrderController::class, 'index'])
            ->middleware('permission:suppliers.manage');
        Route::post('/purchases', [PurchaseOrderController::class, 'store'])
            ->middleware('permission:suppliers.manage');
        Route::post('/purchases/{purchaseOrder}/confirm', [PurchaseOrderController::class, 'confirm'])
            ->middleware('permission:suppliers.manage');

        // POS Catalog & Payment Methods (akses baca kasir tanpa products.manage)
        Route::get('/pos/catalog', [PosController::class, 'catalog'])
            ->middleware('permission:pos.access');
        Route::get('/payment-methods', [PosController::class, 'paymentMethods'])
            ->middleware('permission:pos.access');

        // Transactions, Checkout, Hold/Resume & Void
        Route::get('/transactions/filters', [TransactionController::class, 'filters'])
            ->middleware('permission:transactions.view');
        Route::get('/transactions', [TransactionController::class, 'index'])
            ->middleware('permission:transactions.view');
        Route::post('/transactions', [TransactionController::class, 'store'])
            ->middleware(['permission:pos.access', 'idempotency']);
        Route::get('/transactions/{transaction}', [TransactionController::class, 'show'])
            ->middleware('permission:transactions.view');
        Route::post('/transactions/{transaction}/resume', [TransactionController::class, 'resume'])
            ->middleware('permission:pos.access');
        Route::delete('/transactions/{transaction}', [TransactionController::class, 'destroy'])
            ->middleware('permission:pos.access');
        Route::post('/transactions/{transaction}/void', [TransactionController::class, 'void'])
            ->middleware('permission:pos.access');

        // Returns & Refunds (Phase 4)
        Route::get('/returns', [ReturnController::class, 'index'])
            ->middleware('permission:transactions.view');
        Route::post('/transactions/{transaction}/returns', [ReturnController::class, 'store'])
            ->middleware('permission:pos.access');

        // Cashier Shift Management (Phase 4)
        Route::middleware('permission:cash_sessions.manage')->prefix('cash-sessions')->group(function () {
            Route::get('/', [CashSessionController::class, 'index']);
            Route::get('/active', [CashSessionController::class, 'active']);
            Route::post('/open', [CashSessionController::class, 'open']);
            Route::get('/{cashSession}', [CashSessionController::class, 'show'])->whereNumber('cashSession');
            Route::post('/{cashSession}/movements', [CashSessionController::class, 'addMovement'])->whereNumber('cashSession');
            Route::post('/{cashSession}/close', [CashSessionController::class, 'close'])->whereNumber('cashSession');
        });

        // Expense Management (Phase 4)
        Route::apiResource('/expense-categories', ExpenseCategoryController::class)
            ->except(['show'])
            ->middleware('permission:expenses.manage');
        Route::apiResource('/expenses', ExpenseController::class)
            ->except(['show'])
            ->middleware('permission:expenses.manage');

        // Reports & PDF/Excel Export (Phase 4)
        Route::middleware('permission:reports.view')->prefix('reports')->group(function () {
            Route::get('/{type}', [ReportController::class, 'show']);
            Route::post('/{type}/export', [ReportController::class, 'export']);
        });

        // Offline Sync & Conflict Resolution (Phase 5)
        Route::prefix('sync')->group(function () {
            Route::get('/pull', [SyncController::class, 'pull'])
                ->middleware('permission:pos.access');
            Route::post('/push', [SyncController::class, 'push'])
                ->middleware(['permission:pos.access', 'idempotency']);
            Route::get('/logs', [SyncController::class, 'logs'])
                ->middleware('permission:transactions.view');
            Route::post('/logs/{syncLog}/resolve', [SyncController::class, 'resolve'])
                ->middleware('permission:inventory.manage');
            Route::get('/devices', [SyncController::class, 'devices'])
                ->middleware('permission:settings.view');
        });

        // Universal Business Modules (Phase 7 — terproteksi feature-flag module:{name})
        Route::prefix('modules')->group(function () {
            // Retail / Fashion
            Route::middleware('module:retail_fashion')->prefix('fashion')->group(function () {
                Route::post('/products/{product}/variant-matrix', [FashionModuleController::class, 'generateVariantMatrix'])
                    ->middleware('permission:products.manage');
            });

            // Cafe / Restoran
            Route::middleware('module:cafe_restaurant')->prefix('cafe')->group(function () {
                Route::get('/tables', [CafeModuleController::class, 'tables'])
                    ->middleware('permission:pos.access');
                Route::post('/tables', [CafeModuleController::class, 'storeTable'])
                    ->middleware('permission:settings.update|products.manage');
                Route::put('/tables/{table}', [CafeModuleController::class, 'updateTable'])
                    ->middleware('permission:settings.update|products.manage');
                Route::delete('/tables/{table}', [CafeModuleController::class, 'destroyTable'])
                    ->middleware('permission:settings.update|products.manage');
                Route::patch('/tables/{table}/status', [CafeModuleController::class, 'updateTableStatus'])
                    ->middleware('permission:pos.access');
                Route::get('/tables/{table}/qr', [CafeModuleController::class, 'tableQr'])
                    ->middleware('permission:pos.access');
                Route::post('/tables/{table}/regenerate-qr', [CafeModuleController::class, 'regenerateTableQr'])
                    ->middleware('permission:settings.update|products.manage');

                Route::get('/modifiers', [CafeModuleController::class, 'modifiers'])
                    ->middleware('permission:pos.access');
                Route::post('/modifiers', [CafeModuleController::class, 'storeModifier'])
                    ->middleware('permission:products.manage');
                Route::put('/modifiers/{modifier}', [CafeModuleController::class, 'updateModifier'])
                    ->middleware('permission:products.manage');
                Route::delete('/modifiers/{modifier}', [CafeModuleController::class, 'destroyModifier'])
                    ->middleware('permission:products.manage');

                Route::get('/kitchen-tickets', [CafeModuleController::class, 'kitchenTickets'])
                    ->middleware('permission:pos.access');
                Route::patch('/kitchen-tickets/{ticket}/status', [CafeModuleController::class, 'updateKitchenTicketStatus'])
                    ->middleware('permission:pos.access');

                // Verifikasi Pembayaran QRIS Statis Self-Order Meja
                Route::get('/payment-verifications', [CafeModuleController::class, 'paymentVerifications'])
                    ->middleware('permission:pos.access');
                Route::post('/orders/{transaction}/verify-payment', [CafeModuleController::class, 'verifyPayment'])
                    ->whereNumber('transaction')
                    ->middleware('permission:pos.access');
                Route::post('/orders/{transaction}/reject-payment', [CafeModuleController::class, 'rejectPayment'])
                    ->whereNumber('transaction')
                    ->middleware('permission:pos.access');
            });

            // Usaha Jasa (Service Business)
            Route::middleware('module:service_business')->prefix('service')->group(function () {
                Route::get('/assignments', [ServiceModuleController::class, 'index'])
                    ->middleware('permission:pos.access');
                Route::post('/assignments', [ServiceModuleController::class, 'store'])
                    ->middleware('permission:pos.access');
                Route::patch('/assignments/{assignment}', [ServiceModuleController::class, 'update'])
                    ->middleware('permission:pos.access');
                Route::get('/customers/{customer}/history', [ServiceModuleController::class, 'customerHistory'])
                    ->middleware('permission:customers.manage');
                Route::get('/staff-summary', [ServiceModuleController::class, 'staffSummary'])
                    ->middleware('permission:reports.view');
            });
        });
    });

    // Platform Super Admin Console (Phase 6)
    Route::middleware(['auth:sanctum', 'super_admin'])->prefix('super-admin')->group(function () {
        Route::get('/dashboard', [SuperAdminDashboardController::class, 'summary']);

        Route::get('/tenants', [TenantManagementController::class, 'index']);
        Route::post('/tenants', [TenantManagementController::class, 'store']);
        Route::patch('/tenants/{tenant}/status', [TenantManagementController::class, 'updateStatus']);
        Route::delete('/tenants/{tenant}', [TenantManagementController::class, 'destroy']);

        Route::get('/plans', [PlanController::class, 'index']);
        Route::post('/plans', [PlanController::class, 'store']);
        Route::put('/plans/{plan}', [PlanController::class, 'update']);

        Route::get('/licenses', [LicenseManagementController::class, 'index']);
        Route::post('/licenses', [LicenseManagementController::class, 'store']);
        Route::get('/licenses/{id}', [LicenseManagementController::class, 'show']);
        Route::patch('/licenses/{id}/status', [LicenseManagementController::class, 'updateStatus']);
        Route::post('/licenses/{id}/renew', [LicenseManagementController::class, 'renew']);
        Route::post('/licenses/{id}/reset-devices', [LicenseManagementController::class, 'resetDevices']);
        Route::get('/licenses/{id}/logs', [LicenseManagementController::class, 'logs']);

        Route::get('/versions', [AppVersionController::class, 'index']);
        Route::post('/versions', [AppVersionController::class, 'store']);
        Route::put('/versions/{version}', [AppVersionController::class, 'update']);
    });
});