<?php

/*
| The one screen registry. Each screen drives BOTH its sidebar entry and its permissions:
| `{screen}.{level}` for every level it declares. Levels are cumulative (edit includes view,
| approve includes edit) — see App\Security\Screens. A screen marked `signed_in` needs only a
| signed-in user and has no permissions (a user with no roles still lands somewhere).
|
| Labels are English and shown through __(), so each user sees them in their own language.
| RolesAndPermissionsSeeder creates new permissions on the next deploy and gives them to the
| roles whose defaults include them.
*/

return [
    // Section 0 · Dashboard (S5): the overview, alerts and performance.
    'home' => [
        'label' => 'Home',
        'route' => 'dashboard',
        'group' => 'dashboard',
        'icon' => 'bi-house-door',
        'levels' => [],
        'signed_in' => true,
    ],
    // S7 (spec §5.10, §5): what the system wrote to tell a client, supplier or agent, to send.
    'notices' => [
        'label' => 'Notices to send',
        'route' => 'notices.index',
        'group' => 'dashboard',
        'icon' => 'bi-send',
        'levels' => ['view', 'edit'],
        'active' => ['notices.*'],
        'signed_in' => false,
    ],
    'analytics' => [
        'label' => 'Analysis',
        'route' => 'analytics.index',
        'group' => 'dashboard',
        'icon' => 'bi-bar-chart-line',
        'levels' => ['view'],
        'active' => ['analytics.*'],
        'signed_in' => false,
    ],

    // Section 1 · Operations (S5): request and factory quote, PI, order contract, goods received,
    // the container (planning, packing list, commercial invoice), the orders. Quotations, service
    // invoices and claims sit here until MASDAR says whether to keep them (spec Q-S8).
    // Factory quotes compared before quoting the client (spec §5.8); names factories' prices.
    'sourcing' => [
        'label' => 'Factory quotes',
        'route' => 'sourcing.index',
        'group' => 'operations',
        'icon' => 'bi-ui-checks-grid',
        'levels' => ['view', 'edit'],
        'active' => ['sourcing.*'],
        'signed_in' => false,
    ],
    'quotations' => [
        'label' => 'Quotations',
        'route' => 'quotations.index',
        'group' => 'operations',
        'icon' => 'bi-chat-square-quote',
        'levels' => ['view', 'edit'],
        'active' => ['quotations.*'],
        'signed_in' => false,
    ],
    'proforma_invoices' => [
        'label' => 'Proforma invoices (PI)',
        'route' => 'proforma-invoices.index',
        'group' => 'operations',
        'icon' => 'bi-receipt',
        'levels' => ['view', 'edit', 'approve'],
        'signed_in' => false,
    ],
    'supplier_orders' => [
        'label' => 'Order contracts',
        'route' => 'supplier-orders.index',
        'group' => 'operations',
        'icon' => 'bi-kanban',
        'levels' => ['view', 'edit'],
        'active' => ['supplier-orders.*'],
        'signed_in' => false,
    ],
    'goods_receipts' => [
        'label' => 'Goods received (GRN)',
        'route' => 'goods-receipts.index',
        'group' => 'operations',
        'icon' => 'bi-clipboard-check',
        'levels' => ['view', 'edit'],
        'active' => ['goods-receipts.*'],
        'signed_in' => false,
    ],
    'containers' => [
        'label' => 'Containers',
        'route' => 'containers.index',
        'group' => 'operations',
        'icon' => 'bi-boxes',
        // approve (S7 2.10): management's permission for another client's goods in a container.
        'levels' => ['view', 'edit', 'approve'],
        'active' => ['containers.*', 'shipments.*'],
        'signed_in' => false,
    ],
    // Commission, inspection, freight recharged: invoices besides goods (spec §5.8).
    'service_invoices' => [
        'label' => 'Service invoices',
        'route' => 'service-invoices.index',
        'group' => 'operations',
        'icon' => 'bi-receipt',
        'levels' => ['view', 'edit', 'approve'],
        'active' => ['service-invoices.*'],
        'signed_in' => false,
    ],
    // Quality claims with factories and clients, settled by credit and debit notes (spec §5.8).
    'claims' => [
        'label' => 'Claims & notes',
        'route' => 'claims.index',
        'group' => 'operations',
        'icon' => 'bi-exclamation-octagon',
        'levels' => ['view', 'edit', 'approve'],
        'active' => ['claims.*', 'trade-notes.*'],
        'signed_in' => false,
    ],

    // Section 2 (S5): customers, suppliers and shipping agents — their orders, containers and money.
    'clients' => [
        'label' => 'Clients',
        'route' => 'clients.index',
        'group' => 'parties',
        'icon' => 'bi-person-badge',
        'levels' => ['view', 'edit'],
        'signed_in' => false,
    ],
    'suppliers' => [
        'label' => 'Suppliers',
        'route' => 'suppliers.index',
        'group' => 'parties',
        'icon' => 'bi-shop',
        'levels' => ['view', 'edit'],
        'signed_in' => false,
    ],
    'shipping_companies' => [
        'label' => 'Shipping agents',
        'route' => 'shipping-companies.index',
        'group' => 'parties',
        'icon' => 'bi-truck',
        'levels' => ['view', 'edit'],
        'signed_in' => false,
    ],

    // Section 3 · Accounting (S5): banks, the chart of accounts, manual journals, payables and
    // receivables. Expense claims, budgets, fixed assets and profit sit here until Q-S8.
    'payments' => [
        'label' => 'Payments',
        'route' => 'payments.index',
        'group' => 'accounting',
        'icon' => 'bi-cash-coin',
        'levels' => ['view', 'edit', 'approve'],
        'active' => ['payments.*', 'money-accounts.*', 'fx-rates.*'],
        'signed_in' => false,
    ],
    'bank_reconciliation' => [
        'label' => 'Bank reconciliation',
        'route' => 'bank-reconciliation.index',
        'group' => 'accounting',
        'icon' => 'bi-bank2',
        'levels' => ['view', 'edit'],
        'active' => ['bank-reconciliation.*'],
        'signed_in' => false,
    ],
    'accounting' => [
        'label' => 'Accounting',
        'route' => 'accounting.index',
        'group' => 'accounting',
        'icon' => 'bi-journal-bookmark',
        'levels' => ['view', 'edit', 'approve'],
        'active' => ['accounting.*'],
        'signed_in' => false,
    ],
    'finance_reports' => [
        'label' => 'Financial reports',
        'route' => 'finance-reports.index',
        'group' => 'accounting',
        'icon' => 'bi-graph-up',
        'levels' => ['view'],
        'active' => ['finance-reports.*'],
        'signed_in' => false,
    ],
    'expense_claims' => [
        'label' => 'Expense claims',
        'route' => 'expense-claims.index',
        'group' => 'accounting',
        'icon' => 'bi-receipt-cutoff',
        'levels' => ['view', 'edit', 'approve'],
        'active' => ['expense-claims.*'],
        'signed_in' => false,
    ],
    'budgets' => [
        'label' => 'Budgets',
        'route' => 'budgets.index',
        'group' => 'accounting',
        'icon' => 'bi-clipboard-data',
        'levels' => ['view', 'edit'],
        'active' => ['budgets.*'],
        'signed_in' => false,
    ],
    'fixed_assets' => [
        'label' => 'Fixed assets',
        'route' => 'fixed-assets.index',
        'group' => 'accounting',
        'icon' => 'bi-pc-display',
        'levels' => ['view', 'edit'],
        'active' => ['fixed-assets.*'],
        'signed_in' => false,
    ],
    // Profit per sales order and per container (spec §5.8); names factories' prices.
    'profit' => [
        'label' => 'Profit',
        'route' => 'profit.index',
        'group' => 'accounting',
        'icon' => 'bi-graph-up-arrow',
        'levels' => ['view'],
        'active' => ['profit.*'],
        'signed_in' => false,
    ],

    // Section 4 · Marketing & development (S5): the CRM, products and sourcing.
    'crm' => [
        'label' => 'CRM',
        'route' => 'crm.index',
        'group' => 'marketing',
        'icon' => 'bi-bullseye',
        'levels' => ['view', 'edit'],
        'active' => ['crm.*'],
        'signed_in' => false,
    ],
    'products' => [
        'label' => 'Products',
        'route' => 'products.index',
        'group' => 'marketing',
        'icon' => 'bi-box-seam',
        'levels' => ['view', 'edit'],
        'signed_in' => false,
    ],
    // Samples followed from the factory to the client's answer (spec §5.8).
    'samples' => [
        'label' => 'Samples',
        'route' => 'samples.index',
        'group' => 'marketing',
        'icon' => 'bi-gift',
        'levels' => ['view', 'edit'],
        'active' => ['samples.*'],
        'signed_in' => false,
    ],

    // HR (spec §5.7): not in S5's list; its own section until Q-S8.
    'employees' => [
        'label' => 'Employees',
        'route' => 'employees.index',
        'group' => 'hr',
        'icon' => 'bi-person-vcard',
        'levels' => ['view', 'edit'],
        'active' => ['employees.*'],
        'signed_in' => false,
    ],
    'leave' => [
        'label' => 'Leave & attendance',
        'route' => 'leave.index',
        'group' => 'hr',
        'icon' => 'bi-calendar-check',
        'levels' => ['view', 'edit', 'approve'],
        'active' => ['leave.*', 'attendance.*'],
        'signed_in' => false,
    ],
    'payroll' => [
        'label' => 'Payroll',
        'route' => 'payroll.index',
        'group' => 'hr',
        'icon' => 'bi-wallet2',
        'levels' => ['view', 'edit', 'approve'],
        'active' => ['payroll.*'],
        'signed_in' => false,
    ],

    // Administration: users, roles, settings, the audit log, import and export.
    'configuration' => [
        'label' => 'Lists & options',
        'route' => 'configuration.index',
        'group' => 'admin',
        'icon' => 'bi-sliders',
        'levels' => ['view', 'edit'],
        'signed_in' => false,
    ],
    'users' => [
        'label' => 'Users',
        'route' => 'users.index',
        'group' => 'admin',
        'icon' => 'bi-people',
        'levels' => ['view', 'edit'],
        'signed_in' => false,
    ],
    'roles' => [
        'label' => 'Roles & permissions',
        'route' => 'roles.index',
        'group' => 'admin',
        'icon' => 'bi-shield-lock',
        'levels' => ['view', 'edit'],
        'signed_in' => false,
    ],
    'settings' => [
        'label' => 'Company settings',
        'route' => 'settings.edit',
        'group' => 'admin',
        'icon' => 'bi-gear',
        'levels' => ['view', 'edit'],
        'signed_in' => false,
    ],
    'audit_log' => [
        'label' => 'Audit log',
        'route' => 'audit-logs.index',
        'group' => 'admin',
        'icon' => 'bi-journal-text',
        'levels' => ['view'],
        'signed_in' => false,
    ],
    'import_export' => [
        'label' => 'Import & export',
        'route' => 'import-export.index',
        'group' => 'admin',
        'icon' => 'bi-arrow-down-up',
        'levels' => ['view', 'edit'],
        'signed_in' => false,
    ],
];
