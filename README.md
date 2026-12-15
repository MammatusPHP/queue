# mammatus/queue

⏱️ Queue manager: async queue worker infrastructure with code generation.

## What it does

This package has two sides:

**Code generation (Composer plugin):** On every `composer install` or `composer update`, the plugin scans all classes implementing `Mammatus\Queue\Contracts\Worker` that have `#[Consumer]` or `#[Consumers]` attributes. For each worker/method/DTO combination it generates:

- A `Consumer` class: a `LifeCycleHandler` that starts and stops the queue consumer
- A `WorkerFactory` class: factory that creates the `Worker` configuration
- A `Producer` class: serializes DTOs, encodes them, and sends them to the correct queue
- A `Hydrator` class: EventSauce object hydrator for all DTOs
- Kubernetes Helm `GroupAddons`: adds worker add-ons to Helm values
- Terraform queue list: registers queue names in the `mammatus_queue_list` Terraform variable

**Runtime:** The `Consumer` class polls queues, decodes messages, hydrates them into DTOs, and invokes the worker method. It supports concurrency, OpenTelemetry tracing, and structured logging.

## Setup

Add the package and enable the plugin in `composer.json`:

```json
{
  "extra": {
    "mammatus": {
      "queue": {
        "has-workers": true
      }
    }
  }
}
```

The `"has-workers": true` flag tells the plugin to scan for workers. Without it, the plugin generates no code.

## Defining workers

Create a class implementing `Mammatus\Queue\Contracts\Worker` and annotate it with `#[Consumer]` or `#[Consumers]`:

```php
use Mammatus\Queue\Attributes\Consumer;
use Mammatus\Queue\Contracts\Worker;

#[Consumer(friendlyName: 'my-worker', queue: 'my-queue', dtoClass: MyMessage::class, concurrency: 4)]
final class MyWorker implements Worker
{
    public function handle(MyMessage $work): void
    {
        // Process the message
    }
}
```

The `#[Consumer]` attribute controls:

| Property       | Description                                          |
|----------------|------------------------------------------------------|
| `queue`        | Queue name to consume from                           |
| `dtoClass`     | The message DTO class this consumer handles          |
| `concurrency`  | Number of parallel consumers for this queue          |
| `friendlyName` | Human-readable suffix for generated class names      |

Use `#[Consumers]` to group more than one `#[Consumer]` attribute:

```php
use Mammatus\Queue\Attributes\Consumer;
use Mammatus\Queue\Attributes\Consumers;
use Mammatus\Queue\Contracts\Worker;

#[Consumers(
    new Consumer(friendlyName: 'fast', queue: 'priority', dtoClass: FastMessage::class, concurrency: 8),
    new Consumer(friendlyName: 'slow', queue: 'background', dtoClass: SlowMessage::class, concurrency: 2),
)]
final class MultiWorker implements Worker
{
    public function process(FastMessage|SlowMessage $work): void
    {
        // Handle both message types
    }
}
```

Worker methods must be public and accept exactly one parameter, with a type implementing `Mammatus\Queue\Contracts\Work`. The plugin supports union types, and matches each type in the union against the `dtoClass` in the `#[Consumer]` attribute.

### One active consumer per queue

By default every consumer on a queue gets messages, including those in other pods. When the order of the messages matters, add `#[SingleActiveConsumer]` to the worker:

```php
use Mammatus\Queue\Attributes\Consumer;
use Mammatus\Queue\Attributes\SingleActiveConsumer;
use Mammatus\Queue\Contracts\Worker;

#[SingleActiveConsumer]
#[Consumer(friendlyName: 'my-worker', queue: 'my-queue', dtoClass: MyMessage::class, concurrency: 1)]
final class MyWorker implements Worker
{
    public function handle(MyMessage $work): void
    {
        // Process the messages one by one
    }
}
```

[RabbitMQ](https://www.rabbitmq.com/docs/consumers#single-active-consumer) then picks one consumer per queue, and the next one takes over when that one goes away. The attribute doesn't do that by itself: it lists the queues of the worker in the `mammatus_single_active_consumer_queue_list` Terraform variable, and your Terraform has to create them with `x-single-active-consumer`:

```hcl
variable "mammatus_single_active_consumer_queue_list" {
  description = "The queues that hand their messages to one consumer at a time"
  type        = set(string)
  default     = []
}

resource "rabbitmq_queue" "queues" {
  for_each = var.mammatus_queue_list
  name     = each.value

  settings {
    durable = true
    arguments_json = jsonencode(merge(
      { "x-queue-type" = "quorum" },
      contains(var.mammatus_single_active_consumer_queue_list, each.value) ? { "x-single-active-consumer" = true } : {},
    ))
  }
}
```

Keep in mind:

- RabbitMQ can't change this on an existing queue, so Terraform deletes the queue with the messages in it and creates a new one. Renaming the queue does the same, so let it run empty first.
- One consumer on the queue gets all the messages, so give the queue one `#[Consumer]` with a `concurrency` of `1`.

## Defining messages

Messages are plain DTOs implementing `Mammatus\Queue\Contracts\Work`:

```php
use Mammatus\Queue\Contracts\Work;

final class MyMessage implements Work
{
    public function __construct(
        public readonly string $id,
        public readonly string $payload,
    ) {
    }
}
```

## Sending messages

Use the generated `Mammatus\Queue\Producer` to send messages:

```php
use Mammatus\Queue\Producer;

$producer->send(new MyMessage('abc-123', 'Hello'));
```

The producer serializes the message, encodes it, injects OpenTelemetry trace headers, and routes it to the correct queue based on the DTO class.

## Generated files

All generated files live in `src/`, and the plugin regenerates them on every `composer install` or `composer update`:

| File                              | Purpose                                      |
|-----------------------------------|----------------------------------------------|
| `src/Consumer/*.php`              | Per-worker consumer lifecycle handlers        |
| `src/Consumer/WorkerFactory/*.php`| Worker configuration factories                |
| `src/Producer.php`                | Message sender with queue routing             |
| `src/Hydrator.php`                | EventSauce hydrator for all DTOs              |
| `src/Kubernetes/Helm/GroupAddons.php` | Kubernetes Helm worker add-ons         |
| `src/Terraform/Queues.php`        | Terraform queue name registry                 |

Do not edit these files manually; they will be overwritten on the next Composer run.

## License

The MIT License (MIT)

Copyright © 2026 Cees-Jan Kiewiet

<!-- vale proselint.CurlyQuotes = NO -->
<!-- vale write-good = NO -->
Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

<!-- vale neighbor.AllCapsProse = NO -->
THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
<!-- vale neighbor.AllCapsProse = yes -->
<!-- vale write-good = yes -->
<!-- vale proselint.CurlyQuotes = yes -->
