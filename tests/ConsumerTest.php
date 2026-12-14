<?php

declare(strict_types=1);

namespace Mammatus\Tests\Queue;

use BBQueue\Bunny\Message;
use Closure;
use Mammatus\DevApp\Queue\EmptyMessage;
use Mammatus\DevApp\Queue\Noop;
use Mammatus\Queue\Contracts\Worker as WorkerContract;
use Mammatus\Queue\Worker;
use Mockery;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContextValidator;
use OpenTelemetry\Context\Context;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use React\EventLoop\Loop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use RuntimeException;
use stdClass;
use WyriHaximus\AsyncTestUtilities\AsyncTestCase;
use WyriHaximus\React\PHPUnit\TimeOut;

use function microtime;
use function React\Async\await;
use function React\Promise\Timer\sleep;
use function str_contains;
use function WyriHaximus\React\timedPromise;

#[TimeOut(5)]
final class ConsumerTest extends AsyncTestCase
{
    #[Test]
    public function consumeHappy(): void
    {
        [$consumer, $container, , $internalConsumer, $logger] = ConsumerFactory::create(
            ConsumerFactory::CREATE_CONSUMER_EXPECTED,
        );
        $workerInstance                                       = Mockery::mock(WorkerContract::class);
        $workerInstance->expects('perform')->once()->with(Mockery::type(EmptyMessage::class));
        $container->expects('get')->with(Noop::class)->once()->andReturn($workerInstance);
        $workerContext = Mockery::subset([
            'worker' => Noop::class,
            'method' => 'perform',
            'queue' => 'noop',
            'dtoClass' => EmptyMessage::class,
        ]);
        $fiberContext  = Mockery::subset([
            'worker' => Noop::class,
            'method' => 'perform',
            'queue' => 'noop',
            'dtoClass' => EmptyMessage::class,
            'fiber' => 0,
        ]);

        $logger->expects('log')->with('debug', 'Setting up logger for {worker}', $workerContext)->once();
        $logger->expects('log')->with('debug', 'Getting worker instance for {worker}', $workerContext)->once();
        $logger->expects('log')->with('debug', 'Starting {concurrency} workers for queue {queue} with DTO {dtoClass}', Mockery::subset([
            'concurrency' => 1,
            'queue' => 'noop',
            'dtoClass' => EmptyMessage::class,
        ]))->once();
        $logger->expects('log')->with('info', 'Starting consumer {index} of {concurrency} for queue {queue} with DTO {dtoClass}', Mockery::subset([
            'index' => 1,
            'concurrency' => 1,
            'queue' => 'noop',
            'dtoClass' => EmptyMessage::class,
        ]))->atLeast()->once();
        $logger->expects('log')->with('debug', 'Hydrating message', $fiberContext)->once();
        $logger->expects('log')->with('debug', 'Invoking worker', $fiberContext)->once();
        $logger->expects('log')->with('debug', 'Acknowledging message', $fiberContext)->once();

        $message = new Message();
        $message->setBody('[]');
        $message->setHeaders([]);

        $worker = new Worker(
            'noop',
            1,
            Noop::class,
            'perform',
            EmptyMessage::class,
            [],
        );
        $internalConsumer->expects('receiveNoWait')->once()->andReturn($message);
        $internalConsumer->expects('acknowledge')->with($message)->once();

        $consumer->setupConsumer($worker)->cancel();
        await(sleep(0.01));
    }

