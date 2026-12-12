<?php
declare(strict_types=1);

namespace App\Support;

use PDO;
use PDOException;

/**
 * 统一雪花 ID 生成：41 位毫秒 + 10 位 worker + 12 位序列。
 *
 * 并发安全由 id_sequence 的行锁保证：一次 nextBatch 只占用一行、只持有一个短事务，
 * 多进程 / 多 FPM 并发时按行锁顺序取号，不会出现重复 ID；
 * 时钟回拨时沿用库内 last_ms，保证 ID 单调不减。
 */
final class Snowflake
{
    private const EPOCH = 1704067200000; // 2024-01-01 00:00:00 UTC
    private const MAX_SEQ = 4095;
    /** 死锁 / 锁等待超时时的重试次数与退避基数（微秒） */
    private const RETRY = 3;
    private const RETRY_DELAY = 3000;
    private static ?self $instance = null;

    private PDO $pdo;
    private int $workerId;

    public function __construct(PDO $pdo, int $workerId)
    {
        $this->pdo = $pdo;
        $this->workerId = $workerId & 1023;
    }

    public static function instance(): self
    {
        return self::$instance ??= new self(
            Database::pdo(),
            (int) (Config::get('snowflake_worker_id', 1) & 1023)
        );
    }

    /** @return string[] */
    public function nextBatch(int $count): array
    {
        $count = max(1, min($count, 4000));
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->reserve($count);
            } catch (PDOException $error) {
                if ($attempt >= self::RETRY || !self::retryable($error)) {
                    throw $error;
                }
                usleep(self::RETRY_DELAY * $attempt);
            }
        }
    }

    public function nextId(): string
    {
        return $this->nextBatch(1)[0];
    }

    /**
     * 在独立事务内锁定序号行并一次性预留 $count 个 ID。
     *
     * @return string[]
     */
    private function reserve(int $count): array
    {
        // 调用方已开启事务时不再嵌套：MySQL 不支持嵌套事务，外层提交前锁不会释放
        $transactionStarted = !$this->pdo->inTransaction();
        if ($transactionStarted) {
            $this->pdo->beginTransaction();
        }
        try {
            $stmt = $this->pdo->query('SELECT last_ms, last_seq FROM id_sequence WHERE id = 1 FOR UPDATE');
            $row = $stmt->fetch();
            if (!$row) {
                $this->pdo->exec('INSERT IGNORE INTO id_sequence (id, last_ms, last_seq) VALUES (1, 0, 0)');
                $row = ['last_ms' => 0, 'last_seq' => 0];
            }

            $lastMs = (int) $row['last_ms'];
            $lastSeq = (int) $row['last_seq'];
            $ms = (int) floor(microtime(true) * 1000);
            if ($ms < $lastMs) {
                // 时钟回拨：沿用库内时间与序号，保证跨进程单调
                $ms = $lastMs;
            }
            if ($ms === $lastMs && $lastSeq >= self::MAX_SEQ) {
                $ms++;
            }
            $seq = $ms === $lastMs ? $lastSeq : -1;
            if ($seq + $count > self::MAX_SEQ) {
                $ms++;
                $seq = -1;
            }

            $offset = (int) ($ms - self::EPOCH);
            $worker = $this->workerId << 12;
            $ids = [];
            for ($i = 0; $i < $count; $i++) {
                if ($seq >= self::MAX_SEQ) {
                    $ms++;
                    $offset++;
                    $seq = -1;
                }
                $seq++;
                $ids[] = (string) (($offset << 22) | $worker | $seq);
            }

            $update = $this->pdo->prepare('UPDATE id_sequence SET last_ms = ?, last_seq = ? WHERE id = 1');
            $update->execute([$ms, $seq]);

            if ($transactionStarted) {
                $this->pdo->commit();
            }
            return $ids;
        } catch (\Throwable $error) {
            if ($transactionStarted && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    private static function retryable(PDOException $error): bool
    {
        // 1213 死锁、1205 锁等待超时：换一次锁顺序重试即可
        $code = (int) ($error->errorInfo[1] ?? 0);
        return $code === 1213 || $code === 1205;
    }
}
