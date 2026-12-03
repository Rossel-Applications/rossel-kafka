<?php

declare(strict_types=1);

/*
 * A worker that runs rossel:kafka:listen as a platform does: a console application with an event dispatcher, as
 * FrameworkBundle gives it. The listeners of the topics only wait, so a test can stop the worker with a signal.
 * LISTEN_TOPICS gives the topics option of the command. Each listener writes "listening" once it waits.
 */

use Psr\Log\NullLogger;
use Rossel\RosselKafka\Command\ListenCommand;
use Rossel\RosselKafka\Enum\Config\Broker\TopicConfigKeys;
use Rossel\RosselKafka\Enum\MessageHeaders\MessageType;
use Rossel\RosselKafka\Enum\Topic\TopicDirection;
use Rossel\RosselKafka\Model\Topic;
use Rossel\RosselKafka\Orchestrator\ConsumptionOrchestratorInterface;
use Rossel\RosselKafka\Service\KafkaTopicsFetcherInterface;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\EventDispatcher\EventDispatcher;

require __DIR__.'/../bootstrap.php';

$topics = [
    'log.output' => new Topic(configKey: TopicConfigKeys::KAFKA_TOPIC_PUBLIC_LOG_OUTPUT_V1_JSON_DELETE, name: 'log.output', direction: TopicDirection::CONSUME),
    'sub.input' => new Topic(configKey: TopicConfigKeys::KAFKA_TOPIC_PUBLIC_SUBSCRIPTION_INPUT_V1_JSON_DELETE, name: 'sub.input', direction: TopicDirection::CONSUME),
];

$fetcher = new class($topics) implements KafkaTopicsFetcherInterface {
    /** @param array<string, Topic> $topics */
    public function __construct(private readonly array $topics)
    {
    }

    public function get(TopicConfigKeys $key): Topic
    {
        foreach ($this->topics as $topic) {
            if ($topic->getConfigKey() === $key) {
                return $topic;
            }
        }

        throw new LogicException(sprintf('No topic for "%s" in the worker of the tests.', $key->value));
    }

    public function getAll(): array
    {
        return $this->topics;
    }

    public function getByMessageType(MessageType $messageType): array
    {
        return [];
    }
};

$orchestrator = new class implements ConsumptionOrchestratorInterface {
    public function listen(Topic $topic, ?Closure $onStartCallable = null, ?Closure $onIdleCallable = null, ?Closure $onMessageCallable = null): void
    {
        fwrite(\STDERR, "listening\n");
        sleep(30);
    }
};

$application = new Application();
$application->setDispatcher(new EventDispatcher());
// The children of the multi-topic mode wait as the listener of a topic does
$application->addCommand(new ListenCommand($orchestrator, $fetcher, new NullLogger(), ['php', '-r', 'fwrite(STDERR, "listening\n"); sleep(30);', '--']));
$application->run(new ArgvInput(['console', 'rossel:kafka:listen', '--topics='.getenv('LISTEN_TOPICS')]));
