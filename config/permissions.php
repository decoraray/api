<?php

/*
 * The one list of admin permissions: group, Persian label and whether it exposes something sensitive
 * (costs, profit, wholesale prices, accounting, staff or roles). The roles screen reads it, and
 * PermissionCatalogueTest keeps it equal to the permissions in the database and on the routes.
 *
 * SuperAdmin has no rows of its own: Gate::before lets it pass every check.
 */
return [
    'roles' => [
        'SuperAdmin' => 'مدیر کل',
        'Sales' => 'فروش',
        'Technic' => 'فنی',
        'Catalog' => 'مدیر محصولات',
        'Designer' => 'طراح',
        'Warehouse' => 'انبار',
        'Purchasing' => 'خرید',
        'Accounting' => 'حسابداری',
        'Admin' => 'مدیر (قدیمی)',
    ],

    'groups' => [
        'products' => [
            'label' => 'محصولات و قیمت‌ها',
            'permissions' => [
                'catalog.view' => ['label' => 'مشاهده محصولات و کاتالوگ'],
                'products.edit' => ['label' => 'ویرایش محصولات و تصاویر'],
                'products.delete' => ['label' => 'حذف محصولات'],
                'prices.view' => ['label' => 'مشاهده قیمت‌ها'],
                'prices.edit' => ['label' => 'ویرایش قیمت‌ها'],
                'prices.wholesale' => ['label' => 'قیمت همکار (عمده)', 'sensitive' => true],
                'categories.manage' => ['label' => 'دسته‌ها، رنگ‌ها و متریال‌ها'],
                'discounts.manage' => ['label' => 'تخفیف‌ها و حراج‌ها'],
                'blog.manage' => ['label' => 'مدیریت وبلاگ'],
            ],
        ],
        'orders' => [
            'label' => 'سفارش‌ها',
            'permissions' => [
                'orders.view' => ['label' => 'مشاهده سفارش‌ها'],
                'orders.create' => ['label' => 'ثبت سفارش'],
                'orders.edit' => ['label' => 'ویرایش سفارش'],
                'orders.update-status' => ['label' => 'تغییر وضعیت سفارش'],
                'orders.cancel' => ['label' => 'لغو و مرجوعی سفارش'],
                'orders.contact' => ['label' => 'تلفن و آدرس مشتری'],
                'orders.invoice' => ['label' => 'فاکتور و چاپ سفارش'],
            ],
        ],
        'quotes' => [
            'label' => 'پیش‌فاکتورها',
            'permissions' => [
                'quotes.view' => ['label' => 'مشاهده پیش‌فاکتورها'],
                'quotes.edit' => ['label' => 'ساخت و ویرایش پیش‌فاکتور'],
                'quotes.discount' => ['label' => 'تخفیف روی پیش‌فاکتور'],
                'quotes.convert' => ['label' => 'تبدیل پیش‌فاکتور به سفارش'],
            ],
        ],
        'production' => [
            'label' => 'طرح‌ها و تولید',
            'permissions' => [
                'bom.manage' => ['label' => 'ویرایش طرح‌ها و قطعات'],
                'designs.approve' => ['label' => 'تأیید طرح‌ها'],
                'designs.push-prices' => ['label' => 'اعمال قیمت پیشنهادی روی سایت'],
                'production.view' => ['label' => 'مشاهده تولید'],
                'production.update' => ['label' => 'ثبت مراحل تولید'],
            ],
        ],
        'inventory' => [
            'label' => 'انبار و خرید',
            'permissions' => [
                'inventory.view' => ['label' => 'مشاهده انبار'],
                'inventory.manage' => ['label' => 'ثبت حرکت انبار'],
                'purchasing.view' => ['label' => 'مشاهده خریدها'],
                'purchasing.request' => ['label' => 'درخواست خرید'],
                'purchasing.manage' => ['label' => 'سفارش خرید'],
                'purchasing.receive' => ['label' => 'رسید کالا'],
            ],
        ],
        'finance' => [
            'label' => 'مالی',
            'permissions' => [
                'costs.view' => ['label' => 'مشاهده هزینه و قیمت تمام‌شده', 'sensitive' => true],
                'costs.manage' => ['label' => 'مدیریت هزینه‌ها و قیمت مواد', 'sensitive' => true],
                'finance.view' => ['label' => 'گزارش‌های مالی و سود', 'sensitive' => true],
                'expenses.manage' => ['label' => 'ثبت هزینه‌های جاری', 'sensitive' => true],
                'payments.record' => ['label' => 'ثبت پرداخت'],
                'payments.void' => ['label' => 'ابطال پرداخت', 'sensitive' => true],
            ],
        ],
        'customers' => [
            'label' => 'مشتریان و فروش',
            'permissions' => [
                'customers.view' => ['label' => 'مشاهده مشتریان'],
                'customers.edit' => ['label' => 'ویرایش مشتریان'],
                'leads.manage' => ['label' => 'سرنخ‌ها و پیگیری'],
                'campaigns.manage' => ['label' => 'کمپین پیامکی'],
            ],
        ],
        'admin' => [
            'label' => 'مدیریت',
            'permissions' => [
                'dashboard.view' => ['label' => 'داشبورد'],
                'audit.view' => ['label' => 'گزارش تغییرات', 'sensitive' => true],
                'settings.manage' => ['label' => 'تنظیمات', 'sensitive' => true],
                'staff.manage' => ['label' => 'مدیریت کارکنان', 'sensitive' => true],
                'roles.manage' => ['label' => 'نقش‌ها و دسترسی‌ها', 'sensitive' => true],
            ],
        ],
    ],
];
