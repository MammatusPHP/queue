<?php

declare(strict_types=1);

namespace Mammatus\Tests\Queue\LifeCycle;

use Interop\Queue\Context;
use Mammatus\LifeCycleEvents\Shutdown;
use Mammatus\Queue\LifeCycle\CloseContext;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use WyriHaximus\AsyncTestUtilities\AsyncTestCase;
use WyriHaximus\React\PHPUnit\TimeOut;

use function React\Async\async;
use function React\Async\await;

#[TimeOut(5)]
final class CloseContextTest extends AsyncTestCase
{
    #[Test]
    public function shutdown(): void
    {
        $events  = [];
        $context = Mockery::mock(Context::class);
        $context->allows('close')->once()->andReturnUsing(static function () use (&$events): void {
            $events[] = 'closed';
        });

        $shutdown = async(static fn () => new CloseContext($context)->shutdown(new Shutdown()))();
        $events[] = 'waiting';
        await($shutdown);

        self::assertSame(['waiting', 'closed'], $events);
    }
}
