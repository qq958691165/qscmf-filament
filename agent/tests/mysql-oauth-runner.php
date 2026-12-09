<?php

declare(strict_types=1);

// Lock probes followed by sequential recovery, NOT complete parallel races.
// Each case gets its own runner-created schema and PHPUnit process.
// Usage: php tests/mysql-oauth-runner.php <mysql-host> <local-credentials-env-file>
require dirname(__DIR__).'/vendor/autoload.php';

$host = $argv[1] ?? '';
if (! filter_var($host, FILTER_VALIDATE_IP) || ! isset($argv[2])) {
    fwrite(STDERR, "Supply an explicit MySQL IP address and local credentials env file.\n");
    exit(2);
}
$values = Dotenv\Dotenv::parse(file_get_contents($argv[2]));
$exit = 0;
foreach ([
    'test_mysql_oauth_delete_lock_first_serialises_refresh',
    'test_mysql_oauth_refresh_lock_first_serialises_delete',
] as $case) {
    $database = 'agent_rr_test_'.bin2hex(random_bytes(8));
    if (preg_match('/^agent_rr_test_[a-f0-9]{16}$/D', $database) !== 1) {
        throw new RuntimeException('Invalid disposable schema name.');
    }
    $pdo = null;
    $created = false;
    try {
        $pdo = new PDO('mysql:host='.$host.';port=3306;charset=utf8mb4', $values['DB_USERNAME'], $values['DB_PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $created = true;
        fwrite(STDOUT, 'DISPOSABLE_SCHEMA='.$database.' CASE='.$case.PHP_EOL);
        fflush(STDOUT);
        $env = array_merge(getenv(), [
            'AGENT_RR_HOST' => $host, 'AGENT_RR_DATABASE' => $database, 'AGENT_RR_CASE' => $case,
            'AGENT_RR_USER' => $values['DB_USERNAME'], 'AGENT_RR_PASSWORD' => $values['DB_PASSWORD'],
        ]);
        // 子进程输出先落临时文件、退出后再整体打印：
        //  - 不能直接共享父进程 STDOUT：两个进程会互相覆盖对方已经写出的行（曾导致第一个用例整段丢失）；
        //  - 也不能用管道读完 stdout 再读 stderr：任一管道写满 64K 就会互相等待而挂起。
        $outFile = (string) tempnam(sys_get_temp_dir(), 'agent-oauth-out-');
        $errFile = (string) tempnam(sys_get_temp_dir(), 'agent-oauth-err-');
        $process = proc_open([PHP_BINARY, 'vendor/bin/phpunit', '-c', 'phpunit.xml', 'tests/Feature/OAuthMysqlConcurrencyTest.php', '--filter', $case.'$', '--colors=never'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'w']], $pipes, dirname(__DIR__), $env);
        if (! is_resource($process)) {
            @unlink($outFile);
            @unlink($errFile);
            throw new RuntimeException('PHPUnit process could not start.');
        }
        $exit = proc_close($process);
        $childStdout = (string) file_get_contents($outFile);
        $childStderr = (string) file_get_contents($errFile);
        @unlink($outFile);
        @unlink($errFile);
        fwrite(STDOUT, '---- BEGIN '.$case.' phpunit_exit='.$exit.PHP_EOL.$childStdout.$childStderr.'---- END '.$case.PHP_EOL);
        fflush(STDOUT);
    } catch (Throwable $e) {
        // Never print credentials or connection configuration through traces.
        fwrite(STDERR, 'MySQL OAuth runner failed: '.get_class($e).' code='.$e->getCode().PHP_EOL);
        $exit = 2;
    } finally {
        // Never drop an existing schema: only the exact name this run created.
        if ($created && $pdo !== null) {
            $pdo->exec('DROP DATABASE `'.$database.'`');
            $check = $pdo->prepare('SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = ?');
            $check->execute([$database]);
            if ((int) $check->fetchColumn() !== 0) {
                throw new RuntimeException('Disposable schema cleanup failed.');
            }
            fwrite(STDOUT, 'DISPOSABLE_SCHEMA_DROPPED='.$database.' VERIFIED_ABSENT=1'.PHP_EOL);
        }
    }
    if ($exit !== 0) {
        break; // Stop at the first failed case; do not hide it behind a later run.
    }
}
exit($exit);
