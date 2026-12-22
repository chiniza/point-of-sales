<?php

namespace App\Enums;

enum OrderType: string
{
    case InStore = 'in_store';
    case Takeaway = 'takeaway';
    case Delivery = 'delivery';

    public function label(): string
    {
        return match ($this) {
            self::InStore => 'En el lugar',
            self::Takeaway => 'Para llevar',
            self::Delivery => 'A domicilio',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
