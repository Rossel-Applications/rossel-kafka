<?php

declare(strict_types=1);

namespace Rossel\RosselKafka\Tests\Command;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rossel\RosselKafka\Enum\Config\Broker\TopicConfigKeys;
use Symfony\Component\Process\Process;

/**
 * A platform stops a worker with SIGTERM when it redeploys or scales it down: a requested stop, not a failure. Since
 * Symfony 8.2 the console exits with 128 + the signal number unless the command handles the signal; it exited with 0
 * before.
 */
#[RequiresPhpExtension('pcntl')]
final class ListenCommandSignalTest extends TestCase
{
    #[Test]
    public function shouldExitWithSuccessWhenTheWorkerIsTerminated(): void
    {
        // Arrange: two topics, one child process each
        $worker = $this->startWorker(TopicConfigKeys::KAFKA_TOPIC_PUBLIC_LOG_OUTPUT_V1_JSON_DELETE->value
            .','.TopicConfigKeys::KAFKA_TOPIC_PUBLIC_SUBSCRIPTION_INPUT_V1_JSON_DELETE->value);

        // Act
        $worker->signal(\SIGTERM);
        $worker->wait();

        // Assert
        self::assertSame(0, $worker->getExitCode());
    }

    #[Test]
    public function shouldExitWithSuccessWhenTheListenerOfATopicIsTerminated(): void
    {
        // Arrange: one topic, listened to in the process itself, as each child of the multi-topic mode does
        $worker = $this->startWorker(TopicConfigKeys::KAFKA_TOPIC_PUBLIC_LOG_OUTPUT_V1_JSON_DELETE->value);

        // Act
        $worker->signal(\SIGTERM);
        $worker->wait();

        // Assert
        self::assertSame(0, $worker->getExitCode());
    }

    private function startWorker(string $topics): Process
    {
        $worker = new Process(['php', __DIR__.'/../Fixtures/listen_worker.php'], env: ['LISTEN_TOPICS' => $topics]);
        $worker->start();
        $worker->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'listening'));

        return $worker;
    }
}
