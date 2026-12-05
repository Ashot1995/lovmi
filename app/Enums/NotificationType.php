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
    // 💌 A like with a personal message: shows who it is from and the message (the sender chose to write).
    case LikeMessage = 'like_message';
    // Automatic re-engagement (inactivity, new profiles, unfinished registration); payload.kind says which.
    case Reengagement = 'reengagement';
}
