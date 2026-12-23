<?php
declare(strict_types=1);

namespace App\Security;

use PDO;
use Throwable;

final class RateLimiter
{
    private PDO $pdo;
    private string $appKey;

    public function __construct(PDO $pdo, string $appKey)
    {
        $this->pdo = $pdo;
        $this->appKey = $appKey;
    }

    public function consume(string $bucket, int $limit, int $windowSeconds): bool
    {
        $bucketHash = hash_hmac('sha256', $bucket, $this->appKey, true);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        $this->pdo->beginTransaction();
        try {
            $insert = $this->pdo->prepare(
                'INSERT IGNORE INTO rate_limits (bucket_hash, window_started_at, hit_count) VALUES (?, ?, 0)'
            );
            $insert->execute([$bucketHash, $now->format('Y-m-d H:i:s')]);

            $select = $this->pdo->prepare(
                'SELECT window_started_at, hit_count FROM rate_limits WHERE bucket_hash = ? FOR UPDATE'
            );
            $select->execute([$bucketHash]);
            $row = $select->fetch();

            if (!$row) {
                throw new \RuntimeException('Rate limit row could not be loaded.');
            }

            $windowStarted = new \DateTimeImmutable($row['window_started_at'], new \DateTimeZone('UTC'));
            if (($now->getTimestamp() - $windowStarted->getTimestamp()) >= $windowSeconds) {
                $update = $this->pdo->prepare(
                    'UPDATE rate_limits SET window_started_at = ?, hit_count = 1 WHERE bucket_hash = ?'
                );
                $update->execute([$now->format('Y-m-d H:i:s'), $bucketHash]);
                $allowed = true;
            } elseif ((int)$row['hit_count'] >= $limit) {
                $allowed = false;
            } else {
                $update = $this->pdo->prepare(
                    'UPDATE rate_limits SET hit_count = hit_count + 1 WHERE bucket_hash = ?'
                );
                $update->execute([$bucketHash]);
                $allowed = true;
            }

            $this->pdo->commit();
            return $allowed;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }
}