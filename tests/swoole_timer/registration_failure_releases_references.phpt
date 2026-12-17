--TEST--
swoole_timer: failed after and tick registration releases the argument and callback
--SKIPIF--
<?php
require __DIR__ . '/../include/skipif.inc';
skip('the interval must reach the core deadline check', PHP_INT_SIZE < 8 || SWOOLE_TIMER_MAX_MS < PHP_INT_MAX);
?>
--FILE--
<?php
require __DIR__ . '/../include/bootstrap.php';

use Swoole\Timer;

Swoole\Coroutine::set(['log_file' => DEV_NULL]);
// Once the clock has advanced, adding PHP_INT_MAX overflows the deadline after argument persistence.
Timer::after(1, static function () {
    foreach (['after', 'tick'] as $method) {
        $argument = new stdClass();
        $callback = static function () use ($method) {
            Assert::true(false, "$method callback must not run");
        };
        $argumentRef = WeakReference::create($argument);
        $callbackRef = WeakReference::create($callback);

        error_clear_last();
        $result = @Timer::$method(PHP_INT_MAX, $callback, $argument);
        if ($result !== false) {
            Timer::clear($result);
            throw new RuntimeException("$method unexpectedly accepted an overflowing deadline");
        }
        Assert::contains(error_get_last()['message'], 'add timer failed');

        unset($argument, $callback);
        Assert::null($argumentRef->get(), "$method retained the argument");
        Assert::null($callbackRef->get(), "$method retained the callback");
    }
    echo "DONE\n";
});
Swoole\Event::wait();
?>
--EXPECT--
DONE
