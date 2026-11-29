<?php

namespace App\Enums;

enum ModerationActionType: string
{
    case Warning = 'warning';
    case Suspend = 'suspend';
    case Ban = 'ban';
    case Restore = 'restore';
    case ProfileApprove = 'profile_approve';
    case ProfileReject = 'profile_reject';
    case PhotoRemove = 'photo_remove';
    case AutoHide = 'auto_hide';
    case Note = 'note';
}
