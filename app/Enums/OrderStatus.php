<?php

namespace App\Enums;

enum OrderStatus: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Cancelled = 'cancelled';

    /** Pending may become confirmed or cancelled. Both of those are final. */
    public function canBecome(self $target): bool
    {
        return $this === self::Pending && $target !== self::Pending;
    }
}
