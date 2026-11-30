<?php

declare(strict_types=1);

namespace Rossel\RosselKafka\Exception;

/**
 * Thrown by a consumer when a message failed for a reason that may go away (database down, lost connection,
 * deadlock). The listener does not commit the message and stops, so the message is consumed again after the
 * restart. Wrap the cause as the previous exception. A consumer that throws it must be idempotent.
 */
final class TransientFailureException extends \RuntimeException
{
}
