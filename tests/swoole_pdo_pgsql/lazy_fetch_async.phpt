--TEST--
swoole_pdo_pgsql: lazy execute, fetch and result cleanup yield on fragmented replies
--SKIPIF--
<?php
require __DIR__ . '/../include/skipif.inc';
skip_if_not_defined('SWOOLE_HOOK_PDO_PGSQL');
skip_if_php_version_lower_than('8.5');
?>
--FILE--
<?php
require __DIR__ . '/../include/bootstrap.php';
require __DIR__ . '/../include/api/pgsql_test_server.php';

$pm = new ProcessManager;
$pm->parentFunc = static function () use ($pm): void {
    Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_PDO_PGSQL);
    Co\run(static function () use ($pm): void {
        $pdo = new PDO(pgsql_test_dsn($pm->getFreePort()), 'user', 'pass', [PDO::ATTR_EMULATE_PREPARES => true]);
        $stmt = $pdo->prepare('VALUES (1), (2)', [PDO::ATTR_PREFETCH => 0]);
        $ticks = 0;
        $timer = Swoole\Timer::tick(10, static function () use (&$ticks): void {
            $ticks++;
        });
        try {
            $stmt->execute();
            Assert::greaterThan($ticks, 0, 'execute blocked the event loop');
            Assert::eq($stmt->fetchColumn(), 1);

            $ticks = 0;
            Assert::eq($stmt->fetchColumn(), 2);
            Assert::greaterThan($ticks, 0, 'fetch blocked the event loop');

            $ticks = 0;
            Assert::false($stmt->fetchColumn());
            Assert::greaterThan($ticks, 0, 'waiting for ReadyForQuery blocked the event loop');
            Assert::eq($pdo->query('SELECT 1')->fetchColumn(), 1);
        } finally {
            Swoole\Timer::clear($timer);
        }
    });
    $pm->kill();
    echo "DONE\n";
};
$pm->childFunc = static function () use ($pm): void {
    $server = stream_socket_server('tcp://127.0.0.1:' . $pm->getFreePort());
    $pm->wakeup();
    $client = pgsql_test_accept($server);
    Assert::same(pgsql_test_read_message($client)[0], 'Q');
    usleep(150000);
    fwrite($client, pgsql_test_packet('T', pack('n', 1) . "value\0" . pack('NnNnNn', 0, 0, 23, 4, 0xFFFFFFFF, 0))
        . pgsql_test_packet('D', pack('nN', 1, 1) . '1'));
    usleep(150000);
    fwrite($client, pgsql_test_packet('D', pack('nN', 1, 1) . '2') . pgsql_test_packet('C', "SELECT 2\0"));
    usleep(150000);
    fwrite($client, pgsql_test_packet('Z', 'I'));
    Assert::same(pgsql_test_read_message($client)[0], 'Q');
    fwrite($client, pgsql_test_result() . pgsql_test_packet('Z', 'I'));
};
$pm->childFirst();
$pm->run();
?>
--EXPECT--
DONE