    #[Test]
    public function invalidJson(): void
    {
        [$consumer, $container, , $internalConsumer, $logger] = ConsumerFactory::create(
            ConsumerFactory::CREATE_CONSUMER_EXPECTED,
        );
        $container->expects('get')->with(Noop::class)->once()->andReturn(Mockery::mock(WorkerContract::class));
        $workerContext = Mockery::subset([
            'worker' => Noop::class,
            'method' => 'perform',
            'queue' => 'noop',
            'dtoClass' => EmptyMessage::class,
        ]);
        $fiberContext  = Mockery::subset([
            'worker' => Noop::class,
            'method' => 'perform',
            'queue' => 'noop',
            'dtoClass' => EmptyMessage::class,
            'fiber' => 0,
        ]);

        $logger->expects('log')->with('debug', 'Setting up logger for {worker}', $workerContext)->once();
        $logger->expects('log')->with('debug', 'Getting worker instance for {worker}', $workerContext)->once();
        $logger->expects('log')->with('debug', 'Starting {concurrency} workers for queue {queue} with DTO {dtoClass}', Mockery::subset([
            'concurrency' => 1,
            'queue' => 'noop',
            'dtoClass' => EmptyMessage::class,
        ]))->once();
        $logger->expects('log')->with('info', 'Starting consumer {index} of {concurrency} for queue {queue} with DTO {dtoClass}', Mockery::subset([
            'index' => 1,
            'concurrency' => 1,
            'queue' => 'noop',
            'dtoClass' => EmptyMessage::class,
        ]))->once();
        $logger->expects('log')->with('debug', 'Hydrating message', $fiberContext)->once();
        $logger->expects('log')->with('debug', 'Invoking worker', $fiberContext)->never();
        $logger->expects('log')->with('debug', 'Rejecting message', $fiberContext)->once();
        $logger->expects('log')->withArgs(static function (string $type, string $error): bool {
            if ($type !== 'error') {
                return false;
            }

            return str_contains($error, 'Message is not valid JSON');
        })->once();

        $message = new Message();
        $message->setBody('{]');
        $message->setHeaders([]);

        $worker = new Worker(
            'noop',
            1,
            Noop::class,
            'perform',
            EmptyMessage::class,
            [],
        );
        $internalConsumer->expects('receiveNoWait')->once()->andReturn($message);
        $internalConsumer->expects('reject')->with($message)->once();

        $consumer->setupConsumer($worker)->cancel();
        await(sleep(0.01));
    }

    /** @return iterable<string, array{bool, Closure(): PromiseInterface<mixed>, list<string>}> */
    public static function provideInterruptions(): iterable
    {
        yield 'arrives after cancelling' => [false, static fn (): PromiseInterface => sleep(0.01), []];
        yield 'finishes after cancelling' => [true, static fn (): PromiseInterface => timedPromise(0.01), ['handling', 'handled']];
        yield 'interrupted by cancelling' => [true, static fn (): PromiseInterface => sleep(0.01), ['handling']];
    }

    /**
     * The broker delivers a message again when the connection closes, unless somebody acknowledged or rejected it
     *
     * @param Closure(): PromiseInterface<mixed> $work
     * @param list<string>                       $expected
     */
    #[Test]
    #[DataProvider('provideInterruptions')]
    public function cancellingLeavesAnInterruptedMessageToTheBroker(bool $arrivesBeforeCancelling, Closure $work, array $expected): void
    {
        [$consumer, $container, , $internalConsumer, $logger] = ConsumerFactory::create(ConsumerFactory::CREATE_CONSUMER_EXPECTED);
        $leavingMessage                                       = 'Leaving message unacknowledged, for it to be delivered again';
        $logger->expects('log')->with('debug', $leavingMessage, Mockery::any())->times($arrivesBeforeCancelling ? 1 : 0);
        $logger->allows('log')->with(Mockery::any(), Mockery::not($leavingMessage), Mockery::any());
        $events = [];
        $worker = Mockery::mock(WorkerContract::class);
        $worker->allows('perform')->andReturnUsing(static function () use (&$events, $work): void {
            $events[] = 'handling';
            self::blockUntil($work())();
            $events[] = 'handled';
        });
        $container->expects('get')->once()->andReturn($worker);
        /** @var Deferred<Message> $arrival */
        $arrival = new Deferred();
        $internalConsumer->expects('receiveNoWait')->once()->andReturnUsing(self::blockUntil($arrival->promise()));
        $internalConsumer->expects('acknowledge')->never();
        $internalConsumer->expects('reject')->never();

        $promise = $consumer->setupConsumer(new Worker('noop', 1, Noop::class, 'perform', EmptyMessage::class, []));
        if ($arrivesBeforeCancelling) {
            $arrival->resolve(self::emptyMessage());
        }

        $promise->cancel();
        $arrival->resolve(self::emptyMessage());
        await(sleep(0.05));

        self::assertSame($expected, $events);
    }

