<?php

declare(strict_types=1);

namespace Revolt\EventLoop\Driver;

use PHPUnit\Framework\TestCase;
use Revolt\EventLoop\Driver;
use Revolt\EventLoop\InvalidCallbackError;
use Revolt\EventLoop\UncaughtThrowable;
use Revolt\EventLoop\UnsupportedFeatureException;

if (!\defined("SIGUSR1")) {
    \define("SIGUSR1", 30);
}
if (!\defined("SIGUSR2")) {
    \define("SIGUSR2", 31);
}

if (!\defined("PHP_INT_MIN")) {
    \define("PHP_INT_MIN", ~PHP_INT_MAX);
}

abstract class DriverTest extends TestCase
{
    /**
     * @return array{resource, resource}
     */
    protected static function isWindows(): bool
    {
        return \DIRECTORY_SEPARATOR === "\\";
    }

    protected static function createSocketPair(): array
    {
        $sockets = \stream_socket_pair(
            self::isWindows() ? STREAM_PF_INET : STREAM_PF_UNIX,
            STREAM_SOCK_STREAM,
            STREAM_IPPROTO_IP,
        );

        if (!$sockets) {
            self::fail("Failed to create socket pair");
        }

        return $sockets;
    }

    public Driver $loop;

    /**
     * The DriverFactory to run this test on.
     *
     * @return callable
     */
    abstract public function getFactory(): callable;

    public function setUp(): void
    {
        $this->loop = ($this->getFactory())();
        \gc_collect_cycles();
    }

    public function tearDown(): void
    {
        unset($this->loop);
    }

    public function testCancelAfterStreamIsClosed(): void
    {
        [$left, $right] = self::createSocketPair();

        $callbackId = $this->loop->onReadable($left, static function () {
            // nothing
        });

        $this->loop->defer(function () use ($callbackId, $left): void {
            \fclose($left);
            $this->loop->cancel($callbackId);
        });

        $this->loop->delay(0.1, function (): void {
            $this->loop->stop();
        });

        $this->loop->run();

        \fclose($right);

        self::assertNotContains($callbackId, $this->loop->getIdentifiers());
    }

    /**
     * epoll and kqueue refuse devices such as /dev/null and /dev/urandom, so a driver needs a fallback
     * to watch them at all. That fallback must not turn into a busy loop while there is nothing to do.
     *
     * The test measures the CPU time of the process, because counting callback invocations cannot
     * tell a busy loop apart: a loop can spin without invoking the callback at all, while a callback
     * left enabled on a stream that is always ready is rightly invoked on every tick. The loop itself
     * has no hook to count its ticks.
     */
    public function testRefusedStreamDoesNotSpin(): void
    {
        if (self::isWindows()) {
            self::markTestSkipped('Skip on Windows');
        }

        // PHP flags /dev/null as seekable on Linux, while /dev/urandom isn't, and epoll refuses both
        $stream = \fopen(\PHP_OS_FAMILY === 'Linux' ? '/dev/urandom' : '/dev/null', 'r');
        $before = \getrusage();

        try {
            $this->start(function (Driver $loop) use ($stream): void {
                // runs once where the stream is reported readable, never where it is not
                $readableId = $loop->onReadable($stream, static function (string $callbackId) use ($loop): void {
                    $loop->cancel($callbackId);
                });

                $loop->delay(0.5, function () use ($loop, $readableId): void {
                    $loop->cancel($readableId);
                });
            });
        } finally {
            \fclose($stream);
        }

        $after = \getrusage();

        $cpu = static fn (array $usage): float => $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6
            + $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1e6;

        // Idle waiting for half a second costs about a millisecond of CPU, spinning costs a lot more.
        self::assertLessThan(0.05, $cpu($after) - $cpu($before));
    }

    /**
     * stream_select() reports regular files as readable, at EOF too, so a reader sees the end.
     */
    public function testEmptyRegularFileIsReadable(): void
    {
        $file = \tmpfile();
        $invoked = false;

        $this->loop->onReadable($file, function (string $callbackId) use (&$invoked): void {
            $invoked = true;
            $this->loop->cancel($callbackId);
        });

        $guardId = $this->loop->delay(0.5, function (): void {
            $this->loop->stop();
        });

        try {
            $this->loop->run();
        } finally {
            $this->loop->cancel($guardId);
            \fclose($file);
        }

        self::assertTrue($invoked);
    }

    public function testCorrectTimeoutIfBlockingBeforeActivate(): void
    {
        $start = 0;
        $invoked = 0;

        $this->start(function (Driver $loop) use (&$start, &$invoked): void {
            $loop->defer(function () use ($loop, &$start, &$invoked) {
                $start = \microtime(true);

                $loop->delay(1, function () use (&$invoked) {
                    $invoked = \microtime(true);
                });

                \usleep(500000);
            });
        });

        self::assertNotSame(0, $start);
        self::assertNotSame(0, $invoked);

        // The tolerance is for timers firing slightly early, see the test below.
        self::assertGreaterThanOrEqual(0.995, $invoked - $start);
        // Counting from the activation after blocking would take 1.5 seconds. The margin to that
        // leaves room for runners that oversleep, which CI runners on macOS do.
        self::assertLessThan(1.25, $invoked - $start);
    }

    public function testCorrectTimeoutIfBlockingBeforeDelay(): void
    {
        $start = 0;
        $invoked = 0;

        $this->start(function (Driver $loop) use (&$start, &$invoked): void {
            $start = \microtime(true);

            \usleep(500000);

            $loop->delay(1, function () use (&$invoked) {
                $invoked = \microtime(true);
            });
        });

        self::assertNotSame(0, $start);
        self::assertNotSame(0, $invoked);

        // Counting from the tick start before blocking would take only 1 second. The tolerance is for
        // timers firing slightly early: microtime() here and the clocks of the drivers drift apart, as
        // they do on Windows, and libevent rounds timeouts to milliseconds.
        self::assertGreaterThanOrEqual(1.495, $invoked - $start);
        // Generous, as CI runners on macOS oversleep by more than 0.1 seconds.
        self::assertLessThan(1.75, $invoked - $start);
    }

    public function testLoopTerminatesWithOnlyUnreferencedCallbacks(): void
    {
        $this->start(function (Driver $loop) use (&$end): void {
            $loop->unreference($loop->onReadable(STDIN, static function (): void {
            }));
            $w = $loop->delay(10, static function (): void {
            });
            $loop->defer(function () use ($loop, $w): void {
                $loop->cancel($w);
            });
            $end = true;
        });
        self::assertTrue($end);
    }

