<?php

return [
    'enabled' => env('PAYMENT_PLAN_ERP_WORKFLOW_ENABLED', false),
    'translation' => [
        'enabled' => env('PAYMENT_PLAN_ERP_TRANSLATION_ENABLED', env('LIBRETRANSLATE_ENABLED', false)),
        'display_enabled' => env('ERP_TRANSACTION_TRANSLATION_ENABLED', false),
        'url' => env('PAYMENT_PLAN_ERP_TRANSLATION_URL', ''),
        'office_url' => env('PAYMENT_PLAN_ERP_TRANSLATION_OFFICE_URL', ''),
        'office_api_key' => env('MGI_OFFICE_TRANSLATION_API_KEY', ''),
        'chinese_target' => env('PAYMENT_PLAN_ERP_CHINESE_TARGET', 'zh'),
    ],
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
