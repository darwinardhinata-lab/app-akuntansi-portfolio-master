<?php

return [
    'enabled' => env('PAYMENT_PLAN_ERP_WORKFLOW_ENABLED', false),
    'accounting_enabled' => env('PAYMENT_PLAN_ERP_ACCOUNTING_ENABLED', false),
    'direct_expense_category_ids' => array_values(array_filter(array_map(
        'trim', explode(',', (string) env('PAYMENT_PLAN_ERP_DIRECT_EXPENSE_CATEGORY_IDS', ''))
    ), static fn ($id) => ctype_digit($id))),
    // An explicit scope supplements the single-division legacy user model.
    'manager_division_codes' => ['hrga-mgi@mgi.erp' => ['HR', 'GA']],
    // Only categories explicitly designated by Finance may skip request approval.
    'request_approval_exempt_categories' => array_filter(array_map(
        'trim', explode(',', (string) env('PAYMENT_PLAN_ERP_APPROVAL_EXEMPT_CATEGORY_IDS', ''))
    )),
];
