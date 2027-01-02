--TEST--
swoole_pdo_pgsql: notification waits respect hook flags and leave the connection usable after cancellation
--SKIPIF--
<?php
require __DIR__ . '/../include/skipif.inc';
skip_if_not_defined('SWOOLE_HOOK_PDO_PGSQL');
?>
--FILE--
<?php
require __DIR__ . '/../include/bootstrap.php';
require __DIR__ . '/../include/api/pgsql_test_server.php';

$methods = [PDO::class => 'pgsqlGetNotify'];
if (class_exists(Pdo\Pgsql::class)) {
    $methods[Pdo\Pgsql::class] = 'getNotify';
}

$pm = new ProcessManager;
$pm->parentFunc = function () use ($pm, $methods) {
    Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_PDO_PGSQL);
    Co\run(function () use ($pm, $methods) {
        foreach ($methods as $class => $method) {
            $options = [PDO::ATTR_EMULATE_PREPARES => true];
            $pdo = new $class(pgsql_test_dsn($pm->getFreePort()), 'user', 'pass', $options);
            $done = new Swoole\Coroutine\Channel(1);
            $wait = static function (int $timeout) use ($pdo, $method, $done): void {
                $done->push([$pdo->$method(PDO::FETCH_ASSOC, $timeout)]);
            };
            foreach ([0, SWOOLE_HOOK_PDO_PGSQL] as $flags) {
                Swoole\Runtime::enableCoroutine($flags);
                go($wait, 20);
                // A blocking wait completes before go() returns.
                Assert::same($done->isEmpty(), $flags !== 0);
                Assert::same($done->pop(2), [false]);
            }

            $cid = go($wait, 2000);
            Assert::true(Co::cancel($cid));
            Assert::same($done->pop(2), [false]);
            Assert::eq($pdo->query('SELECT 1')->fetchColumn(), 1);

            // Let the server send the notification only after the waiting coroutine yields.
            Swoole\Timer::after(20, function () use ($pdo, $method, $pm) {
                Assert::throws(fn () => $pdo->$method(PDO::FETCH_ASSOC, 0), PDOException::class);
                $pm->wakeup();
            });
            Assert::same($pdo->$method(PDO::FETCH_NUM, 2000), ['channel', 1234, 'hello']);
            Assert::false($pdo->$method(PDO::FETCH_ASSOC, 0));
            Assert::eq($pdo->query('SELECT 1')->fetchColumn(), 1);
            unset($wait, $pdo);
        }
    });
    $pm->kill();
    echo "DONE\n";
};
$pm->childFunc = function () use ($pm, $methods) {
    $server = stream_socket_server('tcp://127.0.0.1:' . $pm->getFreePort());
    $pm->wakeup();
    $reply = pgsql_test_result() . pgsql_test_packet('Z', 'I');
    foreach ($methods as $method) {
        $client = pgsql_test_accept($server);
        Assert::same(pgsql_test_read_message($client), ['Q', "SELECT 1\0"]);
        fwrite($client, $reply);
        $pm->wait();
        fwrite($client, pgsql_test_packet('A', pack('N', 1234) . "channel\0hello\0"));
        Assert::same(pgsql_test_read_message($client), ['Q', "SELECT 1\0"]);
        fwrite($client, $reply);
        pgsql_test_read_message($client);
        fclose($client);
    }
};
$pm->childFirst();
$pm->run();
?>
--EXPECT--
DONE