    /** @return iterable<string, array{float, Closure(PromiseInterface<mixed>): PromiseInterface<mixed>}> */
    public static function provideCancellations(): iterable
    {
        yield 'after the first second' => [1.1, static fn (PromiseInterface $promise): PromiseInterface => $promise];
        yield 'while something else follows the promise' => [
            0.01,
            static function (PromiseInterface $promise): PromiseInterface {
                $promise->catch(static fn (): null => null);

                return $promise;
            },
        ];

        yield 'through a promise that follows it' => [0.01, static fn (PromiseInterface $promise): PromiseInterface => $promise->catch(static fn (): null => null)];
    }

    /** @param Closure(PromiseInterface<mixed>): PromiseInterface<mixed> $toCancel */
    #[Test]
    #[DataProvider('provideCancellations')]
    public function cancellingInterruptsEveryFiber(float $cancelAfter, Closure $toCancel): void
    {
        [$consumer, $container, , $internalConsumer, $logger] = ConsumerFactory::create(ConsumerFactory::CREATE_CONSUMER_EXPECTED);
        $logger->allows('log');
        $events = [];
        $worker = Mockery::mock(WorkerContract::class);
        $worker->allows('perform')->andReturnUsing(static function () use (&$events): void {
            $events[] = 'handling';
            try {
                self::blockUntil(sleep(3))();
            } finally {
                $events[] = 'interrupted';
            }
        });
        $container->expects('get')->once()->andReturn($worker);
        $internalConsumer->expects('receiveNoWait')->twice()->andReturn(self::emptyMessage());
        $internalConsumer->expects('acknowledge')->never();
        $internalConsumer->expects('reject')->never();

        $promise = $toCancel($consumer->setupConsumer(new Worker('noop', 2, Noop::class, 'perform', EmptyMessage::class, [])));
        await(sleep($cancelAfter));
        $promise->cancel();
        await(sleep(0.01));

        self::assertSame(['handling', 'handling', 'interrupted', 'interrupted'], $events);
    }

    #[Test]
    public function cancellingStopsTheRemainingFibersAfterOneFailed(): void
    {
        [$consumer, $container, , $internalConsumer, $logger] = ConsumerFactory::create(ConsumerFactory::CREATE_CONSUMER_EXPECTED);
        $logger->expects('log')->with('error', Mockery::pattern('/Channel closed/'), Mockery::subset(['fiber' => 0]))->once();
        $logger->allows('log')->with(Mockery::not('error'), Mockery::any(), Mockery::any());
        $workerInstance = Mockery::mock(WorkerContract::class);
        $workerInstance->expects('perform')->never();
        $container->expects('get')->once()->andReturn($workerInstance);
        /** @var Deferred<Message> $arrival */
        $arrival = new Deferred();
        $internalConsumer->expects('receiveNoWait')->once()->andThrow(new RuntimeException('Channel closed'));
        $internalConsumer->expects('receiveNoWait')->once()->andReturnUsing(self::blockUntil($arrival->promise()));

        $consumer->setupConsumer(new Worker('noop', 2, Noop::class, 'perform', EmptyMessage::class, []))->cancel();
        $arrival->resolve(self::emptyMessage());
        await(sleep(0.01));
    }

