<?php
declare(strict_types=1);

namespace App\Auth;

use App\Security\Password;
use App\Users\UserRepository;

final class CryptImapAuthenticator implements ImapAuthenticator
{
    public function __construct(private UserRepository $users) {}

    public function authenticate(string $email, string $password): LoginResult
    {
        $hash = $this->users->passwordHash($email);
        return $hash !== null && Password::verifyDovecot($password, $hash) ? LoginResult::Ok : LoginResult::BadCredentials;
    }
}
