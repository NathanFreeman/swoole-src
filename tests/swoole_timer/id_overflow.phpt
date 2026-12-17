--TEST--
swoole_timer: out-of-range IDs must not match or clear a live timer on Win64
--SKIPIF--
<?php
require __DIR__ . '/../include/skipif.inc';
skip('64-bit integers are required', PHP_INT_SIZE < 8);
?>
--FILE--
<?php
require __DIR__ . '/../include/bootstrap.php';

use Swoole\Timer;

$id = Timer::after(60000, static function () {
    Assert::true(false);
});
Assert::true(Timer::exists($id));
$before = Timer::info($id);

// The first two IDs have the same low 32 bits as the live timer.
$wrap = 1 << 32;
$invalidIds = [$id + $wrap, $id - $wrap, 2147483648, -2147483649, PHP_INT_MAX, PHP_INT_MIN, 0, -1];
foreach ($invalidIds as $invalid) {
    Assert::false(Timer::exists($invalid), "exists matched ID $invalid");
    Assert::null(Timer::info($invalid), "info matched ID $invalid");
    Assert::false(Timer::clear($invalid), "clear accepted ID $invalid");
    Assert::same(Timer::info($id), $before);
}
Assert::true(Timer::clear($id));
Swoole\Event::wait();
echo "DONE\n";
?>
--EXPECT--
DONE