    /** This MUST NOT have a "test" prefix, otherwise it's executed as test and marked as risky. */
    public function checkForSignalCapability(): void
    {
        if (!\extension_loaded('posix')) {
            self::markTestSkipped("ext-posix is required for sending test signals. Skipping.");
        }

        try {
            $callbackId = $this->loop->onSignal(SIGUSR1, static function (): void {
            });
            $this->loop->cancel($callbackId);
        } catch (UnsupportedFeatureException) {
            self::markTestSkipped("The event loop is not capable of handling signals properly. Skipping.");
        }
    }

    private function checkForSignalAlarm(): void
    {
        $this->checkForSignalCapability();

        if (!\function_exists('pcntl_alarm')) {
            self::markTestSkipped("pcntl_alarm() is required for a signal sent from outside the loop. Skipping.");
        }
    }

    public function testCallbackUnrefRerefRunResult(): void
    {
        $invoked = false;
        $this->start(function (Driver $loop) use (&$invoked): void {
            $callbackId = $loop->defer(function () use (&$invoked): void {
                $invoked = true;
            });
            $loop->unreference($callbackId);
            $loop->unreference($callbackId);
            $loop->reference($callbackId);
        });
        self::assertTrue($invoked);
    }

    public function testDeferCallbackUnrefRunResult(): void
    {
        $invoked = false;
        $this->start(function (Driver $loop) use (&$invoked): void {
            $callbackId = $loop->defer(function () use (&$invoked): void {
                $invoked = true;
            });
            $loop->unreference($callbackId);
        });
        self::assertFalse($invoked);
    }

    public function testDelayCallbackUnrefRunResult(): void
    {
        $invoked = false;
        $this->start(function (Driver $loop) use (&$invoked): void {
            $callbackId = $loop->delay(2, function () use (&$invoked): void {
                $invoked = true;
            });
            $loop->unreference($callbackId);
            $loop->unreference($callbackId);
        });
        self::assertFalse($invoked);
    }

    public function testRepeatCallbackUnrefRunResult(): void
    {
        $invoked = false;
        $this->start(function (Driver $loop) use (&$invoked): void {
            $callbackId = $loop->repeat(2, function () use (&$invoked): void {
                $invoked = true;
            });
            $loop->unreference($callbackId);
        });
        self::assertFalse($invoked);
    }

    public function testOnReadableCallbackUnrefRunResult(): void
    {
        $invoked = false;
        $this->start(function (Driver $loop) use (&$invoked): void {
            $callbackId = $loop->onReadable(STDIN, function () use (&$invoked): void {
                $invoked = true;
            });
            $loop->unreference($callbackId);
        });
        self::assertFalse($invoked);
    }

    public function testOnWritableCallbackKeepAliveRunResult(): void
    {
        $invoked = false;
        $this->start(function (Driver $loop) use (&$invoked): void {
            $callbackId = $loop->onWritable(STDOUT, function () use (&$invoked): void {
                $invoked = true;
            });
            $loop->unreference($callbackId);
        });
        self::assertFalse($invoked);
    }

    public function testOnSignalCallbackKeepAliveRunResult(): void
    {
        $this->checkForSignalCapability();

        $invoked = false;

        $this->start(function (Driver $loop) use (&$callbackId, &$invoked): void {
            $callbackId = $loop->onSignal(SIGUSR1, static function () {
                // empty
            });

            $loop->unreference($loop->delay(0.01, function () use (&$invoked, $loop, $callbackId): void {
                $invoked = true;
                $loop->unreference($callbackId);
            }));
        });

        self::assertTrue($invoked);

        $this->loop->cancel($callbackId);
    }

    public function testUnreferencedDeferredCallbackStillExecutes(): void
    {
        $invoked = false;
        $this->start(function (Driver $loop) use (&$invoked): void {
            $callbackId = $loop->defer(function () use (&$invoked): void {
                $invoked = true;
            });
            $loop->unreference($callbackId);
            $loop->defer(static function () {
                // just to keep loop running
            });
        });
        self::assertTrue($invoked);
    }

    public function testLoopDoesNotBlockOnNegativeTimerExpiration(): void
    {
        $invoked = false;
        $this->start(function (Driver $loop) use (&$invoked): void {
            $loop->delay(0.001, function () use (&$invoked): void {
                $invoked = true;
            });

            \usleep(1000 * 10);
        });
        self::assertTrue($invoked);
    }

    public function testDisabledDeferReenableInSubsequentTick(): void
    {
        $this->expectOutputString("123");
        $this->start(function (Driver $loop) {
            $callbackId = $loop->defer(function (): void {
                echo 3;
            });
            $loop->disable($callbackId);
            $loop->defer(function () use ($loop, $callbackId): void {
                $loop->enable($callbackId);
                echo 2;
            });
            echo 1;
        });
    }

    public function provideRegistrationArgs(): iterable
    {
        yield "defer" => [
            "defer",
            [
                static function () {
                },
            ],
        ];

        yield "delay" => [
            "delay",
            [
                0.005,
                static function () {
                },
            ],
        ];

        yield "repeat" => [
            "repeat",
            [
                0.005,
                static function () {
                },
            ],
        ];

        yield "onWritable" => [
            "onWritable",
            [
                \STDOUT,
                static function () {
                },
            ],
        ];

        yield "onReadable" => [
            "onReadable",
            [
                \STDIN,
                static function () {
                },
            ],
        ];

        yield "onSignal" => [
            "onSignal",
            [
                \SIGUSR1,
                static function () {
                },
            ],
        ];
    }

    /** @dataProvider provideRegistrationArgs */
    public function testDisableWithConsecutiveCancel(string $type, array $args): void
    {
        if ($type === "onSignal") {
            $this->checkForSignalCapability();
        }

        $invoked = false;
        $this->start(function (Driver $loop) use (&$invoked, $type, $args): void {
            $func = $loop->{$type}(...);
            $callbackId = $func(...$args);
            $loop->disable($callbackId);
            $loop->defer(function () use (&$invoked, $loop, $callbackId): void {
                $loop->cancel($callbackId);
                $invoked = true;
            });
            $this->assertFalse($invoked);
        });
        self::assertTrue($invoked);
    }

