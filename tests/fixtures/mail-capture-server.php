<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
$bootstrapApp = require $root . '/bootstrap.php';
require_once $root . '/framework/Console.php';
$app = new \Osoni\Application($argv[1], [
    'name' => 'Osoni test',
    'environment' => 'local',
    'debug' => false,
    'secure_cookie' => false,
    'database' => ['driver' => 'sqlite', 'database' => ':memory:'],
]);
exit((new \Osoni\Console($app))->run([
    'mail:serve', '--smtp-port=' . $argv[2], '--web-port=' . $argv[3],
]));
