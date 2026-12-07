<?php

namespace App\Enum;

enum RequestStatus: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
    case Done = 'done';

    /** Statuses that still hold a place on a slot. */
    public const ACTIVE = [self::Pending, self::Accepted];

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'En attente',
            self::Accepted => 'Acceptée',
            self::Declined => 'Refusée',
            self::Cancelled => 'Annulée',
            self::Expired => 'Expirée',
            self::Done => 'Terminée',
        };
    }

    /** CSS modifier used by the "badge" component. */
    public function badge(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Accepted => 'success',
            self::Done => 'info',
            default => 'muted',
        };
    }

    public function isActive(): bool
    {
        return in_array($this, self::ACTIVE, true);
    }
}
