<?php

namespace App\Enums;

enum PaymentApprovalStatus: string
{
    case Approved = 'approved';
    case Pending = 'pending';
    case Denied = 'denied';

    public function label(): string
    {
        return match ($this) {
            self::Approved => 'Aprobado',
            self::Pending => 'En espera de aprobación',
            self::Denied => 'Rechazado',
        };
    }
}
