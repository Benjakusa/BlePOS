<?php

use App\Http\Controllers\MpesaCallbackController;
use App\Http\Controllers\NotificationCenterController;
use App\Http\Controllers\Platform\AuthController;
use App\Http\Controllers\Platform\DashboardController;
use App\Http\Controllers\Platform\MfaController;
use App\Http\Controllers\Platform\PlatformAnalyticsController;
use App\Http\Controllers\Platform\PlatformAnnouncementController;
use App\Http\Controllers\Platform\PlatformApprovalController;
use App\Http\Controllers\Platform\PlatformAuditController;
use App\Http\Controllers\Platform\PlatformComplianceController;
use App\Http\Controllers\Platform\PlatformDataProtectionController;
use App\Http\Controllers\Platform\PlatformDunningController;
use App\Http\Controllers\Platform\PlatformEtimsSettingsController;
use App\Http\Controllers\Platform\PlatformIndustryTemplateController;
use App\Http\Controllers\Platform\PlatformInfrastructureController;
use App\Http\Controllers\Platform\PlatformInvoiceController;
use App\Http\Controllers\Platform\PlatformLegalDocumentController;
use App\Http\Controllers\Platform\PlatformModuleController;
use App\Http\Controllers\Platform\PlatformMpesaController;
use App\Http\Controllers\Platform\PlatformPasswordResetController;
use App\Http\Controllers\Platform\PlatformPlanController;
use App\Http\Controllers\Platform\PlatformProvisioningController;
use App\Http\Controllers\Platform\PlatformRoleController;
use App\Http\Controllers\Platform\PlatformSecurityController;
use App\Http\Controllers\Platform\PlatformSecurityEventController;
use App\Http\Controllers\Platform\PlatformSecurityIncidentController;
use App\Http\Controllers\Platform\PlatformSecurityIpRuleController;
use App\Http\Controllers\Platform\PlatformSecurityKeyController;
use App\Http\Controllers\Platform\PlatformSessionController;
use App\Http\Controllers\Platform\PlatformSmsController;
use App\Http\Controllers\Platform\PlatformSubscriptionController;
use App\Http\Controllers\Platform\PlatformSupportAssistController;
use App\Http\Controllers\Platform\PlatformSupportCaseController;
use App\Http\Controllers\Platform\PlatformTenantController;
use App\Http\Controllers\Platform\PlatformTenantModuleController;
use App\Http\Controllers\Platform\PlatformUserController;
use App\Http\Controllers\Platform\StepUpController;
use App\Http\Controllers\PublicPricingController;
use App\Http\Controllers\Tenant\Accounting\AccountingReportController;
use App\Http\Controllers\Tenant\Accounting\ChartOfAccountsController;
use App\Http\Controllers\Tenant\Accounting\ExpenseController;
use App\Http\Controllers\Tenant\Accounting\JournalEntryController;
use App\Http\Controllers\Tenant\Agrovet\AgrovetController;
use App\Http\Controllers\Tenant\Auth\TenantAuthController;
use App\Http\Controllers\Tenant\Auth\TenantMfaController;
use App\Http\Controllers\Tenant\Auth\TenantPasswordChangeController;
use App\Http\Controllers\Tenant\Auth\TenantStepUpController;
use App\Http\Controllers\Tenant\CashierShiftController;
use App\Http\Controllers\Tenant\CatalogueController;
use App\Http\Controllers\Tenant\CategoryController;
use App\Http\Controllers\Tenant\EtimsSettingsController;
use App\Http\Controllers\Tenant\Fleet\FleetController;
use App\Http\Controllers\Tenant\Garage\GarageController;
use App\Http\Controllers\Tenant\Gym\GymController;
use App\Http\Controllers\Tenant\InventoryController;
use App\Http\Controllers\Tenant\MpesaCredentialController;
use App\Http\Controllers\Tenant\ParcelController;
use App\Http\Controllers\Tenant\PharmacyController;
use App\Http\Controllers\Tenant\PosController;
use App\Http\Controllers\Tenant\Printing\PrintingController;
use App\Http\Controllers\Tenant\ProductLookupController;
use App\Http\Controllers\Tenant\RecipeController;
use App\Http\Controllers\Tenant\TableController;
use App\Http\Controllers\Tenant\TenantActivityController;
use App\Http\Controllers\Tenant\TenantAnalyticsController;
use App\Http\Controllers\Tenant\TenantAnnouncementController;
use App\Http\Controllers\Tenant\TenantAuditIssueController;
use App\Http\Controllers\Tenant\TenantDashboardController;
use App\Http\Controllers\Tenant\TenantInvitationController;
use App\Http\Controllers\Tenant\TenantLegalDocumentController;
use App\Http\Controllers\Tenant\TenantRoleController;
use App\Http\Controllers\Tenant\TenantSmsController;
use App\Http\Controllers\Tenant\TenantSubscriptionController;
use App\Http\Controllers\Tenant\TenantSupportCaseController;
use App\Http\Controllers\Tenant\TenantUserController;
use App\Http\Middleware\StartBleposSession;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

