<?php
/** @var App\Core\Router $router */

use App\Controllers as C;
use App\Core\Response;

// ---------- Guest ----------
$router->get('/', fn() => Response::redirect(App\Core\Auth::check() ? App\Core\Auth::homeUrl() : '/login'));
$router->get('/login', [C\AuthController::class, 'loginForm'], ['guest']);
$router->post('/login', [C\AuthController::class, 'login'], ['guest']);
$router->get('/login/otp', [C\AuthController::class, 'otpForm'], ['guest']);
$router->post('/login/otp', [C\AuthController::class, 'otpVerify'], ['guest']);
$router->get('/forgot-password', [C\AuthController::class, 'forgotForm'], ['guest']);
$router->post('/forgot-password', [C\AuthController::class, 'forgot'], ['guest']);
$router->get('/reset-password/{token}', [C\AuthController::class, 'resetForm'], ['guest']);
$router->post('/reset-password/{token}', [C\AuthController::class, 'reset'], ['guest']);
$router->get('/cron/run', [C\CronController::class, 'web'], ['nocsrf']);
$router->post('/deploy/migrate', [C\DeployController::class, 'migrate'], ['nocsrf']);

// ---------- Any signed-in user ----------
$router->group('', ['auth'], function ($r) {
    $r->post('/logout', [C\AuthController::class, 'logout']);
    $r->get('/account', [C\AccountController::class, 'index']);
    $r->get('/account/password', [C\AccountController::class, 'passwordForm']);
    $r->post('/account/password', [C\AccountController::class, 'password']);
    $r->post('/account/otp', [C\AccountController::class, 'otp']);
    $r->post('/account/sessions/revoke', [C\AccountController::class, 'revokeSessions']);
    $r->post('/account/theme', [C\AccountController::class, 'theme']);
    $r->post('/account/branch-filter', [C\AccountController::class, 'branchFilter']);
    $r->get('/account/notifications', [C\AccountController::class, 'notificationsForm']);
    $r->post('/account/notifications', [C\AccountController::class, 'notifications']);
    $r->get('/notifications', [C\NotificationController::class, 'index']);
    $r->get('/notifications/feed', [C\NotificationController::class, 'feed']);
    $r->post('/notifications/read-all', [C\NotificationController::class, 'readAll']);
    $r->get('/notifications/{id}/open', [C\NotificationController::class, 'open']);
});

// ---------- Partner portals (DSA / dealer) ----------
$router->group('/partner', ['auth'], function ($r) {
    $r->get('/dsa', [C\Portal\PartnerPortalController::class, 'home'], ['portal:dsa']);
    $r->get('/dealer', [C\Portal\PartnerPortalController::class, 'home'], ['portal:dealer']);
    $r->get('/leads', [C\Portal\PartnerPortalController::class, 'leads']);
    $r->get('/leads/create', [C\Portal\PartnerPortalController::class, 'createLead']);
    $r->post('/leads', [C\Portal\PartnerPortalController::class, 'storeLead']);
    $r->get('/leads/{id}', [C\Portal\PartnerPortalController::class, 'showLead']);
    $r->post('/leads/{id}/documents', [C\Portal\PartnerPortalController::class, 'uploadDocument']);
    $r->get('/applications', [C\Portal\PartnerPortalController::class, 'applications']);
    $r->get('/applications/{id}', [C\Portal\PartnerPortalController::class, 'showApplication']);
    $r->get('/commissions', [C\Portal\PartnerPortalController::class, 'commissions']);
    $r->get('/payouts', [C\Portal\PartnerPortalController::class, 'payouts']);
    $r->get('/payouts/{id}/statement', [C\Portal\PartnerPortalController::class, 'payoutStatement']);
    $r->get('/statement', [C\Portal\PartnerPortalController::class, 'statement']);
    $r->get('/profile', [C\Portal\PartnerPortalController::class, 'profile']);
});