    /** @dataProvider provideRegistrationArgs */
    public function testCallbackReferenceInfo(string $type, array $args): void
    {
        if ($type === "onSignal") {
            $this->checkForSignalCapability();
        }

        $loop = $this->loop;

        $func = $loop->{$type}(...);
        if (\str_starts_with($type, "on")) {
            $type = "on_" . \lcfirst(\substr($type, 2));
        }

        // being referenced is the default
        $callbackId1 = $func(...$args);

        self::assertTrue($loop->isReferenced($callbackId1));
        self::assertTrue($loop->isEnabled($callbackId1));

        // explicitly reference() even though it's the default setting
        $argsCopy = $args;
        $callbackId2 = \call_user_func_array($func, $argsCopy);
        $loop->reference($callbackId2);
        $loop->reference($callbackId2);

        self::assertTrue($loop->isReferenced($callbackId1));
        self::assertTrue($loop->isEnabled($callbackId1));
        self::assertTrue($loop->isReferenced($callbackId2));
        self::assertTrue($loop->isEnabled($callbackId2));

        // disabling a referenced callback should decrement the referenced count
        $loop->disable($callbackId2);
        $loop->disable($callbackId2);
        $loop->disable($callbackId2);

        self::assertTrue($loop->isReferenced($callbackId1));
        self::assertTrue($loop->isEnabled($callbackId1));
        self::assertTrue($loop->isReferenced($callbackId2));
        self::assertFalse($loop->isEnabled($callbackId2));

        // enabling a referenced callback should increment the referenced count
        $loop->enable($callbackId2);
        $loop->enable($callbackId2);

        self::assertTrue($loop->isReferenced($callbackId1));
        self::assertTrue($loop->isEnabled($callbackId1));
        self::assertTrue($loop->isReferenced($callbackId2));
        self::assertTrue($loop->isEnabled($callbackId2));

        // cancelling a referenced callback should decrement the referenced count
        $loop->cancel($callbackId2);

        self::assertTrue($loop->isReferenced($callbackId1));
        self::assertTrue($loop->isEnabled($callbackId1));

        self::assertInstanceOf(InvalidCallbackError::class, (function () use ($loop, $callbackId2) {
            try {
                $loop->isReferenced($callbackId2);
            } catch (InvalidCallbackError $e) {
                return $e;
            }
        })());

        self::assertInstanceOf(InvalidCallbackError::class, (function () use ($loop, $callbackId2) {
            try {
                $loop->isEnabled($callbackId2);
            } catch (InvalidCallbackError $e) {
                return $e;
            }
        })());

        // unreference() should just increment unreferenced count
        $callbackId2 = $func(...$args);
        $loop->unreference($callbackId2);

        self::assertFalse($loop->isReferenced($callbackId2));
        self::assertTrue($loop->isEnabled($callbackId2));

        $loop->cancel($callbackId1);
        $loop->cancel($callbackId2);
    }

    /** @dataProvider provideRegistrationArgs */
    public function testCallbackRegistrationAndCancellationInfo(string $type, array $args): void
    {
        if ($type === "onSignal") {
            $this->checkForSignalCapability();
        }

        $loop = $this->loop;

        $func = $loop->{$type}(...);
        if (\str_starts_with($type, "on")) {
            $type = "on_" . \lcfirst(\substr($type, 2));
        }

        $callbackId = $func(...$args);
        self::assertIsString($callbackId);

        // invoke enable() on active callback to ensure it has no side effects
        $loop->enable($callbackId);

        // invoke disable() twice to ensure it has no side effects
        $loop->disable($callbackId);
        $loop->disable($callbackId);

        self::assertFalse($loop->isEnabled($callbackId));

        $loop->cancel($callbackId);

        self::assertNotContains($callbackId, $loop->getIdentifiers());

        $callbackId = $func(...$args);

        self::assertContains($callbackId, $loop->getIdentifiers());

        $loop->cancel($callbackId);
    }

    /**
     * @dataProvider provideRegistrationArgs
     * @group memoryleak
     */
    public function testNoMemoryLeak(string $type, array $args): void
    {
        if ($this->getTestResultObject()->getCollectCodeCoverageInformation()) {
            self::markTestSkipped("Cannot run this test with code coverage active [code coverage consumes memory which makes it impossible to rely on memory_get_usage()]");
        }

        if (\DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('Skip on Windows for now, investigate');
        }

        if ($type === "onSignal") {
            $this->checkForSignalCapability();
        }

        $this->start(function (Driver $loop) use ($type, $args): void {
            $runs = 2000;

            $initialMem = \memory_get_usage();
            $cb = static function ($runs) use ($loop, $type, $args): void {
                $func = $loop->{$type}(...);
                for ($callbacks = [], $i = 0; $i < $runs; $i++) {
                    $callbacks[] = $func(...$args);
                }

                foreach ($callbacks as $callback) {
                    $loop->cancel($callback);
                }

                for ($callbacks = [], $i = 0; $i < $runs; $i++) {
                    $callbacks[] = $func(...$args);
                }

                foreach ($callbacks as $callback) {
                    $loop->disable($callback);
                    $loop->cancel($callback);
                }

                for ($callbacks = [], $i = 0; $i < $runs; $i++) {
                    $callbacks[] = $func(...$args);
                }

                if ($type === "repeat") {
                    $loop->delay(0.007, function () use ($loop, $callbacks): void {
                        foreach ($callbacks as $callback) {
                            $loop->cancel($callback);
                        }
                    });
                } elseif ($type !== "defer" && $type !== "delay") {
                    $loop->defer(function () use ($loop, $callbacks) {
                        foreach ($callbacks as $callback) {
                            $loop->cancel($callback);
                        }
                    });
                }

                $loop->run();

                match ($type) {
                    "defer" => $loop->defer($fn = static function () use (&$fn, $loop, $runs): void {
                        static $i = null;

                        $i = $i ?? $runs;

                        if ($i--) {
                            $loop->defer($fn);
                        }
                    }),
                    "delay" => $loop->delay(0, $fn = static function () use (&$fn, $loop, $runs): void {
                        static $i = null;

                        $i = $i ?? $runs;

                        if ($i--) {
                            $loop->delay(0, $fn);
                        }
                    }),
                    "repeat" => $loop->repeat(0, $fn = static function ($callbackId) use (&$fn, $loop, $runs): void {
                        static $i = null;

                        $i = $i ?? $runs;

                        $loop->cancel($callbackId);
                        if ($i--) {
                            $loop->repeat(0, $fn);
                        }
                    }),
                    "onReadable", "onWritable" => $loop->defer(static function ($callbackId) use ($loop, $runs): void {
                        $fn = static function ($callbackId, $socket) use (&$fn, $loop, $runs): void {
                            static $i = null;

                            $i = $i ?? ($runs + 1);

                            $loop->cancel($callbackId);
                            if ($socket) {
                                \fwrite($socket, ".");
                            }

                            if ($i--) {
                                // explicitly use *different* streams with *different* resource ids
                                $ends = self::createSocketPair();

                                $loop->onWritable($ends[0], $fn);
                                $loop->onReadable($ends[1], function ($callbackId) use ($loop): void {
                                    $loop->cancel($callbackId);
                                });
                            }
                        };

                        $fn($callbackId, null);
                    }),
                    "onSignal" => $loop->defer(function () use ($loop, $runs): void {
                        $sendSignal = static function (): void {
                            \posix_kill(\getmypid(), \SIGUSR1);
                        };
                        $loop->onSignal(
                            \SIGUSR1,
                            $fn = static function ($callbackId) use (&$fn, $loop, $sendSignal, $runs): void {
                                static $i = null;

                                $i = $i ?? $runs;

                                if ($i--) {
                                    $loop->onSignal(\SIGUSR1, $fn);
                                    $loop->delay(0, $sendSignal);
                                }
                                $loop->cancel($callbackId);
                            }
                        );
                        $loop->delay(0, $sendSignal);
                    }),
                };

                $loop->run();
            };

            $closureMem = \memory_get_usage() - $initialMem;
            $cb($runs); /* just to set up eventual structures inside loop without counting towards memory comparison */

            \gc_collect_cycles();
            $initialMem = \memory_get_usage() - $closureMem;

            $cb($runs);
            unset($cb);

            \gc_collect_cycles();
            $endMem = \memory_get_usage();

            /* this is allowing some memory usage due to runtime caches etc., but nothing actually leaking */
            $this->assertLessThan($runs * 4, $endMem - $initialMem); // * 4, as 4 is minimal sizeof(void *)
        });
    }

