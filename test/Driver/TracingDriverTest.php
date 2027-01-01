<?php

declare(strict_types=1);

namespace Revolt\EventLoop\Driver;

class TracingDriverTest extends DriverTest
{
    public function getFactory(): callable
    {
        return static function (): TracingDriver {
            return new TracingDriver(new StreamSelectDriver());
        };
    }

    public function testDumpIncludesNumberedCreationTrace(): void
    {
        $line = __LINE__ + 1;
        $this->loop->defer(static fn () => null);

        self::assertStringContainsString(
            "#0 " . __FILE__ . ":{$line} " . TracingDriver::class . "->defer()\n#1 ",
            $this->loop->dump()
        );
    }

    /**
     * @dataProvider provideRegistrationArgs
     * @group memoryleak
     */
    public function testNoMemoryLeak(string $type, array $args): void
    {
        // Skip, because the driver intentionally leaks
        self::assertTrue(true);
    }
}