    #[Test]
    public function theTraceOfAMessageEndsWhenRejectingItFails(): void
    {
        [$consumer, $container, , $internalConsumer, $logger] = ConsumerFactory::create(ConsumerFactory::CREATE_CONSUMER_EXPECTED);
        $internalConsumer->expects('reject')->once()->andThrow(new RuntimeException('Channel closed'));
        $traceIds = [];
        $logger->expects('log')->with('error', Mockery::pattern('/Channel closed/'), Mockery::any())->once()->andReturnUsing(static function () use (&$traceIds): void {
            $traceIds[] = Span::getCurrent()->getContext()->getTraceId();
        });
        $logger->allows('log')->with(Mockery::not('error'), Mockery::any(), Mockery::any());
        $worker = Mockery::mock(WorkerContract::class);
        $worker->expects('perform')->once()->andReturnUsing(static function () use (&$traceIds): never {
            $traceIds[] = Span::getCurrent()->getContext()->getTraceId();

            throw new RuntimeException('Worker failed');
        });
        $container->expects('get')->once()->andReturn($worker);
        /** @var Deferred<Message> $arrival */
        $arrival = new Deferred();
        $scopes  = [];
        $internalConsumer->expects('receiveNoWait')->once()->andReturnUsing(static function () use ($arrival, &$scopes): Message {
            /** @phpstan-ignore staticMethod.internal (it has to attach the first context of the fiber) */
            $scopes[] = Context::getRoot()->activate();

            return self::blockUntil($arrival->promise())();
        });
        $message = self::emptyMessage();
        $message->setHeaders([TraceContextPropagator::TRACEPARENT => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01']);

        $promise = $consumer->setupConsumer(new Worker('noop', 1, Noop::class, 'perform', EmptyMessage::class, []));
        $arrival->resolve($message);
        $promise->cancel();

        self::assertSame(['4bf92f3577b34da6a3ce929d0e0e4736', SpanContextValidator::INVALID_TRACE], $traceIds);
    }

    #[Test]
    public function cancellingIsNotLoggedAsAnError(): void
    {
        [$consumer, $container, , $internalConsumer, $logger] = ConsumerFactory::create(ConsumerFactory::CREATE_CONSUMER_EXPECTED);
        $logger->expects('log')->with('error', Mockery::any(), Mockery::any())->never();
        $logger->allows('log')->with(Mockery::not('error'), Mockery::any(), Mockery::any());
        $container->expects('get')->once()->andReturn(Mockery::mock(WorkerContract::class));
        $internalConsumer->expects('receiveNoWait')->once()->andReturnUsing(self::blockUntil(sleep(3)));

        $consumer->setupConsumer(new Worker('noop', 1, Noop::class, 'perform', EmptyMessage::class, []))->cancel();
        await(sleep(0.01));
    }

    #[Test]
    public function takesAtLeastASecondToResolve(): void
    {
        [$consumer, $container, , $internalConsumer, $logger] = ConsumerFactory::create(ConsumerFactory::CREATE_CONSUMER_EXPECTED);
        $logger->allows('log');
        $container->expects('get')->once()->andReturn(Mockery::mock(WorkerContract::class));
        $internalConsumer->expects('receiveNoWait')->once()->andThrow(new RuntimeException('Channel closed'));

        // ext-uv counts timers from its last iteration, so give it one to catch up with tests that blocked it
        await(sleep(0.01));

        $startedAt = microtime(true);
        await($consumer->setupConsumer(new Worker('noop', 1, Noop::class, 'perform', EmptyMessage::class, [])));
        $elapsed = microtime(true) - $startedAt;

        self::assertGreaterThanOrEqual(0.5, $elapsed);
        self::assertLessThan(1.9, $elapsed);
    }

    #[Test]
    public function invalidWorkerInstance(): void
    {
        [$consumer, $container, , , $logger] = ConsumerFactory::create(
            ConsumerFactory::CREATE_CONSUMER_NOT_EXPECTED,
        );
        $container->expects('get')->with(Noop::class)->once()->andReturn(new stdClass());
        $workerContext = Mockery::subset([
            'worker' => Noop::class,
            'method' => 'perform',
            'queue' => 'noop',
            'dtoClass' => EmptyMessage::class,
        ]);

        $logger->expects('log')->with('debug', 'Setting up logger for {worker}', $workerContext)->once();
        $logger->expects('log')->with('debug', 'Getting worker instance for {worker}', $workerContext)->once();

        $worker = new Worker(
            'noop',
            1,
            Noop::class,
            'perform',
            EmptyMessage::class,
            [],
        );

        self::expectException(RuntimeException::class);
        self::expectExceptionMessageIsOrContains('Worker instance must be instance of ' . WorkerContract::class);

        await($consumer->setupConsumer($worker));
    }

    #[Test]
    public function consumeAfterInitiallyMissingMessage(): void
    {
        [$consumer, $container, , $internalConsumer, $logger] = ConsumerFactory::create(
            ConsumerFactory::CREATE_CONSUMER_EXPECTED,
        );
        $workerInstance                                       = Mockery::mock(WorkerContract::class);
        $workerInstance->expects('perform')->once()->with(Mockery::type(EmptyMessage::class));
        $container->expects('get')->with(Noop::class)->once()->andReturn($workerInstance);
        $workerContext = Mockery::subset([
            'worker' => Noop::class,
            'method' => 'perform',
            'queue' => 'noop',
            'dtoClass' => EmptyMessage::class,
        ]);
        $fiberContext  = Mockery::subset([
            'worker' => Noop::class,
            'method' => 'perform',
            'queue' => 'noop',
            'dtoClass' => EmptyMessage::class,
            'fiber' => 0,
        ]);

        $logger->expects('log')->with('debug', 'Setting up logger for {worker}', $workerContext)->once();
        $logger->expects('log')->with('debug', 'Getting worker instance for {worker}', $workerContext)->once();
        $logger->expects('log')->with('debug', 'Starting {concurrency} workers for queue {queue} with DTO {dtoClass}', Mockery::subset([
            'concurrency' => 1,
            'queue' => 'noop',
            'dtoClass' => EmptyMessage::class,
        ]))->once();
        $logger->expects('log')->with('info', 'Starting consumer {index} of {concurrency} for queue {queue} with DTO {dtoClass}', Mockery::subset([
            'index' => 1,
            'concurrency' => 1,
            'queue' => 'noop',
            'dtoClass' => EmptyMessage::class,
        ]))->once();
        $logger->expects('log')->with('debug', 'Hydrating message', $fiberContext)->once();
        $logger->expects('log')->with('debug', 'Invoking worker', $fiberContext)->once();
        $logger->expects('log')->with('debug', 'Acknowledging message', $fiberContext)->once();

        $worker  = new Worker(
            'noop',
            1,
            Noop::class,
            'perform',
            EmptyMessage::class,
            [],
        );
        $message = new Message();
        $message->setBody('[]');
        $message->setHeaders([]);
        $ready          = false;
        $readyScheduled = false;
        $internalConsumer->expects('receiveNoWait')->twice()->andReturnUsing(
            static function () use (&$ready, &$readyScheduled, $message): Message|null {
                if (! $ready) {
                    if ($readyScheduled) {
                        throw new RuntimeException('Consumer did not yield while polling');
                    }

                    $readyScheduled = true;
                    Loop::futureTick(static function () use (&$ready): void {
                        $ready = true;
                    });

                    return null;
                }

                return $message;
            },
        );
        /** @var Deferred<null> $acknowledged */
        $acknowledged = new Deferred();
        $internalConsumer->expects('acknowledge')->with($message)->once()->andReturnUsing(static function () use ($acknowledged): void {
            $acknowledged->resolve(null);
        });

        $promise = $consumer->setupConsumer($worker);
        await($acknowledged->promise());
        $promise->cancel();
    }

    private static function emptyMessage(): Message
    {
        $message = new Message();
        $message->setBody('[]');
        $message->setHeaders([]);

        return $message;
    }

    /**
     * A stub that blocks the fiber of the consumer calling it, the way bbqueue/bunny does while it waits for a message
     *
     * @param PromiseInterface<T> $promise
     *
     * @return Closure(): T
     *
     * @template T
     */
    private static function blockUntil(PromiseInterface $promise): Closure
    {
        /** @phpstan-ignore wyrihaximus.reactphp.async.awaitWithoutAsync (it has to block the fiber that calls it) */
        return static fn (): mixed => await($promise);
    }
}
