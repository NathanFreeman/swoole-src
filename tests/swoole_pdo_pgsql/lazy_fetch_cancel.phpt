--TEST--
swoole_pdo_pgsql: canceling an abandoned lazy statement yields only with hooks enabled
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
    foreach ([0, SWOOLE_HOOK_PDO_PGSQL] as $flags) {
        Swoole\Runtime::enableCoroutine($flags);
        Co\run(static function () use ($pm, $flags): void {
            $pdo = new PDO(pgsql_test_dsn($pm->getFreePort()), 'user', 'pass', [PDO::ATTR_EMULATE_PREPARES => true]);
            foreach (['unread', 'before-eof', 'drained', 'buffered'] as $mode) {
                $options = $mode === 'buffered' ? [] : [PDO::ATTR_PREFETCH => 0];
                $stmt = $pdo->prepare('SELECT 1', $options);
                $stmt->execute();
                if ($mode === 'before-eof' || $mode === 'drained') {
                    Assert::eq($stmt->fetchColumn(), 1);
                }
                if ($mode === 'drained') {
                    Assert::false($stmt->fetchColumn());
                }

                $done = new Swoole\Coroutine\Channel(1);
                go(static function () use (&$stmt, $done): void {
                    $stmt = null;
                    $done->push(true);
                });
                // Reading the last row does not consume EOF until the next fetch.
                $cancel = $mode === 'unread' || $mode === 'before-eof';
                Assert::same($done->isEmpty(), $cancel && $flags !== 0, $mode);
                Assert::true($done->pop(5));
                Assert::eq($pdo->query('SELECT 1')->fetchColumn(), 1);
            }
        });
    }
    $pm->kill();
    echo "DONE\n";
};
$pm->childFunc = static function () use ($pm): void {
    $server = stream_socket_server('tcp://127.0.0.1:' . $pm->getFreePort());
    $pm->wakeup();
    $reply = pgsql_test_result() . pgsql_test_packet('Z', 'I');
    for ($i = 0; $i < 2; $i++) {
        $client = pgsql_test_accept($server);
        foreach (['unread', 'before-eof', 'drained', 'buffered'] as $mode) {
            Assert::same(pgsql_test_read_message($client), ['Q', "SELECT 1\0"]);
            fwrite($client, $reply);

            if ($mode === 'unread' || $mode === 'before-eof') {
                $cancel = stream_socket_accept($server, 5);
                Assert::notEmpty($cancel);
                stream_set_timeout($cancel, 5);
                Assert::same(pgsql_test_read_exact($cancel, 16), pack('NNNN', 16, 80877102, 1234, 5678));
                usleep(50000);
                if ($mode === 'before-eof') {
                    // libpq expects EOF. Unexpected data makes PQcancelPoll fail.
                    fwrite($cancel, '!');
                }
                fclose($cancel);
            } else {
                // The next query must arrive without opening a cancellation connection.
                $read = [$server, $client];
                $write = $except = null;
                Assert::same(stream_select($read, $write, $except, 5), 1);
                Assert::same(array_values($read), [$client]);
            }
            Assert::same(pgsql_test_read_message($client), ['Q', "SELECT 1\0"]);
            fwrite($client, $reply);
        }
        pgsql_test_read_message($client);
        fclose($client);
    }
};
$pm->childFirst();
$pm->run();
?>
--EXPECT--
DONE
