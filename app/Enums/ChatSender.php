<?php

namespace App\Enums;

/**
 * Which end of an order chat a message came from.
 *
 * A role, not a person. The app asks "is this mine?" to pick a side of the
 * screen, and that has to stay answerable after an account is deleted — so
 * the side is stored rather than derived from a user id that may be gone.
 */
enum ChatSender: string
{
    case Customer = 'customer';
    case Rider = 'rider';

    /*
     * Lines the platform writes itself: "your delivery partner changed".
     * Shown centred, belonging to neither side, and never counted as unread —
     * nobody needs a badge telling them the platform spoke.
     */
    case System = 'system';

    /** The side opposite this one, or null for a system line. */
    public function other(): ?self
    {
        return match ($this) {
            self::Customer => self::Rider,
            self::Rider => self::Customer,
            self::System => null,
        };
    }
}
