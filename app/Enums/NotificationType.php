<?php

namespace App\Enums;

enum NotificationType: string
{
    case LikeReceived = 'like_received';
    case MatchCreated = 'match_created';
    case MessageReceived = 'message_received';
    case ContactShared = 'contact_shared';
    case Moderation = 'moderation';
    case Reminder = 'reminder';
    // Purchases, renewals, expiry, refunds, grants: always delivered (they are about the member's money).
    case Premium = 'premium';
    case SuperLike = 'super_like';
}