    /**
     * The first number of each tuple indicates the tick in which the callback is supposed to execute, the second digit
     * indicates the order within the tick.
     */
    public function testExecutionOrderGuarantees(): void
    {
        $this->expectOutputString("01 02 03 04 " . \str_repeat("05 ", 8) . "10 11 12 " . \str_repeat(
            "13 ",
            4
        ) . "20 " . \str_repeat("21 ", 4) . "30 40 41 ");
        $this->start(function (Driver $loop): void {
            // Wrap in extra defer, so driver creation time doesn't count for timers, as timers are driver creation
            // relative instead of last tick relative before first tick.
            $loop->defer(function () use ($loop): void {
                $f = function (...$args) use ($loop): callable {
                    return function ($callbackId) use ($loop, &$args): void {
                        if (!$args) {
                            $this->fail("Callback called too often");
                        }
                        $loop->cancel($callbackId);
                        echo \array_shift($args) . \array_shift($args), " ";
                    };
                };

                $loop->onWritable(STDOUT, $f(0, 5));
                $writ1 = $loop->onWritable(STDOUT, $f(0, 5));
                $writ2 = $loop->onWritable(STDOUT, $f(0, 5));

                $loop->delay(0, $f(0, 5));
                $del1 = $loop->delay(0, $f(0, 5));
                $del2 = $loop->delay(0, $f(0, 5));
                $del3 = $loop->delay(0, $f());
                $del4 = $loop->delay(0, $f(1, 3));
                $del5 = $loop->delay(0, $f(2, 0));
                $loop->defer(function () use ($loop, $del5): void {
                    $loop->disable($del5);
                });
                $loop->cancel($del3);
                $loop->disable($del1);
                $loop->disable($del2);

                $writ3 = $loop->onWritable(STDOUT, $f());
                $loop->cancel($writ3);
                $loop->disable($writ1);
                $loop->disable($writ2);
                $loop->enable($writ1);
                $writ4 = $loop->onWritable(STDOUT, $f(1, 3));
                $loop->onWritable(STDOUT, $f(0, 5));
                $loop->enable($writ2);
                $loop->disable($writ4);
                $loop->defer(function () use ($loop, $writ4, $f): void {
                    $loop->enable($writ4);
                    $loop->onWritable(STDOUT, $f(1, 3));
                });

                $loop->enable($del1);
                $loop->delay(0, $f(0, 5));
                $loop->enable($del2);
                $loop->disable($del4);
                $loop->defer(function () use ($loop, $del4, $f): void {
                    $loop->enable($del4);
                    $loop->onWritable(STDOUT, $f(1, 3));
                });

                $loop->delay(1, $f(4, 1));
                $loop->delay(0.6, $f(3, 0));
                $loop->delay(0.5, $f(2, 1));
                $loop->repeat(0.5, $f(2, 1));
                $rep1 = $loop->repeat(0.25, $f(2, 1));
                $loop->disable($rep1);
                $loop->delay(0.5, $f(2, 1));
                $loop->enable($rep1);

                $loop->defer($f(0, 1));
                $def1 = $loop->defer($f(0, 3));
                $def2 = $loop->defer($f(1, 1));
                $def3 = $loop->defer($f());
                $loop->defer($f(0, 2));
                $loop->disable($def1);
                $loop->cancel($def3);
                $loop->enable($def1);
                $loop->defer(function () use ($loop, $def2, $del5, $f): void {
                    $tick = $f(0, 4);
                    $tick("invalid");
                    $loop->defer($f(1, 0));
                    $loop->enable($def2);
                    $loop->defer($f(1, 2));
                    $loop->defer(function () use ($loop, $del5, $f): void {
                        $loop->enable($del5);
                        $loop->defer(function () use ($loop, $f): void {
                            \usleep(700000); // to have delays of 0.5 and 0.6 run at the same tick (but not 0.15)
                            $loop->defer(function () use ($loop, $f): void {
                                $loop->defer($f(4, 0));
                            });
                        });
                    });
                });
                $loop->disable($def2);
            });
        });
    }

    public function testSignalExecutionOrder(): void
    {
        $this->checkForSignalCapability();

        $this->expectOutputString("122222");
        $this->start(function (Driver $loop): void {
            $f = static function ($i) use ($loop) {
                return static function ($callbackId) use ($loop, $i): void {
                    $loop->cancel($callbackId);
                    echo $i;
                };
            };

            $loop->defer($f(1));
            $sig0 = $loop->onSignal(SIGUSR1, $f(2));
            $sig1 = $loop->onSignal(SIGUSR1, $f(2));
            $sig2 = $loop->onSignal(SIGUSR1, $f(2));
            $sig3 = $loop->onSignal(SIGUSR1, $f(" FAIL - MUST NOT BE CALLED "));
            $loop->disable($sig1);
            $sig4 = $loop->onSignal(SIGUSR1, $f(2));
            $loop->disable($sig2);
            $loop->enable($sig1);
            $loop->cancel($sig3);
            $sig5 = $loop->onSignal(SIGUSR1, $f(2));
            $loop->defer(function () use ($loop, $sig0, $sig1, $sig2, $sig3, $sig4, $sig5): void {
                $loop->enable($sig2);
                $loop->delay(0.001, function () use ($loop, $sig0, $sig1, $sig2, $sig3, $sig4, $sig5) {
                    \posix_kill(\getmypid(), \SIGUSR1);

                    $loop->delay(0.001, function () use ($loop, $sig0, $sig1, $sig2, $sig3, $sig4, $sig5) {
                        $loop->cancel($sig0);
                        $loop->cancel($sig1);
                        $loop->cancel($sig2);
                        $loop->cancel($sig3);
                        $loop->cancel($sig4);
                        $loop->cancel($sig5);
                    });
                });
            });
        });
    }

