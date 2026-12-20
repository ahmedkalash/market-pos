<?php

use App\Enums\Roles;

return [
    'roles' => [
        Roles::COMPANY_ADMIN->value => [
            // Company Admin has all permissions automatically mapped using global check
            // However, we can either leave it empty and let action resolve it, or specify 'ALL'
            'permissions' => ['ALL_COMPANY_PERMISSIONS'],
        ],
        Roles::STORE_MANAGER->value => [
            'permissions' => [
                // users
                'view_any_user',
                'view_user',
                'create_user',
                'update_user',
                'delete_user',
                'delete_any_user',
                'assign_role_to_user',
                // main dashboard '/company'
                'company_dashboard',
                // store settings page
                'manage_store_settings',
                // products
                'view_any_product',
                'view_product',
                'create_product',
                'update_product',
                'delete_product',
                'delete_any_product',
                // product categories
                'view_any_product_category',
                'view_product_category',
                'create_product_category',
                'update_product_category',
                'delete_product_category',
                'delete_any_product_category',
                // attributes
                'view_any_attribute',
                'view_attribute',
                'create_attribute',
                'update_attribute',
                'delete_attribute',
                'delete_any_attribute',
                // unit of measures
                'view_any_unit_of_measure',
                'view_unit_of_measure',
                'create_unit_of_measure',
                'update_unit_of_measure',
                'delete_unit_of_measure',
                'delete_any_unit_of_measure',
                // brands
                'view_any_brand',
                'view_brand',
                'create_brand',
                'update_brand',
                'delete_brand',
                'delete_any_brand',
                // inventory
                'adjust_stock',
                'view_inventory_movement',
                // vendors
                'view_any_vendor',
                'view_vendor',
                'create_vendor',
                'update_vendor',
                'delete_vendor',
                'delete_any_vendor',
                // sale invoices
                'view_any_sale_invoice',
                'view_sale_invoice',
                'create_sale_invoice',
                'update_sale_invoice',
                'delete_sale_invoice',
                'delete_any_sale_invoice',
                'finalize_sale_invoice',
                // POS
                'access_pos',
                // cash shifts
                'view_any_cash_shift',
                'view_cash_shift',
                'manage_own_cash_shift',
                'force_close_cash_shift',
                // customers
                'view_any_customer',
                'view_customer',
                'create_customer',
                'update_customer',
                'delete_customer',
                'delete_any_customer',
                // sale returns
                'view_any_sale_return',
                'view_sale_return',
                'create_sale_return',
                'update_sale_return',
                'delete_sale_return',
                'delete_any_sale_return',
                'finalize_sale_return',
                // shipping destinations
                'view_any_shipping_destination',
                'view_shipping_destination',
                'create_shipping_destination',
                'update_shipping_destination',
                'delete_shipping_destination',
                'delete_any_shipping_destination',
            ],
        ],
        Roles::CASHIER->value => [
            'permissions' => [
                'company_dashboard',
                // products
                'view_any_product',
                'view_product',
                // product categories
                'view_any_product_category',
                'view_product_category',
                // attributes
                'view_any_attribute',
                'view_attribute',
                // unit of measures
                'view_any_unit_of_measure',
                'view_unit_of_measure',
                // brands
                'view_any_brand',
                'view_brand',
                // sale invoices
                'view_any_sale_invoice',
                'view_sale_invoice',
                'create_sale_invoice',
                'update_sale_invoice',
                'finalize_sale_invoice',
                // sale returns
                'view_any_sale_return',
                'view_sale_return',
                'create_sale_return',
                'update_sale_return',
                'finalize_sale_return',
                // POS
                'access_pos',
                // cash shifts
                'manage_own_cash_shift',
                // customers
                'view_any_customer',
                'view_customer',
                'create_customer',
            ],
        ],
        Roles::STOCK_CLERK->value => [
            'permissions' => [
                // products
                'view_any_product',
                'view_product',
                'create_product',
                'update_product',
                'delete_product',
                'delete_any_product',
                // product categories
                'view_any_product_category',
                'view_product_category',
                'create_product_category',
                'update_product_category',
                // attributes
                'view_any_attribute',
                'view_attribute',
                'create_attribute',
                'update_attribute',
                // unit of measures
                'view_any_unit_of_measure',
                'view_unit_of_measure',
                'create_unit_of_measure',
                'update_unit_of_measure',
                // brands
                'view_any_brand',
                'view_brand',
                'create_brand',
                'update_brand',
                // inventory
                'adjust_stock',
                'view_inventory_movement',
                // vendors
                'view_any_vendor',
                'view_vendor',
                'create_vendor',
                'update_vendor',
                // sale invoices (read-only)
                'view_any_sale_invoice',
                'view_sale_invoice',
            ],
        ],
        Roles::ACCOUNTANT->value => [
            'permissions' => [
                'view_any_store',
                'view_store',
                'company_dashboard',
                // sale invoices (read-only)
                'view_any_sale_invoice',
                'view_sale_invoice',
                // cash shifts (read-only)
                'view_any_cash_shift',
                'view_cash_shift',
                // sale returns (read-only)
                'view_any_sale_return',
                'view_sale_return',
            ],
        ],
    ],
];
