<?php

namespace App\Enums;

enum ExpenseCategory: string
{
    case RENT = 'rent';
    case SALARY = 'salary';
    case UTILITIES = 'utilities';
    case TRANSPORT = 'transport';
    case MARKETING = 'marketing';
    case MAINTENANCE = 'maintenance';
    case OTHER = 'other';

    public function label(): string
    {
        return match ($this) {
            self::RENT => 'اجاره',
            self::SALARY => 'حقوق و دستمزد',
            self::UTILITIES => 'قبوض',
            self::TRANSPORT => 'حمل‌ونقل',
            self::MARKETING => 'تبلیغات',
            self::MAINTENANCE => 'تعمیر و نگهداری',
            self::OTHER => 'سایر',
        };
    }

    public static function values(): array
    {
        return array_map(fn (self $c) => ['id' => $c->value, 'name' => $c->label()], self::cases());
    }
}
