<?php

namespace App\Data;

class PermissionList
{
    const string PREFIX = '';

    public static function get(): array
    {
        $permissions = [
            ['admin.index', 'مشاهده لیست پرسنل'],
            ['admin.create', 'افزودن پرسنل جدید'],
            ['admin.edit', 'ویرایش پرسنل'],
            ['admin.toggle', 'مسدودسازی پرسنل'],
            ['admin.login-as-admin', 'ورود به عنوان ادمین'],

            ['roles.permissions', 'مدیریت نقش ها و مجوز ها'],

            ['transaction.index', 'مشاهده لیست تراکنش ها'],

            ['session.index', 'مشاهده نشست های فعال'],
            ['session.destroy', 'حذف نشست های فعال'],

            ['user.index', 'مشاهده صفحه لیست کاربران'],
            ['user.inquiry', 'استعلام کاربر'],
            ['user.create', 'افزودن کاربر جدید'],
            ['user.edit', 'ویرایش کاربر'],
            ['user.edit-note', 'ویرایش یادداشت کاربر'],
            ['user.verify', 'تایید حساب کاربر'],
            ['user.excel', 'دانلود خروجی اکسل از لیست کاربران'],
            ['user.login-as-customer', 'ورود به عنوان کاربر'],

            ['referral_code.index', 'مشاهده کد های معرف'],
            ['referral_code.create', 'افزودن کد معرف'],
            ['referral_code.edit', 'ویرایش کد معرف'],

            ['setting.int.index', 'مشاهده تنظیمات داخلی'],
            ['setting.int.view-logs', 'مشاهده لاگ ها و خطاهای سیستم'],

            ['sweeper.management', 'مدیریت کانتینرهای Sweeper'],

            ['currency', 'مدیریت کوین ها'],
            ['market', 'مدیریت بازار'],
            ['ref-exchanges', 'مدیریت صرافی های مرجع'],
            ['ref-exchanges-spot-orders', 'مدیریت سفارش های اسپات در صرافی مرجع'],
            ['wallet', 'مدیریت کیف پول ها'],
            ['hd_wallet', 'مدیریت hd-wallet'],

            ['transaction', 'مدیریت تراکنش ها'],
            ['otc_order', 'مشاهده لیست سفارش ها'],
            ['spot', 'مشاهده لیست اسپات'],
            ['deposit', 'مشاهده لیست واریزی ها'],
            ['withdrawal', 'مشاهده لیست برداشت ها'],
            ['stock', 'مدیریت معجزه قرن'],
            ['api-system', 'مدیریت سیستم API'],
            ['bot-management', 'مدیریت ربات معاملاتی'],
            ['site-menu', 'مدیریت منوی لندینگ'],

            ['report', 'لیست گزارش ها'],
            ['admin-activity', 'مشاهده اکشن‌های ادمین‌ها'],
            ['view-logs', 'لیست ارورها'],

            ['notifications', 'لیست اعلان های مدیریت'],
            ['all_notifications', 'مشاهده تمام اعلان های مدیریت'],
            ['support', 'پشتیبانی کاربر'],
            ['viewTelescope', 'لاراول تلسکوپ'],
            ['viewPulse', 'مشاهده گزارش عملکرد API (لاراول پالس)'],

            ['accounting.login', 'ورود به پنل حسابداری'],

        ];

        return array_map(fn($permission) => [$permission[0], $permission[1]], $permissions);
    }
}
