<?php
declare(strict_types=1);

namespace App\Users;

use App\Admin\AdminRepository;
use App\Settings\Settings;
use PDO;

final class NamePolicy
{
    private UserRepository $users;

    public function __construct(private PDO $pdo)
    {
        $this->users = new UserRepository($pdo);
    }

    /** @return array<string,mixed> */
    public function check(string $local, string $email): array
    {
        $why = [];
        if ($this->users->exists($email)) {
            $why['taken'] = true;
        }
        if (($from = $this->users->aliasesFrom($email)) !== []) {
            $why['alias_source'] = $from;
        }
        if ($this->users->pending($email)) {
            $why['pending'] = true;
        }
        if (($reserved = Accounts::reservedBy($local, Settings::get('reserved_local_parts'))) !== null) {
            $why['reserved_' . $reserved[0]] = $reserved[1];
        }
        if ($this->users->filesLeft($email)) {
            $why['files_left'] = true;
        }
        if ($this->users->webmailLeft($email)) {
            $why['webmail_left'] = true;
        }
        if (($deleted = $this->users->deletedAt($email, Settings::int('deleted_name_hold_days'))) !== null) {
            $why['deleted'] = $deleted;
        }
        if (($to = $this->users->aliasesPointingTo($email)) !== []) {
            $why['alias_target'] = $to;
        }
        if ((new AdminRepository($this->pdo))->findByEmail($email) !== null) {
            $why['admin_login'] = true;
        }
        return $why;
    }
}
