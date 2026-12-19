<?php

use App\Http\Controllers\Admin\AlertSourceController;
use App\Http\Controllers\Admin\ClientController as AdminClientController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\AlertController;
use App\Http\Controllers\AlertTriageController;
use App\Http\Controllers\AlertUploadController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\CaseController;
use App\Http\Controllers\CaseEvidenceController;
use App\Http\Controllers\CaseReviewController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\ClosedCaseController;
use App\Http\Controllers\CorrelationRuleController;
use App\Http\Controllers\DashboardClientFilterController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ExtendSessionController;
use App\Http\Controllers\IncidentController;
use App\Http\Controllers\PortalController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ResponseTargetController;
use App\Http\Controllers\SecurityController;
use App\Http\Controllers\WhitelistController;
use Illuminate\Support\Facades\Route;

// No public home page: guests go to sign-in, signed-in users to their dashboard.
Route::get('/', fn () => redirect()->route(auth()->check() ? 'dashboard' : 'login'));

// Every signed-in page passes these checks, in this order:
//   auth           -> signed in
//   account.usable -> not locked or deactivated (Task 5)
//   security.setup -> temporary password changed, 2FA set up where required (Task 6)
Route::middleware(['auth', 'account.usable'])->group(function () {
    // The one page an unfinished account is allowed to open.
    Route::get('/security', [SecurityController::class, 'edit'])->name('security.edit');

    Route::middleware('security.setup')->group(function () {
        // A missing id gives the same 403 as an existing one, so admin URLs don't reveal which ids exist.
        $forbidMissing = fn () => abort(403);

        Route::get('/dashboard', DashboardController::class)->name('dashboard');
        // "Stay signed in" on the idle warning. Pressed by the user, never called on a timer.
        Route::post('/session/extend', ExtendSessionController::class)->name('session.extend');
        // "Client: All" chip (D-6): narrows the dashboard to one visible client. All-client roles only (checked in the request).
        Route::post('/dashboard/client-filter', DashboardClientFilterController::class)
            ->middleware('can:dashboard.internal')->name('dashboard.client-filter');

        // Client portal (wireframe 17, FR-14). The viewer's landing page is /dashboard (?case=id opens a case).
        // Comments only work while the Super Admin has them switched on (checked in the request and the service).
        Route::get('/portal/reports', [PortalController::class, 'reports'])->middleware('can:portal.monthly_report')->name('portal.reports');
        Route::get('/portal/reports/{id}/download', [ReportController::class, 'download'])->middleware('can:portal.monthly_report')->name('portal.reports.download');
        Route::post('/portal/cases/{id}/comments', [PortalController::class, 'comment'])
            ->middleware(['can:portal.comment', 'throttle:portal-comment'])->name('portal.comments.store');

        // System Settings (wireframe 18, NFR-7). Super Admin only. Every change needs a reason and is logged.
        Route::middleware('can:settings.manage')->prefix('admin/settings')->name('settings.')
            ->controller(SettingsController::class)->group(function () {
                Route::get('/', 'edit')->name('edit');
                Route::put('/retention', 'retention')->name('retention');
                Route::put('/client-portal', 'portal')->name('portal');
            });

        // FR-14 reference pattern: scoped lookup, same 403 for missing and foreign records.
        Route::get('/clients/{id}', [ClientController::class, 'show'])->name('clients.show');

        // Users & Roles (wireframe 14). Super Admin only: Table 3.2 users.manage.
        Route::middleware('can:users.manage')->prefix('admin/users')->name('admin.users.')
            ->controller(UserController::class)->missing($forbidMissing)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/permissions', 'permissions')->name('permissions');
                Route::get('/create', 'create')->name('create');
                Route::post('/', 'store')->name('store');
                Route::get('/{user}/edit', 'edit')->name('edit');
                Route::put('/{user}', 'update')->name('update');
                Route::post('/{user}/deactivate', 'deactivate')->name('deactivate');
                Route::post('/{user}/reactivate', 'reactivate')->name('reactivate');
                Route::post('/{user}/unlock', 'unlock')->name('unlock');
                Route::post('/{user}/reset-password', 'resetPassword')->name('reset-password');
                Route::post('/{user}/reset-two-factor', 'resetTwoFactor')->name('reset-two-factor');
            });

        // Clients (wireframe 22). Super Admin only: Table 3.2 clients.manage. No delete route (NFR-7).
        Route::middleware('can:clients.manage')->prefix('admin/clients')->name('admin.clients.')
            ->controller(AdminClientController::class)->missing($forbidMissing)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/create', 'create')->name('create');
                Route::post('/', 'store')->name('store');
                Route::get('/{client}/edit', 'edit')->name('edit');
                Route::put('/{client}', 'update')->name('update');
                Route::post('/{client}/deactivate', 'deactivate')->name('deactivate');
                Route::post('/{client}/reactivate', 'reactivate')->name('reactivate');
            });

        // Upload Alert File (Table 3.7): IT Manager and Super Admin. Registered before /alerts/{id}.
        Route::middleware('can:alerts.upload')->prefix('alerts/upload')->name('alerts.upload.')
            ->controller(AlertUploadController::class)->group(function () {
                Route::get('/', 'create')->name('create');
                Route::post('/', 'store')->name('store');
            });

        // Alert Queue and Alert Detail (wireframes 05, 06). Table 3.2 alerts.view; scoped per client (FR-14).
        Route::middleware('can:alerts.view')->group(function () {
            Route::get('/alerts', [AlertController::class, 'index'])->name('alerts.index');
            Route::get('/alerts/{id}', [AlertController::class, 'show'])->name('alerts.show');
        });

        // Analyst triage on an alert (wireframe 06, FR-6). Table 3.7: SOC Analyst, plus IT Manager and Super Admin.
        Route::post('/alerts/{id}/false-positive', [AlertTriageController::class, 'falsePositive'])
            ->middleware('can:alerts.triage')->name('alerts.false-positive');

        // Merge or Split (wireframe 07, FR-6). Viewing follows alerts.view; changes need alerts.triage.
        Route::get('/incidents/{id}', [IncidentController::class, 'show'])->middleware('can:alerts.view')->name('incidents.show');
        Route::middleware('can:alerts.triage')->controller(IncidentController::class)->group(function () {
            Route::post('/incidents/{id}/split', 'split')->name('incidents.split');
            Route::post('/incidents/{id}/move', 'move')->name('incidents.move');
            Route::post('/incidents/{id}/merge', 'merge')->name('incidents.merge');
        });

        // Incident Cases / My Cases (wireframe 10), FR-8. Viewing needs cases.view and is scoped per client;
        // assigning needs cases.assign (IT Manager) and passes the case policy as well.
        // Closed Cases (wireframe 21, Table 3.2): read-only for the Auditor (and Super Admin); the extract
        // also needs audit.export. Registered before /cases/{id} so "closed" is not taken for an id.
        Route::get('/cases/closed', [ClosedCaseController::class, 'index'])->middleware('can:cases.view_closed')->name('cases.closed');
        Route::get('/cases/closed/export', [ClosedCaseController::class, 'export'])->middleware(['can:cases.view_closed', 'can:audit.export'])->name('cases.closed.export');
        Route::get('/cases', [CaseController::class, 'index'])->middleware('can:cases.view')->name('cases.index');
        Route::post('/cases/{id}/assign', [CaseController::class, 'assign'])->middleware('can:cases.assign')->name('cases.assign');

        // Case detail and the analyst's work (wireframe 11), FR-7/FR-8. Viewing and evidence downloads follow
        // cases.view and the case scope; changes need cases.update_assigned and the case policy "work"
        // (the assignee only); printing needs cases.print_own and "printOwn".
        Route::get('/cases/{id}', [CaseController::class, 'show'])->middleware('can:cases.view')->name('cases.show');
        Route::get('/cases/{id}/print', [CaseController::class, 'print'])->middleware('can:cases.print_own')->name('cases.print');
        Route::get('/cases/{id}/evidence/{evidence}', [CaseEvidenceController::class, 'download'])->middleware('can:cases.view')->name('cases.evidence.download');
        Route::middleware('can:cases.update_assigned')->group(function () {
            Route::post('/cases/{id}/acknowledge', [CaseController::class, 'acknowledge'])->name('cases.acknowledge');
            Route::post('/cases/{id}/notes', [CaseController::class, 'addNote'])->name('cases.notes.store');
            Route::post('/cases/{id}/evidence', [CaseEvidenceController::class, 'store'])->name('cases.evidence.store');
            Route::post('/cases/{id}/client-data', [CaseController::class, 'flagClientData'])->name('cases.client-data');
            Route::post('/cases/{id}/resolve', [CaseController::class, 'resolve'])->name('cases.resolve');
        });

        // Client-facing summary (D-1): the assignee or a holder of cases.close, decided by the case policy.
        Route::post('/cases/{id}/client-summary', [CaseController::class, 'clientSummary'])->middleware('can:cases.view')->name('cases.client-summary');

        // IT Manager review (wireframe 12), FR-7/FR-8: close, return, client notification and reopen need
        // cases.close; severity needs cases.change_severity. Each passes the case policy as well.
        Route::middleware('can:cases.close')->group(function () {
            Route::post('/cases/{id}/close', [CaseReviewController::class, 'close'])->name('cases.close');
            Route::post('/cases/{id}/return', [CaseReviewController::class, 'returnToAnalyst'])->name('cases.return');
            Route::post('/cases/{id}/client-notified', [CaseReviewController::class, 'clientNotified'])->name('cases.client-notified');
            Route::post('/cases/{id}/reopen', [CaseReviewController::class, 'reopen'])->name('cases.reopen');
        });
        Route::post('/cases/{id}/severity', [CaseReviewController::class, 'changeSeverity'])->middleware('can:cases.change_severity')->name('cases.severity');

        // Reports (wireframe 16, FR-16): IT Manager and Super Admin (reports.export). Viewers download their own
        // client's monthly report through the portal route above; Report::downloadableBy decides for both.
        Route::middleware('can:reports.export')->prefix('reports')->name('reports.')->controller(ReportController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->middleware('throttle:report-generate')->name('store');
            Route::get('/{id}/download', 'download')->name('download');
        });

        // Alert Sources & Ingestion (wireframe 09). Super Admin only: Table 3.2 sources.manage.
        // Keys can be rotated or revoked; sources are never deleted (their alerts stay linked).
        Route::middleware('can:sources.manage')->prefix('admin/sources')->name('sources.')
            ->controller(AlertSourceController::class)->missing($forbidMissing)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/create', 'create')->name('create');
                Route::post('/', 'store')->name('store');
                Route::post('/{source}/rotate-key', 'rotate')->name('rotate');
                Route::post('/{source}/revoke', 'revoke')->name('revoke');
            });

        // Correlation Rules and Whitelist (wireframe 08). Table 3.7: Super Admin and IT Manager (rules.manage).
        // Changes are POST/PUT with a reason; whitelist entries are removed with a flag, never deleted.
        Route::middleware('can:rules.manage')->prefix('rules')->name('rules.')->group(function () {
            Route::get('/', [CorrelationRuleController::class, 'index'])->name('index');
            Route::get('/history', [CorrelationRuleController::class, 'history'])->name('history');
            Route::get('/whitelist', [WhitelistController::class, 'index'])->name('whitelist');
            Route::post('/whitelist', [WhitelistController::class, 'store'])->name('whitelist.store');
            Route::post('/whitelist/{id}/remove', [WhitelistController::class, 'remove'])->name('whitelist.remove');
            Route::put('/{code}', [CorrelationRuleController::class, 'update'])->whereIn('code', ['R1', 'R2', 'R3', 'R4'])->name('update');
            Route::post('/{code}/toggle', [CorrelationRuleController::class, 'toggle'])->whereIn('code', ['R1', 'R2', 'R3', 'R4'])->name('toggle');
        });

        // Response Targets (wireframe 13), FR-9. Super Admin only (targets.manage). Overrides are
        // removed with a POST and a reason; the activity log keeps the old values.
        Route::middleware('can:targets.manage')->prefix('admin/targets')->name('targets.')
            ->controller(ResponseTargetController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::put('/', 'update')->name('update');
                Route::post('/overrides', 'storeOverride')->name('overrides.store');
                Route::post('/overrides/{id}/remove', 'removeOverride')->name('overrides.remove');
            });

        // Activity log (wireframe 15). Read-only: GET only, no route edits or deletes a row.
        Route::get('/audit', [AuditLogController::class, 'index'])->middleware('can:audit.view')->name('audit.index');
        Route::get('/audit/cases', [AuditLogController::class, 'cases'])->middleware('can:audit.view')->name('audit.cases');
        Route::get('/audit/export', [AuditLogController::class, 'export'])->middleware('can:audit.export')->name('audit.export');
    });
});
