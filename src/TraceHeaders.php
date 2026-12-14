<?php

declare(strict_types=1);

namespace Mammatus\Queue;

use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\Context\Context;

final class TraceHeaders
{
    /** @return array<string, string> */
    public static function inject(): array
    {
        $headers = [];
        TraceContextPropagator::getInstance()->inject($headers);

        // @phpstan-ignore return.type (inject() widens the by-ref carrier to mixed)
        return $headers;
    }

    /**
     * @param array<mixed> $headers
     *
     * @return callable(): void
     */
    public static function activate(array $headers): callable
    {
        /** @phpstan-ignore staticMethod.internal (the fiber of a consumer has no context yet, and OpenTelemetry warns when it has to fall back) */
        $scope = TraceContextPropagator::getInstance()->extract($headers, null, Context::getRoot())->activate();

        return static function () use ($scope): void {
            $scope->detach();
        };
    }
}
