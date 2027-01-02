--TEST--
swoole_pdo_pgsql: a buffered query discards an earlier result when the connection drops
--SKIPIF--
<?php
require __DIR__ . '/../include/skipif.inc';
skip_if_not_defined('SWOOLE_HOOK_PDO_PGSQL');
?>
--FILE--
<?php
require __DIR__ . '/../include/bootstrap.php';
require __DIR__ . '/../include/api/pgsql_test_server.php';

$pm = new ProcessManager;
$pm->parentFunc = static function () use ($pm): void {
    Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_PDO_PGSQL);
    Co\run(static function () use ($pm): void {
        $pdo = new PDO(pgsql_test_dsn($pm->getFreePort()), 'user', 'pass', [
            PDO::ATTR_EMULATE_PREPARES => true,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        try {
            $pdo->query('SELECT 1; SELECT 2');
            Assert::true(false, 'the first result masked the disconnect');
        } catch (PDOException $e) {
            Assert::same($e->getCode(), '08006');
        }
    });
    $pm->kill();
    echo "DONE\n";
};
$pm->childFunc = static function () use ($pm): void {
    $server = stream_socket_server('tcp://127.0.0.1:' . $pm->getFreePort());
    $pm->wakeup();
    $client = pgsql_test_accept($server);
    Assert::same(pgsql_test_read_message($client), ['Q', "SELECT 1; SELECT 2\0"]);
    // Complete only the first SELECT, then disconnect before the second result and ReadyForQuery.
    fwrite($client, pgsql_test_result());
    usleep(100000);
    fclose($client);
};
$pm->childFirst();
$pm->run();
?>
--EXPECT--
DONE
