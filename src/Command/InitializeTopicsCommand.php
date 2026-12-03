<?php

declare(strict_types=1);

namespace Rossel\RosselKafka\Command;

use Rossel\RosselKafka\Service\KafkaTopicsFetcherInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Process\Process;

#[AsCommand(name: 'rossel:kafka:initialize-topics', description: 'Initializes topics')]
final readonly class InitializeTopicsCommand
{
    public function __construct(
        private KafkaTopicsFetcherInterface $kafkaTopicsFetcher,
    ) {
    }

    public function __invoke(): int
    {
        $processes = [];

        foreach ($this->kafkaTopicsFetcher->getAll() as $topic) {
            $process = new Process([
                './kafka-topics.sh',
                '--bootstrap-server=localhost:9092',
                '--create',
                \sprintf('--topic=%s', $topic->getName()),
            ]);

            $process->start();
            $processes[] = $process;
        }

        do {
            foreach ($processes as $key => $process) {
                if ($process->isRunning()) {
                    echo $process->getIncrementalOutput();
                    echo $process->getIncrementalErrorOutput();
                } else {
                    echo $process->getIncrementalOutput();
                    echo $process->getIncrementalErrorOutput();

                    unset($processes[$key]);
                }
            }

            usleep(100000); // 100 ms
        } while (!empty($processes));

        return Command::SUCCESS;
    }
}