    public function testExceptionOnEnableNonexistentCallback(): void
    {
        $this->expectException(InvalidCallbackError::class);

        try {
            $this->loop->enable("nonexistent");
        } catch (InvalidCallbackError $e) {
            self::assertSame("nonexistent", $e->getCallbackId());
            throw $e;
        }
    }

    public function testSuccessOnDisableNonexistentCallback(): void
    {
        $this->loop->disable("nonexistent");

        // Otherwise risky, throwing fails the test
        self::assertTrue(true);
    }

    public function testSuccessOnCancelNonexistentCallback(): void
    {
        $this->loop->cancel("nonexistent");

        // Otherwise risky, throwing fails the test
        self::assertTrue(true);
    }

    public function testExceptionOnReferenceNonexistentCallback(): void
    {
        $this->expectException(InvalidCallbackError::class);

        try {
            $this->loop->reference("nonexistent");
        } catch (InvalidCallbackError $e) {
            self::assertSame("nonexistent", $e->getCallbackId());
            throw $e;
        }
    }

    public function testSuccessOnUnreferenceNonexistentCallback(): void
    {
        $this->loop->unreference("nonexistent");

        // Otherwise risky, throwing fails the test
        self::assertTrue(true);
    }

    public function testInvalidityOnDefer(): void
    {
        $this->expectException(InvalidCallbackError::class);

        try {
            $this->start(function (Driver $loop): void {
                $loop->defer(function ($callbackId) use ($loop): void {
                    $loop->enable($callbackId);
                });
            });
        } catch (UncaughtThrowable $e) {
            throw $e->getPrevious();
        }
    }

    public function testInvalidityOnDelay(): void
    {
        $this->expectException(InvalidCallbackError::class);

        try {
            $this->start(function (Driver $loop): void {
                $loop->delay(0, function ($callbackId) use ($loop): void {
                    $loop->enable($callbackId);
                });
            });
        } catch (UncaughtThrowable $e) {
            throw $e->getPrevious();
        }
    }

    public function testEventsNotExecutedInSameTickAsEnabled(): void
    {
        $this->start(function (Driver $loop): void {
            $loop->defer(function () use ($loop): void {
                $loop->defer(function () use ($loop, &$discallbacks, &$callbacks): void {
                    $loop->defer(function () use ($loop, $discallbacks): void {
                        foreach ($discallbacks as $callbackId) {
                            $loop->disable($callbackId);
                        }
                        $loop->defer(function () use ($loop, $discallbacks): void {
                            $loop->defer(function () use ($loop, $discallbacks): void {
                                foreach ($discallbacks as $callbackId) {
                                    $loop->cancel($callbackId);
                                }
                            });
                            foreach ($discallbacks as $callbackId) {
                                $loop->enable($callbackId);
                            }
                        });
                    });
                    foreach ($callbacks as $callbackId) {
                        $loop->cancel($callbackId);
                    }
                    foreach ($discallbacks as $callbackId) {
                        $loop->disable($callbackId);
                        $loop->enable($callbackId);
                    }
                });

                $f = function () use ($loop): array {
                    $callbacks[] = $loop->defer(fn () => $this->fail());
                    $callbacks[] = $loop->delay(0, fn () => $this->fail());
                    $callbacks[] = $loop->repeat(0, fn () => $this->fail());
                    $callbacks[] = $loop->onWritable(STDIN, fn () => $this->fail());
                    return $callbacks;
                };
                $callbacks = $f();
                $discallbacks = $f();
            });
        });

        // Otherwise risky, as we only rely on $this->fail()
        self::assertTrue(true);
    }

    public function testEnablingAllowsSubsequentInvocation(): void
    {
        $increment = 0;
        $callbackId = $this->loop->defer(function () use (&$increment): void {
            $increment++;
        });
        $this->loop->disable($callbackId);
        $this->loop->delay(0.005, $this->loop->stop(...));
        $this->loop->run();
        self::assertSame(0, $increment);
        $this->loop->enable($callbackId);
        $this->loop->delay(0.005, $this->loop->stop(...));
        $this->loop->run();
        self::assertSame(1, $increment);
    }

    public function testUnresolvedEventsAreReenabledOnRunFollowingPreviousStop(): void
    {
        $increment = 0;
        $this->start(function (Driver $loop) use (&$increment): void {
            $loop->defer($loop->stop(...));
            $loop->run();

            $loop->defer(function () use (&$increment, $loop): void {
                $loop->delay(0.1, function () use ($loop, &$increment): void {
                    $increment++;
                    $loop->stop();
                });
            });

            $this->assertSame(0, $increment);
            \usleep(5000);
        });
        self::assertSame(1, $increment);
    }

    public function testTimerParameterOrder(): void
    {
        $this->start(function (Driver $loop): void {
            $counter = 0;
            $loop->defer(function ($callbackId) use ($loop, &$counter): void {
                $this->assertIsString($callbackId);
                if (++$counter === 3) {
                    $loop->stop();
                }
            });
            $loop->delay(0.005, function ($callbackId) use ($loop, &$counter): void {
                $this->assertIsString($callbackId);
                if (++$counter === 3) {
                    $loop->stop();
                }
            });
            $loop->repeat(0.005, function ($callbackId) use ($loop, &$counter): void {
                $this->assertIsString($callbackId);
                $loop->cancel($callbackId);
                if (++$counter === 3) {
                    $loop->stop();
                }
            });
        });
    }

    public function testStreamParameterOrder(): void
    {
        $this->start(function (Driver $loop) use (&$invoked): void {
            $invoked = 0;
            $loop->onWritable(STDOUT, function ($callbackId, $stream) use ($loop, &$invoked): void {
                $this->assertIsString($callbackId);
                $this->assertSame(STDOUT, $stream);
                $invoked++;
                $loop->cancel($callbackId);
            });
        });
        self::assertSame(1, $invoked);
    }

    public function testDisablingPreventsSubsequentInvocation(): void
    {
        $this->start(function (Driver $loop): void {
            $increment = 0;
            $callbackId = $loop->defer(function () use (&$increment): void {
                $increment++;
            });

            $loop->disable($callbackId);
            $loop->delay(0.005, $loop->stop(...));

            $this->assertSame(0, $increment);
        });
    }

