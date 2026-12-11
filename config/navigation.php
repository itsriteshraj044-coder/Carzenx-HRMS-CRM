<?php
// Role-based navigation. 'perm' may be a string or array (any of). 'self' => true means any staff user with an employee profile.
return [
    'Overview' => [
        ['Dashboard', '/dashboard', 'layout-dashboard', 'dashboard.view'],
        ['My Workspace', '/me', 'user-round', null, 'self' => true],
        ['Tasks', '/tasks', 'list-checks', 'tasks.view'],
        ['Follow-ups', '/follow-ups', 'phone-call', 'followups.view'],
        ['Notifications', '/notifications', 'bell', null],
    ],
    'CRM' => [
        ['Leads', '/leads', 'target', 'leads.view'],
        ['Customers', '/customers', 'contact-round', 'customers.view'],
        ['Loan Applications', '/loans', 'file-text', 'loans.view'],
        ['Documents', '/documents', 'folder-lock', 'documents.view'],
        ['RTO Services', '/rto-requests', 'car', 'rto.view'],
        ['Vehicles', '/vehicles', 'car-front', 'customers.view'],
    ],
    'Partners' => [
        ['Banks & NBFCs', '/bank-partners', 'landmark', 'banks.view'],
        ['Lender Comparison', '/lenders/compare', 'scale', 'banks.view'],
        ['DSA Partners', '/dsa-partners', 'handshake', 'dsa.view'],
        ['Dealers', '/dealers', 'store', 'dealers.view'],
        ['Distributors', '/distributors', 'network', 'distributors.view'],
    ],
    'Finance' => [
        ['Finance Dashboard', '/finance', 'chart-no-axes-combined', 'finance.view'],
        ['Commissions', '/commissions', 'badge-indian-rupee', 'commissions.view'],
        ['Payouts', '/payouts', 'wallet', 'payouts.view'],
        ['Expenses', '/expenses', 'receipt', 'expenses.view'],
        ['Commission Rules', '/commission-rules', 'percent', 'commissions.configure'],
    ],
    'People' => [
        ['Employees', '/employees', 'users', 'employees.view'],
        ['Attendance', '/attendance', 'calendar-check', 'attendance.view'],
        ['Leave', '/leave', 'plane', 'leave.view'],
        ['Shifts', '/shift-assignments', 'clock', 'shifts.view'],
        ['Payroll', '/payroll', 'indian-rupee', 'payroll.view'],
        ['Recruitment', '/recruitment', 'briefcase', 'recruitment.view'],
        ['Performance', '/performance', 'trending-up', 'performance.view'],
        ['HR Helpdesk', '/tickets', 'life-buoy', null, 'self' => true],
    ],
    'Insights' => [
        ['Reports', '/reports', 'file-bar-chart', 'reports.view'],
        ['Announcements', '/news', 'megaphone', null],
        ['Policies', '/policies', 'book-open', null],
    ],
    'Administration' => [
        ['Organization', '/organization', 'building-2', 'organization.view'],
        ['Users & Access', '/users', 'shield-check', 'users.view'],
        ['Roles & Permissions', '/roles', 'key-round', 'roles.manage'],
        ['Settings', '/settings', 'settings', 'settings.view'],
        ['Website Lead API', '/api-keys', 'plug', 'api.manage'],
        ['Audit Logs', '/audit', 'scroll-text', 'audit.view'],
        ['Backups', '/backups', 'database-backup', 'backups.manage'],
    ],
];
