<?php
declare(strict_types=1);

namespace App\Auth;

use App\Admin\AdminRepository;
use App\Security\Password;

final class AdminAuthenticator
{
    private const DUMMY_HASH = '$argon2id$v=19$m=65536,t=4,p=1$MzhGbDhMZVVya0F6NDh0NQ$m17wfOCv9qhOCRhWdzyw5LNGQtaF2PFSNfLBnXCcHKo';

    public function __construct(private AdminRepository $admins) {}

    /**
     * @param bool|null $exists
     * @return array{id:int,pwd_hash:string}|null
     */
    public function verify(string $email, string $password, ?bool &$exists = null): ?array
    {
        $row    = $this->admins->findByEmail($email);
        $exists = $row !== null;
        $valid  = Password::verifyAdmin($password, $row !== null ? (string) $row['pwd_hash'] : self::DUMMY_HASH);

        return $valid && $row !== null ? ['id' => (int) $row['id'], 'pwd_hash' => (string) $row['pwd_hash']] : null;
    }
}
