<?php

namespace App\Enums;

enum UserStatus: string
{
    case Registering = 'registering';
    case Active = 'active';
    case Hidden = 'hidden';
    case Suspended = 'suspended';
    case Banned = 'banned';
    case Deleted = 'deleted';
}
