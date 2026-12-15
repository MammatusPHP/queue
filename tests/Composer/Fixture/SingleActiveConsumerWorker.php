<?php

declare(strict_types=1);

namespace Mammatus\Tests\Queue\Composer\Fixture;

use Mammatus\DevApp\Queue\EmptyMessage;
use Mammatus\Queue\Attributes\Consumer;
use Mammatus\Queue\Attributes\SingleActiveConsumer;
use Mammatus\Queue\Contracts\Worker;

#[SingleActiveConsumer]
#[Consumer(friendlyName: 'own', queue: 'zebra', dtoClass: EmptyMessage::class, concurrency: 1)]
#[Consumer(friendlyName: 'shared', queue: 'noop', dtoClass: EmptyMessage::class, concurrency: 1)]
final class SingleActiveConsumerWorker implements Worker
{
    public function perform(EmptyMessage $work): void
    {
    }
}
