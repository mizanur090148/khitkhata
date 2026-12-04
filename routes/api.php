<?php

use App\Http\Controllers\Api\V1\AttendanceController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BillController;
use App\Http\Controllers\Api\V1\BootstrapController;
use App\Http\Controllers\Api\V1\ChallanController;
use App\Http\Controllers\Api\V1\EmployeeController;
use App\Http\Controllers\Api\V1\ExpenseController;
use App\Http\Controllers\Api\V1\FabricRollController;
use App\Http\Controllers\Api\V1\FactoryDashboardController;
use App\Http\Controllers\Api\V1\FactoryProfileController;
use App\Http\Controllers\Api\V1\JobCardController;
use App\Http\Controllers\Api\V1\MachineController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\PartnerController;
use App\Http\Controllers\Api\V1\PartyController;
use App\Http\Controllers\Api\V1\ProductionController;
use App\Http\Controllers\Api\V1\PublicAndMarketplaceController;
use App\Http\Controllers\Api\V1\QcController;
use App\Http\Controllers\Api\V1\StoreController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\YarnController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // Health & Bootstrap State (anonymous callers receive public directory data only)
    Route::get('/health', [BootstrapController::class, 'health']);
    Route::get('/bootstrap', [BootstrapController::class, 'index']);

    // Auth & Multi-Role Profile
    Route::prefix('auth')->group(function () {
        Route::middleware('throttle:10,1')->group(function () {
            Route::post('/login', [AuthController::class, 'login']);
            Route::post('/register', [AuthController::class, 'register']);
            Route::post('/send-otp', [AuthController::class, 'sendOtp']);
            Route::post('/verify-otp', [AuthController::class, 'verifyOtp']);
            Route::post('/reset-password', [AuthController::class, 'resetPassword']);
        });

        Route::middleware(['auth:sanctum', 'account.active'])->group(function () {
            Route::get('/me', [AuthController::class, 'me']);
            Route::put('/profile', [AuthController::class, 'updateProfile']);
        });
        Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');
    });

    // Factory & Vendor Portal Operations
    Route::prefix('portal')->middleware(['auth:sanctum', 'account.active'])->group(function () {
        // Shared by factory and vendor (rows are isolated by tenant scopes)
        Route::middleware('role:fac,ven')->group(function () {
            Route::get('/orders', [OrderController::class, 'getOrders']);
            Route::get('/parties', [PartyController::class, 'getParties']);
            Route::get('/qc', [QcController::class, 'getQcInspections']);
            Route::post('/qc', [QcController::class, 'storeQcInspection']);
            Route::post('/qc/{qcNo}/sign', [QcController::class, 'signQcInspection']);
            Route::post('/qc/{qcNo}/action', [QcController::class, 'updateQcAction']);
            Route::get('/rolls', [FabricRollController::class, 'getRolls']);
            Route::get('/challans', [ChallanController::class, 'getChallans']);
            Route::get('/bills', [BillController::class, 'getBills']);
            Route::post('/yarn/request-return', [YarnController::class, 'requestReturn']);
            Route::post('/threads/{threadCode}/messages', [PublicAndMarketplaceController::class, 'sendMessage']);
        });

        // Vendor only
        Route::post('/challans/{challanNo}/sign', [ChallanController::class, 'signChallanReceipt'])->middleware('role:ven');

        // Any signed-in account with a partner profile
        Route::post('/partner/payout', [PartnerController::class, 'requestPayout']);

        // Factory only
        Route::middleware('role:fac')->group(function () {
            // Factory Dashboard Core & Actions
            Route::get('/dashboard', [FactoryDashboardController::class, 'index']);
            Route::post('/dashboard/quick-production', [FactoryDashboardController::class, 'quickProduction']);
            Route::post('/dashboard/toggle-machine', [FactoryDashboardController::class, 'toggleMachineStatus']);
            Route::post('/dashboard/broadcast-free', [FactoryDashboardController::class, 'broadcastFreeMachines']);
            Route::post('/dashboard/submit-quotation', [FactoryDashboardController::class, 'submitQuotation']);

            // Orders Management
            Route::post('/orders', [OrderController::class, 'storeOrder']);
            Route::delete('/orders/{orderNo}', [OrderController::class, 'deleteOrder']);
            Route::delete('/orders', [OrderController::class, 'clearOrders']);
            Route::post('/orders/{orderNo}/toggle-machine', [OrderController::class, 'toggleOrderMachine']);

            // Production, QC action, Job Cards, Challans
            Route::post('/production', [ProductionController::class, 'storeProductionEntry']);
            Route::post('/production/shift', [ProductionController::class, 'storeShiftProduction']);
            Route::post('/jobcard/save', [JobCardController::class, 'saveJobCard']);
            Route::post('/challans', [ChallanController::class, 'storeChallan']);

            // Yarn Inventory & Inward
            Route::post('/yarn/receive', [YarnController::class, 'receiveYarn']);
            Route::post('/yarn/return-challan', [YarnController::class, 'createReturnChallan']);

            // Store & Spare Parts
            Route::get('/store', [StoreController::class, 'getStoreData']);
            Route::post('/store/movement', [StoreController::class, 'storeStockMovement']);
            Route::post('/store/item', [StoreController::class, 'storeNewItem']);

            // Parties (Vendors / Buyers / Mills)
            Route::post('/parties', [PartyController::class, 'storeParty']);
            Route::put('/parties/{id}', [PartyController::class, 'updateParty']);
            Route::post('/parties/{id}/toggle', [PartyController::class, 'toggleParty']);
            Route::delete('/parties/{id}', [PartyController::class, 'deleteParty']);

            // Billing & Payments
            Route::post('/bills', [BillController::class, 'storeBill']);
            Route::post('/bills/{billNo}/pay', [BillController::class, 'recordBillPayment']);

            // Accounts & Expenses
            Route::get('/accounts/expenses', [ExpenseController::class, 'getExpenses']);
            Route::post('/accounts/expenses', [ExpenseController::class, 'storeExpense']);

            // HR, Attendance, Employees & Operators
            Route::get('/operators', [AttendanceController::class, 'getOperators']);
            Route::get('/employees', [EmployeeController::class, 'index']);
            Route::get('/employees/{id}', [EmployeeController::class, 'show']);
            Route::post('/employees', [EmployeeController::class, 'store']);
            Route::put('/employees/{id}', [EmployeeController::class, 'update']);
            Route::delete('/employees/{id}', [EmployeeController::class, 'destroy']);
            Route::get('/attendance', [AttendanceController::class, 'getAttendance']);
            Route::post('/attendance/punch', [AttendanceController::class, 'storeAttendance']);

            // Users & Permissions
            Route::post('/users', [UserController::class, 'storeUser']);
            Route::post('/users/{id}/toggle', [UserController::class, 'toggleUser']);

            // Factory Profile & My Machines
            Route::post('/profile', [FactoryProfileController::class, 'updateFactoryProfile']);
            Route::get('/machines', [MachineController::class, 'index']);
            Route::post('/machines', [MachineController::class, 'store']);
            Route::post('/machines/bulk', [MachineController::class, 'bulkStore']);
            Route::put('/machines/{id}', [MachineController::class, 'update']);
            Route::delete('/machines/{id}', [MachineController::class, 'destroy']);
        });
    });

    // Public Jobs, Suppliers, RFQs, Ads & Subcontract Marketplace
    Route::prefix('public')->group(function () {
        Route::get('/jobs', [PublicAndMarketplaceController::class, 'jobs']);
        Route::post('/jobs/{jobId}/apply', [PublicAndMarketplaceController::class, 'applyJob'])->middleware('throttle:5,1');
        Route::get('/subcontract/free-machines', [PublicAndMarketplaceController::class, 'subcontractMatches']);

        Route::middleware(['auth:sanctum', 'account.active', 'throttle:30,1'])->group(function () {
            Route::post('/jobs', [PublicAndMarketplaceController::class, 'storeJob']);
            Route::post('/rfq', [PublicAndMarketplaceController::class, 'storeRfq']);
            Route::post('/rfq/{rfqNo}/quote', [PublicAndMarketplaceController::class, 'quoteRfq'])->middleware('role:sup');
            Route::post('/ads', [PublicAndMarketplaceController::class, 'storeAd']);
            Route::post('/subcontract/posts', [PublicAndMarketplaceController::class, 'storeSubcontractPost']);
            Route::post('/subcontract/posts/{postId}/quotations', [PublicAndMarketplaceController::class, 'storeQuotation']);
        });
    });
});