    public function testImmediateExecution(): void
    {
        $increment = 0;
        $this->start(function (Driver $loop) use (&$increment): void {
            $loop->defer(function () use (&$increment): void {
                $increment++;
            });
            $loop->defer($loop->stop(...));
        });
        self::assertSame(1, $increment);
    }

    public function testImmediatelyCallbacksDoNotRecurseInSameTick(): void
    {
        $increment = 0;
        $this->start(function (Driver $loop) use (&$increment): void {
            $loop->defer(function () use ($loop, &$increment) {
                $increment++;
                $loop->defer(function () use (&$increment) {
                    $increment++;
                });
            });
            $loop->defer($loop->stop(...));
        });
        self::assertSame(1, $increment);
    }

    public function testRunExecutesEventsUntilExplicitlyStopped(): void
    {
        $increment = 0;
        $this->start(function (Driver $loop) use (&$increment): void {
            $loop->repeat(0.005, function ($callbackId) use ($loop, &$increment): void {
                $increment++;
                if ($increment === 10) {
                    $loop->cancel($callbackId);
                }
            });
        });
        self::assertSame(10, $increment);
    }

    public function testLoopAllowsExceptionToBubbleUpDuringStart(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage("loop error");

        try {
            $this->start(function (Driver $loop): void {
                $loop->defer(function (): void {
                    throw new \Exception("loop error");
                });
            });
        } catch (UncaughtThrowable $e) {
            throw $e->getPrevious();
        }
    }

    public function testLoopAllowsExceptionToBubbleUpFromRepeatingAlarmDuringStart(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("test");

        try {
            $this->start(function (Driver $loop): void {
                $loop->repeat(0.001, function (): void {
                    throw new \RuntimeException("test");
                });
            });
        } catch (UncaughtThrowable $e) {
            throw $e->getPrevious();
        }
    }

    public function testErrorHandlerCapturesUncaughtException(): void
    {
        $msg = "";
        $this->loop->setErrorHandler($f = static function (): void {
        });
        $oldErrorHandler = $this->loop->getErrorHandler();
        $this->loop->setErrorHandler(function (\Exception $error) use (&$msg): void {
            $msg = $error->getMessage();
        });
        self::assertSame($f, $oldErrorHandler);
        $this->start(function (Driver $loop) {
            $loop->defer(function () {
                throw new \Exception("loop error");
            });
        });
        self::assertSame("loop error", $msg);
    }

    public function testOnErrorFailure(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage("errorception");

        $this->loop->setErrorHandler(function (): void {
            throw new \Exception("errorception");
        });

        try {
            $this->start(function (Driver $loop): void {
                $loop->delay(0.005, function () {
                    throw new \Exception("error");
                });
            });
        } catch (UncaughtThrowable $e) {
            throw $e->getPrevious();
        }
    }

    public function testLoopException(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("test");

        try {
            $this->start(function (Driver $loop): void {
                $loop->defer(function () use ($loop): void {
                    // force next tick, outside of primary startup tick
                    $loop->defer(function () {
                        throw new \RuntimeException("test");
                    });
                });
            });
        } catch (UncaughtThrowable $e) {
            $this->assertStringStartsWith(
                'Uncaught RuntimeException thrown in event loop callback Revolt\EventLoop',
                $e->getMessage()
            );

            throw $e->getPrevious();
        }
    }

    public function testUncaughtThrowableInstanceIsRethrownAsIs(): void
    {
        $error = UncaughtThrowable::throwingCallback(static fn () => null, new \Error("Test error"));
        $this->loop->queue(static fn () => throw $error);
        try {
            $this->loop->getSuspension()->suspend();
        } catch (UncaughtThrowable $t) {
            self::assertSame($error, $t);
        }
    }

    public function testUncaughtThrowableInstanceIsRethrownAsIsFromErrorHandler(): void
    {
        $error = UncaughtThrowable::throwingErrorHandler(static fn () => null, new \Error("Test error"));
        $this->loop->setErrorHandler(static fn () => throw $error);
        $this->loop->queue(static fn () => throw new \Error());
        try {
            $this->loop->getSuspension()->suspend();
        } catch (UncaughtThrowable $t) {
            self::assertSame($error, $t);
        }
    }

    public function testOnSignalCallback(): void
    {
        $this->checkForSignalCapability();

        $this->expectOutputString("caught SIGUSR1");
        $this->start(function (Driver $loop): void {
            $loop->delay(0.001, function (): void {
                \posix_kill(\getmypid(), \SIGUSR1);
            });

            $loop->onSignal(SIGUSR1, function ($callbackId) use ($loop): void {
                $loop->cancel($callbackId);
                echo "caught SIGUSR1";
            });
        });
    }

    /**
     * With no stream and no timer to wait for, the loop sleeps until a signal arrives.
     */
    public function testSignalOnlyLoopSleepsUntilTheSignal(): void
    {
        $this->checkForSignalAlarm();

        $invoked = false;

        try {
            $this->start(function (Driver $loop) use (&$invoked): void {
                $loop->onSignal(\SIGALRM, function (string $callbackId) use ($loop, &$invoked): void {
                    $invoked = true;
                    $loop->cancel($callbackId);
                });

                \pcntl_alarm(1);
            });
        } finally {
            \pcntl_alarm(0);
        }

        self::assertTrue($invoked);
    }

    /**
     * The next timer is due after longer than usleep() accepts at once: UINT_MAX microseconds, about 71 minutes.
     */
    public function testSignalArrivesWhileSleepingUntilADistantTimer(): void
    {
        $this->checkForSignalAlarm();

        $invoked = false;

        try {
            $this->start(function (Driver $loop) use (&$invoked): void {
                $timerId = $loop->delay(5000, static function (): void {
                    // never reached
                });

                $loop->onSignal(\SIGALRM, function (string $callbackId) use ($loop, $timerId, &$invoked): void {
                    $invoked = true;
                    $loop->cancel($callbackId);
                    $loop->cancel($timerId);
                });

                \pcntl_alarm(1);
            });
        } finally {
            \pcntl_alarm(0);
        }

        self::assertTrue($invoked);
    }

    public function testInitiallyDisabledOnSignalCallback(): void
    {
        $this->checkForSignalCapability();

        $this->expectOutputString("caught SIGUSR1");
        $this->start(function (Driver $loop): void {
            $stop = $loop->delay(0.1, function () use ($loop): void {
                echo "ERROR: manual stop";
                $loop->stop();
            });
            $callbackId = $loop->onSignal(SIGUSR1, function ($callbackId) use ($loop, $stop): void {
                echo "caught SIGUSR1";
                $loop->disable($stop);
                $loop->disable($callbackId);
            });
            $loop->disable($callbackId);

            $loop->delay(0.001, function () use ($loop, $callbackId): void {
                $loop->enable($callbackId);
                $loop->delay(0.001, function () {
                    \posix_kill(\getmypid(), SIGUSR1);
                });
            });
        });
    }

