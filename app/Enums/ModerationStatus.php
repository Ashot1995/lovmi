<?php

namespace App\Enums;

enum ModerationStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    // Hidden automatically after several reports, waiting for a moderator.
    case Held = 'held';
    // Edited after a rejection or hold: stays out of discovery until a moderator approves it.
    case Resubmitted = 'resubmitted';
}
