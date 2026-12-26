<?php
declare(strict_types=1);

namespace App\Auth;

interface ImapAuthenticator
{
    public function authenticate(string $email, string $password): LoginResult;
}
