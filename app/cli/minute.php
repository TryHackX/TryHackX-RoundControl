<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/bootstrap.php';

use App\Admin\Maintenance;
use App\Support\Database;

try {
    foreach ((new Maintenance(Database::pdo()))->everyMinute(time()) as $ip) {
        echo "<5>RoundControl: the timed ban of $ip in panel-tempban ended\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, '<3>RoundControl: the every-minute job: ' . $e->getMessage() . "\n");
    exit(1);
}
