<?php

declare(strict_types=1);

namespace Rossel\RosselKafka\Factory;

use Ramsey\Uuid\Uuid;
use RdKafka\Message as RdKafkaMessage;
use Rossel\RosselKafka\Enum\MessageHeaders\Area;
use Rossel\RosselKafka\Enum\MessageHeaders\MessageType;
use Rossel\RosselKafka\Model\Message;
use Rossel\RosselKafka\Model\MessageHeaders;
use Rossel\RosselKafka\Utils\ArrayUtils;
use Symfony\Component\OptionsResolver\OptionsResolver;

final readonly class MessageFactory implements MessageFactoryInterface
{
    // Namespace of the track ids derived from a Kafka record (UUIDv5). Never change it: it would change every derived id.
    private const RECORD_TRACK_ID_NAMESPACE = '0b8e5c3e-6f1a-4d2b-9a57-3c1f2e8d4b60';

    /**
     * @throws \Exception
     */
    public function createMessageFromRdKafka(RdKafkaMessage $message): Message
    {
        return new Message(
            $this->createMessageHeadersFromRdKafka($message),
            $message->payload ?? '',
            $message->key,
        );
    }

    /**
     * @throws \Exception
     */
    private function createMessageHeadersFromRdKafka(RdKafkaMessage $message): MessageHeaders
    {
        $headers = $message->headers;

        $this->validateMessageHeaders($headers);

        /** @var ?string $dateTimeString */
        $dateTimeString = ArrayUtils::pull($headers, MessageHeaders::KEY_DATE_TIME);

        /** @var ?string $dateTimeOriginalString */
        $dateTimeOriginalString = ArrayUtils::pull($headers, MessageHeaders::KEY_DATE_TIME_ORIGINAL);

        /** @var int|string $area */
        $area = ArrayUtils::pull($headers, MessageHeaders::KEY_AREA);

        /** @var string $from */
        $from = ArrayUtils::pull($headers, MessageHeaders::KEY_FROM);

        /** @var string $messageType */
        $messageType = ArrayUtils::pull($headers, MessageHeaders::KEY_MESSAGE_TYPE);

        /** @var string|null $trackId */
        $trackId = ArrayUtils::pull($headers, MessageHeaders::KEY_TRACK_ID);

        /** @var string|null $fromOriginal */
        $fromOriginal = ArrayUtils::pull($headers, MessageHeaders::KEY_FROM_ORIGINAL);

        /** @var string|null $trackIdOriginal */
        $trackIdOriginal = ArrayUtils::pull($headers, MessageHeaders::KEY_TRACK_ID_ORIGINAL);

        /** @var string $version */
        $version = ArrayUtils::pull($headers, MessageHeaders::KEY_VERSION);

        /** @var array<string, scalar> $additionalHeaders */
        $additionalHeaders = $headers;

        return new MessageHeaders(
            area: Area::from($area),
            from: $from,
            messageType: MessageType::from($messageType),
            trackId: $trackId ?? self::deriveTrackId($message),
            dateTime: null === $dateTimeString ? null : new \DateTimeImmutable($dateTimeString),
            dateTimeOriginal: null === $dateTimeOriginalString ? null : new \DateTimeImmutable($dateTimeOriginalString),
            fromOriginal: $fromOriginal,
            trackIdOriginal: $trackIdOriginal,
            version: $version,
            additionalHeaders: $additionalHeaders,
        );
    }

    /**
     * A record without a track id gets the same one at each delivery, so consumers can deduplicate a redelivery.
     * The timestamp tells apart two records at the same offset of a topic that was deleted and created again.
     */
    private static function deriveTrackId(RdKafkaMessage $message): string
    {
        return Uuid::uuid5(
            self::RECORD_TRACK_ID_NAMESPACE,
            \sprintf('%s/%d/%d/%d', $message->topic_name, $message->partition, $message->offset, $message->timestamp),
        )->toString();
    }

    /**
     * @param array<array-key, mixed> $headers
     */
    private function validateMessageHeaders(array $headers): void
    {
        $optionsResolver = new OptionsResolver();

        $optionsResolver
            ->setIgnoreUndefined()
            ->define(MessageHeaders::KEY_AREA)
                ->allowedTypes('string')
                ->required()
            ->define(MessageHeaders::KEY_FROM)
                ->allowedTypes('string')
                ->required()
            ->define(MessageHeaders::KEY_MESSAGE_TYPE)
                ->allowedTypes('string')
                ->required()
            ->define(MessageHeaders::KEY_TRACK_ID)
                ->allowedTypes('string', 'null')
                ->required()
            ->define(MessageHeaders::KEY_DATE_TIME)
                ->allowedTypes('string', 'null')
                ->required()
            ->define(MessageHeaders::KEY_DATE_TIME_ORIGINAL)
                ->allowedTypes('string', 'null')
                ->required()
            ->define(MessageHeaders::KEY_FROM_ORIGINAL)
                ->allowedTypes('string', 'null')
                ->required()
            ->define(MessageHeaders::KEY_TRACK_ID_ORIGINAL)
                ->allowedTypes('string', 'null')
                ->required();

        $optionsResolver->resolve($headers);
    }
}