// The public landing page is stateless; it must not load/save an old tenant
// session before tenant context can be resolved.
Route::view('/', 'welcome')
    ->withoutMiddleware([StartBleposSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->name('home');

Route::prefix('')->name('public.')->group(function (): void {
    Route::get('/pricing', [PublicPricingController::class, 'index'])
        ->withoutMiddleware([StartBleposSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
        ->name('pricing');
    Route::view('/about', 'public-site.about')
        ->withoutMiddleware([StartBleposSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
        ->name('about');
    Route::view('/solutions', 'public-site.solutions')
        ->withoutMiddleware([StartBleposSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
        ->name('solutions');
    Route::view('/contact', 'public-site.contact')
        ->withoutMiddleware([StartBleposSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
        ->name('contact');
    Route::view('/sign-in', 'public-site.sign-in')
        ->withoutMiddleware([StartBleposSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
        ->name('sign-in');
});

Route::post('/api/mpesa/callback/{token}', [MpesaCallbackController::class, 'handle'])
    ->middleware('throttle:mpesa-callback')
    ->withoutMiddleware([VerifyCsrfToken::class])
    ->name('mpesa.callback');

Route::prefix('platform-console')->name('platform.')->middleware(['platform.headers', 'platform.ip-allowlist'])->group(function (): void {
    Route::get('/login', [AuthController::class, 'create'])->name('login');
    Route::post('/login', [AuthController::class, 'store'])->middleware('throttle:platform-login')->name('login.store');
    Route::get('/password/forgot', [PlatformPasswordResetController::class, 'requestForm'])->name('password.request');
    Route::post('/password/forgot', [PlatformPasswordResetController::class, 'sendLink'])->middleware('throttle:platform-password-reset')->name('password.email');
    Route::get('/password/reset/{token}', [PlatformPasswordResetController::class, 'showResetForm'])->middleware('throttle:platform-password-reset')->name('password.reset');
    Route::post('/password/reset', [PlatformPasswordResetController::class, 'reset'])->middleware('throttle:platform-password-reset')->name('password.update');
    Route::get('/invitations/{token}', [PlatformUserController::class, 'showInvitation'])->middleware(['signed', 'throttle:10,1'])->name('invitation.accept');
    Route::post('/invitations/{token}', [PlatformUserController::class, 'acceptInvitation'])->middleware(['signed', 'throttle:10,1'])->name('invitation.accept.store');

    Route::middleware('auth:platform')->group(function (): void {
        Route::get('/password/change-required', [PlatformPasswordResetController::class, 'forceChangeForm'])->name('password.change');
        Route::post('/password/change-required', [PlatformPasswordResetController::class, 'forceChange'])->middleware('throttle:platform-password-reset')->name('password.change.store');
        Route::get('/mfa/setup', [MfaController::class, 'setup'])->middleware('throttle:platform-mfa')->name('mfa.setup');
        Route::post('/mfa/setup', [MfaController::class, 'confirmSetup'])->middleware('throttle:platform-mfa')->name('mfa.setup.confirm');
        Route::get('/mfa/challenge', [MfaController::class, 'challenge'])->middleware('throttle:platform-mfa')->name('mfa.challenge');
        Route::post('/mfa/challenge', [MfaController::class, 'verify'])->middleware('throttle:platform-mfa')->name('mfa.verify');
        Route::post('/logout', [AuthController::class, 'destroy'])->name('logout');

        Route::middleware(['platform.mfa', 'platform.session'])->group(function (): void {
            Route::get('/notifications', [NotificationCenterController::class, 'index'])->name('notifications.index');
            Route::get('/notifications/poll', [NotificationCenterController::class, 'poll'])->name('notifications.poll');
            Route::post('/notifications/{notification}/read', [NotificationCenterController::class, 'read'])->name('notifications.read');
            Route::post('/notifications/{notification}/dismiss', [NotificationCenterController::class, 'dismiss'])->name('notifications.dismiss');
            Route::post('/notifications/read-all', [NotificationCenterController::class, 'readAll'])->name('notifications.read-all');
            Route::get('/security/step-up', [StepUpController::class, 'create'])->name('step-up');
            Route::post('/security/step-up', [StepUpController::class, 'store'])->middleware('throttle:platform-step-up')->name('step-up.store');
            Route::get('/', DashboardController::class)
                ->middleware('platform.permission:platform.dashboard.view')
                ->name('dashboard');

            Route::prefix('sms')->name('sms.')->middleware('platform.permission:platform.sms.manage')->group(function (): void {
                Route::get('/', [PlatformSmsController::class, 'index'])->name('index');
                Route::put('/settings', [PlatformSmsController::class, 'updateSettings'])->middleware('platform.step-up')->name('settings.update');
                Route::post('/test-connection', [PlatformSmsController::class, 'testConnection'])->middleware('platform.step-up')->name('settings.test');
                Route::post('/requests/{smsRequest}/approve', [PlatformSmsController::class, 'approveRequest'])->middleware('platform.step-up')->name('requests.approve');
                Route::post('/requests/{smsRequest}/reject', [PlatformSmsController::class, 'rejectRequest'])->middleware('platform.step-up')->name('requests.reject');
                Route::put('/accounts/{account}/sender', [PlatformSmsController::class, 'updateTenantSender'])->middleware('platform.step-up')->name('accounts.sender');
                Route::post('/accounts/{account}/suspend', [PlatformSmsController::class, 'suspendTenant'])->middleware('platform.step-up')->name('accounts.suspend');
                Route::post('/accounts/{account}/reactivate', [PlatformSmsController::class, 'reactivateTenant'])->middleware('platform.step-up')->name('accounts.reactivate');
                Route::post('/tenants/{tenant}/wallet/credit', [PlatformSmsController::class, 'creditWallet'])->middleware('platform.step-up')->name('wallet.credit');
                Route::get('/contacts', [PlatformSmsController::class, 'contacts'])->name('contacts');
                Route::post('/contacts', [PlatformSmsController::class, 'storeContact'])->middleware('platform.step-up')->name('contacts.store');
                Route::get('/campaigns/create', [PlatformSmsController::class, 'createCampaign'])->name('campaigns.create');
                Route::post('/campaigns', [PlatformSmsController::class, 'storeCampaign'])->middleware('platform.step-up')->name('campaigns.store');
                Route::get('/campaigns/{campaign}', [PlatformSmsController::class, 'showCampaign'])->whereNumber('campaign')->name('campaigns.show');
            });

            // Platform Analytics & Reports (Annex A Part 32)
            Route::get('/analytics', [PlatformAnalyticsController::class, 'index'])
                ->middleware('platform.permission:platform.dashboard.view')
                ->name('analytics.index');
            Route::post('/analytics/export', [PlatformAnalyticsController::class, 'export'])
                ->middleware(['platform.permission:platform.dashboard.view', 'platform.step-up'])
                ->name('analytics.export');

            Route::get('/tenants', [PlatformTenantController::class, 'index'])
                ->middleware('platform.permission:platform.tenants.view')->name('tenants.index');
            Route::get('/tenants/create', [PlatformTenantController::class, 'create'])
                ->middleware('platform.permission:platform.tenants.create')->name('tenants.create');
            Route::post('/tenants', [PlatformTenantController::class, 'store'])
                ->middleware(['platform.permission:platform.tenants.create', 'platform.step-up'])->name('tenants.store');
            Route::get('/tenants/{tenant}/edit', [PlatformTenantController::class, 'edit'])
                ->middleware('platform.permission:platform.tenants.update')->name('tenants.edit');
            Route::put('/tenants/{tenant}', [PlatformTenantController::class, 'update'])
                ->middleware(['platform.permission:platform.tenants.update', 'platform.step-up'])->name('tenants.update');
            Route::get('/tenants/{tenant}', [PlatformTenantController::class, 'show'])
                ->middleware('platform.permission:platform.tenants.view')->name('tenants.show');
            Route::post('/tenants/{tenant}/suspend', [PlatformTenantController::class, 'suspend'])
                ->middleware(['platform.permission:platform.tenants.suspend', 'platform.step-up'])->name('tenants.suspend');
            Route::post('/tenants/{tenant}/reactivate', [PlatformTenantController::class, 'reactivate'])
                ->middleware(['platform.permission:platform.tenants.reactivate', 'platform.step-up'])->name('tenants.reactivate');

            Route::prefix('mpesa')->name('mpesa.')->middleware('platform.permission:platform.tenants.view')->group(function (): void {
                Route::get('/', [PlatformMpesaController::class, 'index'])->name('index');
                Route::get('/refund-review', [PlatformMpesaController::class, 'refundReviewIndex'])
                    ->middleware('platform.permission:platform.billing.view')->name('refunds.index');
                Route::post('/refund-review/{transaction}', [PlatformMpesaController::class, 'recordRefundReview'])
                    ->middleware(['platform.permission:platform.billing.subscriptions.manage', 'platform.step-up'])->name('refunds.record');
                Route::get('/create', [PlatformMpesaController::class, 'create'])->middleware('platform.permission:platform.integrations.mpesa.manage')->name('create');
                Route::post('/', [PlatformMpesaController::class, 'store'])->middleware(['platform.permission:platform.integrations.mpesa.manage', 'platform.step-up'])->name('store');
                Route::get('/{credential}/edit', [PlatformMpesaController::class, 'edit'])->middleware('platform.permission:platform.integrations.mpesa.manage')->name('edit');
                Route::put('/{credential}', [PlatformMpesaController::class, 'update'])->middleware(['platform.permission:platform.integrations.mpesa.manage', 'platform.step-up'])->name('update');
                Route::delete('/{credential}', [PlatformMpesaController::class, 'destroy'])->middleware(['platform.permission:platform.integrations.mpesa.manage', 'platform.step-up'])->name('destroy');
            });

            Route::prefix('integrations/etims-settings')->name('etims-settings.')->group(function (): void {
                Route::get('/', [PlatformEtimsSettingsController::class, 'index'])
                    ->middleware('platform.permission:platform.compliance.view')->name('index');
                Route::post('/verify', [PlatformEtimsSettingsController::class, 'verify'])
                    ->middleware(['platform.permission:platform.integrations.etims.manage', 'throttle:10,1'])->name('verify');
                Route::put('/', [PlatformEtimsSettingsController::class, 'update'])
                    ->middleware(['platform.permission:platform.integrations.etims.manage', 'platform.step-up'])->name('update');
            });

            Route::get('/provisioning', [PlatformProvisioningController::class, 'index'])
                ->middleware('platform.permission:platform.provisioning.view')->name('provisioning.index');
            Route::get('/provisioning/{provisioningRun}', [PlatformProvisioningController::class, 'show'])
                ->middleware('platform.permission:platform.provisioning.view')->name('provisioning.show');
            Route::post('/provisioning/{provisioningRun}/retry', [PlatformProvisioningController::class, 'retry'])
                ->middleware(['platform.permission:platform.provisioning.retry', 'platform.step-up'])->name('provisioning.retry');

            // Plans Catalogue
            Route::get('/plans', [PlatformPlanController::class, 'index'])
                ->middleware('platform.permission:platform.billing.view')->name('plans.index');
            Route::get('/plans/create', [PlatformPlanController::class, 'create'])
                ->middleware('platform.permission:platform.billing.plans.manage')->name('plans.create');
            Route::post('/plans', [PlatformPlanController::class, 'store'])
                ->middleware(['platform.permission:platform.billing.plans.manage', 'platform.step-up'])->name('plans.store');
            Route::get('/plans/{plan}/edit', [PlatformPlanController::class, 'edit'])
                ->middleware('platform.permission:platform.billing.plans.manage')->name('plans.edit');
            Route::put('/plans/{plan}', [PlatformPlanController::class, 'update'])
                ->middleware(['platform.permission:platform.billing.plans.manage', 'platform.step-up'])->name('plans.update');
            Route::post('/plans/{plan}/toggle', [PlatformPlanController::class, 'toggleStatus'])
                ->middleware(['platform.permission:platform.billing.plans.manage', 'platform.step-up'])->name('plans.toggle');

            // Tenant Subscription Assignment & Lifecycle
            Route::post('/tenants/{tenant}/subscription', [PlatformSubscriptionController::class, 'assign'])
                ->middleware(['platform.permission:platform.billing.subscriptions.manage', 'platform.step-up'])->name('tenants.subscription.assign');
            Route::post('/tenants/{tenant}/subscription/{subscription}/transition', [PlatformSubscriptionController::class, 'transition'])
                ->middleware(['platform.permission:platform.billing.subscriptions.manage', 'platform.step-up'])->name('tenants.subscription.transition');

            // Platform Invoices & Billing
            Route::get('/invoices', [PlatformInvoiceController::class, 'index'])
                ->middleware('platform.permission:platform.billing.view')->name('invoices.index');
            Route::get('/invoices/create', [PlatformInvoiceController::class, 'create'])
                ->middleware('platform.permission:platform.billing.subscriptions.manage')->name('invoices.create');
            Route::post('/invoices', [PlatformInvoiceController::class, 'store'])
                ->middleware(['platform.permission:platform.billing.subscriptions.manage', 'platform.step-up'])->name('invoices.store');
            Route::get('/invoices/{invoice}', [PlatformInvoiceController::class, 'show'])
                ->middleware('platform.permission:platform.billing.view')->name('invoices.show');
            Route::post('/invoices/{invoice}/payments', [PlatformInvoiceController::class, 'recordPayment'])
                ->middleware(['platform.permission:platform.billing.subscriptions.manage', 'platform.step-up'])->name('invoices.payment');
            Route::post('/invoices/{invoice}/payments/mpesa-stk', [PlatformInvoiceController::class, 'initiateMpesaStkPush'])
                ->middleware(['platform.permission:platform.billing.subscriptions.manage', 'platform.step-up', 'throttle:mpesa-stk'])->name('invoices.payment.stk');
            Route::post('/invoices/{invoice}/payments/{payment}/reconcile', [PlatformInvoiceController::class, 'reconcilePendingPayment'])
                ->middleware(['platform.permission:platform.billing.subscriptions.manage', 'platform.step-up'])->name('invoices.payment.reconcile');
            Route::post('/invoices/{invoice}/payments/{payment}/refund', [PlatformInvoiceController::class, 'recordRefund'])
                ->middleware(['platform.permission:platform.billing.subscriptions.manage', 'platform.step-up'])->name('invoices.refund');
            Route::post('/invoices/{invoice}/void', [PlatformInvoiceController::class, 'void'])
                ->middleware(['platform.permission:platform.billing.subscriptions.manage', 'platform.step-up'])->name('invoices.void');

            // Platform Dunning Engine
            Route::get('/dunning', [PlatformDunningController::class, 'index'])
                ->middleware('platform.permission:platform.billing.view')->name('dunning.index');
            Route::post('/dunning/trigger', [PlatformDunningController::class, 'trigger'])
                ->middleware(['platform.permission:platform.billing.subscriptions.manage', 'platform.step-up'])->name('dunning.trigger');

            Route::get('/security/users', [PlatformUserController::class, 'index'])
                ->middleware('platform.permission:platform.security.users.view')->name('users.index');
            Route::post('/security/users/invitations', [PlatformUserController::class, 'invite'])
                ->middleware(['platform.permission:platform.security.users.invite', 'platform.step-up'])->name('users.invite');
            Route::post('/security/users/invitations/{platformInvitation}/resend', [PlatformUserController::class, 'resendInvitation'])
                ->middleware(['platform.permission:platform.security.users.invite', 'platform.step-up'])->name('users.invitations.resend');
            Route::delete('/security/users/invitations/{platformInvitation}', [PlatformUserController::class, 'cancelInvitation'])
                ->middleware(['platform.permission:platform.security.users.invite', 'platform.step-up'])->name('users.invitations.cancel');
            Route::patch('/security/users/{platformUser}/status', [PlatformUserController::class, 'updateStatus'])
                ->middleware(['platform.permission:platform.security.users.status', 'platform.step-up'])->name('users.status');
            Route::post('/security/users/{platformUser}/mfa-reset', [PlatformUserController::class, 'requestMfaReset'])
                ->middleware(['platform.permission:platform.security.users.mfa-reset.request', 'platform.step-up'])->name('users.mfa-reset');
            Route::post('/security/users/{platformUser}/password-reset', [PlatformUserController::class, 'requirePasswordReset'])
                ->middleware(['platform.permission:platform.security.users.password-reset', 'platform.step-up'])->name('users.password-reset');
            Route::post('/security/users/{platformUser}/roles', [PlatformRoleController::class, 'assign'])
                ->middleware(['platform.permission:platform.security.users.roles.manage', 'platform.step-up'])->name('users.roles.assign');
            Route::delete('/security/users/{platformUser}/roles/{platformRole}', [PlatformRoleController::class, 'remove'])
                ->middleware(['platform.permission:platform.security.users.roles.manage', 'platform.step-up'])->name('users.roles.remove');

            Route::middleware('platform.permission:platform.security.roles.manage')->group(function (): void {
                Route::get('/security/roles', [PlatformRoleController::class, 'index'])->name('roles.index');
                Route::post('/security/roles', [PlatformRoleController::class, 'store'])->middleware('platform.step-up')->name('roles.store');
                Route::put('/security/roles/{platformRole}', [PlatformRoleController::class, 'update'])->middleware('platform.step-up')->name('roles.update');
                Route::delete('/security/roles/{platformRole}', [PlatformRoleController::class, 'destroy'])->middleware('platform.step-up')->name('roles.destroy');
            });

            Route::middleware('platform.permission:platform.security.approvals.review')->group(function (): void {
                Route::get('/security/approvals', [PlatformApprovalController::class, 'index'])->name('approvals.index');
                Route::post('/security/approvals/{platformApproval}/approve', [PlatformApprovalController::class, 'approve'])->middleware('platform.step-up')->name('approvals.approve');
                Route::post('/security/approvals/{platformApproval}/cancel', [PlatformApprovalController::class, 'cancel'])->middleware('platform.step-up')->name('approvals.cancel');
            });

            Route::middleware('platform.permission:platform.security.sessions.revoke')->group(function (): void {
                Route::get('/security/sessions', [PlatformSessionController::class, 'index'])->name('sessions.index');
                Route::delete('/security/sessions/{platformSession}', [PlatformSessionController::class, 'destroy'])->middleware('platform.step-up')->name('sessions.destroy');
                Route::delete('/security/users/{platformUser}/sessions', [PlatformSessionController::class, 'revokeAll'])->middleware('platform.step-up')->name('users.sessions.revoke-all');
            });

            // Security Centre Console
            Route::get('/security', [PlatformSecurityController::class, 'index'])
                ->middleware('platform.permission:platform.security.view')
                ->name('security.index');

            // Security Incidents
            Route::get('/security/incidents', [PlatformSecurityIncidentController::class, 'index'])
                ->middleware('platform.permission:platform.security.view')
                ->name('security.incidents.index');
            Route::get('/security/incidents/create', [PlatformSecurityIncidentController::class, 'create'])
                ->middleware('platform.permission:platform.security.view')
                ->name('security.incidents.create');
            Route::post('/security/incidents', [PlatformSecurityIncidentController::class, 'store'])
                ->middleware(['platform.permission:platform.security.view', 'platform.step-up'])
                ->name('security.incidents.store');
            Route::get('/security/incidents/{incident}', [PlatformSecurityIncidentController::class, 'show'])
                ->middleware('platform.permission:platform.security.view')
                ->name('security.incidents.show');
            Route::post('/security/incidents/{incident}/status', [PlatformSecurityIncidentController::class, 'updateStatus'])
                ->middleware(['platform.permission:platform.security.view', 'platform.step-up'])
                ->name('security.incidents.status');
            Route::post('/security/incidents/{incident}/notes', [PlatformSecurityIncidentController::class, 'addNote'])
                ->middleware(['platform.permission:platform.security.view', 'platform.step-up'])
                ->name('security.incidents.notes');

            // IP & Abuse Rules
            Route::get('/security/ip-rules', [PlatformSecurityIpRuleController::class, 'index'])
                ->middleware('platform.permission:platform.security.view')
                ->name('security.ip-rules.index');
            Route::post('/security/ip-rules', [PlatformSecurityIpRuleController::class, 'store'])
                ->middleware(['platform.permission:platform.security.view', 'platform.step-up'])
                ->name('security.ip-rules.store');
            Route::post('/security/ip-rules/{rule}/toggle', [PlatformSecurityIpRuleController::class, 'toggle'])
                ->middleware(['platform.permission:platform.security.view', 'platform.step-up'])
                ->name('security.ip-rules.toggle');
            Route::delete('/security/ip-rules/{rule}', [PlatformSecurityIpRuleController::class, 'destroy'])
                ->middleware(['platform.permission:platform.security.view', 'platform.step-up'])
                ->name('security.ip-rules.destroy');

            // Cryptographic Key Management
            Route::get('/security/keys', [PlatformSecurityKeyController::class, 'index'])
                ->middleware('platform.permission:platform.security.view')
                ->name('security.keys.index');
            Route::post('/security/keys/{key}/rotate', [PlatformSecurityKeyController::class, 'rotate'])
                ->middleware(['platform.permission:platform.security.view', 'platform.step-up'])
                ->name('security.keys.rotate');

            Route::get('/security/events', [PlatformSecurityEventController::class, 'index'])
                ->middleware('platform.permission:platform.security.view')
                ->name('security.events.index');

            Route::get('/audit/export', [PlatformAuditController::class, 'export'])
                ->middleware('platform.permission:platform.audit.export')
                ->name('audit.export');
            Route::get('/audit', [PlatformAuditController::class, 'index'])
                ->middleware('platform.permission:platform.audit.view')
                ->name('audit.index');

            // Module Catalogue & Entitlements
            Route::get('/modules', [PlatformModuleController::class, 'index'])
                ->middleware('platform.permission:platform.modules.view')
                ->name('modules.index');
            Route::get('/modules/{module}', [PlatformModuleController::class, 'show'])
                ->middleware('platform.permission:platform.modules.view')
                ->name('modules.show');
            Route::post('/tenants/{tenant}/modules/enable', [PlatformTenantModuleController::class, 'enable'])
                ->middleware(['platform.permission:platform.modules.manage', 'platform.step-up'])
                ->name('tenants.modules.enable');
            Route::post('/tenants/{tenant}/modules/{module}/disable', [PlatformTenantModuleController::class, 'disable'])
                ->middleware(['platform.permission:platform.modules.manage', 'platform.step-up'])
                ->name('tenants.modules.disable');

            // Industry Templates
            Route::get('/templates', [PlatformIndustryTemplateController::class, 'index'])
                ->middleware('platform.permission:platform.modules.view')
                ->name('templates.index');
            Route::get('/templates/create', [PlatformIndustryTemplateController::class, 'create'])
                ->middleware('platform.permission:platform.modules.manage')
                ->name('templates.create');
            Route::post('/templates', [PlatformIndustryTemplateController::class, 'store'])
                ->middleware(['platform.permission:platform.modules.manage', 'platform.step-up'])
                ->name('templates.store');
            Route::get('/templates/{template}', [PlatformIndustryTemplateController::class, 'show'])
                ->middleware('platform.permission:platform.modules.view')
                ->name('templates.show');
            Route::get('/templates/{template}/edit', [PlatformIndustryTemplateController::class, 'edit'])
                ->middleware('platform.permission:platform.modules.manage')
                ->name('templates.edit');
            Route::put('/templates/{template}', [PlatformIndustryTemplateController::class, 'update'])
                ->middleware(['platform.permission:platform.modules.manage', 'platform.step-up'])
                ->name('templates.update');
            Route::delete('/templates/{template}', [PlatformIndustryTemplateController::class, 'destroy'])
                ->middleware(['platform.permission:platform.modules.manage', 'platform.step-up'])
                ->name('templates.destroy');
            Route::post('/templates/{template}/toggle-active', [PlatformIndustryTemplateController::class, 'toggleActive'])
                ->middleware(['platform.permission:platform.modules.manage', 'platform.step-up'])
                ->name('templates.toggle-active');
            Route::get('/templates/{template}/tenants/{tenant}/preview', [PlatformIndustryTemplateController::class, 'preview'])
                ->middleware('platform.permission:platform.modules.view')
                ->name('templates.preview');
            Route::post('/templates/{template}/apply', [PlatformIndustryTemplateController::class, 'applyToTenant'])
                ->middleware(['platform.permission:platform.modules.manage', 'platform.step-up'])
                ->name('templates.apply');
            Route::post('/tenants/{tenant}/templates/apply', [PlatformIndustryTemplateController::class, 'apply'])
                ->middleware(['platform.permission:platform.modules.manage', 'platform.step-up'])
                ->name('tenants.templates.apply');

            // Support Centre & Cases
            Route::get('/support/cases', [PlatformSupportCaseController::class, 'index'])
                ->middleware('platform.permission:platform.support.view')->name('support.cases.index');
            Route::get('/support/cases/create', [PlatformSupportCaseController::class, 'create'])
                ->middleware('platform.permission:platform.support.view')->name('support.cases.create');
            Route::post('/support/cases', [PlatformSupportCaseController::class, 'store'])
                ->middleware(['platform.permission:platform.support.view', 'platform.step-up'])->name('support.cases.store');
            Route::get('/support/cases/{case}', [PlatformSupportCaseController::class, 'show'])
                ->middleware('platform.permission:platform.support.view')->name('support.cases.show');
            Route::post('/support/cases/{case}/assign', [PlatformSupportCaseController::class, 'assign'])
                ->middleware(['platform.permission:platform.support.view', 'platform.step-up'])->name('support.cases.assign');
            Route::post('/support/cases/{case}/status', [PlatformSupportCaseController::class, 'updateStatus'])
                ->middleware(['platform.permission:platform.support.view', 'platform.step-up'])->name('support.cases.status');
            Route::post('/support/cases/{case}/notes', [PlatformSupportCaseController::class, 'addNote'])
                ->middleware(['platform.permission:platform.support.view', 'platform.step-up'])->name('support.cases.notes.store');

            // Non-impersonating Tenant Assist Diagnostics (Annex A 13.2, 13.3)
            Route::get('/support/assist/{tenant}', [PlatformSupportAssistController::class, 'overview'])
                ->middleware('platform.permission:platform.support.view')->name('support.assist.overview');
            Route::post('/support/assist/{tenant}/integrity-check', [PlatformSupportAssistController::class, 'integrityCheck'])
                ->middleware(['platform.permission:platform.support.view', 'platform.step-up'])->name('support.assist.integrity');

            // Announcements & Bulletins
            Route::get('/announcements', [PlatformAnnouncementController::class, 'index'])
                ->middleware('platform.permission:platform.support.view')->name('announcements.index');
            Route::get('/announcements/create', [PlatformAnnouncementController::class, 'create'])
                ->middleware('platform.permission:platform.support.view')->name('announcements.create');
            Route::post('/announcements', [PlatformAnnouncementController::class, 'store'])
                ->middleware(['platform.permission:platform.support.view', 'platform.step-up'])->name('announcements.store');
            Route::post('/announcements/{announcement}/archive', [PlatformAnnouncementController::class, 'archive'])
                ->middleware(['platform.permission:platform.support.view', 'platform.step-up'])->name('announcements.archive');

            // Infrastructure, Probes, Queues, Migrations & Recovery
            Route::get('/infrastructure', [PlatformInfrastructureController::class, 'index'])
                ->middleware('platform.permission:platform.infrastructure.view')->name('infrastructure.index');
            Route::post('/infrastructure/probes', [PlatformInfrastructureController::class, 'runProbes'])
                ->middleware(['platform.permission:platform.infrastructure.view', 'platform.step-up'])->name('infrastructure.probes');
            Route::get('/infrastructure/queues', [PlatformInfrastructureController::class, 'queues'])
                ->middleware('platform.permission:platform.infrastructure.view')->name('infrastructure.queues');
            Route::post('/infrastructure/queues/{id}/retry', [PlatformInfrastructureController::class, 'retryFailedJob'])
                ->middleware(['platform.permission:platform.infrastructure.view', 'platform.step-up'])->name('infrastructure.queues.retry');
            Route::get('/infrastructure/migrations', [PlatformInfrastructureController::class, 'migrations'])
                ->middleware('platform.permission:platform.infrastructure.view')->name('infrastructure.migrations');
            Route::get('/infrastructure/backups', [PlatformInfrastructureController::class, 'backups'])
                ->middleware('platform.permission:platform.infrastructure.view')->name('infrastructure.backups');
            Route::post('/infrastructure/backups/trigger', [PlatformInfrastructureController::class, 'triggerBackup'])
                ->middleware(['platform.permission:platform.infrastructure.view', 'platform.step-up'])->name('infrastructure.backups.trigger');
            Route::get('/infrastructure/restores', [PlatformInfrastructureController::class, 'restoreRequests'])
                ->middleware('platform.permission:platform.infrastructure.view')->name('infrastructure.restores');
            Route::post('/infrastructure/restores', [PlatformInfrastructureController::class, 'storeRestoreRequest'])
                ->middleware(['platform.permission:platform.infrastructure.view', 'platform.step-up'])->name('infrastructure.restores.store');
            Route::post('/infrastructure/restores/{restore}/approve', [PlatformInfrastructureController::class, 'approveRestore'])
                ->middleware(['platform.permission:platform.infrastructure.view', 'platform.step-up'])->name('infrastructure.restores.approve');

            // Compliance & eTIMS Console (Annex A Part 9, 15)
            Route::get('/compliance', [PlatformComplianceController::class, 'index'])
                ->middleware('platform.permission:platform.compliance.view')->name('compliance.index');
            Route::post('/compliance/etims-certifications/{item}', [PlatformComplianceController::class, 'updateCertification'])
                ->middleware(['platform.permission:platform.etims.manage', 'platform.step-up'])->name('compliance.etims-cert.update');

            // Data Protection Requests (DSAR / Kenya DPA 2019)
            Route::get('/compliance/data-protection', [PlatformDataProtectionController::class, 'index'])
                ->middleware('platform.permission:platform.compliance.view')->name('compliance.dpa.index');
            Route::get('/compliance/data-protection/create', [PlatformDataProtectionController::class, 'create'])
                ->middleware('platform.permission:platform.compliance.view')->name('compliance.dpa.create');
            Route::post('/compliance/data-protection', [PlatformDataProtectionController::class, 'store'])
                ->middleware(['platform.permission:platform.compliance.view', 'platform.step-up'])->name('compliance.dpa.store');
            Route::get('/compliance/data-protection/{dpa}', [PlatformDataProtectionController::class, 'show'])
                ->middleware('platform.permission:platform.compliance.view')->name('compliance.dpa.show');
            Route::post('/compliance/data-protection/{dpa}/status', [PlatformDataProtectionController::class, 'updateStatus'])
                ->middleware(['platform.permission:platform.compliance.view', 'platform.step-up'])->name('compliance.dpa.status');

            // Legal & Policy Documents
            Route::get('/compliance/legal', [PlatformLegalDocumentController::class, 'index'])
                ->middleware('platform.permission:platform.compliance.view')->name('compliance.legal.index');
            Route::get('/compliance/legal/create', [PlatformLegalDocumentController::class, 'create'])
                ->middleware('platform.permission:platform.compliance.view')->name('compliance.legal.create');
            Route::post('/compliance/legal', [PlatformLegalDocumentController::class, 'store'])
                ->middleware(['platform.permission:platform.compliance.view', 'platform.step-up'])->name('compliance.legal.store');
            Route::get('/compliance/legal/{legal}', [PlatformLegalDocumentController::class, 'show'])
                ->middleware('platform.permission:platform.compliance.view')->name('compliance.legal.show');
        });
    });
});

// Tenant Authentication
Route::middleware('web')->group(function (): void {
    Route::get('/tenant/invitations/{token}', [TenantInvitationController::class, 'show'])->middleware('throttle:10,1')->name('tenant.invitation.accept');
    Route::post('/tenant/invitations', [TenantInvitationController::class, 'accept'])->middleware('throttle:10,1')->name('tenant.invitation.accept.store');
    Route::get('/tenant/login', [TenantAuthController::class, 'create'])->name('tenant.login');
    Route::post('/tenant/login', [TenantAuthController::class, 'store'])->middleware('throttle:10,1')->name('tenant.login.store');
    Route::post('/tenant/logout', [TenantAuthController::class, 'destroy'])->name('tenant.logout');
});

Route::middleware(['web', 'auth', 'tenant.password-change'])->prefix('tenant/password')->name('tenant.password.')->group(function (): void {
    Route::get('/change-required', [TenantPasswordChangeController::class, 'show'])->name('change');
    Route::post('/change-required', [TenantPasswordChangeController::class, 'update'])->middleware('throttle:10,1')->name('change.store');
});

Route::middleware(['web', 'auth'])->prefix('tenant/mfa')->name('tenant.mfa.')->group(function (): void {
    Route::get('/setup', [TenantMfaController::class, 'setup'])->name('setup');
    Route::post('/setup', [TenantMfaController::class, 'confirmSetup'])->middleware('throttle:10,1')->name('setup.confirm');
    Route::get('/challenge', [TenantMfaController::class, 'challenge'])->name('challenge');
    Route::post('/challenge', [TenantMfaController::class, 'verify'])->middleware('throttle:10,1')->name('verify');
});

Route::prefix('tenant')->name('tenant.')->middleware(['web', 'auth', 'tenant.password-change', 'tenant.resolve', 'tenant.context-required', 'tenant.mfa', 'tenant.isolate', 'shop.isolate', 'tenant.activity'])->group(function (): void {
    Route::get('/', TenantDashboardController::class)->name('dashboard');
    Route::middleware('tenant.permission:users.manage')->prefix('sms')->name('sms.')->group(function (): void {
        Route::get('/', [TenantSmsController::class, 'index'])->name('index');
        Route::post('/request-activation', [TenantSmsController::class, 'requestActivation'])->name('request');
        Route::get('/contacts', [TenantSmsController::class, 'contacts'])->name('contacts');
        Route::put('/automations/{eventKey}', [TenantSmsController::class, 'updateAutomation'])->name('automations.update');
        Route::post('/contacts', [TenantSmsController::class, 'storeContact'])->name('contacts.store');
        Route::post('/contacts/import', [TenantSmsController::class, 'importContacts'])->name('contacts.import');
        Route::get('/campaigns/create', [TenantSmsController::class, 'createCampaign'])->name('campaigns.create');
        Route::post('/campaigns', [TenantSmsController::class, 'storeCampaign'])->name('campaigns.store');
        Route::get('/campaigns/{campaign}', [TenantSmsController::class, 'showCampaign'])->whereNumber('campaign')->name('campaigns.show');
    });
    Route::middleware('tenant.permission:users.manage')->prefix('settings/etims')->name('settings.etims.')->group(function (): void {
        Route::get('/', [EtimsSettingsController::class, 'edit'])->name('edit');
        Route::put('/', [EtimsSettingsController::class, 'update'])->middleware('tenant.step-up')->name('update');
        Route::post('/verify', [EtimsSettingsController::class, 'verify'])->middleware('throttle:10,1')->name('verify');
        Route::post('/disable', [EtimsSettingsController::class, 'disable'])->middleware('tenant.step-up')->name('disable');
    });
    Route::middleware('tenant.permission:users.manage')->prefix('activity')->name('activity.')->group(function (): void {
        Route::get('/', [TenantActivityController::class, 'index'])->name('index');
        Route::get('/employees/{employee}', [TenantActivityController::class, 'employee'])->whereNumber('employee')->name('employee');
        Route::get('/employees/{employee}/export/{format}', [TenantActivityController::class, 'exportEmployee'])
            ->whereNumber('employee')->whereIn('format', ['csv', 'pdf'])->middleware('tenant.step-up')->name('employee.export');
    });
    Route::get('/notifications', [NotificationCenterController::class, 'index'])->name('notifications.index');
    Route::get('/notifications/poll', [NotificationCenterController::class, 'poll'])->name('notifications.poll');
    Route::post('/notifications/{notification}/read', [NotificationCenterController::class, 'read'])->name('notifications.read');
    Route::post('/notifications/{notification}/dismiss', [NotificationCenterController::class, 'dismiss'])->name('notifications.dismiss');
    Route::post('/notifications/read-all', [NotificationCenterController::class, 'readAll'])->name('notifications.read-all');

    Route::get('/announcements', [TenantAnnouncementController::class, 'index'])->name('announcements.index');
    Route::get('/announcements/{announcement}', [TenantAnnouncementController::class, 'show'])->name('announcements.show');

    Route::get('/support/cases', [TenantSupportCaseController::class, 'index'])->name('support.cases.index');
    Route::get('/support/cases/create', [TenantSupportCaseController::class, 'create'])->name('support.cases.create');
    Route::post('/support/cases', [TenantSupportCaseController::class, 'store'])->middleware('throttle:10,1')->name('support.cases.store');
    Route::get('/support/cases/{case}', [TenantSupportCaseController::class, 'show'])->whereNumber('case')->name('support.cases.show');
    Route::post('/support/cases/{case}/replies', [TenantSupportCaseController::class, 'reply'])->middleware('throttle:20,1')->whereNumber('case')->name('support.cases.reply');

    // Legal & Regulatory Compliance (Kenya DPA 2019 & Terms of Service)
    Route::prefix('legal')->name('legal.')->group(function (): void {
        Route::get('/', [TenantLegalDocumentController::class, 'index'])->name('index');
        Route::get('/privacy-policy', [TenantLegalDocumentController::class, 'privacy'])->name('privacy');
        Route::get('/terms-of-service', [TenantLegalDocumentController::class, 'terms'])->name('terms');
        Route::get('/dpa', [TenantLegalDocumentController::class, 'dpa'])->name('dpa');
        Route::get('/{slug}', [TenantLegalDocumentController::class, 'show'])->name('show');
    });

    // Business Analytics & Data Export Center
    Route::prefix('analytics')->name('analytics.')->middleware('tenant.permission:reports.sales.view')->group(function (): void {
        Route::get('/', [TenantAnalyticsController::class, 'index'])->name('index');
        Route::get('/export', [TenantAnalyticsController::class, 'exportCenter'])->name('export-center');
        Route::post('/export', [TenantAnalyticsController::class, 'export'])->middleware('tenant.step-up')->name('export');
    });

    // Staff & Team Management (Owner & Staff Manager)
    Route::resource('users', TenantUserController::class)
        ->middleware(['tenant.permission:users.manage', 'tenant.step-up'])
        ->except(['show', 'destroy']);

    Route::resource('roles', TenantRoleController::class)
        ->middleware(['tenant.permission:users.manage', 'tenant.step-up'])
        ->except(['show']);

    // Tenant Step-Up Identity Confirmation
    Route::get('/security/step-up', [TenantStepUpController::class, 'create'])->name('step-up');
    Route::post('/security/step-up', [TenantStepUpController::class, 'store'])->middleware('throttle:tenant-step-up')->name('step-up.store');

    // Catalog - Categories
    Route::resource('categories', CategoryController::class)
        ->middleware('tenant.permission:catalog.categories.manage')
        ->middlewareFor('destroy', 'tenant.step-up')
        ->except(['show']);

    // Catalog - Products
    Route::get('/products/lookup', [ProductLookupController::class, 'lookup'])->name('products.lookup');
    Route::get('/products', [CatalogueController::class, 'index'])->middleware('tenant.permission:catalog.products.manage')->name('products.index');
    Route::get('/products/create', [CatalogueController::class, 'create'])->middleware('tenant.permission:catalog.products.manage')->name('products.create');
    Route::post('/products', [CatalogueController::class, 'store'])->middleware('tenant.permission:catalog.products.manage')->name('products.store');
    Route::get('/products/{product}', [CatalogueController::class, 'show'])->middleware('tenant.permission:catalog.products.manage')->name('products.show');
    Route::get('/products/{product}/edit', [CatalogueController::class, 'edit'])->middleware('tenant.permission:catalog.products.manage')->name('products.edit');
    Route::put('/products/{product}', [CatalogueController::class, 'update'])->middleware('tenant.permission:catalog.products.manage')->name('products.update');
    Route::delete('/products/{product}', [CatalogueController::class, 'destroy'])->middleware(['tenant.permission:catalog.products.manage', 'tenant.step-up'])->name('products.destroy');

    Route::middleware('module.enabled:mod-pharmacy')->prefix('pharmacy')->name('pharmacy.')->group(function (): void {
        Route::get('/', [PharmacyController::class, 'index'])->middleware('tenant.permission:inventory.view')->name('index');
        Route::get('/batches', [PharmacyController::class, 'batches'])->middleware('tenant.permission:inventory.view')->name('batches.index');
        Route::post('/batches', [PharmacyController::class, 'storeBatch'])->middleware('tenant.permission:inventory.receive')->name('batches.store');
        Route::get('/prescriptions', [PharmacyController::class, 'prescriptions'])->middleware('tenant.permission:inventory.view')->name('prescriptions.index');
        Route::post('/prescriptions', [PharmacyController::class, 'storePrescription'])->middleware('tenant.permission:users.manage')->name('prescriptions.store');
        Route::get('/dispensing', [PharmacyController::class, 'dispensing'])->middleware('tenant.permission:inventory.view')->name('dispensing.index');
    });

    // Point of Sale & Checkout
    Route::get('/pos/checkout', [PosController::class, 'checkout'])->middleware('tenant.permission:pos.sale.create')->name('pos.checkout');
    Route::post('/pos/process', [PosController::class, 'processSale'])->middleware('tenant.permission:pos.sale.create')->name('pos.process');
    Route::get('/pos/held-orders', [PosController::class, 'heldOrders'])->middleware('tenant.permission:pos.sale.create')->name('pos.held-orders.index');
    Route::post('/pos/held-orders', [PosController::class, 'storeHeldOrder'])->middleware('tenant.permission:pos.sale.create')->name('pos.held-orders.store');
    Route::get('/pos/held-orders/{heldOrder}', [PosController::class, 'showHeldOrder'])->middleware('tenant.permission:pos.sale.create')->name('pos.held-orders.show');
    Route::delete('/pos/held-orders/{heldOrder}', [PosController::class, 'cancelHeldOrder'])->middleware('tenant.permission:pos.sale.create')->name('pos.held-orders.cancel');
    Route::post('/pos/mpesa/stk-push', [PosController::class, 'initiateMpesaStkPush'])->middleware(['tenant.permission:pos.sale.create', 'throttle:mpesa-stk'])->name('pos.mpesa.stk-push');
    Route::post('/pos/mpesa/module-stk-push', [PosController::class, 'initiateModuleMpesaStkPush'])->middleware(['tenant.permission:pos.sale.create', 'throttle:mpesa-stk'])->name('pos.mpesa.module-stk-push');
    Route::get('/pos/mpesa/transactions/{transaction}/status', [PosController::class, 'mpesaStkStatus'])->middleware('tenant.permission:pos.sale.create')->name('pos.mpesa.status');
    Route::post('/pos/mpesa/fetch', [PosController::class, 'fetchMpesaPayment'])->middleware(['tenant.permission:pos.sale.create', 'throttle:30,1'])->name('pos.mpesa.fetch');
    Route::get('/pos/receipt/{sale}', [PosController::class, 'receipt'])->middleware('tenant.permission:pos.sales.view')->name('pos.receipt');
    Route::get('/pos/sales', [PosController::class, 'sales'])->middleware('tenant.permission:pos.sales.view|print.view|printing.view')->name('pos.sales');
    Route::post('/pos/sales/{sale}/void', [PosController::class, 'voidSale'])->middleware(['tenant.permission:pos.sale.void', 'tenant.step-up'])->name('pos.void');

    // Industry-Specific POS Terminal Operations
    Route::post('/pos/parcels/intake', [PosController::class, 'processParcelIntake'])->middleware(['tenant.permission:pos.sale.create', 'module.enabled:parcel-delivery'])->name('pos.parcels.intake');
    Route::get('/pos/parcels/{parcel}/waybill', [PosController::class, 'waybill'])->middleware(['tenant.permission:pos.sales.view', 'module.enabled:parcel-delivery'])->name('pos.waybill');
    Route::post('/pos/gym/action', [PosController::class, 'processGymAction'])->middleware(['tenant.permission:pos.sale.create', 'module.enabled:gym'])->name('pos.gym.action');
    Route::get('/pos/gym/slip/{payment}', [PosController::class, 'gymSlip'])->middleware(['tenant.permission:pos.sales.view', 'module.enabled:gym'])->name('pos.gym-slip');
    Route::post('/pos/fleet/dispatch', [PosController::class, 'processFleetDispatch'])->middleware(['tenant.permission:pos.sale.create', 'module.enabled:fleet'])->name('pos.fleet.dispatch');
    Route::get('/pos/fleet/slip/{booking}', [PosController::class, 'fleetSlip'])->middleware(['tenant.permission:pos.sales.view', 'module.enabled:fleet'])->name('pos.fleet-slip');
    Route::post('/pos/garage/intake', [PosController::class, 'processGarageIntake'])->middleware(['tenant.permission:pos.sale.create', 'module.enabled:garage'])->name('pos.garage.intake');
    Route::get('/pos/garage/slip/{jobCard}', [PosController::class, 'garageSlip'])->middleware(['tenant.permission:pos.sales.view', 'module.enabled:garage'])->name('pos.garage-slip');

    // Cashier Shifts
    Route::get('/shifts', [CashierShiftController::class, 'index'])->middleware('tenant.permission:shifts.view')->name('shifts.index');
    Route::get('/shifts/my-shift', [CashierShiftController::class, 'myShift'])->name('shifts.my-shift');
    Route::get('/shifts/create', [CashierShiftController::class, 'create'])->middleware('tenant.permission:shifts.manage')->name('shifts.create');
    Route::post('/shifts', [CashierShiftController::class, 'store'])->middleware('tenant.permission:shifts.manage')->name('shifts.store');
    Route::get('/shifts/{shift}', [CashierShiftController::class, 'show'])->middleware('tenant.permission:shifts.view')->name('shifts.show');
    Route::get('/shifts/{shift}/z-report', [CashierShiftController::class, 'printZReport'])->middleware('tenant.permission:shifts.view')->name('shifts.z-report');
    Route::post('/shifts/{shift}/cash-movement', [CashierShiftController::class, 'cashMovement'])->middleware('tenant.permission:shifts.manage')->name('shifts.cash-movement');
    Route::post('/shifts/{shift}/close', [CashierShiftController::class, 'close'])->middleware('tenant.permission:shifts.manage')->name('shifts.close');

    // Inventory Stock & Movements
    Route::get('/inventory', [InventoryController::class, 'index'])->middleware('tenant.permission:inventory.view')->name('inventory.index');
    Route::get('/inventory/products/create', [InventoryController::class, 'createProduct'])->middleware('tenant.permission:inventory.receive')->name('inventory.products.create');
    Route::post('/inventory/products', [InventoryController::class, 'storeProduct'])->middleware('tenant.permission:inventory.receive')->name('inventory.products.store');
    Route::get('/inventory/products/{product}/edit', [InventoryController::class, 'editProduct'])->middleware('tenant.permission:inventory.receive')->name('inventory.products.edit');
    Route::put('/inventory/products/{product}', [InventoryController::class, 'updateProduct'])->middleware('tenant.permission:inventory.receive')->name('inventory.products.update');
    Route::get('/inventory/adjust', [InventoryController::class, 'adjustForm'])->middleware('tenant.permission:inventory.adjust')->name('inventory.adjust');
    Route::post('/inventory/adjust', [InventoryController::class, 'adjust'])->middleware('tenant.permission:inventory.adjust')->name('inventory.adjust.store');
    Route::get('/inventory/receive', [InventoryController::class, 'receiveForm'])->middleware('tenant.permission:inventory.receive')->name('inventory.receive');
    Route::post('/inventory/receive', [InventoryController::class, 'receive'])->middleware('tenant.permission:inventory.receive')->name('inventory.receive.store');
    Route::get('/inventory/movements', [InventoryController::class, 'movements'])->middleware('tenant.permission:inventory.view')->name('inventory.movements');
    Route::prefix('audit-issues')->name('audit-issues.')->middleware('tenant.permission:users.manage')->group(function (): void {
        Route::get('/', [TenantAuditIssueController::class, 'index'])->name('index');
        Route::get('/{auditIssue}', [TenantAuditIssueController::class, 'show'])->whereNumber('auditIssue')->name('show');
        Route::post('/{auditIssue}/investigate', [TenantAuditIssueController::class, 'investigate'])->whereNumber('auditIssue')->name('investigate');
        Route::post('/{auditIssue}/resolve', [TenantAuditIssueController::class, 'resolve'])->whereNumber('auditIssue')->name('resolve');
        Route::post('/{auditIssue}/correction', [TenantAuditIssueController::class, 'applyCorrection'])->middleware('tenant.permission:inventory.adjust')->whereNumber('auditIssue')->name('correction.apply');
        Route::post('/{auditIssue}/correction/approve', [TenantAuditIssueController::class, 'approveCorrection'])->middleware('tenant.permission:inventory.adjust')->whereNumber('auditIssue')->name('correction.approve');
    });

    // Recipes & Bills of Materials
    Route::prefix('inventory/recipes')->name('inventory.recipes.')->group(function (): void {
        Route::get('/', [RecipeController::class, 'index'])->middleware('tenant.permission:inventory.view')->name('index');
        Route::get('/create', [RecipeController::class, 'create'])->middleware('tenant.permission:inventory.receive|inventory.adjust|catalog.products.manage')->name('create');
        Route::post('/', [RecipeController::class, 'store'])->middleware('tenant.permission:inventory.receive|inventory.adjust|catalog.products.manage')->name('store');
        Route::post('/preview-cost', [RecipeController::class, 'previewCost'])->middleware('tenant.permission:inventory.view')->name('preview-cost');
        Route::get('/{recipe}', [RecipeController::class, 'show'])->middleware('tenant.permission:inventory.view')->name('show');
        Route::get('/{recipe}/edit', [RecipeController::class, 'edit'])->middleware('tenant.permission:inventory.receive|inventory.adjust|catalog.products.manage')->name('edit');
        Route::post('/{recipe}/versions', [RecipeController::class, 'storeVersion'])->middleware('tenant.permission:inventory.receive|inventory.adjust|catalog.products.manage')->name('versions.store');
        Route::post('/{recipe}/versions/{version}/activate', [RecipeController::class, 'activateVersion'])->middleware('tenant.permission:inventory.receive|inventory.adjust|catalog.products.manage')->name('versions.activate');
    });

    // Financial Ledgers & Double-Entry Accounting
    Route::prefix('accounting')->name('accounting.')->middleware('tenant.permission:accounting.view')->group(function (): void {
        Route::resource('accounts', ChartOfAccountsController::class)->only(['index', 'create', 'store']);
        Route::resource('journals', JournalEntryController::class)->only(['index', 'create', 'store', 'show']);
        Route::resource('expenses', ExpenseController::class)->only(['index', 'create', 'store']);
        Route::get('/reports/trial-balance', [AccountingReportController::class, 'trialBalance'])->name('reports.trial-balance');
        Route::get('/reports/profit-loss', [AccountingReportController::class, 'profitLoss'])->name('reports.profit-loss');
        Route::get('/reports/balance-sheet', [AccountingReportController::class, 'balanceSheet'])->name('reports.balance-sheet');
        Route::get('/reports/general-ledger', [AccountingReportController::class, 'generalLedger'])->name('reports.general-ledger');
    });

    // Restaurant and hotel/lodging floor tables
    Route::middleware('tenant.industry:restaurant,hotel,bar')->group(function (): void {
        Route::get('/tables', [TableController::class, 'index'])->middleware('tenant.permission:pos.sale.create')->name('tables.index');
        Route::post('/tables', [TableController::class, 'store'])->middleware('tenant.permission:users.manage')->name('tables.store');
        Route::patch('/tables/{table}/status', [TableController::class, 'updateStatus'])->middleware('tenant.permission:pos.sale.create')->name('tables.status');
        Route::delete('/tables/{table}', [TableController::class, 'destroy'])->middleware(['tenant.permission:users.manage', 'tenant.step-up'])->name('tables.destroy');
    });

    // M-Pesa Credential Vault
    Route::middleware('tenant.permission:users.manage')->group(function (): void {
        Route::get('/mpesa', [MpesaCredentialController::class, 'index'])->name('mpesa.index');
        Route::get('/mpesa/create', [MpesaCredentialController::class, 'create'])->name('mpesa.create');
        Route::post('/mpesa', [MpesaCredentialController::class, 'store'])->middleware('tenant.step-up')->name('mpesa.store');
        Route::get('/mpesa/{mpesaCredential}/edit', [MpesaCredentialController::class, 'edit'])->name('mpesa.edit');
        Route::put('/mpesa/{mpesaCredential}', [MpesaCredentialController::class, 'update'])->middleware('tenant.step-up')->name('mpesa.update');
        Route::delete('/mpesa/{mpesaCredential}', [MpesaCredentialController::class, 'destroy'])->middleware('tenant.step-up')->name('mpesa.destroy');
        Route::post('/mpesa/{mpesaCredential}/test', [MpesaCredentialController::class, 'testConnection'])->name('mpesa.test')->middleware('throttle:5,1');

        // Self-service Subscription & Billing
        Route::get('/subscription', [TenantSubscriptionController::class, 'index'])->name('subscription.index');
        Route::get('/subscription/invoices/{invoice}', [TenantSubscriptionController::class, 'showInvoice'])->name('subscription.invoices.show');
        Route::post('/subscription/pay', [TenantSubscriptionController::class, 'pay'])->middleware('tenant.step-up')->name('subscription.pay');
    });

    // Gym & Fitness Studio
    Route::middleware('module.enabled:gym')->prefix('gym')->name('gym.')->group(function (): void {
        Route::get('/', [GymController::class, 'index'])->middleware('tenant.permission:gym.view')->name('index');
        Route::middleware('tenant.permission:gym.member.manage')->group(function (): void {
            Route::get('/members', [GymController::class, 'members'])->name('members');
            Route::get('/members/create', [GymController::class, 'createMember'])->name('members.create');
            Route::post('/members', [GymController::class, 'storeMember'])->name('members.store');
            Route::get('/members/{member}/edit', [GymController::class, 'editMember'])->name('members.edit');
            Route::put('/members/{member}', [GymController::class, 'updateMember'])->name('members.update');
        });
        Route::middleware('tenant.permission:gym.subscription.manage')->group(function (): void {
            Route::get('/plans', [GymController::class, 'plans'])->name('plans');
            Route::get('/plans/create', [GymController::class, 'createPlan'])->name('plans.create');
            Route::post('/plans', [GymController::class, 'storePlan'])->name('plans.store');
            Route::get('/subscriptions', [GymController::class, 'subscriptions'])->name('subscriptions');
            Route::get('/subscriptions/create', [GymController::class, 'createSubscription'])->name('subscriptions.create');
            Route::post('/subscriptions', [GymController::class, 'storeSubscription'])->name('subscriptions.store');
            Route::post('/subscriptions/mpesa-stk-push', [GymController::class, 'initiateCreateMpesaStkPush'])->middleware('throttle:mpesa-stk')->name('subscriptions.create.mpesa.stk-push');
            Route::post('/subscriptions/{subscription}/freeze', [GymController::class, 'freezeSubscription'])->name('subscriptions.freeze');
            Route::post('/subscriptions/{subscription}/unfreeze', [GymController::class, 'unfreezeSubscription'])->name('subscriptions.unfreeze');
            Route::post('/subscriptions/{subscription}/renew', [GymController::class, 'renewSubscription'])->name('subscriptions.renew');
            Route::post('/subscriptions/{subscription}/mpesa-stk-push', [GymController::class, 'initiateRenewalMpesaStkPush'])->middleware('throttle:mpesa-stk')->name('subscriptions.mpesa.stk-push');
            Route::get('/subscriptions/mpesa/transactions/{transaction}/status', [GymController::class, 'renewalMpesaStkStatus'])->name('subscriptions.mpesa.status');
        });
        Route::middleware('tenant.permission:gym.checkin.manage')->group(function (): void {
            Route::get('/checkin', [GymController::class, 'checkin'])->name('checkin');
            Route::post('/checkin', [GymController::class, 'processCheckin'])->name('checkin.store');
        });
        Route::middleware('tenant.permission:gym.class.manage')->group(function (): void {
            Route::get('/classes', [GymController::class, 'classes'])->name('classes');
            Route::get('/classes/create', [GymController::class, 'createClass'])->name('classes.create');
            Route::post('/classes', [GymController::class, 'storeClass'])->name('classes.store');
            Route::post('/classes/book', [GymController::class, 'bookClass'])->name('classes.book');
            Route::post('/bookings/{booking}/attend', [GymController::class, 'markAttendance'])->name('classes.attend');
        });
        Route::middleware('tenant.permission:gym.trainer.manage')->group(function (): void {
            Route::get('/trainers', [GymController::class, 'trainers'])->name('trainers');
            Route::get('/trainers/create', [GymController::class, 'createTrainer'])->name('trainers.create');
            Route::post('/trainers', [GymController::class, 'storeTrainer'])->name('trainers.store');
        });
    });

    // Printing & Branding
    Route::middleware('module.enabled:printing')->prefix('printing')->name('printing.')->group(function (): void {
        Route::get('/', [PrintingController::class, 'index'])->middleware('tenant.permission:printing.view|print.view')->name('index');
        Route::get('/jobs', [PrintingController::class, 'jobs'])->middleware('tenant.permission:printing.view|print.view')->name('jobs');
        Route::get('/reports', [PrintingController::class, 'reports'])->middleware('tenant.permission:printing.view|print.view')->name('reports');

        Route::middleware('tenant.permission:print.create|print.job.create')->group(function (): void {
            Route::get('/jobs/create', [PrintingController::class, 'createJob'])->name('jobs.create');
            Route::post('/jobs', [PrintingController::class, 'storeJob'])->name('jobs.store');
            Route::post('/jobs/quote', [PrintingController::class, 'quotePreview'])->name('jobs.quote.preview');
        });

        Route::get('/jobs/{job}', [PrintingController::class, 'showJob'])->middleware('tenant.permission:printing.view|print.view')->name('jobs.show');
        Route::get('/jobs/{job}/edit', [PrintingController::class, 'editJob'])->middleware('tenant.permission:print.job.edit|users.manage')->name('jobs.edit');
        Route::put('/jobs/{job}', [PrintingController::class, 'updateJob'])->middleware('tenant.permission:print.job.edit|users.manage')->name('jobs.update');
        Route::delete('/jobs/{job}', [PrintingController::class, 'destroyJob'])->middleware('tenant.permission:print.job.delete|users.manage')->name('jobs.destroy');
        Route::get('/jobs/{job}/payments/{payment}/receipt', [PrintingController::class, 'paymentReceipt'])->middleware('tenant.permission:printing.view|print.view')->name('jobs.payments.receipt');
        Route::post('/jobs/{job}/approve', [PrintingController::class, 'approveJob'])->middleware('tenant.permission:print.approve|print.job.approve')->name('jobs.approve');
        Route::post('/jobs/{job}/start', [PrintingController::class, 'startJob'])->middleware('tenant.permission:print.production')->name('jobs.start');
        Route::post('/jobs/{job}/stage/advance', [PrintingController::class, 'advanceProductionStage'])->middleware('tenant.permission:print.production')->name('jobs.stage.advance');
        Route::post('/jobs/{job}/finishing', [PrintingController::class, 'finishingJob'])->middleware('tenant.permission:print.production')->name('jobs.finishing');
        Route::post('/jobs/{job}/ready', [PrintingController::class, 'readyJob'])->middleware('tenant.permission:print.production')->name('jobs.ready');
        Route::post('/jobs/{job}/hold', [PrintingController::class, 'holdJob'])->middleware('tenant.permission:print.production')->name('jobs.hold');
        Route::post('/jobs/{job}/resume', [PrintingController::class, 'resumeJob'])->middleware('tenant.permission:print.production')->name('jobs.resume');
        Route::post('/jobs/{job}/rework', [PrintingController::class, 'reworkJob'])->middleware('tenant.permission:print.production')->name('jobs.rework');
        Route::post('/jobs/{job}/collect', [PrintingController::class, 'collectJob'])->middleware('tenant.permission:print.complete')->name('jobs.collect');
        Route::post('/jobs/{job}/complete', [PrintingController::class, 'completeJob'])->middleware('tenant.permission:print.complete')->name('jobs.complete');
        Route::post('/jobs/{job}/cancel', [PrintingController::class, 'cancelJob'])->middleware('tenant.permission:print.cancel')->name('jobs.cancel');
        Route::post('/jobs/{job}/payments', [PrintingController::class, 'recordJobPayment'])->middleware('tenant.permission:print.payment.record|print.approve')->name('jobs.payments.store');
        Route::post('/jobs/{job}/mpesa-stk-push', [PrintingController::class, 'initiateJobMpesaStkPush'])->middleware(['tenant.permission:print.payment.record|print.approve', 'throttle:mpesa-stk'])->name('jobs.mpesa.stk-push');
        Route::get('/mpesa/transactions/{transaction}/status', [PrintingController::class, 'jobMpesaStkStatus'])->middleware('tenant.permission:printing.view|print.view')->name('mpesa.status');
        Route::post('/jobs/{job}/items/{item}/override-price', [PrintingController::class, 'overrideItemPrice'])->middleware('tenant.permission:print.override.approve')->name('jobs.items.override-price');

        Route::middleware('tenant.permission:print.manage_clients|print.create')->group(function (): void {
            Route::get('/clients', [PrintingController::class, 'clients'])->name('clients');
            Route::post('/clients', [PrintingController::class, 'storeClient'])->name('clients.store');
        });

        Route::middleware('tenant.permission:print.manage_pricing')->group(function (): void {
            Route::get('/pricing-rules', [PrintingController::class, 'pricingRules'])->name('pricing-rules');
            Route::post('/pricing-rules', [PrintingController::class, 'storePricingRule'])->middleware('tenant.step-up')->name('pricing-rules.store');
            Route::delete('/pricing-rules/{rule}', [PrintingController::class, 'deletePricingRule'])->middleware('tenant.step-up')->name('pricing-rules.destroy');
            Route::post('/design-rates', [PrintingController::class, 'storeDesignRate'])->middleware('tenant.step-up')->name('design-rates.store');
            Route::delete('/design-rates/{rate}', [PrintingController::class, 'deleteDesignRate'])->middleware('tenant.step-up')->name('design-rates.destroy');
        });

        Route::middleware('tenant.permission:print.material.manage')->group(function (): void {
            Route::get('/materials', [PrintingController::class, 'materials'])->name('materials');
            Route::get('/materials/create', fn () => redirect()->route('tenant.inventory.index'))->name('materials.create');
        });
    });

    // Agrovet Operations
    Route::middleware('module.enabled:agrovet')->prefix('agrovet')->name('agrovet.')->group(function (): void {
        Route::get('/', [AgrovetController::class, 'index'])->middleware('tenant.permission:agrovet.view')->name('index');
        Route::middleware('tenant.permission:agrovet.product.manage')->group(function (): void {
            Route::get('/products', [AgrovetController::class, 'products'])->name('products');
            Route::get('/products/create', fn () => redirect()->route('tenant.inventory.index'))->name('products.create');
        });
        Route::middleware('tenant.permission:agrovet.customer.manage')->group(function (): void {
            Route::get('/customers', [AgrovetController::class, 'customers'])->name('customers');
            Route::get('/customers/create', [AgrovetController::class, 'createCustomer'])->name('customers.create');
            Route::post('/customers', [AgrovetController::class, 'storeCustomer'])->name('customers.store');
        });
        Route::middleware('tenant.permission:agrovet.credit.grant')->group(function (): void {
            Route::get('/customers/{customer}/ledger', [AgrovetController::class, 'creditLedger'])->name('credit-ledger');
        });
        Route::post('/credit/repay', [AgrovetController::class, 'repayCredit'])->middleware('tenant.permission:agrovet.credit.approve')->name('credit.repay');
        Route::middleware('tenant.permission:agrovet.purchase.manage')->group(function (): void {
            Route::get('/purchases', [AgrovetController::class, 'purchases'])->name('purchases');
            Route::get('/purchases/create', [AgrovetController::class, 'createPurchase'])->name('purchases.create');
            Route::post('/purchases', [AgrovetController::class, 'storePurchase'])->name('purchases.store');
        });
        Route::middleware('tenant.permission:agrovet.sales.manage')->group(function (): void {
            Route::get('/sales', [AgrovetController::class, 'sales'])->name('sales');
            Route::get('/sales/create', [AgrovetController::class, 'createSale'])->name('sales.create');
            Route::post('/sales', [AgrovetController::class, 'storeSale'])->name('sales.store');
        });
    });

    // Auto Garage & Repair Shop
    Route::middleware('module.enabled:garage')->prefix('garage')->name('garage.')->group(function (): void {
        Route::get('/', [GarageController::class, 'index'])->middleware('tenant.permission:garage.view')->name('index');
        Route::middleware('tenant.permission:garage.job.manage')->group(function (): void {
            Route::get('/jobs', [GarageController::class, 'jobs'])->name('jobs');
            Route::get('/jobs/create', [GarageController::class, 'createJob'])->name('jobs.create');
            Route::post('/jobs', [GarageController::class, 'storeJob'])->name('jobs.store');
            Route::get('/jobs/{jobCard}', [GarageController::class, 'showJob'])->name('jobs.show');
            Route::post('/jobs/{jobCard}/advance', [GarageController::class, 'advanceStatus'])->name('jobs.advance');
        });
        Route::post('/jobs/{jobCard}/estimate', [GarageController::class, 'storeEstimate'])->middleware('tenant.permission:garage.job.manage')->name('estimates.store');
        Route::post('/jobs/{jobCard}/estimate/approve', [GarageController::class, 'approveEstimate'])->middleware('tenant.permission:garage.estimate.approve')->name('estimates.approve');
        Route::post('/jobs/{jobCard}/consume-part', [GarageController::class, 'consumePart'])->middleware('tenant.permission:garage.part.manage')->name('parts.consume');
        Route::post('/jobs/{jobCard}/payment', [GarageController::class, 'recordPayment'])->middleware('tenant.permission:garage.payment.record')->name('payments.store');
        Route::middleware('tenant.permission:garage.vehicle.manage')->group(function (): void {
            Route::get('/vehicles/{vehicle}/history', [GarageController::class, 'vehicleHistory'])->name('vehicles.history');
            Route::get('/vehicles/create', [GarageController::class, 'createVehicle'])->name('vehicles.create');
            Route::post('/vehicles', [GarageController::class, 'storeVehicle'])->name('vehicles.store');
        });
        Route::middleware('tenant.permission:garage.customer.manage')->group(function (): void {
            Route::get('/customers', [GarageController::class, 'customers'])->name('customers');
            Route::get('/customers/create', [GarageController::class, 'createCustomer'])->name('customers.create');
            Route::post('/customers', [GarageController::class, 'storeCustomer'])->name('customers.store');
        });
        Route::middleware('tenant.permission:garage.part.manage')->group(function (): void {
            Route::get('/parts', [GarageController::class, 'parts'])->name('parts');
            Route::get('/parts/create', fn () => redirect()->route('tenant.inventory.index'))->name('parts.create');
        });
        Route::middleware('tenant.permission:garage.mechanic.manage')->group(function (): void {
            Route::get('/mechanics', [GarageController::class, 'mechanics'])->name('mechanics');
            Route::get('/mechanics/create', [GarageController::class, 'createMechanic'])->name('mechanics.create');
            Route::post('/mechanics', [GarageController::class, 'storeMechanic'])->name('mechanics.store');
        });
    });

    // Fleet & Car Hire
    Route::middleware('module.enabled:fleet')->prefix('fleet')->name('fleet.')->group(function (): void {
        Route::get('/', [FleetController::class, 'index'])->middleware('tenant.permission:fleet.view')->name('index');
        Route::middleware('tenant.permission:fleet.vehicle.manage')->group(function (): void {
            Route::get('/vehicles', [FleetController::class, 'vehicles'])->name('vehicles');
            Route::get('/vehicles/create', [FleetController::class, 'createVehicle'])->name('vehicles.create');
            Route::post('/vehicles', [FleetController::class, 'storeVehicle'])->name('vehicles.store');
        });
        Route::middleware('tenant.permission:fleet.booking.manage')->group(function (): void {
            Route::get('/bookings', [FleetController::class, 'bookings'])->name('bookings');
            Route::get('/bookings/create', [FleetController::class, 'createBooking'])->name('bookings.create');
            Route::post('/bookings', [FleetController::class, 'storeBooking'])->name('bookings.store');
            Route::post('/bookings/{booking}/complete', [FleetController::class, 'completeBooking'])->name('bookings.complete');
            Route::get('/customers', [FleetController::class, 'customers'])->name('customers');
            Route::get('/customers/create', [FleetController::class, 'createCustomer'])->name('customers.create');
            Route::post('/customers', [FleetController::class, 'storeCustomer'])->name('customers.store');
            Route::get('/drivers', [FleetController::class, 'drivers'])->name('drivers');
            Route::get('/drivers/create', [FleetController::class, 'createDriver'])->name('drivers.create');
            Route::post('/drivers', [FleetController::class, 'storeDriver'])->name('drivers.store');
        });
        Route::middleware('tenant.permission:fleet.payment.manage')->group(function (): void {
            Route::post('/bookings/{booking}/payment', [FleetController::class, 'recordPayment'])->name('bookings.payment');
            Route::post('/bookings/{booking}/refund-deposit', [FleetController::class, 'refundDeposit'])->name('bookings.refund-deposit');
        });
        Route::post('/bookings/{booking}/inspection', [FleetController::class, 'storeInspection'])->middleware('tenant.permission:fleet.inspection.manage')->name('bookings.inspection');
        Route::middleware('tenant.permission:fleet.maintenance.manage')->group(function (): void {
            Route::get('/maintenance', [FleetController::class, 'maintenance'])->name('maintenance');
            Route::post('/maintenance', [FleetController::class, 'logMaintenance'])->name('maintenance.store');
            Route::post('/maintenance/{maintenance}/complete', [FleetController::class, 'completeMaintenance'])->name('maintenance.complete');
        });
    });

    // Parcel intake, office handoffs, and delivery
    Route::middleware('module.enabled:parcel-delivery')->prefix('parcels')->name('parcels.')->group(function (): void {
        Route::get('/', [ParcelController::class, 'index'])->middleware('tenant.permission:parcel.view')->name('index');
        Route::get('/create', [ParcelController::class, 'create'])->middleware('tenant.permission:parcel.receive')->name('create');
        Route::post('/', [ParcelController::class, 'store'])->middleware('tenant.permission:parcel.receive')->name('store');
        Route::get('/{parcel}', [ParcelController::class, 'show'])->middleware('tenant.permission:parcel.view')->name('show');
        Route::post('/{parcel}/dispatch', [ParcelController::class, 'dispatch'])->middleware('tenant.permission:parcel.dispatch')->name('dispatch');
        Route::post('/{parcel}/receive-destination', [ParcelController::class, 'receiveAtDestination'])->middleware('tenant.permission:parcel.receive')->name('receive-destination');
        Route::post('/{parcel}/deliver', [ParcelController::class, 'deliver'])->middleware('tenant.permission:parcel.deliver')->name('deliver');
    });
});
