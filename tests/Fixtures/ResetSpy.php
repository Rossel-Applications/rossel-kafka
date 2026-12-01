<?php

declare(strict_types=1);

namespace Rossel\RosselKafka\Tests\Fixtures;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Stands for Symfony's services_resetter. Records each reset in a shared event list, so tests can check when it
 * happens. Tests use it instead of Symfony's class, which moved from HttpKernel to DependencyInjection in 8.1.
 */
final class ResetSpy implements ResetInterface
{
    /** @var list<string> */
    public array $events = [];

    public function reset(): void
    {
        $this->events[] = 'reset';
    }
}