// ---------- Staff application ----------
$router->group('', ['auth', 'portal:staff'], function ($r) {
    $r->get('/dashboard', [C\DashboardController::class, 'index'], ['perm:dashboard.view']);
    $r->get('/search', [C\SearchController::class, 'index']);
    $r->get('/news', [C\NewsController::class, 'index']);
    $r->get('/news/{id}', [C\NewsController::class, 'show']);
    $r->get('/policies', [C\NewsController::class, 'policies']);
    $r->get('/policies/{id}/download', [C\NewsController::class, 'policyFile']);
    $r->get('/organization', [C\SettingsController::class, 'organization'], ['perm:organization.view']);

    // Self-service
    $r->get('/me', [C\SelfServiceController::class, 'index']);
    $r->get('/me/profile', [C\SelfServiceController::class, 'profile']);
    $r->post('/me/profile', [C\SelfServiceController::class, 'updateProfile']);
    $r->get('/me/attendance', [C\AttendanceController::class, 'mine']);
    $r->post('/me/attendance/check-in', [C\AttendanceController::class, 'checkIn']);
    $r->post('/me/attendance/check-out', [C\AttendanceController::class, 'checkOut']);
    $r->post('/me/attendance/break', [C\AttendanceController::class, 'toggleBreak']);
    $r->post('/me/attendance/correction', [C\AttendanceController::class, 'requestCorrection']);
    $r->post('/me/shift-request', [C\ShiftController::class, 'requestChange']);
    $r->get('/me/leave', [C\LeaveController::class, 'mine']);
    $r->get('/me/leave/apply', [C\LeaveController::class, 'applyForm']);
    $r->post('/me/leave/apply', [C\LeaveController::class, 'apply']);
    $r->post('/me/leave/{id}/cancel', [C\LeaveController::class, 'cancel']);
    $r->get('/me/payslips', [C\PayrollController::class, 'mine']);
    $r->get('/me/documents', [C\SelfServiceController::class, 'documents']);
    $r->get('/me/performance', [C\PerformanceController::class, 'mine']);

    // Employees
    $r->get('/employees', [C\EmployeeController::class, 'index'], ['perm:employees.view']);
    $r->get('/employees/export', [C\EmployeeController::class, 'export'], ['perm:employees.export']);
    $r->get('/employees/org-chart', [C\EmployeeController::class, 'orgChart'], ['perm:employees.view']);
    $r->get('/employees/create', [C\EmployeeController::class, 'create'], ['perm:employees.create']);
    $r->post('/employees', [C\EmployeeController::class, 'store'], ['perm:employees.create']);
    $r->get('/employees/{id}', [C\EmployeeController::class, 'show']);
    $r->get('/employees/{id}/edit', [C\EmployeeController::class, 'edit'], ['perm:employees.edit']);
    $r->post('/employees/{id}', [C\EmployeeController::class, 'update'], ['perm:employees.edit']);
    $r->post('/employees/{id}/delete', [C\EmployeeController::class, 'destroy'], ['perm:employees.delete']);
    $r->post('/employees/{id}/lifecycle', [C\EmployeeController::class, 'lifecycle'], ['perm:employees.lifecycle']);
    $r->post('/employees/{id}/login', [C\EmployeeController::class, 'createLogin'], ['perm:users.create']);
    $r->post('/employees/{id}/link-login', [C\EmployeeController::class, 'linkLogin'], ['perm:users.create']);
    $r->post('/employees/{id}/onboarding/{item_id}', [C\EmployeeController::class, 'onboarding'], ['perm:employees.edit']);
    $r->post('/employees/{id}/qualifications', [C\EmployeeController::class, 'addQualification'], ['perm:employees.edit']);
    $r->post('/employees/{id}/experience', [C\EmployeeController::class, 'addExperience'], ['perm:employees.edit']);
    $r->get('/employees/{id}/salary', [C\PayrollController::class, 'salaryForm'], ['perm:payroll.salary']);
    $r->post('/employees/{id}/salary', [C\PayrollController::class, 'saveSalary'], ['perm:payroll.salary']);
    $r->get('/employees/{id}/documents/upload', [C\EmployeeController::class, 'documentForm']);
    $r->post('/employees/{id}/documents', [C\EmployeeController::class, 'uploadDocument']);
    $r->get('/files/photo/{id}', [C\EmployeeController::class, 'photo']);
    $r->get('/employee-documents/{id}/view', [C\EmployeeController::class, 'viewDocument']);
    $r->post('/employee-documents/{id}/verify', [C\EmployeeController::class, 'verifyDocument'], ['perm:employees.documents']);

    // Attendance & shifts
    $r->get('/attendance', [C\AttendanceController::class, 'index'], ['perm:attendance.view']);
    $r->get('/attendance/monthly', [C\AttendanceController::class, 'monthly'], ['perm:attendance.view']);
    $r->get('/attendance/export', [C\AttendanceController::class, 'export'], ['perm:attendance.export']);
    $r->get('/attendance/manual', [C\AttendanceController::class, 'manualForm'], ['perm:attendance.create']);
    $r->post('/attendance/manual', [C\AttendanceController::class, 'manual'], ['perm:attendance.create']);
    $r->get('/attendance/corrections', [C\AttendanceController::class, 'corrections'], ['perm:attendance.view']);
    $r->post('/attendance/corrections/{id}/review', [C\AttendanceController::class, 'reviewCorrection'], ['perm:attendance.approve']);
    $r->get('/shift-assignments', [C\ShiftController::class, 'assignments'], ['perm:shifts.view']);
    $r->get('/shift-assignments/create', [C\ShiftController::class, 'assignForm'], ['perm:shifts.edit']);
    $r->post('/shift-assignments', [C\ShiftController::class, 'assign'], ['perm:shifts.edit']);
    $r->get('/shift-requests', [C\ShiftController::class, 'requests'], ['perm:shifts.view']);
    $r->post('/shift-requests/{id}/review', [C\ShiftController::class, 'review'], ['perm:shifts.approve']);

    // Leave
    $r->get('/leave', [C\LeaveController::class, 'index'], ['perm:leave.view']);
    $r->get('/leave/calendar', [C\LeaveController::class, 'calendar'], ['perm:leave.view']);
    $r->get('/leave/balances', [C\LeaveController::class, 'balances'], ['perm:leave.view']);
    $r->post('/leave/balances/adjust', [C\LeaveController::class, 'adjust'], ['perm:leave.adjust']);
    $r->post('/leave/allocate', [C\LeaveController::class, 'allocate'], ['perm:leave.adjust']);
    $r->get('/leave/export', [C\LeaveController::class, 'export'], ['perm:leave.export']);
    $r->get('/leave/{id}', [C\LeaveController::class, 'show']);
    $r->post('/leave/{id}/review', [C\LeaveController::class, 'review'], ['perm:leave.approve']);
    $r->get('/leave/{id}/attachment', [C\LeaveController::class, 'attachment']);

    // Payroll
    $r->get('/payroll', [C\PayrollController::class, 'index'], ['perm:payroll.view']);
    $r->post('/payroll/generate', [C\PayrollController::class, 'generate'], ['perm:payroll.create']);
    $r->get('/payroll/runs/{id}', [C\PayrollController::class, 'run'], ['perm:payroll.view']);
    $r->post('/payroll/runs/{id}/action', [C\PayrollController::class, 'runAction']);
    $r->get('/payroll/runs/{id}/export', [C\PayrollController::class, 'exportRun'], ['perm:payroll.export']);
    $r->get('/payroll/runs/{id}/bank-statement', [C\PayrollController::class, 'bankStatement'], ['perm:payroll.export']);
    $r->post('/payroll/runs/{id}/payments', [C\PayrollController::class, 'recordPayments'], ['perm:payroll.pay']);
    $r->get('/payroll/{id}', [C\PayrollController::class, 'show']);
    $r->get('/payroll/{id}/payslip', [C\PayrollController::class, 'payslip']);

    // Recruitment, letters, performance, tickets
    $r->get('/recruitment', [C\RecruitmentController::class, 'index'], ['perm:recruitment.view']);
    $r->post('/candidates/{id}/stage', [C\RecruitmentController::class, 'stage'], ['perm:recruitment.edit']);
    $r->get('/candidates/{id}/resume', [C\RecruitmentController::class, 'resume'], ['perm:recruitment.view']);
    $r->get('/candidates/{id}/convert', [C\RecruitmentController::class, 'convertForm'], ['perm:employees.create']);
    $r->get('/letters/generate', [C\RecruitmentController::class, 'letterForm'], ['perm:recruitment.letters']);
    $r->post('/letters/generate', [C\RecruitmentController::class, 'generateLetter'], ['perm:recruitment.letters']);
    $r->get('/letters/{id}/download', [C\RecruitmentController::class, 'downloadLetter']);
    $r->get('/performance', [C\PerformanceController::class, 'index'], ['perm:performance.view']);
    $r->get('/reviews', [C\PerformanceController::class, 'reviews'], ['perm:performance.view']);
    $r->post('/reviews', [C\PerformanceController::class, 'createReview'], ['perm:performance.create']);
    $r->get('/reviews/{id}', [C\PerformanceController::class, 'review']);
    $r->post('/reviews/{id}', [C\PerformanceController::class, 'saveReview']);
    $r->get('/tickets', [C\TicketController::class, 'index']);
    $r->get('/tickets/create', [C\TicketController::class, 'create']);
    $r->post('/tickets', [C\TicketController::class, 'store']);
    $r->get('/tickets/{id}', [C\TicketController::class, 'show']);
    $r->post('/tickets/{id}/comment', [C\TicketController::class, 'comment']);
    $r->post('/tickets/{id}/status', [C\TicketController::class, 'status'], ['perm:tickets.manage']);

    // CRM: leads
    $r->get('/leads', [C\LeadController::class, 'index'], ['perm:leads.view']);
    $r->get('/leads/board', [C\LeadController::class, 'board'], ['perm:leads.view']);
    $r->get('/leads/export', [C\LeadController::class, 'export'], ['perm:leads.export']);
    $r->get('/leads/import', [C\LeadController::class, 'importForm'], ['perm:leads.import']);
    $r->post('/leads/import', [C\LeadController::class, 'import'], ['perm:leads.import']);
    $r->get('/leads/import/template', [C\LeadController::class, 'importTemplate'], ['perm:leads.import']);
    $r->get('/leads/check-duplicate', [C\LeadController::class, 'checkDuplicate'], ['perm:leads.create']);
    $r->post('/leads/bulk', [C\LeadController::class, 'bulk'], ['perm:leads.assign']);
    $r->get('/leads/create', [C\LeadController::class, 'create'], ['perm:leads.create']);
    $r->post('/leads', [C\LeadController::class, 'store'], ['perm:leads.create']);
    $r->get('/leads/{id}', [C\LeadController::class, 'show'], ['perm:leads.view']);
    $r->get('/leads/{id}/edit', [C\LeadController::class, 'edit'], ['perm:leads.edit']);
    $r->post('/leads/{id}', [C\LeadController::class, 'update'], ['perm:leads.edit']);
    $r->post('/leads/{id}/delete', [C\LeadController::class, 'destroy'], ['perm:leads.delete']);
    $r->post('/leads/{id}/stage', [C\LeadController::class, 'stage'], ['perm:leads.edit']);
    $r->post('/leads/{id}/assign', [C\LeadController::class, 'assign'], ['perm:leads.assign']);
    $r->post('/leads/{id}/activity', [C\LeadController::class, 'activity'], ['perm:leads.edit']);
    $r->post('/leads/{id}/archive', [C\LeadController::class, 'archive'], ['perm:leads.edit']);
    $r->post('/leads/{id}/merge', [C\LeadController::class, 'merge'], ['perm:leads.merge']);
    $r->get('/leads/{id}/convert', [C\LoanController::class, 'convertForm'], ['perm:loans.create']);
    $r->post('/leads/{id}/convert', [C\LoanController::class, 'convert'], ['perm:loans.create']);
    $r->get('/customers/{id}/360', [C\CustomerController::class, 'view360'], ['perm:customers.view']);

    // CRM: loans & lenders
    $r->get('/loans', [C\LoanController::class, 'index'], ['perm:loans.view']);
    $r->get('/loans/board', [C\LoanController::class, 'board'], ['perm:loans.view']);
    $r->get('/loans/export', [C\LoanController::class, 'export'], ['perm:loans.export']);
    $r->get('/loans/create', [C\LoanController::class, 'create'], ['perm:loans.create']);
    $r->post('/loans', [C\LoanController::class, 'store'], ['perm:loans.create']);
    $r->get('/loans/{id}', [C\LoanController::class, 'show'], ['perm:loans.view']);
    $r->get('/loans/{id}/edit', [C\LoanController::class, 'edit'], ['perm:loans.edit']);
    $r->post('/loans/{id}', [C\LoanController::class, 'update'], ['perm:loans.edit']);
    $r->post('/loans/{id}/stage', [C\LoanController::class, 'stage'], ['perm:loans.stage']);
    $r->post('/loans/{id}/submissions', [C\LoanController::class, 'addSubmission'], ['perm:loans.submit']);
    $r->post('/bank-submissions/{id}/status', [C\LoanController::class, 'submissionStatus'], ['perm:loans.submit']);
    $r->get('/lenders/compare', [C\LoanController::class, 'compare'], ['perm:banks.view']);
    $r->get('/bank-partners/{id}/performance', [C\LoanController::class, 'bankPerformance'], ['perm:banks.view']);
    $r->get('/loan-products/{id}/documents', [C\SettingsController::class, 'productDocuments'], ['perm:products.manage']);
    $r->post('/loan-products/{id}/documents', [C\SettingsController::class, 'saveProductDocuments'], ['perm:products.manage']);

    // Documents
    $r->get('/documents', [C\DocumentController::class, 'index'], ['perm:documents.view']);
    $r->get('/documents/upload', [C\DocumentController::class, 'uploadForm'], ['perm:documents.upload']);
    $r->post('/documents/upload', [C\DocumentController::class, 'upload'], ['perm:documents.upload']);
    $r->get('/documents/{id}/view', [C\DocumentController::class, 'view'], ['perm:documents.download']);
    $r->get('/documents/{id}/download', [C\DocumentController::class, 'download'], ['perm:documents.download']);
    $r->post('/documents/{id}/review', [C\DocumentController::class, 'review'], ['perm:documents.verify']);
    $r->post('/documents/{id}/delete', [C\DocumentController::class, 'destroy'], ['perm:documents.delete']);

    // Follow-ups, tasks
    $r->get('/follow-ups', [C\FollowUpController::class, 'index'], ['perm:followups.view']);
    $r->get('/follow-ups/calendar', [C\FollowUpController::class, 'calendar'], ['perm:followups.view']);
    $r->get('/follow-ups/create', [C\FollowUpController::class, 'create'], ['perm:followups.create']);
    $r->post('/follow-ups', [C\FollowUpController::class, 'store'], ['perm:followups.create']);
    $r->post('/follow-ups/{id}/complete', [C\FollowUpController::class, 'complete'], ['perm:followups.edit']);
    $r->post('/follow-ups/{id}/reschedule', [C\FollowUpController::class, 'reschedule'], ['perm:followups.edit']);
    $r->post('/follow-ups/{id}/cancel', [C\FollowUpController::class, 'cancel'], ['perm:followups.edit']);
    $r->get('/tasks', [C\TaskController::class, 'index'], ['perm:tasks.view']);
    $r->get('/tasks/create', [C\TaskController::class, 'create'], ['perm:tasks.create']);
    $r->post('/tasks', [C\TaskController::class, 'store'], ['perm:tasks.create']);
    $r->get('/tasks/{id}', [C\TaskController::class, 'show'], ['perm:tasks.view']);
    $r->get('/tasks/{id}/edit', [C\TaskController::class, 'edit'], ['perm:tasks.edit']);
    $r->post('/tasks/{id}', [C\TaskController::class, 'update'], ['perm:tasks.edit']);
    $r->post('/tasks/{id}/status', [C\TaskController::class, 'status'], ['perm:tasks.view']);
    $r->post('/tasks/{id}/comment', [C\TaskController::class, 'comment'], ['perm:tasks.view']);
    $r->post('/tasks/{id}/checklist', [C\TaskController::class, 'addChecklist'], ['perm:tasks.view']);
    $r->post('/task-checklist/{id}/toggle', [C\TaskController::class, 'toggleChecklist'], ['perm:tasks.view']);
    $r->post('/tasks/{id}/attachments', [C\TaskController::class, 'attach'], ['perm:tasks.view']);
    $r->get('/task-attachments/{id}', [C\TaskController::class, 'attachment'], ['perm:tasks.view']);
    $r->post('/tasks/{id}/delete', [C\TaskController::class, 'destroy'], ['perm:tasks.delete']);

    // Partners (admin side) & RTO
    $r->post('/partners/{kind}/{id}/approve', [C\PartnerAdminController::class, 'approve']);
    $r->post('/partners/{kind}/{id}/reject', [C\PartnerAdminController::class, 'reject']);
    $r->post('/partners/{kind}/{id}/login', [C\PartnerAdminController::class, 'createLogin'], ['perm:users.create']);
    $r->get('/partners/{kind}/{id}/statement', [C\PartnerAdminController::class, 'statement'], ['perm:commissions.view']);
    $r->get('/partners/{kind}/{id}/documents/upload', [C\PartnerAdminController::class, 'documentForm'], ['perm:documents.upload']);
    $r->post('/partners/{kind}/{id}/documents', [C\PartnerAdminController::class, 'uploadDocument'], ['perm:documents.upload']);
    $r->get('/partner-documents/{id}/view', [C\PartnerAdminController::class, 'viewDocument'], ['perm:documents.download']);
    $r->post('/partner-documents/{id}/review', [C\PartnerAdminController::class, 'reviewDocument'], ['perm:documents.verify']);
    $r->get('/rto-requests/{id}/status', [C\RtoController::class, 'statusForm'], ['perm:rto.edit']);
    $r->post('/rto-requests/{id}/status', [C\RtoController::class, 'status'], ['perm:rto.edit']);
    $r->get('/rto-requests/{id}/documents/upload', [C\RtoController::class, 'documentForm'], ['perm:documents.upload']);
    $r->post('/rto-requests/{id}/documents', [C\RtoController::class, 'uploadDocument'], ['perm:documents.upload']);
    $r->get('/rto-documents/{id}/view', [C\RtoController::class, 'viewDocument'], ['perm:documents.download']);
    $r->get('/settings/rto-checklists', [C\RtoController::class, 'checklists'], ['perm:settings.edit']);
    $r->post('/settings/rto-checklists', [C\RtoController::class, 'saveChecklists'], ['perm:settings.edit']);

    // Finance
    $r->get('/commissions', [C\CommissionController::class, 'index'], ['perm:commissions.view']);
    $r->get('/commissions/export', [C\CommissionController::class, 'export'], ['perm:commissions.view']);
    $r->get('/commissions/preview/{submission_id}', [C\CommissionController::class, 'preview'], ['perm:commissions.calculate']);
    $r->post('/commissions/calculate/{submission_id}', [C\CommissionController::class, 'calculate'], ['perm:commissions.calculate']);
    $r->get('/commissions/{id}', [C\CommissionController::class, 'show'], ['perm:commissions.view']);
    $r->post('/commissions/{id}/approve', [C\CommissionController::class, 'approve'], ['perm:commissions.approve']);
    $r->post('/commissions/{id}/receipt', [C\CommissionController::class, 'receipt'], ['perm:commissions.receive']);
    $r->post('/commissions/{id}/adjust', [C\CommissionController::class, 'adjust'], ['perm:commissions.adjust']);
    $r->post('/commission-adjustments/{id}/review', [C\CommissionController::class, 'reviewAdjustment'], ['perm:commissions.approve']);
    $r->get('/payouts', [C\PayoutController::class, 'index'], ['perm:payouts.view']);
    $r->get('/payouts/create', [C\PayoutController::class, 'create'], ['perm:payouts.create']);
    $r->post('/payouts', [C\PayoutController::class, 'store'], ['perm:payouts.create']);
    $r->get('/payouts/{id}', [C\PayoutController::class, 'show'], ['perm:payouts.view']);
    $r->post('/payouts/{id}/action', [C\PayoutController::class, 'action']);
    $r->get('/payouts/{id}/statement', [C\PayoutController::class, 'statement'], ['perm:payouts.view']);
    $r->get('/payouts/{id}/proof', [C\PayoutController::class, 'proof'], ['perm:payouts.view']);
    $r->get('/expenses', [C\ExpenseController::class, 'index'], ['perm:expenses.view']);
    $r->get('/expenses/export', [C\ExpenseController::class, 'export'], ['perm:expenses.view']);
    $r->get('/expenses/create', [C\ExpenseController::class, 'create'], ['perm:expenses.create']);
    $r->post('/expenses', [C\ExpenseController::class, 'store'], ['perm:expenses.create']);
    $r->get('/expenses/{id}', [C\ExpenseController::class, 'show'], ['perm:expenses.view']);
    $r->post('/expenses/{id}/action', [C\ExpenseController::class, 'action']);
    $r->get('/expenses/{id}/receipt', [C\ExpenseController::class, 'receipt'], ['perm:expenses.view']);
    $r->get('/finance', [C\FinanceController::class, 'index'], ['perm:finance.view']);
    $r->get('/finance/reconciliation', [C\FinanceController::class, 'reconciliation'], ['perm:finance.reconcile']);
    $r->get('/finance/statement', [C\FinanceController::class, 'statement'], ['perm:finance.view']);

    // Reports
    $r->get('/reports', [C\ReportController::class, 'index'], ['perm:reports.view']);
    $r->get('/reports/{slug}', [C\ReportController::class, 'show'], ['perm:reports.view']);

    // Administration
    $r->get('/settings', [C\SettingsController::class, 'index'], ['perm:settings.view']);
    $r->post('/settings/{slug}', [C\SettingsController::class, 'save'], ['perm:settings.edit']);
    $r->post('/settings-migrate', [C\SettingsController::class, 'migrate'], ['perm:settings.edit']);
    $r->post('/settings-test-email', [C\SettingsController::class, 'testEmail'], ['perm:settings.edit']);
    $r->get('/workflow', [C\SettingsController::class, 'workflow'], ['perm:products.manage']);
    $r->post('/workflow/stages/{id}', [C\SettingsController::class, 'saveStage'], ['perm:products.manage']);
    $r->post('/workflow/stages', [C\SettingsController::class, 'addStage'], ['perm:products.manage']);
    $r->post('/workflow/transitions', [C\SettingsController::class, 'saveTransitions'], ['perm:products.manage']);
    $r->get('/users', [C\UserController::class, 'index'], ['perm:users.view']);
    $r->get('/users/create', [C\UserController::class, 'create'], ['perm:users.create']);
    $r->post('/users', [C\UserController::class, 'store'], ['perm:users.create']);
    $r->get('/users/{id}', [C\UserController::class, 'show'], ['perm:users.view']);
    $r->get('/users/{id}/edit', [C\UserController::class, 'edit'], ['perm:users.edit']);
    $r->post('/users/{id}', [C\UserController::class, 'update'], ['perm:users.edit']);
    $r->post('/users/{id}/action', [C\UserController::class, 'action'], ['perm:users.suspend']);
    $r->post('/users/{id}/delete', [C\UserController::class, 'destroy'], ['perm:users.suspend']);
    $r->get('/roles', [C\RoleController::class, 'index'], ['perm:roles.manage']);
    $r->post('/roles', [C\RoleController::class, 'store'], ['perm:roles.manage']);
    $r->get('/roles/{id}', [C\RoleController::class, 'edit'], ['perm:roles.manage']);
    $r->post('/roles/{id}', [C\RoleController::class, 'update'], ['perm:roles.manage']);
    $r->post('/roles/{id}/delete', [C\RoleController::class, 'destroy'], ['perm:roles.manage']);
    $r->get('/audit', [C\AuditController::class, 'index'], ['perm:audit.view']);
    $r->get('/audit/logins', [C\AuditController::class, 'logins'], ['perm:audit.view']);
    $r->get('/api-keys', [C\ApiKeyController::class, 'index'], ['perm:api.manage']);
    $r->post('/api-keys', [C\ApiKeyController::class, 'store'], ['perm:api.manage']);
    $r->post('/api-keys/{id}/revoke', [C\ApiKeyController::class, 'revoke'], ['perm:api.manage']);
    $r->get('/api-keys/logs', [C\ApiKeyController::class, 'logs'], ['perm:api.manage']);
    $r->get('/api-keys/docs', [C\ApiKeyController::class, 'docs'], ['perm:api.manage']);
    $r->get('/backups', [C\BackupController::class, 'index'], ['perm:backups.manage']);
    $r->post('/backups', [C\BackupController::class, 'create'], ['perm:backups.manage']);
    $r->get('/backups/{id}/download', [C\BackupController::class, 'download'], ['perm:backups.manage']);
    $r->post('/backups/{id}/delete', [C\BackupController::class, 'destroy'], ['perm:backups.manage']);

    // Generic resource routes (registered last so custom routes win)
    foreach (array_keys(App\Resources\Resource::registry()) as $slug) {
        $r->get("/{$slug}", fn() => (new C\ResourceController())->index($slug));
        $r->get("/{$slug}/export", fn() => (new C\ResourceController())->export($slug));
        $r->get("/{$slug}/create", fn() => (new C\ResourceController())->create($slug));
        $r->post("/{$slug}", fn() => (new C\ResourceController())->store($slug));
        $r->get("/{$slug}/{id}", fn(int $id) => (new C\ResourceController())->show($slug, $id));
        $r->get("/{$slug}/{id}/edit", fn(int $id) => (new C\ResourceController())->edit($slug, $id));
        $r->post("/{$slug}/{id}", fn(int $id) => (new C\ResourceController())->update($slug, $id));
        $r->post("/{$slug}/{id}/delete", fn(int $id) => (new C\ResourceController())->destroy($slug, $id));
    }
});
