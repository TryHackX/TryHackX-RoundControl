<?php
declare(strict_types=1);

namespace App\Auth;

enum LoginResult
{
    case Ok;
    case BadCredentials;
    case Unavailable;
    case Locked;
}
