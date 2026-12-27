<?php

declare(strict_types=1);

namespace App\Console;

use App\Services\ChatGenerationState;
use App\Services\RedisClient;
use App\Services\Settings;
use Doctrine\DBAL\Connection;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'redis:cleanup', description: 'Backfill missing chat generation TTLs (dry-run by default)')]
final class RedisCleanupCommand extends Command
{
    public function __construct(private readonly ContainerInterface $container)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report without writing')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Set TTLs on verified terminal generations');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $apply = $input->getOption('apply') && ! $input->getOption('dry-run');
        $redis = $this->container->get(RedisClient::class);
        $db = $this->container->get(Connection::class);
        $settings = $this->container->get(Settings::class);
        $states = new ChatGenerationState($redis, $settings);
        $counts = ['done' => 0, 'stopped' => 0, 'error' => 0, 'deleted' => 0, 'skipped' => 0];
        $deleted = [];
        foreach ($redis->persistentKeys($settings->get('redis.prefix') . 'chat:generation:') as $key) {
            $state = $redis->hgetall($key);
            $status = $state['status'] ?? '';
            $id = $state['messageId'] ?? null;
            if ($status === 'deleted' && $id === '') {
                $deleted[$key] = true;
                continue;
            }

            $eligible = in_array($status, ['done', 'stopped'], true);
            if ($status === 'error' && $id !== null) {
                $row = $db->fetchAssociative(
                    "SELECT user_id, thread_id FROM chat_turn WHERE id = ? AND status = 'rolled_back'",
                    [$id],
                );
                $eligible = $row && $states->key($row['user_id'], $row['thread_id']) === $key;
            }

            if ($eligible && is_string($id) && $id !== ''
                && (! $apply || $redis->expireMatchingState($key, $status, $id, $states->terminalSeconds()))) {
                $counts[$status]++;
            } else {
                $counts['skipped']++;
            }
        }

        // Tombstones have no message ID. Reconstruct their hashed keys only from verified deletions.
        if ($deleted !== []) {
            $sql = 'SELECT DISTINCT t.user_id, t.thread_id FROM chat_turn t WHERE t.deleted_at IS NOT NULL'
                . ' AND NOT EXISTS (SELECT 1 FROM chat_history h WHERE h.user_id=t.user_id AND h.thread_id=t.thread_id)'
                . ' AND NOT EXISTS (SELECT 1 FROM chat_turn a WHERE a.user_id=t.user_id AND a.thread_id=t.thread_id'
                . ' AND a.deleted_at IS NULL)';
            foreach ($db->iterateAssociative($sql) as $row) {
                $key = $states->key($row['user_id'], $row['thread_id']);
                if (isset($deleted[$key])
                    && (! $apply || $redis->expireMatchingState($key, 'deleted', '', $states->deletedSeconds()))) {
                    unset($deleted[$key]);
                    $counts['deleted']++;
                }
            }
        }

        $counts['skipped'] += count($deleted);
        $output->writeln(json_encode(['apply' => $apply, 'generations' => $counts], JSON_THROW_ON_ERROR));
        return Command::SUCCESS;
    }
}