    public function testCancelRemovesCallback(): void
    {
        $invoked = false;

        $this->start(function (Driver $loop) use (&$invoked): void {
            $callbackId = $loop->delay(0.01, function (): void {
                $this->fail('Callback was not cancelled as expected');
            });

            $loop->defer(function () use ($loop, $callbackId, &$invoked): void {
                $loop->cancel($callbackId);
                $invoked = true;
            });

            $loop->delay(0.005, $loop->stop(...));
        });

        self::assertTrue($invoked);
    }

    public function testOnWritable(): void
    {
        $flag = false;
        $this->start(function (Driver $loop) use (&$flag): void {
            $loop->onWritable(STDOUT, function () use ($loop, &$flag) {
                $flag = true;
                $loop->stop();
            });
            $loop->delay(0.005, $loop->stop(...));
        });
        self::assertTrue($flag);
    }

    public function testInitiallyDisabledWrite(): void
    {
        $increment = 0;
        $this->start(function (Driver $loop): void {
            $callbackId = $loop->onWritable(STDOUT, function () use (&$increment): void {
                $increment++;
            });
            $loop->disable($callbackId);
            $loop->delay(0.005, $loop->stop(...));
        });
        self::assertSame(0, $increment);
    }

    public function testInitiallyDisabledWriteIsTriggeredOnceEnabled(): void
    {
        $this->expectOutputString("12");
        $this->start(function (Driver $loop): void {
            $callbackId = $loop->onWritable(STDOUT, function () use ($loop): void {
                echo 2;
                $loop->stop();
            });
            $loop->disable($callbackId);
            $loop->defer(function () use ($loop, $callbackId): void {
                $loop->enable($callbackId);
                echo 1;
            });
        });
    }

    public function testStreamDoesntSwallowExceptions(): void
    {
        $this->expectException(\RuntimeException::class);

        try {
            $this->start(function (Driver $loop): void {
                $loop->onWritable(STDOUT, function () {
                    throw new \RuntimeException();
                });
                $loop->delay(0.005, $loop->stop(...));
            });
        } catch (UncaughtThrowable $e) {
            throw $e->getPrevious();
        }
    }

    public function testReactorRunsUntilNoCallbacksRemain(): void
    {
        $var1 = $var2 = 0;
        $this->start(function (Driver $loop) use (&$var1, &$var2): void {
            $loop->repeat(0.001, function ($callbackId) use ($loop, &$var1): void {
                if (++$var1 === 3) {
                    $loop->cancel($callbackId);
                }
            });

            $loop->onWritable(STDOUT, function ($callbackId) use ($loop, &$var2): void {
                if (++$var2 === 4) {
                    $loop->cancel($callbackId);
                }
            });
        });
        self::assertSame(3, $var1);
        self::assertSame(4, $var2);
    }

    public function testReactorRunsUntilNoCallbacksRemainWhenStartedDeferred(): void
    {
        $var1 = $var2 = 0;
        $this->start(function (Driver $loop) use (&$var1, &$var2): void {
            $loop->defer(function () use ($loop, &$var1, &$var2): void {
                $loop->repeat(0.001, function ($callbackId) use ($loop, &$var1): void {
                    if (++$var1 === 3) {
                        $loop->cancel($callbackId);
                    }
                });

                $loop->onWritable(STDOUT, function ($callbackId) use ($loop, &$var2): void {
                    if (++$var2 === 4) {
                        $loop->cancel($callbackId);
                    }
                });
            });
        });
        self::assertSame(3, $var1);
        self::assertSame(4, $var2);
    }

    public function testOptionalCallbackDataPassedOnInvocation(): void
    {
        $callbackData = new \StdClass();

        $this->start(function (Driver $loop) use ($callbackData): void {
            $loop->defer(function () use ($callbackData): void {
                $callbackData->defer = true;
            });
            $loop->delay(0.001, function () use ($callbackData): void {
                $callbackData->delay = true;
            });
            $loop->repeat(0.001, function ($callbackId) use ($loop, $callbackData): void {
                $callbackData->repeat = true;
                $loop->cancel($callbackId);
            });
            $loop->onWritable(STDERR, function ($callbackId) use ($loop, $callbackData): void {
                $callbackData->onWritable = true;
                $loop->cancel($callbackId);
            });
        });

        self::assertTrue($callbackData->defer);
        self::assertTrue($callbackData->delay);
        self::assertTrue($callbackData->repeat);
        self::assertTrue($callbackData->onWritable);
    }

    public function testLoopStopPreventsTimerExecution(): void
    {
        $t = \microtime(true);
        $this->start(function (Driver $loop): void {
            $loop->defer(function () use ($loop): void {
                $loop->delay(1, function (): void {
                    $this->fail("Timer was executed despite stopped loop");
                });
            });
            $loop->defer($loop->stop(...));
        });
        self::assertGreaterThan(\microtime(true), $t + 0.1);
    }

    public function testDeferEnabledInNextTick(): void
    {
        $tick = function () {
            $this->loop->defer($this->loop->stop(...));
            $this->loop->run();
        };

        $invoked = 0;

        $callbackId = $this->loop->onWritable(STDOUT, function () use (&$invoked): void {
            $invoked++;
        });

        $tick();
        $tick();
        $tick();

        $this->loop->disable($callbackId);
        $this->loop->enable($callbackId);
        $tick(); // disable + immediate enable after a tick should have no effect either

        self::assertSame(4, $invoked);
    }

    public function testMicrotaskExecutedImmediatelyAfterCallback(): void
    {
        $this->expectOutputString('12835674');

        $this->loop->queue(function (): void {
            print 1;
        });

        $this->start(function (Driver $loop): void {
            $loop->queue(function (): void {
                print 2;
            });

            $loop->defer(function () use ($loop): void {
                print 3;

                $loop->defer(function (): void {
                    print 4;
                });

                $loop->queue(function (): void {
                    print 5;
                });

                $loop->queue(function (): void {
                    print 6;
                });
            });

            $loop->defer(function (): void {
                print 7;
            });

            $loop->queue(function (): void {
                print 8;
            });
        });
    }

    public function testMicrotaskExecutionDoesNotKeepReferenceToArgs(): void
    {
        $this->expectOutputString('123');

        $this->loop->queue(function (object $object): void {
            print 1;
            unset($object);
            print 3;
        }, new class () {
            public function __destruct()
            {
                print 2;
            }
        });

        $this->loop->run();
    }

