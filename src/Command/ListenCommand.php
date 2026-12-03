<?php

declare(strict_types=1);

namespace Rossel\RosselKafka\Command;

use Psr\Log\LoggerInterface;
use Rossel\RosselKafka\Command\Output\ListenOutputStrategyInterface;
use Rossel\RosselKafka\Command\Output\PlainListenOutputStrategy;
use Rossel\RosselKafka\Command\Output\TableListenOutputStrategy;
use Rossel\RosselKafka\Enum\Config\Broker\TopicConfigKeys;
use Rossel\RosselKafka\Model\Topic;
use Rossel\RosselKafka\Orchestrator\ConsumptionOrchestratorInterface;
use Rossel\RosselKafka\Service\KafkaTopicsFetcherInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

#[AsCommand(name: 'rossel:kafka:listen', description: 'Launch Kafka listeners')]
final class ListenCommand extends Command implements SignalableCommandInterface
{
    private const COMMAND_OPTION_TOPIC_NAME = 'topics';
    private const COMMAND_OPTION_TOPIC_SHORTCUT = 't';
    private const COMMAND_OPTION_TOPIC_DESCRIPTION = 'Topics to listen to (separated by comma)';

    /** @var array<array{topic: Topic, process: Process}> the children of the multi-topic mode still running */
    private array $running = [];

    /**
     * @param list<string> $childCommandPrefix how a child process runs this application's console
     */
    public function __construct(
        private readonly ConsumptionOrchestratorInterface $consumptionOrchestrator,
        private readonly KafkaTopicsFetcherInterface $kafkaTopicsFetcher,
        private readonly LoggerInterface $logger,
        private readonly array $childCommandPrefix = ['php', 'bin/console'],
    ) {
        parent::__construct();
    }

    /**
     * Without pcntl the console cannot catch a signal: subscribing to none keeps the command usable.
     *
     * @return list<int>
     */
    public function getSubscribedSignals(): array
    {
        return \extension_loaded('pcntl') ? [\SIGTERM, \SIGINT] : [];
    }

    /**
     * A platform stops a worker with SIGTERM when it redeploys or scales it down: a requested stop, which exits with 0.
     * Since Symfony 8.2 the console exits with 128 + the signal number unless the command says otherwise. The children
     * of the multi-topic mode get the signal in turn. A message being processed is not committed: it is read again at
     * the next start.
     */
    public function handleSignal(int $signal, int|false $previousExitCode = 0): int
    {
        foreach ($this->running as $item) {
            $item['process']->stop(10); // SIGTERM, then SIGKILL after 10 seconds
        }

        return Command::SUCCESS;
    }

