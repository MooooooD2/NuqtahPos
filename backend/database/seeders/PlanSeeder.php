<?php

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Seeder;

class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            [
                'id' => 'basic',
                'name' => 'Basic',
                'monthly_price' => 700,
                'annual_price' => 7000,
                'trial_days' => 14,
                'max_users' => 3,
                'max_products' => 500,
                'sort_order' => 1,
                'features' => [
                    ['ar' => 'نقطة البيع (POS) السريعة',            'en' => 'Fast Point of Sale (POS)'],
                    ['ar' => 'إدارة المخزون الأساسية',               'en' => 'Basic inventory management'],
                    ['ar' => 'تقارير المبيعات الأساسية',              'en' => 'Basic sales reports'],
                    ['ar' => 'حتى 3 مستخدمين',                       'en' => 'Up to 3 users'],
                    ['ar' => 'حتى 500 منتج',                          'en' => 'Up to 500 products'],
                    ['ar' => 'دعم عبر البريد الإلكتروني',             'en' => 'Email support'],
                ],
            ],
            [
                'id' => 'pro',
                'name' => 'Pro',
                'monthly_price' => 1300,
                'annual_price' => 13000,
                'trial_days' => 14,
                'max_users' => 10,
                'max_products' => null,
                'sort_order' => 2,
                'features' => [
                    ['ar' => 'كل مميزات Basic',                       'en' => 'Everything in Basic'],
                    ['ar' => 'منتجات غير محدودة',                     'en' => 'Unlimited products'],
                    ['ar' => 'تقارير وتحليلات متقدمة',                'en' => 'Advanced reports & analytics'],
                    ['ar' => 'وحدة المحاسبة المتكاملة',               'en' => 'Integrated accounting module'],
                    ['ar' => 'أوامر الشراء وإدارة الموردين',          'en' => 'Purchase orders & supplier management'],
                    ['ar' => 'حتى 10 مستخدمين',                       'en' => 'Up to 10 users'],
                    ['ar' => 'تكامل واتساب',                           'en' => 'WhatsApp integration'],
                    ['ar' => 'دعم ذو أولوية',                          'en' => 'Priority support'],
                ],
            ],
            [
                'id' => 'enterprise',
                'name' => 'Enterprise',
                'monthly_price' => 2500,
                'annual_price' => 25000,
                'trial_days' => 30,
                'max_users' => null,
                'max_products' => null,
                'sort_order' => 3,
                'features' => [
                    ['ar' => 'كل مميزات Pro',                          'en' => 'Everything in Pro'],
                    ['ar' => 'مستخدمون غير محدودون',                  'en' => 'Unlimited users'],
                    ['ar' => 'فروع ومستودعات متعددة',                 'en' => 'Multi-branch & warehouses'],
                    ['ar' => 'مجموعات عملاء وعروض ترويجية',           'en' => 'Customer groups & promotions'],
                    ['ar' => 'تقارير الميزانية مقابل الفعلي',         'en' => 'Budget vs Actual reports'],
                    ['ar' => 'تقارير مالية احترافية',                 'en' => 'Professional financial reports'],
                    ['ar' => 'وصول كامل لـ API',                      'en' => 'Full API access'],
                    ['ar' => 'مدير حساب مخصص',                        'en' => 'Dedicated account manager'],
                ],
            ],
        ];

        foreach ($plans as $data) {
            Plan::updateOrCreate(['id' => $data['id']], $data);
        }

        // Landing page defaults — currency shown on public pricing + the "Save X%" annual badge
        \Illuminate\Support\Facades\DB::connection('mysql')
            ->table('settings')
            ->updateOrInsert(['key' => 'landing_currency'], ['value' => 'EGP']);
        \Illuminate\Support\Facades\DB::connection('mysql')
            ->table('settings')
            ->updateOrInsert(['key' => 'landing_annual_discount_percent'], ['value' => '17']);
        // Sitewide promo discount shown as a strikethrough price on every plan — matches the launch-offer popup copy
        \Illuminate\Support\Facades\DB::connection('mysql')
            ->table('settings')
            ->updateOrInsert(['key' => 'landing_promo_discount_percent'], ['value' => '10']);
    }
}
