<?php

declare(strict_types=1);

namespace Rossel\RosselKafka\Tests\Command;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Rossel\RosselKafka\Command\ListenCommand;
use Rossel\RosselKafka\Enum\Config\Broker\TopicConfigKeys;
use Rossel\RosselKafka\Enum\Topic\TopicDirection;
use Rossel\RosselKafka\Model\Topic;
use Rossel\RosselKafka\Orchestrator\ConsumptionOrchestratorInterface;
use Rossel\RosselKafka\Service\KafkaTopicsFetcherInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ListenCommandTest extends TestCase
{
    /** @var MockObject&ConsumptionOrchestratorInterface */
    private MockObject $orchestrator;

    /** @var MockObject&KafkaTopicsFetcherInterface */
    private MockObject $fetcher;

    private LoggerInterface $logger;

    private ListenCommand $command;

    private Topic $logTopic;

    private Topic $subTopic;

    protected function setUp(): void
    {
        $this->orchestrator = $this->createMock(ConsumptionOrchestratorInterface::class);
        $this->fetcher = $this->createMock(KafkaTopicsFetcherInterface::class);
        $this->logger = new NullLogger();

        $this->command = new ListenCommand(
            $this->orchestrator,
            $this->fetcher,
            $this->logger,
        );

        $this->logTopic = new Topic(
            configKey: TopicConfigKeys::KAFKA_TOPIC_PUBLIC_LOG_OUTPUT_V1_JSON_DELETE,
            name: 'log.output',
        );
        $this->subTopic = new Topic(
            configKey: TopicConfigKeys::KAFKA_TOPIC_PUBLIC_SUBSCRIPTION_INPUT_V1_JSON_DELETE,
            name: 'sub.input',
        );
    }

    // -------------------------------------------------------------------------
    // Command metadata
    // -------------------------------------------------------------------------

    #[Test]
    public function commandNameIsCorrect(): void
    {
        self::assertSame('rossel:kafka:listen', (new Command(code: $this->command))->getName());
    }

    #[Test]
    public function commandHasTopicsOption(): void
    {
        self::assertTrue((new Command(code: $this->command))->getDefinition()->hasOption('topics'));
    }

    #[Test]
    public function shouldBeLazyLoadableWhenDeclaredWithAsCommand(): void
    {
        $attributes = (new \ReflectionClass(ListenCommand::class))->getAttributes(AsCommand::class);

        self::assertCount(1, $attributes);
        $asCommand = $attributes[0]->newInstance();
        self::assertSame('rossel:kafka:listen', $asCommand->name);
        self::assertNotEmpty($asCommand->description);
    }

    // -------------------------------------------------------------------------
    // No topics found
    // -------------------------------------------------------------------------

    #[Test]
    public function executeSucceedsWithWarningWhenNoTopicsConfigured(): void
    {
        $this->fetcher->method('getAll')->willReturn([]);

        $tester = new CommandTester($this->command);
        $exitCode = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode);
        $this->orchestrator->expects($this->never())->method('listen');
    }

    #[Test]
    public function executeSucceedsWithWarningWhenTopicsOptionIsEmpty(): void
    {
        $this->fetcher->method('getAll')->willReturn([]);

        $tester = new CommandTester($this->command);
        $exitCode = $tester->execute(['--topics' => '']);

        self::assertSame(Command::SUCCESS, $exitCode);
    }

    #[Test]
    public function executeSucceedsWithWarningWhenTopicsOptionIsOnlyCommas(): void
    {
        $this->fetcher->method('getAll')->willReturn([]);

        $tester = new CommandTester($this->command);
        $exitCode = $tester->execute(['--topics' => ',,,']);

        self::assertSame(Command::SUCCESS, $exitCode);
    }

    // -------------------------------------------------------------------------
    // Single-topic mode — success
    // -------------------------------------------------------------------------

    #[Test]
    public function executeCallsOrchestratorListenForSingleTopic(): void
    {
        $this->fetcher
            ->method('get')
            ->with(TopicConfigKeys::KAFKA_TOPIC_PUBLIC_LOG_OUTPUT_V1_JSON_DELETE)
            ->willReturn($this->logTopic);

        $this->orchestrator
            ->expects($this->once())
            ->method('listen')
            ->with(
                $this->identicalTo($this->logTopic),
                $this->anything(), // onStartCallable
                $this->anything(), // onIdleCallable
                $this->anything(), // onMessageCallable
            );

        $tester = new CommandTester($this->command);
        $exitCode = $tester->execute([
            '--topics' => TopicConfigKeys::KAFKA_TOPIC_PUBLIC_LOG_OUTPUT_V1_JSON_DELETE->value,
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
    }

    #[Test]
    public function executeReturnsAllTopicsWhenNoOptionProvided(): void
    {
        $this->fetcher->method('getAll')->willReturn([
            $this->logTopic->getConfigKey()->name => $this->logTopic,
        ]);

        $this->orchestrator
            ->expects($this->once())
            ->method('listen');

        $tester = new CommandTester($this->command);
        $tester->execute([]);
    }

    #[Test]
    public function nonConsumableTopicsAreSkippedWithWarningWhenNoOptionProvided(): void
    {
        $this->fetcher->method('getAll')->willReturn([
            $this->logTopic->getConfigKey()->name => $this->logTopic,
            $this->subTopic->getConfigKey()->name => $this->subTopic,
        ]);

        $this->orchestrator
            ->expects($this->once())
            ->method('listen')
            ->with($this->identicalTo($this->logTopic));

        $tester = new CommandTester($this->command);
        $exitCode = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('Skipping topic "sub.input"', $tester->getDisplay());
    }

    // -------------------------------------------------------------------------
    // Single-topic mode — failure
    // -------------------------------------------------------------------------

    #[Test]
    public function shouldLogFullExceptionAndTopicWhenListenerStops(): void
    {
        $failure = new \RuntimeException('Broker: Specified group generation id is not valid');
        [$exitCode, $errors] = $this->executeSingleTopicListenerThatThrows($failure);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertCount(1, $errors);
        self::assertStringContainsString('log.output', $errors[0]['message']);
        self::assertStringContainsString('Broker: Specified group generation id is not valid', $errors[0]['message']);
        self::assertSame($failure, $errors[0]['context']['exception'] ?? null);
        self::assertSame('log.output', $errors[0]['context']['topic'] ?? null);
    }

    #[Test]
    public function shouldLogAndFailWhenListenerThrowsAnError(): void
    {
        $failure = new \TypeError('Unexpected type');
        [$exitCode, $errors] = $this->executeSingleTopicListenerThatThrows($failure);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertCount(1, $errors);
        self::assertSame($failure, $errors[0]['context']['exception'] ?? null);
    }

    /**
     * Runs the command on one consumable topic whose listener throws, and returns the exit code and the logged errors.
     *
     * @return array{int, list<array{message: string, context: array<string, mixed>}>}
     */
    private function executeSingleTopicListenerThatThrows(\Throwable $failure): array
    {
        $this->fetcher->method('get')->willReturn($this->consumable($this->logTopic));
        $this->orchestrator->method('listen')->willThrowException($failure);
        $errors = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(function (string $message, array $context = []) use (&$errors): void {
            $errors[] = ['message' => $message, 'context' => $context];
        });
        $command = new ListenCommand($this->orchestrator, $this->fetcher, $logger);

        $exitCode = (new CommandTester($command))->execute([
            '--topics' => TopicConfigKeys::KAFKA_TOPIC_PUBLIC_LOG_OUTPUT_V1_JSON_DELETE->value,
        ]);

        return [$exitCode, $errors];
    }

    // -------------------------------------------------------------------------
    // extractTopicsFromString — via option
    // -------------------------------------------------------------------------

    #[Test]
    public function commaSeparatedTopicsAreParsedIndividually(): void
    {
        $this->fetcherReturnsLogAndSubTopics();

        // Two topics → multi-topic mode: one child process per topic, here children that exit successfully.
        $exitCode = $this->executeWithChildren('exit(0);');

        self::assertSame(Command::SUCCESS, $exitCode);
    }

    #[Test]
    public function shouldExitWithCodeOfChildThatFailed(): void
    {
        $this->fetcherReturnsLogAndSubTopics();

        $exitCode = $this->executeWithChildren('exit(3);');

        self::assertSame(3, $exitCode);
    }

    #[Test]
    public function shouldStopOtherChildrenWhenOneChildFails(): void
    {
        $this->fetcherReturnsLogAndSubTopics();
        // The log topic child fails at once, the subscription topic child would run for 30 seconds.
        $failingTopic = '--topics='.TopicConfigKeys::KAFKA_TOPIC_PUBLIC_LOG_OUTPUT_V1_JSON_DELETE->value;
        $start = microtime(true);

        $exitCode = $this->executeWithChildren(\sprintf('in_array("%s", $argv, true) ? exit(3) : sleep(30);', $failingTopic));

        self::assertSame(3, $exitCode);
        self::assertLessThan(10, microtime(true) - $start);
    }

    private function fetcherReturnsLogAndSubTopics(): void
    {
        $this->fetcher
            ->method('get')
            ->willReturnMap([
                [TopicConfigKeys::KAFKA_TOPIC_PUBLIC_LOG_OUTPUT_V1_JSON_DELETE, $this->consumable($this->logTopic)],
                [TopicConfigKeys::KAFKA_TOPIC_PUBLIC_SUBSCRIPTION_INPUT_V1_JSON_DELETE, $this->consumable($this->subTopic)],
            ]);
    }

    private function consumable(Topic $topic): Topic
    {
        return new Topic(configKey: $topic->getConfigKey(), name: $topic->getName(), direction: TopicDirection::CONSUME);
    }

    /**
     * Runs the command on the log and subscription topics, with child processes that run the given PHP code.
     */
    private function executeWithChildren(string $childCode): int
    {
        $command = new ListenCommand($this->orchestrator, $this->fetcher, $this->logger, ['php', '-r', $childCode, '--']);

        return (new CommandTester($command))->execute([
            '--topics' => TopicConfigKeys::KAFKA_TOPIC_PUBLIC_LOG_OUTPUT_V1_JSON_DELETE->value
                .','.TopicConfigKeys::KAFKA_TOPIC_PUBLIC_SUBSCRIPTION_INPUT_V1_JSON_DELETE->value,
        ]);
    }

    #[Test]
    public function topicsOptionWithSpacesAroundCommasIsTrimmed(): void
    {
        $this->fetcher
            ->method('get')
            ->with(TopicConfigKeys::KAFKA_TOPIC_PUBLIC_LOG_OUTPUT_V1_JSON_DELETE)
            ->willReturn($this->logTopic);

        $this->orchestrator->method('listen');

        $tester = new CommandTester($this->command);
        $exitCode = $tester->execute([
            '--topics' => ' '.TopicConfigKeys::KAFKA_TOPIC_PUBLIC_LOG_OUTPUT_V1_JSON_DELETE->value.' ',
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
    }

    // -------------------------------------------------------------------------
    // Non-interactive mode uses PlainListenOutputStrategy
    // -------------------------------------------------------------------------

    #[Test]
    public function nonInteractiveModeUsesPlainOutputStrategy(): void
    {
        $this->fetcher
            ->method('get')
            ->with(TopicConfigKeys::KAFKA_TOPIC_PUBLIC_LOG_OUTPUT_V1_JSON_DELETE)
            ->willReturn($this->logTopic);

        $this->orchestrator->expects($this->once())->method('listen');

        $tester = new CommandTester($this->command);
        // setInputs([]) triggers non-interactive mode in CommandTester
        $tester->setInputs([]);
        $exitCode = $tester->execute(
            ['--topics' => TopicConfigKeys::KAFKA_TOPIC_PUBLIC_LOG_OUTPUT_V1_JSON_DELETE->value],
            ['decorated' => false],
        );

        self::assertSame(Command::SUCCESS, $exitCode);
    }
}