    public function testMicrotaskThrowingStillExecutesNextMicrotask(): void
    {
        $exception = new \Exception();
        $invoked = false;

        try {
            $this->start(function (Driver $loop) use (&$invoked, $exception): void {
                $loop->queue(function () use ($exception): void {
                    throw $exception;
                });

                $loop->queue(function () use (&$invoked): void {
                    $invoked = true;
                });
            });
        } catch (UncaughtThrowable $e) {
            self::assertSame($exception, $e->getPrevious());
        }

        $this->start(fn () => null);

        self::assertTrue($invoked);
    }

    public function testRethrowsFromCallbacks(): void
    {
        foreach (["onReadable", "onWritable", "defer", "delay", "repeat", "onSignal"] as $method) {
            if ($method === "onSignal") {
                $this->checkForSignalCapability();
            }

            try {
                $args = [];

                switch ($method) {
                    case "onSignal":
                        $args[] = SIGUSR1;
                        break;

                    case "onWritable":
                        $args[] = STDOUT;
                        break;

                    case "onReadable":
                        $ends = self::createSocketPair();
                        \fwrite($ends[0], "trigger readability callback");
                        $args[] = $ends[1];
                        break;

                    case "delay":
                    case "repeat":
                        $args[] = 0.005;
                        break;
                }

                $args[] = function ($callbackId) {
                    $this->loop->cancel($callbackId);
                    throw new \Exception("rethrow test");
                };

                [$this->loop, $method](...$args);

                if ($method === "onSignal") {
                    $this->loop->delay(0.1, function () {
                        \posix_kill(\getmypid(), \SIGUSR1);
                    });
                }

                $this->loop->run();

                self::fail("Didn't throw expected exception.");
            } catch (UncaughtThrowable $e) {
                self::assertSame("rethrow test", $e->getPrevious()->getMessage());
            }
        }
    }

    public function testMultipleCallbacksOnSameDescriptor(): void
    {
        $sockets = self::createSocketPair();
        \fwrite($sockets[1], "testing");

        $invoked = 0;
        $callbackId1 = $this->loop->onReadable($sockets[0], function ($callbackId) use (&$invoked): void {
            $invoked += 1;
            $this->loop->disable($callbackId);
        });
        $callbackId2 = $this->loop->onReadable($sockets[0], function ($callbackId) use (&$invoked): void {
            $invoked += 10;
            $this->loop->disable($callbackId);
        });
        $callbackId3 = $this->loop->onWritable($sockets[0], function ($callbackId) use (&$invoked): void {
            $invoked += 100;
            $this->loop->disable($callbackId);
        });
        $callbackId4 = $this->loop->onWritable($sockets[0], function ($callbackId) use (&$invoked): void {
            $invoked += 1000;
            $this->loop->disable($callbackId);
        });

        $this->loop->defer(function () use ($callbackId1, $callbackId3): void {
            $this->loop->delay(0.2, function () use ($callbackId1, $callbackId3): void {
                $this->loop->enable($callbackId1);
                $this->loop->enable($callbackId3);
            });
        });

        $this->loop->run();

        self::assertSame(1212, $invoked);

        $this->loop->enable($callbackId1);
        $this->loop->enable($callbackId3);

        $this->loop->delay(0.1, function () use ($callbackId2, $callbackId4) {
            $this->loop->enable($callbackId2);
            $this->loop->enable($callbackId4);
        });

        $this->loop->run();

        self::assertSame(2323, $invoked);
    }

    public function testStreamWritableIfConnectFails(): void
    {
        // first verify the operating system actually refuses the connection and no firewall is in place
        // use higher timeout because Windows retires multiple times and has a noticeable delay
        // @link https://stackoverflow.com/questions/19440364/why-do-failed-attempts-of-socket-connect-take-1-sec-on-windows
        $errno = $errstr = null;
        if (
            @\stream_socket_client('127.0.0.1:1', $errno, $errstr, 10) !== false
            || (\defined('SOCKET_ECONNREFUSED') && $errno !== \SOCKET_ECONNREFUSED)
        ) {
            self::markTestSkipped('Expected host to refuse connection, but got error ' . $errno . ': ' . $errstr);
        }

        $connecting = \stream_socket_client(
            '127.0.0.1:1',
            $errno,
            $errstr,
            0,
            STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT
        );

        $called = 0;
        $callbackId = $this->loop->onWritable($connecting, function (string $callbackId) use (&$called) {
            ++$called;

            $this->loop->cancel($callbackId);
        });

        $this->loop->unreference($this->loop->delay(10, function () use ($callbackId) {
            $this->loop->cancel($callbackId);
        }));

        $this->loop->run();

        self::assertEquals(1, $called);
    }

    public function testTimerIntervalCountedWhenNotRunning(): void
    {
        $this->loop->delay(1, function () use (&$start): void {
            $this->assertLessThan(0.5, \microtime(true) - $start);
        });

        \usleep(600000); // 600ms instead of 500ms to allow for variations in timing.
        $start = \microtime(true);
        $this->loop->run();
    }

    public function testShortTimerDoesNotBlockOtherTimers(): void
    {
        $this->loop->repeat(0, function (): void {
            static $i = 0;

            if (++$i === 5) {
                $this->fail("Loop continues with repeat callback");
            }

            \usleep(2000);
        });

        $this->loop->delay(0.002, function (): void {
            $this->assertTrue(true);
            $this->loop->stop();
        });

        $this->loop->run();
    }

    public function testTwoShortRepeatTimersWorkAsExpected(): void
    {
        $this->loop->repeat(0, function () use (&$j): void {
            static $i = 0;
            if (++$i === 5) {
                $this->loop->stop();
            }
            $j = $i;
        });
        $this->loop->repeat(0, function () use (&$k): void {
            static $i = 0;
            if (++$i === 5) {
                $this->loop->stop();
            }
            $k = $i;
        });

        $this->loop->run();
        self::assertLessThan(2, \abs($j - $k));
        self::assertNotSame(0, $j);
    }

    public function testLargeDelayTimer(): void
    {
        $invoked = false;

        $this->loop->delay(\PHP_INT_MAX, function () use (&$invoked) {
            $invoked = true;
        });

        $this->loop->delay(0.002, function () {
            $this->loop->stop();
        });

        $this->loop->run();

        self::assertFalse($invoked);
    }

    public function testLargeRepeatTimer(): void
    {
        $invoked = false;

        $this->loop->repeat(\PHP_INT_MAX, function () use (&$invoked) {
            $invoked = true;
        });

        $this->loop->delay(0.002, function () {
            $this->loop->stop();
        });

        $this->loop->run();

        self::assertFalse($invoked);
    }

    protected function start($cb): void
    {
        $cb($this->loop);
        $this->loop->run();
    }
}