    protected function configure(): void
    {
        $this->addOption(
            name: self::COMMAND_OPTION_TOPIC_NAME,
            shortcut: self::COMMAND_OPTION_TOPIC_SHORTCUT,
            mode: InputOption::VALUE_OPTIONAL,
            description: self::COMMAND_OPTION_TOPIC_DESCRIPTION,
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Child processes spawned for multi-topic use --no-interaction; they output
        // plain parseable text. The parent (and single-topic mode) uses the table
        // strategy which streams each message as a formatted row.
        $outputStrategy = $input->isInteractive()
            ? new TableListenOutputStrategy($output)
            : new PlainListenOutputStrategy($output);

        /** @var string $topicsInput */
        $topicsInput = $input->getOption('topics');

        $topics = $this->extractConsumableTopicsFromString($topicsInput, $outputStrategy);

        if (0 === ($topicsCount = \count($topics))) {
            $message = 'This topic is not configured for consumption.';
            $outputStrategy->warning($message);
            $this->logger->warning($message);

            return Command::SUCCESS;
        }

        if (1 === $topicsCount) {
            try {
                $this->consumptionOrchestrator->listen(
                    topic: $topics[0],
                    onStartCallable: $outputStrategy->onStart(...),
                    onIdleCallable: $outputStrategy->onIdle(...),
                    onMessageCallable: $outputStrategy->onMessage(...),
                );

                return Command::SUCCESS;
            } catch (\Throwable $e) {
                // The exception in the context gives Monolog its class and stack trace
                $this->logger->error(
                    \sprintf('Listener of topic "%s" stopped: %s', $topics[0]->getName(), $e->getMessage()),
                    ['topic' => $topics[0]->getName(), 'exception' => $e],
                );

                return Command::FAILURE;
            }
        }

        // Multi-topic: spawn one child process per topic and stream their output
        // as table rows, each topic identified by its own color column.
        $tableStrategy = new TableListenOutputStrategy($output);

        return $this->runParallel($topics, $tableStrategy);
    }

    /**
     * Spawns one child process per topic and formats their output as table rows.
     *
     * @param list<Topic> $topics
     */
    private function runParallel(array $topics, TableListenOutputStrategy $strategy): int
    {
        $baseArgs = [...$this->childCommandPrefix, (string) $this->getName(), '--no-interaction'];

        foreach ($topics as $topic) {
            $strategy->onStart($topic); // pre-register color before output starts

            $process = new Process([
                ...$baseArgs,
                \sprintf('--%s=%s', self::COMMAND_OPTION_TOPIC_NAME, $topic->getConfigKey()->value),
            ]);

            $process->start();

            $this->running[] = ['topic' => $topic, 'process' => $process];
        }

        do {
            foreach ($this->running as $key => $item) {
                // Checked before reading the output, so the last lines of a finished child are not lost
                $finished = !$item['process']->isRunning();
                $this->routeProcessOutput($item['process'], $item['topic'], $strategy);

                if (!$finished) {
                    continue;
                }

                unset($this->running[$key]);
                $exitCode = $item['process']->getExitCode() ?? Command::FAILURE;

                if (Command::SUCCESS !== $exitCode) {
                    $this->stopChildren($this->running, $item['topic'], $exitCode, $strategy);

                    return $exitCode;
                }
            }

            usleep(50000); // 50 ms polling
        } while (!empty($this->running));

        return Command::SUCCESS;
    }

    /**
     * Fail fast: once a child failed, stop the others so the parent exits and the platform restarts the whole worker.
     * Otherwise the topic of the failed child would no longer be consumed while the worker looks healthy.
     *
     * @param array<array{topic: Topic, process: Process}> $running
     */
    private function stopChildren(array $running, Topic $failedTopic, int $exitCode, TableListenOutputStrategy $strategy): void
    {
        $message = \sprintf('Listener of topic "%s" exited with code %d, stopping the other listeners.', $failedTopic->getName(), $exitCode);
        $strategy->printRow(date('H:i:s'), $failedTopic->getName(), $message);
        $this->logger->error($message, ['topic' => $failedTopic->getName(), 'exitCode' => $exitCode]);

        foreach ($running as $item) {
            $item['process']->stop(10); // SIGTERM, then SIGKILL after 10 seconds
        }
    }

    /**
     * Reads incremental output from a child process and prints matching lines as table rows.
     *
     * Expected plain output from children (PlainListenOutputStrategy):
     *   "Starting listening on {topic}..."  → skip (topic is already the column header)
     *   "Event received: {TYPE}"            → print row with TYPE as message
     *   any other line                      → print row as-is
     */
    private function routeProcessOutput(Process $process, Topic $topic, TableListenOutputStrategy $strategy): void
    {
        foreach ([$process->getIncrementalOutput(), $process->getIncrementalErrorOutput()] as $chunk) {
            if ('' === $chunk) {
                continue;
            }

            foreach (explode("\n", rtrim($chunk, "\n")) as $line) {
                if ('' === $line || str_starts_with($line, 'Starting listening on ')) {
                    continue;
                }

                $message = str_starts_with($line, 'Event received: ')
                    ? substr($line, \strlen('Event received: '))
                    : $line;

                $strategy->printRow(date('H:i:s'), $topic->getName(), $message);
            }
        }
    }

    /**
     * Without explicit topics, configured topics that are not consumable are skipped with a warning.
     *
     * @return list<Topic>
     */
    private function extractConsumableTopicsFromString(?string $topics, ListenOutputStrategyInterface $outputStrategy): array
    {
        $results = [];

        if (null === $topics || '' === str_replace([',', ' '], '', $topics)) {
            foreach ($this->kafkaTopicsFetcher->getAll() as $topic) {
                if ($topic->isConsumable()) {
                    $results[] = $topic;

                    continue;
                }

                $message = \sprintf('Skipping topic "%s": not consumable (direction: %s).', $topic->getName(), $topic->getDirection()->name);
                $outputStrategy->warning($message);
                $this->logger->warning($message);
            }

            return $results;
        }

        foreach (explode(',', $topics) as $topicString) {
            $resolvedTopic = $this->kafkaTopicsFetcher->get(TopicConfigKeys::from(trim($topicString)));

            if ($resolvedTopic->isConsumable()) {
                $results[] = $resolvedTopic;
            }
        }

        return $results;
    }
}
