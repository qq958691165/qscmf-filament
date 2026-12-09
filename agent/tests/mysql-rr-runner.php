<?php

declare(strict_types=1);

// Opt-in integration runner. Credentials are read locally, never printed or written to project config.
// Usage: php tests/mysql-rr-runner.php <mysql-host> <local-credentials-env-file>
require dirname(__DIR__).'/vendor/autoload.php';

$host = $argv[1] ?? '';
if (! filter_var($host, FILTER_VALIDATE_IP) || ! isset($argv[2])) {
    fwrite(STDERR, "Supply an explicit MySQL IP address and local credentials env file.\n");
    exit(2);
}
$values = Dotenv\Dotenv::parse(file_get_contents($argv[2]));
$database = 'agent_rr_test_'.bin2hex(random_bytes(8));
$pdo = null;
$exit = 2;
try {
    $pdo = new PDO('mysql:host='.$host.';port=3306;charset=utf8mb4', $values['DB_USERNAME'], $values['DB_PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    echo 'DISPOSABLE_SCHEMA='.$database.PHP_EOL;
    fflush(STDOUT);
    $env = array_merge(getenv(), [
        'AGENT_RR_HOST' => $host, 'AGENT_RR_DATABASE' => $database,
        'AGENT_RR_USER' => $values['DB_USERNAME'], 'AGENT_RR_PASSWORD' => $values['DB_PASSWORD'],
    ]);
    $process = proc_open([PHP_BINARY, 'vendor/bin/phpunit', '-c', 'phpunit.xml', 'tests/Feature/ResourceWriteToolsTest.php', '--filter', 'test_mysql_rr_', '--colors=never'], [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, dirname(__DIR__), $env);
    $exit = proc_close($process);
} catch (Throwable $e) {
    // Do not leak credentials or connection configuration through traces.
    fwrite(STDERR, 'RR runner failed: '.get_class($e).' code='.$e->getCode().PHP_EOL);
} finally {
    if ($pdo !== null) {
        $pdo->exec('DROP DATABASE IF EXISTS `'.$database.'`');
        echo 'DISPOSABLE_SCHEMA_DROPPED='.$database.PHP_EOL;
    }
}
exit($exit);
