<?php

namespace App\Enums;

enum FinishedGoodsReason: string
{
    case COUNT = 'count';
    case PRODUCED = 'produced';
    case SOLD = 'sold';
    case DAMAGED = 'damaged';
    case OTHER = 'other';

    public function label(): string
    {
        return match ($this) {
            self::COUNT => 'شمارش',
            self::PRODUCED => 'تولید',
            self::SOLD => 'فروش',
            self::DAMAGED => 'آسیب',
            self::OTHER => 'سایر',
        };
    }

    public static function values(): array
    {
        return array_map(fn (self $c) => ['id' => $c->value, 'name' => $c->label()], self::cases());
    }
}
