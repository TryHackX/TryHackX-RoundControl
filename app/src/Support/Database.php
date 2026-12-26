<?php
declare(strict_types=1);

namespace App\Support;

use PDO;
use Throwable;

final class Database
{
    private const CONNECT_SECONDS = 3;
    private const READ_SECONDS    = 10;

    private static ?PDO $pdo = null;
    private static ?Throwable $down = null;

    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }
        if (self::$down !== null) {
            throw self::$down;
        }

        $start = microtime(true);
        ini_set('mysqlnd.net_read_timeout', (string) self::READ_SECONDS);
        try {
            self::$pdo = new PDO(
                (string) Env::get('PANEL_DB_DSN', ''),
                (string) Env::get('PANEL_DB_USER', 'root'),
                (string) Env::get('PANEL_DB_PASS', ''),
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                    PDO::ATTR_TIMEOUT            => self::CONNECT_SECONDS,
                ]
            );
        } catch (Throwable $e) {
            if (microtime(true) - $start > 1.0) {
                self::$down = $e;
            }
            throw $e;
        } finally {
            ini_restore('mysqlnd.net_read_timeout');
        }

        return self::$pdo;
    }
}
