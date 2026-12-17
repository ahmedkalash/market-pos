<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Application Permissions
    |--------------------------------------------------------------------------
    |
    | Define all permissions the application needs here. They are synced to
    | the database by the RoleAndPermissionSeeder — no manual DB entry needed.
    |
    |--------------------------------------------------------------------------
    | NAMING CONVENTION (Filament + Global Gate)
    |--------------------------------------------------------------------------
    |
    | The AppServiceProvider Global Gate translates standard Laravel ability
    | checks into Spatie permission strings using this pattern: {snake_ability}_{snake_model}
    |
    | For example, when Filament checks `viewAny` on a `Store` model, the
    | Global Gate looks for a permission named `view_any_store`.
    |
    | STANDARD TEMPLATE — replace {model} with the snake_case, singular
    | model name:
    |
    |   'view_any_{model}',          // List / index page
    |   'view_{model}',              // Show / detail page
    |   'create_{model}',            // Create page
    |   'update_{model}',            // Edit page
    |   'delete_{model}',            // Single delete
    |   'delete_any_{model}',        // Bulk delete
    |
    */

    'permissions' => [
        'Dashboard' => [
            'company_dashboard',
        ],
        'Users' => [
            'view_any_user',
            'view_user',
            'create_user',
            'update_user',
            'delete_user',
            'delete_any_user',
            'assign_role_to_user',
        ],
        'Roles' => [
            'view_any_role',
            'view_role',
            'create_role',
            'update_role',
            'delete_role',
            'delete_any_role',
        ],

        'Stores' => [
            'view_any_store',
            'view_store',
            'create_store',
            'update_store',
            'delete_store',
            'delete_any_store',
        ],
        'Settings' => [
            'view_any_setting', // company settings
            'update_setting', // company settings
            'manage_store_settings',
        ],
        'Product Category' => [
            'view_any_product_category',
            'view_product_category',
            'create_product_category',
            'update_product_category',
            'delete_product_category',
            'delete_any_product_category',
        ],
        'Products' => [
            'view_any_product',
            'view_product',
            'create_product',
            'update_product',
            'delete_product',
            'delete_any_product',
        ],
        'Attributes' => [
            'view_any_attribute',
            'view_attribute',
            'create_attribute',
            'update_attribute',
            'delete_attribute',
            'delete_any_attribute',
        ],
        'Unit of Measures' => [
            'view_any_unit_of_measure',
            'view_unit_of_measure',
            'create_unit_of_measure',
            'update_unit_of_measure',
            'delete_unit_of_measure',
            'delete_any_unit_of_measure',
        ],
        'Brands' => [
            'view_any_brand',
            'view_brand',
            'create_brand',
            'update_brand',
            'delete_brand',
            'delete_any_brand',
        ],
        'Inventory' => [
            'adjust_stock',
            'view_inventory_movement',
        ],
        'Vendors' => [
            'view_any_vendor',
            'view_vendor',
            'create_vendor',
            'update_vendor',
            'delete_vendor',
            'delete_any_vendor',
        ],
        'Purchase Invoices' => [
            'view_any_purchase_invoice',
            'view_purchase_invoice',
            'create_purchase_invoice',
            'update_purchase_invoice',   // edit draft invoices
            'delete_purchase_invoice',   // delete draft invoices only
            'delete_any_purchase_invoice',
            'finalize_purchase_invoice', // lock invoice & update stock (senior staff only)
        ],
        'Purchase Returns' => [
            'view_any_purchase_return',
            'view_purchase_return',
            'create_purchase_return',
            'update_purchase_return',
            'delete_purchase_return',
            'finalize_purchase_return',  // lock return & reverse stock (senior staff only)
            'override_purchase_return_unit_cost',
        ],
        'Sale Invoices' => [
            'view_any_sale_invoice',
            'view_sale_invoice',
            'create_sale_invoice',
            'update_sale_invoice',
            'delete_sale_invoice',
            'delete_any_sale_invoice',
            'finalize_sale_invoice',
        ],
        'POS' => [
            'access_pos',
        ],
        'Cash Shifts' => [
            'view_any_cash_shift',
            'view_cash_shift',
            'manage_own_cash_shift',
            'force_close_cash_shift',
        ],
        'Customers' => [
            'view_any_customer',
            'view_customer',
            'create_customer',
            'update_customer',
            'delete_customer',
            'delete_any_customer',
        ],

        'Sale Returns' => [
            'view_any_sale_return',
            'view_sale_return',
            'create_sale_return',
            'update_sale_return',
            'delete_sale_return',
            'delete_any_sale_return',
            'finalize_sale_return',
            'override_sale_return_refund_amount',
        ],
        'Invoice Extra Item Presets' => [
            'view_any_invoice_extra_item_preset',
            'view_invoice_extra_item_preset',
            'create_invoice_extra_item_preset',
            'update_invoice_extra_item_preset',
            'delete_invoice_extra_item_preset',
            'delete_any_invoice_extra_item_preset',
        ],
        'Shipping Destinations' => [
            'view_any_shipping_destination',
            'view_shipping_destination',
            'create_shipping_destination',
            'update_shipping_destination',
            'delete_shipping_destination',
            'delete_any_shipping_destination',
        ],
    ],
];
