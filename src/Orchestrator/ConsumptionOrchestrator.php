<?php

declare(strict_types=1);

namespace Rossel\RosselKafka\Orchestrator;

use Psr\Log\LoggerInterface;
use RdKafka\Exception as RdKafkaException;
use RdKafka\KafkaConsumer;
use RdKafka\Message as RdKafkaMessage;
use Rossel\RosselKafka\Consumer\ConsumerInterface;
use Rossel\RosselKafka\Enum\MessageHeaders\Area;
use Rossel\RosselKafka\Enum\MessageHeaders\MessageType;
use Rossel\RosselKafka\Exception\TransientFailureException;
use Rossel\RosselKafka\Exception\UnauthorizedTopicOperationException;
use Rossel\RosselKafka\Factory\MessageFactoryInterface;
use Rossel\RosselKafka\Model\Message;
use Rossel\RosselKafka\Model\MessageHeaders;
use Rossel\RosselKafka\Model\Topic;
use Rossel\RosselKafka\Service\Connector\KafkaConnectorInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\Service\ResetInterface;

final readonly class ConsumptionOrchestrator implements ConsumptionOrchestratorInterface
{
    private const CONSUME_TIMEOUT_MS = 500;

    // librdkafka reports these when there is simply no message to read yet.
    private const NO_MESSAGE_ERRORS = [
        \RD_KAFKA_RESP_ERR__PARTITION_EOF,
        \RD_KAFKA_RESP_ERR__TIMED_OUT,
        \RD_KAFKA_RESP_ERR__TRANSPORT,
    ];

    // The broker refuses a commit with these when the group rebalanced after the message was read. The message is
    // processed but not committed: the new owner of the partition reads it again, so the listener can go on.
    private const REBALANCE_COMMIT_ERRORS = [
        \RD_KAFKA_RESP_ERR_ILLEGAL_GENERATION,
        \RD_KAFKA_RESP_ERR_REBALANCE_IN_PROGRESS,
        \RD_KAFKA_RESP_ERR_UNKNOWN_MEMBER_ID,
    ];

    /**
     * @param iterable<ConsumerInterface> $consumers
     */
    public function __construct(
        private LoggerInterface $logger,
        private KafkaConnectorInterface $kafkaConnector,
        private MessageFactoryInterface $messageFactory,
        #[AutowireIterator(ConsumerInterface::TAG)]
        private iterable $consumers,
        #[Autowire(param: 'rossel_kafka.producer.app_name')]
        private string $appName,
        #[Autowire(param: 'rossel_kafka.producer.send_log_messages')]
        private bool $sendLogMessages = true,
        // Resets the services tagged kernel.reset after each message, as Symfony does between two requests.
        // Null without FrameworkBundle, which registers the services_resetter service.
        #[Autowire(service: 'services_resetter')]
        private ?ResetInterface $servicesResetter = null,
    ) {
    }

    public function listen(
        Topic $topic,
        ?\Closure $onStartCallable = null,
        ?\Closure $onIdleCallable = null,
        ?\Closure $onMessageCallable = null,
    ): void {
        if (null !== $onStartCallable) {
            $this->logger->debug('Executing onStartCallable before consumer creation.');
            $onStartCallable($topic);
        }

        $this->logger->info(\sprintf('Initializing Kafka consumer for topic "%s"...', $topic->getName()));

        $consumer = null;

        while (true) {
            try {
                if (null === $consumer) {
                    $this->logger->debug(\sprintf('Creating consumer for topic %s...', $topic->getName()));
                    $consumer = $this->kafkaConnector->createConsumer($topic);
                    $this->logger->debug(\sprintf('Consumer for topic %s successfully created.', $topic->getName()));
                    $this->logger->info(\sprintf('Consumer is now listening on topic "%s".', $topic->getName()));
                }
            } catch (UnauthorizedTopicOperationException $e) {
                $this->logger->error(
                    \sprintf('Cannot listen on topic "%s": %s', $topic->getName(), $e->getMessage()),
                    ['topic' => $topic->getName(), 'direction' => $topic->getDirection()->name],
                );

                return;
            }

            $message = $consumer->consume(self::CONSUME_TIMEOUT_MS);

            if (\in_array($message->err, self::NO_MESSAGE_ERRORS, true)) {
                if (null !== $onIdleCallable) {
                    $onIdleCallable($topic);
                }

                continue;
            }

            if (\RD_KAFKA_RESP_ERR_NO_ERROR !== $message->err) {
                throw new \RuntimeException($message->errstr() ?? \sprintf('Kafka error %d', $message->err), $message->err);
            }

            $messageId = \sprintf('%d:%d', $message->partition, $message->offset);
            $this->logger->info('Message received from consumer.', ['id' => $messageId]);

            try {
                $rosselMessage = $this->handleMessage($message, $messageId, $topic);

                $this->commit($consumer, $message, $messageId, $topic);
            } finally {
                // Each message is a unit of work: the next one must not see the state this one left
                $this->servicesResetter?->reset();
            }

            if (null !== $rosselMessage && null !== $onMessageCallable) {
                $onMessageCallable($topic, $rosselMessage->getType());
            }
        }
    }

    private function commit(KafkaConsumer $consumer, RdKafkaMessage $message, string $messageId, Topic $topic): void
    {
        try {
            $consumer->commit($message);
        } catch (RdKafkaException $e) {
            if (!\in_array($e->getCode(), self::REBALANCE_COMMIT_ERRORS, true)) {
                throw $e;
            }

            $this->logger->warning(
                \sprintf('Commit of message #%s from topic "%s" refused by a rebalance, the message will be read again: %s', $messageId, $topic->getName(), $e->getMessage()),
                ['id' => $messageId, 'topic' => $topic->getName(), 'exception' => $e],
            );
        }
    }

    /**
     * A failing message is logged and skipped, so it never stops the listener, except on a
     * TransientFailureException: it is rethrown so the message is not committed and is read again on restart.
     * Sends one log message per message that could be built.
     */
    private function handleMessage(RdKafkaMessage $rdKafkaMessage, string $messageId, Topic $topic): ?Message
    {
        $message = null;

        try {
            $message = $this->messageFactory->createMessageFromRdKafka($rdKafkaMessage);
            $consumed = $this->processRosselMessage($message, $messageId, $topic);
        } catch (TransientFailureException $e) {
            $this->logger->error(
                \sprintf('Transient failure on message #%s from topic "%s", stopping without commit: %s', $messageId, $topic->getName(), $e->getMessage()),
                ['id' => $messageId, 'topic' => $topic->getName(), 'exception' => $e],
            );

            throw $e;
        } catch (\Throwable $e) {
            $consumed = false;
            $this->logger->error(
                \sprintf('Failed to process message #%s from topic "%s": %s', $messageId, $topic->getName(), $e->getMessage()),
                ['id' => $messageId, 'topic' => $topic->getName(), 'exception' => $e],
            );
        }

        if (null !== $message) {
            $this->sendLogMessage($message, $topic, $consumed);
        }

        return $message;
    }

    private function processRosselMessage(
        Message $message,
        string $messageId,
        Topic $topic,
    ): bool {
        $this->logger->debug(
            \sprintf('Processing message #%s...', $messageId),
            [
                'id' => $messageId,
            ],
        );

        foreach ($this->consumers as $consumer) {
            if (true === $this->tryConsumer($consumer, $message, $messageId, $topic)) {
                return true;
            }
        }

        $this->logger->error(
            \sprintf(
                'No consumer found for message type %s and topic %s',
                $message->getType()->name,
                $topic->getName(),
            ),
            [
                'id' => $messageId,
                'topic' => $topic->getName(),
                'type' => $message->getType()->name,
            ]
        );

        return false;
    }

    private function tryConsumer(
        ConsumerInterface $consumer,
        Message $message,
        string $messageId,
        Topic $topic,
    ): bool {
        if (($supportsMessageType = $consumer->supportsMessageType($message))
            && ($supportsTopic = $consumer->supportsTopic($topic))
        ) {
            $consumer($message);

            $this->logger->info(
                \sprintf(
                    'Message #%s consumed by %s',
                    $messageId,
                    $consumer::class,
                ),
                [
                    'id' => $messageId,
                    'consumer' => $consumer::class,
                ]
            );

            return true;
        }

        $reasons = [];

        if (false === $supportsMessageType) {
            $reasons['supportsMessageType'] = false;
        }

        if (isset($supportsTopic)) {
            $reasons['supportsTopic'] = false;
        }

        $this->logger->debug(
            \sprintf(
                'Message #%s doesn\'t satisfy the requirements to be consumed by the %s consumer.',
                $messageId,
                $consumer::class,
            ),
            [
                'id' => $messageId,
                'consumer' => $consumer::class,
                'reasons' => $reasons,
            ]
        );

        return false;
    }

    /**
     * @throws \JsonException
     */
    private function sendLogMessage(
        Message $originalMessage,
        Topic $topic,
        bool $success,
    ): void {
        if (!$this->sendLogMessages) {
            return;
        }

        $originalHeaders = $originalMessage->getHeaders();

        $areaValue = $originalHeaders[MessageHeaders::KEY_AREA];
        $area = Area::from(\is_string($areaValue) ? $areaValue : '');

        $trackId = null;

        if (\array_key_exists(MessageHeaders::KEY_TRACK_ID, $originalHeaders)
            && \is_string($originalHeaders[MessageHeaders::KEY_TRACK_ID])
        ) {
            $trackId = $originalHeaders[MessageHeaders::KEY_TRACK_ID];
        }

        $message = new Message(
            new MessageHeaders(
                area: $area,
                from: $this->appName,
                messageType: MessageType::LOG,
                trackId: $trackId,
            ),
            $success ? 'EXEC_SUCCESS' : 'EXEC_ERROR',
        );

        try {
            $this->kafkaConnector->send($topic, $message);
        } catch (UnauthorizedTopicOperationException $e) {
            $this->logger->error(
                \sprintf('Cannot send log message to topic "%s": %s', $topic->getName(), $e->getMessage()),
                ['topic' => $topic->getName(), 'direction' => $topic->getDirection()->name],
            );
        }
    }
}
