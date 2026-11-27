<?php

namespace App\Enums;

enum OpeningBalanceStatusEnum: string
{
    case Draft = 'draft';
    case Confirmed = 'confirmed';
    case Cancelled = 'cancelled';
}
