<?php

namespace App\Enums;

enum SecurityPurpose: string
{
    case PasswordSetup = 'password_setup';
    case SocialLink = 'social_link';
    case SocialUnlink = 'social_unlink';
}
