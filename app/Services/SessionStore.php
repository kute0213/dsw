<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Database;
use App\Support\HttpError;
use App\Support\Schema;
use App\Support\Snowflake;
use PDO;

/**
 * 会话与消息存储。
 *
 * 会话元数据在 sessions 表，消息按行存放在 messages 表：
 * 每条消息有全局唯一的雪花 ID、会话内递增的 seq（排序与分页依据）、
 * 以及 parent_id / selected_child_id 表达的多版本分支关系。
 * 这里只做数据存取与分页计算，不改写业务语义。
 */
final class SessionStore
{
    private const ID_PATTERN = '/^[0-9]{1,20}$/';
    /** 单条 SQL 的 IN 列表上限，避免超长语句 */
    private const CHUNK = 300;

    /** 预建归档表：已由 Schema 负责，这里保证调用方在事务外调用时可用。 */
    public static function prepareArchive(): void
    {
        try {
            Database::pdo()->exec(
                'CREATE TABLE IF NOT EXISTS usage_archives (
                    user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
                    input_tokens BIGINT NOT NULL DEFAULT 0,
                    output_tokens BIGINT NOT NULL DEFAULT 0,
                    messages BIGINT NOT NULL DEFAULT 0,
                    sessions BIGINT NOT NULL DEFAULT 0
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
        } catch (\Throwable) {
            // 无建表权限时忽略，用量退化为仅当前会话
        }
    }

    /** 导入历史覆盖全部会话前，先把现有统计值归档。 */
    public static function archiveAll(string $userId): void
    {
        try {
            $stmt = Database::pdo()->prepare(
                'INSERT INTO usage_archives (user_id, input_tokens, output_tokens, messages, sessions)
                 SELECT user_id, COALESCE(SUM(input_tokens), 0), COALESCE(SUM(output_tokens), 0),
                        COALESCE(SUM(messages_count), 0), COUNT(*)
                 FROM sessions WHERE user_id = ? GROUP BY user_id
                 ON DUPLICATE KEY UPDATE
                    input_tokens = input_tokens + VALUES(input_tokens),
                    output_tokens = output_tokens + VALUES(output_tokens),
                    messages = messages + VALUES(messages),
                    sessions = sessions + VALUES(sessions)'
            );
            $stmt->execute([$userId]);
        } catch (\Throwable) {
            // 归档失败时不影响导入
        }
    }

    /**
     * 按置顶优先、更新时间倒序分页返回会话摘要，配合前端滚动加载，避免一次拉取全部记录。
     *
     * @return array{sessions: array<int, array>, nextCursor: ?string}
     */
    public static function summaries(
        string $userId,
        int $limit = 30,
        ?int $beforeUpdated = null,
        ?string $beforeId = null,
        ?int $beforePinned = null
    ): array {
        $limit = max(1, min(100, $limit));
        $sql = 'SELECT id, title, pinned, created_ms, updated_ms FROM sessions WHERE user_id = ?';
        $args = [$userId];
        // 键集分页：用 (pinned, updated_ms, id) 作为游标，避免数据变动时 OFFSET 跳页或重复
        if ($beforeUpdated !== null && $beforeId !== null) {
            $pinned = $beforePinned ?? 0;
            $sql .= ' AND (pinned < ? OR (pinned = ? AND (updated_ms < ? OR (updated_ms = ? AND id < ?))))';
            $args[] = $pinned;
            $args[] = $pinned;
            $args[] = $beforeUpdated;
            $args[] = $beforeUpdated;
            $args[] = $beforeId;
        }
        $sql .= ' ORDER BY pinned DESC, updated_ms DESC, id DESC LIMIT ' . ($limit + 1);
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($args);
        $rows = $stmt->fetchAll();
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }
        $sessions = array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'title' => (string) $row['title'],
            'pinned' => (int) ($row['pinned'] ?? 0) === 1,
            'createdAt' => (int) $row['created_ms'],
            'updatedAt' => (int) $row['updated_ms'],
        ], $rows);
        $nextCursor = null;
        if ($hasMore && $sessions !== []) {
            $last = $sessions[count($sessions) - 1];
            $nextCursor = ($last['pinned'] ? '1' : '0') . '_' . $last['updatedAt'] . '_' . $last['id'];
        }
        return ['sessions' => $sessions, 'nextCursor' => $nextCursor];
    }

    /** 置顶 / 取消置顶：只更新标记，不改动更新时间 */
    public static function setPinned(string $userId, string $sessionId, bool $pinned): void
    {
        $stmt = Database::pdo()->prepare('UPDATE sessions SET pinned = ? WHERE user_id = ? AND id = ?');
        $stmt->execute([$pinned ? 1 : 0, $userId, $sessionId]);
    }

    /** 账号 Token 用量：总计与按会话明细（仅已写入的统计值） */
    public static function usage(string $userId): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) AS sessions, COALESCE(SUM(input_tokens), 0) AS input_tokens,
                    COALESCE(SUM(output_tokens), 0) AS output_tokens, COALESCE(SUM(messages_count), 0) AS messages
             FROM sessions WHERE user_id = ?'
        );
        $stmt->execute([$userId]);
        $totals = $stmt->fetch() ?: [];
        $archived = ['input_tokens' => 0, 'output_tokens' => 0, 'messages' => 0, 'sessions' => 0];
        try {
            $stmt = $pdo->prepare(
                'SELECT input_tokens, output_tokens, messages, sessions FROM usage_archives WHERE user_id = ?'
            );
            $stmt->execute([$userId]);
            $row = $stmt->fetch();
            if ($row !== false) {
                $archived = [
                    'input_tokens' => (int) $row['input_tokens'],
                    'output_tokens' => (int) $row['output_tokens'],
                    'messages' => (int) $row['messages'],
                    'sessions' => (int) $row['sessions'],
                ];
            }
        } catch (\Throwable) {
            // 归档表不可用时仅统计当前会话
        }
        $stmt = $pdo->prepare(
            'SELECT id, title, messages_count, input_tokens, output_tokens, updated_ms
             FROM sessions WHERE user_id = ? ORDER BY (input_tokens + output_tokens) DESC LIMIT 50'
        );
        $stmt->execute([$userId]);
        $items = [];
        foreach ($stmt->fetchAll() as $row) {
            $items[] = [
                'id' => (string) $row['id'],
                'title' => (string) $row['title'],
                'messages' => (int) $row['messages_count'],
                'inputTokens' => (int) $row['input_tokens'],
                'outputTokens' => (int) $row['output_tokens'],
                'updatedAt' => (int) $row['updated_ms'],
            ];
        }
        $input = (int) ($totals['input_tokens'] ?? 0) + $archived['input_tokens'];
        $output = (int) ($totals['output_tokens'] ?? 0) + $archived['output_tokens'];
        return [
            'inputTokens' => $input,
            'outputTokens' => $output,
            'totalTokens' => $input + $output,
            'sessions' => (int) ($totals['sessions'] ?? 0) + $archived['sessions'],
            'messages' => (int) ($totals['messages'] ?? 0) + $archived['messages'],
            'items' => $items,
        ];
    }

    /**
     * 会话搜索：标题或消息正文命中的会话，按更新时间倒序返回；
     * 命中正文时给出该条消息的 ID 与片段，前端据此跳转到对应位置。
     */
    public static function search(string $userId, string $query, int $limit = 20): array
    {
        $query = trim($query);
        if ($query === '') {
            return ['results' => []];
        }
        $limit = max(1, min(50, $limit));
        $like = '%' . addcslashes($query, '%_\\') . '%';
        $pdo = Database::pdo();

        $found = [];
        $stmt = $pdo->prepare(
            'SELECT id, title, updated_ms FROM sessions
             WHERE user_id = ? AND title LIKE ? ORDER BY updated_ms DESC LIMIT ' . $limit
        );
        $stmt->execute([$userId, $like]);
        foreach ($stmt->fetchAll() as $row) {
            $found[(string) $row['id']] = [
                'sessionId' => (string) $row['id'],
                'title' => (string) $row['title'],
                'updatedAt' => (int) $row['updated_ms'],
                'messageId' => null,
                'snippet' => '',
            ];
        }

        $stmt = $pdo->prepare(
            'SELECT DISTINCT s.id, s.title, s.updated_ms, s.root_message_id
             FROM sessions s JOIN messages m ON m.session_id = s.id
             WHERE s.user_id = ? AND m.payload LIKE ?
             ORDER BY s.updated_ms DESC LIMIT ' . ($limit * 3)
        );
        $stmt->execute([$userId, $like]);
        foreach ($stmt->fetchAll() as $row) {
            $sessionId = (string) $row['id'];
            $match = self::findMatch(
                ['rootMessageId' => $row['root_message_id'] !== null ? (string) $row['root_message_id'] : null],
                self::loadMessages($sessionId)
            );
            if ($match === null) {
                continue;
            }
            $found[$sessionId] = [
                'sessionId' => $sessionId,
                'title' => (string) $row['title'],
                'updatedAt' => (int) $row['updated_ms'],
                'messageId' => $match['id'],
                'snippet' => $match['snippet'],
            ];
        }

        $results = array_values($found);
        usort($results, static fn (array $a, array $b): int => $b['updatedAt'] <=> $a['updatedAt']);
        return ['results' => array_slice($results, 0, $limit)];
    }

    /** 在可见分支中查找第一条命中的消息，返回消息 ID 与上下文片段。 */
    private static function findMatch(array $session, string $query): ?array
    {
        $ordered = self::visiblePath($session, $session['messages'] ?? []);
        if ($ordered === []) {
            $ordered = $session['messages'] ?? [];
        }
        foreach ($ordered as $message) {
            $text = self::messageText($message);
            $position = $text === '' ? false : mb_stripos($text, $query, 0, 'UTF-8');
            if ($position === false) {
                continue;
            }
            $start = max(0, $position - 30);
            $snippet = mb_substr($text, $start, mb_strlen($query, 'UTF-8') + 60, 'UTF-8');
            return [
                'id' => (string) ($message['id'] ?? ''),
                'snippet' => ($start > 0 ? '…' : '') . $snippet . '…',
            ];
        }
        return null;
    }

    /** 沿 selectedChildId 还原当前可见分支；线性会话按存储顺序返回。 */
    private static function visiblePath(array $session, array $messages): array
    {
        if (!array_key_exists('rootMessageId', $session) || $session['rootMessageId'] === null) {
            return array_values($messages);
        }
        $byId = [];
        foreach ($messages as $message) {
            if (isset($message['id'])) {
                $byId[(string) $message['id']] = $message;
            }
        }
        $path = [];
        $id = (string) $session['rootMessageId'];
        while ($id !== '' && isset($byId[$id])) {
            $message = $byId[$id];
            unset($byId[$id]);
            $path[] = $message;
            $next = $message['selectedChildId'] ?? null;
            $id = is_string($next) && $next !== '' ? $next : '';
        }
        return $path;
    }

    private static function messageText(array $message): string
    {
        if (($message['role'] ?? '') === 'user') {
            return (string) ($message['content'] ?? '');
        }
        $parts = [];
        foreach (is_array($message['blocks'] ?? null) ? $message['blocks'] : [] as $block) {
            if (is_array($block) && ($block['type'] ?? '') === 'text' && isset($block['text'])) {
                $parts[] = (string) $block['text'];
            }
        }
        return implode("\n", $parts);
    }

    public static function load(string $userId, string $sessionId): ?array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT id, title, root_message_id, created_ms, updated_ms
             FROM sessions WHERE user_id = ? AND id = ?'
        );
        $stmt->execute([$userId, $sessionId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        return self::buildSession($row);
    }

    private static function buildSession(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'title' => (string) $row['title'],
            'createdAt' => (int) $row['created_ms'],
            'updatedAt' => (int) $row['updated_ms'],
            'rootMessageId' => $row['root_message_id'] !== null ? (string) $row['root_message_id'] : null,
            'messages' => self::loadMessages((string) $row['id']),
        ];
    }

    /**
     * 按会话内 seq 顺序读取全部消息，并还原为前端使用的结构。
     *
     * @return array<int, array>
     */
    public static function loadMessages(string $sessionId): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT seq, id, parent_id, selected_child_id, role, status, created_ms, payload
             FROM messages WHERE session_id = ? ORDER BY seq ASC'
        );
        $stmt->execute([$sessionId]);
        $messages = [];
        foreach ($stmt->fetchAll() as $row) {
            $payload = json_decode((string) $row['payload'], true);
            $message = is_array($payload) ? $payload : [];
            unset($message['parentId'], $message['selectedChildId']);
            $message['id'] = (string) $row['id'];
            $message['seq'] = (int) $row['seq'];
            $message['role'] = (string) $row['role'];
            $message['createdAt'] = (int) $row['created_ms'];
            if ($row['parent_id'] !== null) {
                $message['parentId'] = (string) $row['parent_id'];
            }
            if ($row['selected_child_id'] !== null) {
                $message['selectedChildId'] = (string) $row['selected_child_id'];
            }
            $messages[] = $message;
        }
        return $messages;
    }

    /**
     * 消息分页：不传 $before 返回最近 $limit 条，传 $before 返回它之前的 $limit 条。
     * 仍有更早消息时，把窗口首条消息作为临时根节点，保证前端能沿 selectedChildId 渲染。
     * hasNewer 表示窗口之后是否还有更晚的消息（最新页为 false，向上翻页时为 true）。
     *
     * @return array{session: array, hasMore: bool, hasNewer: bool}
     */
    public static function page(array $session, ?string $before, int $limit): array
    {
        $limit = max(1, min(50, $limit));
        $messages = self::messages($session);
        $end = count($messages);
        if ($before !== null && $before !== '') {
            $index = null;
            foreach ($messages as $position => $message) {
                if ((string) ($message['id'] ?? '') === $before) {
                    $index = $position;
                    break;
                }
            }
            // 游标对应消息已被删除时直接结束，避免重复返回同一页
            if ($index === null) {
                $session['messages'] = [];
                return ['session' => $session, 'hasMore' => false, 'hasNewer' => false];
            }
            $end = $index;
        }
        $start = max(0, $end - $limit);
        $slice = array_slice($messages, $start, $end - $start);
        $hasMore = $start > 0;
        $hasNewer = $end < count($messages);
        $session['messages'] = $slice;
        if ($hasMore && $slice !== []) {
            $session['rootMessageId'] = (string) $slice[0]['id'];
        }
        return ['session' => $session, 'hasMore' => $hasMore, 'hasNewer' => $hasNewer];
    }

    /**
     * 向后分页：返回 $after 之后的 $limit 条消息，用于跳转到中间窗口后继续向下加载。
     * 基于可见路径定位，保证追加的消息与前端当前分支一致。
     *
     * @return array{session: array, hasNewer: bool}
     */
    public static function pageAfter(array $session, string $after, int $limit): array
    {
        $limit = max(1, min(50, $limit));
        $ordered = self::orderedMessages($session);
        $index = null;
        foreach ($ordered as $position => $message) {
            if ((string) ($message['id'] ?? '') === $after) {
                $index = $position;
                break;
            }
        }
        if ($index === null) {
            $session['messages'] = [];
            return ['session' => $session, 'hasNewer' => false];
        }
        $start = $index + 1;
        $end = min(count($ordered), $start + $limit);
        $session['messages'] = array_slice($ordered, $start, $end - $start);
        return ['session' => $session, 'hasNewer' => $end < count($ordered)];
    }

    /**
     * 会话精简大纲：只返回用户提问的 ID、全局序号与前 50 个字预览，
     * 供右侧导航栏按窗口加载（每次 20 条），避免为定位而读取整段聊天记录。
     *
     * @return array{total:int, offset:int, items:array<int, array{id:string,index:int,preview:string}>}
     */
    public static function outline(array $session, int $offset, int $limit, ?string $around = null): array
    {
        $limit = max(1, min(20, $limit));
        $ordered = self::orderedMessages($session);
        $questions = [];
        foreach ($ordered as $message) {
            if (($message['role'] ?? '') === 'user') {
                $questions[] = $message;
            }
        }
        $total = count($questions);
        if ($total === 0) {
            return ['total' => 0, 'offset' => 0, 'items' => []];
        }
        $start = max(0, min($offset, $total - $limit));
        if ($around !== null && $around !== '') {
            foreach ($questions as $position => $message) {
                if ((string) ($message['id'] ?? '') === $around) {
                    $start = max(0, min($position - intdiv($limit, 2), $total - $limit));
                    break;
                }
            }
        } else {
            $start = max(0, min($start, $total - $limit));
        }
        $slice = array_slice($questions, $start, $limit);
        $items = [];
        foreach ($slice as $position => $message) {
            $text = preg_replace('/\s+/u', ' ', trim((string) ($message['content'] ?? '')));
            $items[] = [
                'id' => (string) ($message['id'] ?? ''),
                'index' => $start + $position,
                'preview' => mb_substr((string) $text, 0, 50, 'UTF-8'),
            ];
        }
        return ['total' => $total, 'offset' => $start, 'items' => $items];
    }

    /**
     * 定位到某条消息所在的窗口：以该消息为中心取一页，并保证它后面的同轮回答
     * （通常是 AI 消息）也进入窗口，避免跳转后只看到提问、看不到回答。
     *
     * @return array{session: array, hasMore: bool, hasNewer: bool}
     */
    public static function pageAround(array $session, string $messageId, int $limit): array
    {
        $limit = max(1, min(50, $limit));
        $ordered = self::orderedMessages($session);
        $index = null;
        foreach ($ordered as $position => $message) {
            if ((string) ($message['id'] ?? '') === $messageId) {
                $index = $position;
                break;
            }
        }
        if ($index === null) {
            return ['session' => $session, 'hasMore' => false, 'hasNewer' => false];
        }
        $count = count($ordered);
        $start = max(0, $index - intdiv($limit, 2));
        $end = min($count, $start + $limit);
        // 目标之后的同轮回答必须进入窗口
        $minEnd = min($count, $index + 2);
        if ($end < $minEnd) {
            $end = $minEnd;
            $start = max(0, $end - $limit);
        }
        $slice = array_slice($ordered, $start, $end - $start);
        $session['messages'] = $slice;
        if ($slice !== []) {
            $session['rootMessageId'] = (string) $slice[0]['id'];
        }
        return ['session' => $session, 'hasMore' => $start > 0, 'hasNewer' => $end < $count];
    }

    /**
     * 保存会话：消息按 ID 覆盖写入，新消息追加会话内 seq。
     *
     * - partial=true（前端只持有分页窗口）只做覆盖，不删除库内更早的消息；
     * - partial=false（前端持有完整历史）以本次提交为准，删除库内多余消息。
     * 同一会话的并发保存通过行锁严格串行，避免两个请求互相覆盖。
     */
    public static function save(string $userId, string $sessionId, array $session, bool $partial = false): void
    {
        if (preg_match(self::ID_PATTERN, $sessionId) !== 1) {
            throw new HttpError('会话 ID 非法', 400);
        }
        if ((string) ($session['id'] ?? '') !== $sessionId) {
            throw new HttpError('会话 ID 不匹配', 400);
        }
        if (!isset($session['messages']) || !is_array($session['messages'])) {
            throw new HttpError('会话数据不完整', 422);
        }

        $now = (int) floor(microtime(true) * 1000);
        $createdAt = (int) ($session['createdAt'] ?? $now);
        if ($createdAt < 946684800000 || $createdAt > $now + 86400000) {
            $createdAt = $now;
        }
        $updatedAt = (int) ($session['updatedAt'] ?? $now);
        if ($updatedAt < $createdAt || $updatedAt > $now + 86400000) {
            $updatedAt = $now;
        }
        $title = mb_substr((string) ($session['title'] ?? ''), 0, 200);

        $messages = [];
        foreach ($session['messages'] as $message) {
            if (is_array($message)) {
                $messages[] = self::normalizeMessage($message);
            }
        }

        // 缺少雪花 ID 的消息先批量取号；取号必须发生在事务之外，避免长时间持锁
        $missing = 0;
        foreach ($messages as $message) {
            if ($message['id'] === '') {
                $missing++;
            }
        }
        if ($missing > 0) {
            $pool = Snowflake::instance()->nextBatch($missing);
            $cursor = 0;
            foreach ($messages as $index => $message) {
                if ($message['id'] === '') {
                    $messages[$index]['id'] = $pool[$cursor++];
                }
            }
        }

        $root = $session['rootMessageId'] ?? null;
        $root = is_string($root) && preg_match(self::ID_PATTERN, $root) === 1 ? $root : null;

        $pdo = Database::pdo();
        Database::tx(function () use ($pdo, $userId, $sessionId, $messages, $title, $root, $createdAt, $updatedAt, $partial): void {
            $existing = self::lockSession($pdo, $userId, $sessionId);

            $sessionRoot = $root;
            if (!$existing) {
                // 新建会话：锁用户行，使配额检查与插入串行，避免并发超限；
                // 等锁期间另一个请求可能已经建好同一会话，这里重新确认一次
                $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$userId]);
                $existing = self::lockSession($pdo, $userId, $sessionId);
            }
            if (!$existing) {
                $limit = (int) SiteSettings::get('max_sessions_per_user', '0');
                if ($limit > 0) {
                    $count = $pdo->prepare('SELECT COUNT(*) FROM sessions WHERE user_id = ?');
                    $count->execute([$userId]);
                    if ((int) $count->fetchColumn() >= $limit) {
                        throw new HttpError('会话数量已达上限', 422);
                    }
                }
                $pdo->prepare(
                    'INSERT INTO sessions
                        (id, user_id, title, root_message_id, messages_count, input_tokens, output_tokens, created_ms, updated_ms)
                     VALUES (?, ?, ?, ?, 0, 0, 0, ?, ?)'
                )->execute([$sessionId, $userId, $title, $sessionRoot, $createdAt, $updatedAt]);
            } elseif ($partial) {
                // 分页窗口的根是临时根，库内根节点保持不变
                $sessionRoot = $existing['root_message_id'] !== null
                    ? (string) $existing['root_message_id']
                    : $root;
            }

            $stmt = $pdo->prepare('SELECT id, seq FROM messages WHERE session_id = ?');
            $stmt->execute([$sessionId]);
            $seqById = [];
            $maxSeq = 0;
            foreach ($stmt->fetchAll() as $row) {
                $seqById[(string) $row['id']] = (int) $row['seq'];
                $maxSeq = max($maxSeq, (int) $row['seq']);
            }
            $usedSeq = [];

            // 消息 ID 全局唯一：确认这些 ID 没有被别的会话占用，避免越权覆盖他人消息
            $incomingIds = [];
            foreach ($messages as $message) {
                $incomingIds[$message['id']] = true;
            }
            foreach (array_chunk(array_keys($incomingIds), self::CHUNK) as $chunk) {
                $in = implode(',', array_fill(0, count($chunk), '?'));
                $conflict = $pdo->prepare(
                    'SELECT 1 FROM messages WHERE id IN (' . $in . ') AND session_id <> ? LIMIT 1'
                );
                $conflict->execute([...$chunk, $sessionId]);
                if ($conflict->fetchColumn() !== false) {
                    throw new HttpError('消息 ID 冲突', 409);
                }
            }

            $insert = $pdo->prepare(
                'INSERT INTO messages
                    (session_id, seq, id, parent_id, selected_child_id, role, status, input_tokens, output_tokens, created_ms, payload)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE parent_id = VALUES(parent_id), selected_child_id = VALUES(selected_child_id),
                    role = VALUES(role), status = VALUES(status), input_tokens = VALUES(input_tokens),
                    output_tokens = VALUES(output_tokens), created_ms = VALUES(created_ms), payload = VALUES(payload)'
            );
            $clearRefs = $pdo->prepare('DELETE FROM message_files WHERE session_id = ? AND seq = ?');
            $insertRef = $pdo->prepare(
                'INSERT IGNORE INTO message_files (session_id, seq, file_id) VALUES (?, ?, ?)'
            );

            foreach ($messages as $message) {
                $id = $message['id'];
                $seq = $seqById[$id] ?? 0;
                if ($seq === 0 || isset($usedSeq[$seq])) {
                    $maxSeq++;
                    $seq = $maxSeq;
                }
                $usedSeq[$seq] = true;
                $insert->execute([
                    $sessionId,
                    $seq,
                    $id,
                    $message['parent'],
                    $message['child'],
                    $message['role'],
                    $message['status'],
                    $message['input'],
                    $message['output'],
                    $message['created'],
                    $message['payload'],
                ]);
                $clearRefs->execute([$sessionId, $seq]);
                foreach ($message['files'] as $fileId) {
                    $insertRef->execute([$sessionId, $seq, $fileId]);
                }
            }

            if (!$partial) {
                // 完整提交：删除库内但本次未提交的消息（撤销、导入替换都走这里）
                $keep = [];
                foreach ($messages as $message) {
                    $keep[$message['id']] = true;
                }
                $dropSeq = [];
                foreach ($seqById as $id => $seq) {
                    if (!isset($keep[(string) $id])) {
                        $dropSeq[] = $seq;
                    }
                }
                foreach (array_chunk($dropSeq, self::CHUNK) as $chunk) {
                    $in = implode(',', array_fill(0, count($chunk), '?'));
                    $pdo->prepare('DELETE FROM messages WHERE session_id = ? AND seq IN (' . $in . ')')
                        ->execute([$sessionId, ...$chunk]);
                    $pdo->prepare('DELETE FROM message_files WHERE session_id = ? AND seq IN (' . $in . ')')
                        ->execute([$sessionId, ...$chunk]);
                }
            }

            $pdo->prepare(
                'UPDATE sessions SET title = ?, root_message_id = ?, updated_ms = GREATEST(updated_ms, ?)
                 WHERE id = ? AND user_id = ?'
            )->execute([$title, $sessionRoot, $updatedAt, $sessionId, $userId]);

            self::refreshTotals($pdo, $userId, $sessionId);
            Schema::syncSessionFiles($pdo, $userId, $sessionId);
        });

        self::cleanupOrphans($userId);
    }

    /**
     * 撤销某一轮：从指定消息开始删除当前可见路径上的后续消息，
     * 以及这些消息派生出的分支；消息不存在时退化为「删除 seq 不小于给定值」。
     *
     * 全流程在单个事务内加行锁完成，前端不需要先补齐全部分页，
     * 因此不会再出现滚动抽搐或撤销失败。
     *
     * @return array{removed:int, rootMessageId:?string, updatedAt:int}
     */
    public static function truncate(string $userId, string $sessionId, string $messageId, ?int $seq = null): array
    {
        if (preg_match(self::ID_PATTERN, $sessionId) !== 1) {
            throw new HttpError('会话 ID 非法', 400);
        }
        $target = preg_match(self::ID_PATTERN, $messageId) === 1 ? $messageId : '';

        $pdo = Database::pdo();
        $result = Database::tx(function () use ($pdo, $userId, $sessionId, $target, $seq): array {
            $stmt = $pdo->prepare('SELECT user_id, root_message_id FROM sessions WHERE id = ? FOR UPDATE');
            $stmt->execute([$sessionId]);
            $session = $stmt->fetch();
            if (!$session || (string) $session['user_id'] !== $userId) {
                throw new HttpError('会话不存在', 404);
            }

            $stmt = $pdo->prepare(
                'SELECT seq, id, parent_id, selected_child_id FROM messages WHERE session_id = ? ORDER BY seq ASC'
            );
            $stmt->execute([$sessionId]);
            $rows = $stmt->fetchAll();

            $byId = [];
            $parentOf = [];
            $seqOf = [];
            foreach ($rows as $row) {
                $id = (string) $row['id'];
                $byId[$id] = $row;
                $parentOf[$id] = $row['parent_id'] !== null ? (string) $row['parent_id'] : null;
                $seqOf[$id] = (int) $row['seq'];
            }

            // 可见路径：从根节点沿 selected_child_id 前进
            $path = [];
            $root = $session['root_message_id'] !== null ? (string) $session['root_message_id'] : null;
            $current = $root;
            while ($current !== null && isset($byId[$current])) {
                $path[] = $current;
                $next = $byId[$current]['selected_child_id'];
                unset($byId[$current]);
                $current = $next !== null ? (string) $next : null;
            }

            $removed = [];
            $position = $target !== '' ? array_search($target, $path, true) : false;
            if ($position !== false) {
                foreach (array_slice($path, (int) $position) as $id) {
                    $removed[$id] = true;
                }
            } elseif ($seq !== null) {
                foreach ($seqOf as $id => $value) {
                    if ($value >= $seq) {
                        $removed[$id] = true;
                    }
                }
            } else {
                throw new HttpError('目标消息不存在', 409);
            }

            // 被删消息派生出的其他版本一并清理，避免留下孤立分支
            $changed = true;
            while ($changed) {
                $changed = false;
                foreach ($parentOf as $id => $parent) {
                    if (!isset($removed[$id]) && $parent !== null && isset($removed[$parent])) {
                        $removed[$id] = true;
                        $changed = true;
                    }
                }
            }

            $seqs = [];
            foreach ($removed as $id => $_) {
                $seqs[] = $seqOf[$id];
            }
            foreach (array_chunk($seqs, self::CHUNK) as $chunk) {
                $in = implode(',', array_fill(0, count($chunk), '?'));
                $pdo->prepare('DELETE FROM messages WHERE session_id = ? AND seq IN (' . $in . ')')
                    ->execute([$sessionId, ...$chunk]);
                $pdo->prepare('DELETE FROM message_files WHERE session_id = ? AND seq IN (' . $in . ')')
                    ->execute([$sessionId, ...$chunk]);
            }

            // 其他消息指向被删消息的选中分支需要清空
            $ids = array_keys($removed);
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                $in = implode(',', array_fill(0, count($chunk), '?'));
                $pdo->prepare(
                    'UPDATE messages SET selected_child_id = NULL
                     WHERE session_id = ? AND selected_child_id IN (' . $in . ')'
                )->execute([$sessionId, ...$chunk]);
            }

            if ($root !== null && isset($removed[$root])) {
                $root = null;
            }
            $now = (int) floor(microtime(true) * 1000);
            $pdo->prepare(
                'UPDATE sessions SET root_message_id = ?, updated_ms = GREATEST(updated_ms, ?)
                 WHERE id = ? AND user_id = ?'
            )->execute([$root, $now, $sessionId, $userId]);

            self::refreshTotals($pdo, $userId, $sessionId);
            Schema::syncSessionFiles($pdo, $userId, $sessionId);

            return ['removed' => count($seqs), 'rootMessageId' => $root, 'updatedAt' => $now];
        });

        self::cleanupOrphans($userId);
        return $result;
    }

    /**
     * 读取并锁定会话行；不存在时返回 null。
     * 先做普通查询再决定是否加锁：对不存在的行直接 FOR UPDATE 会留下间隙锁，
     * 并发新建不同会话时容易互相阻塞甚至死锁。
     */
    private static function lockSession(PDO $pdo, string $userId, string $sessionId): ?array
    {
        $stmt = $pdo->prepare('SELECT user_id, root_message_id FROM sessions WHERE id = ?');
        $stmt->execute([$sessionId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        if ((string) $row['user_id'] !== $userId) {
            throw new HttpError('会话不存在', 404);
        }
        $stmt = $pdo->prepare('SELECT user_id, root_message_id FROM sessions WHERE id = ? FOR UPDATE');
        $stmt->execute([$sessionId]);
        $locked = $stmt->fetch();
        if ($locked === false) {
            return null;
        }
        if ((string) $locked['user_id'] !== $userId) {
            throw new HttpError('会话不存在', 404);
        }
        return $locked;
    }

    /** 重新计算会话的消息数量与 Token 累计（Token 只增不减） */
    private static function refreshTotals(PDO $pdo, string $userId, string $sessionId): void
    {
        $pdo->prepare(
            'UPDATE sessions s SET
                messages_count = (SELECT COUNT(*) FROM messages m WHERE m.session_id = s.id),
                input_tokens = GREATEST(s.input_tokens,
                    (SELECT COALESCE(SUM(m.input_tokens), 0) FROM messages m WHERE m.session_id = s.id)),
                output_tokens = GREATEST(s.output_tokens,
                    (SELECT COALESCE(SUM(m.output_tokens), 0) FROM messages m WHERE m.session_id = s.id))
             WHERE s.user_id = ? AND s.id = ?'
        )->execute([$userId, $sessionId]);
    }

    /** 把一批消息按顺序写入指定会话（导入历史使用），调用方需自行开启事务。 */
    public static function writeMessages(PDO $pdo, string $sessionId, array $messages): void
    {
        $insert = $pdo->prepare(
            'INSERT INTO messages
                (session_id, seq, id, parent_id, selected_child_id, role, status, input_tokens, output_tokens, created_ms, payload)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insertRef = $pdo->prepare(
            'INSERT IGNORE INTO message_files (session_id, seq, file_id) VALUES (?, ?, ?)'
        );
        $seq = 0;
        foreach ($messages as $message) {
            if (!is_array($message)) {
                continue;
            }
            $row = self::normalizeMessage($message);
            if ($row['id'] === '') {
                throw new HttpError('消息 ID 非法', 422);
            }
            $seq++;
            $insert->execute([
                $sessionId,
                $seq,
                $row['id'],
                $row['parent'],
                $row['child'],
                $row['role'],
                $row['status'],
                $row['input'],
                $row['output'],
                $row['created'],
                $row['payload'],
            ]);
            foreach ($row['files'] as $fileId) {
                $insertRef->execute([$sessionId, $seq, $fileId]);
            }
        }
    }

    /** 把前端消息整理成行存储需要的字段，并序列化 payload */
    private static function normalizeMessage(array $message): array
    {
        $id = (string) ($message['id'] ?? '');
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            $id = '';
        }
        $parent = $message['parentId'] ?? null;
        $parent = is_string($parent) && preg_match(self::ID_PATTERN, $parent) === 1 ? $parent : null;
        $child = $message['selectedChildId'] ?? null;
        $child = is_string($child) && preg_match(self::ID_PATTERN, $child) === 1 ? $child : null;

        $created = (int) ($message['createdAt'] ?? 0);
        if ($created <= 0) {
            $created = (int) floor(microtime(true) * 1000);
        }

        $input = 0;
        $output = 0;
        if (($message['role'] ?? '') === 'assistant' && isset($message['usage']) && is_array($message['usage'])) {
            $usage = $message['usage'];
            $input = (int) ($usage['input_tokens'] ?? 0)
                + (int) ($usage['cache_creation_input_tokens'] ?? 0)
                + (int) ($usage['cache_read_input_tokens'] ?? 0);
            $output = (int) ($usage['output_tokens'] ?? 0);
        }

        $files = [];
        if (($message['role'] ?? '') === 'user' && isset($message['files']) && is_array($message['files'])) {
            foreach ($message['files'] as $file) {
                $fileId = is_array($file) ? (string) ($file['id'] ?? '') : '';
                if ($fileId !== '' && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $fileId) === 1) {
                    $files[$fileId] = true;
                }
            }
        }

        $payload = $message;
        unset($payload['id'], $payload['parentId'], $payload['selectedChildId'], $payload['seq'], $payload['createdAt']);
        $payload['role'] = (string) ($message['role'] ?? '');
        $payload['createdAt'] = $created;
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new HttpError('会话数据序列化失败', 422);
        }

        return [
            'id' => $id,
            'parent' => $parent,
            'child' => $child,
            'role' => $payload['role'],
            'status' => (string) ($message['status'] ?? ''),
            'input' => $input,
            'output' => $output,
            'created' => $created,
            'payload' => $json,
            'files' => array_keys($files),
        ];
    }

    /** 消息数组（过滤非法项） */
    private static function messages(array $session): array
    {
        return array_values(array_filter(
            is_array($session['messages'] ?? null) ? $session['messages'] : [],
            static fn ($message): bool => is_array($message)
        ));
    }

    /** 可见分支顺序；线性会话按存储顺序 */
    private static function orderedMessages(array $session): array
    {
        $messages = self::messages($session);
        $ordered = array_key_exists('rootMessageId', $session)
            ? self::visiblePath($session, $messages)
            : $messages;
        return $ordered === [] ? $messages : $ordered;
    }

    public static function rename(string $userId, string $sessionId, string $title): void
    {
        $stmt = Database::pdo()->prepare(
            'UPDATE sessions SET title = ?, updated_ms = GREATEST(updated_ms, ?) WHERE user_id = ? AND id = ?'
        );
        $stmt->execute([mb_substr(trim($title), 0, 200), (int) floor(microtime(true) * 1000), $userId, $sessionId]);
    }

    public static function delete(string $userId, string $sessionId): void
    {
        Database::tx(function () use ($userId, $sessionId): void {
            $pdo = Database::pdo();
            $stmt = $pdo->prepare(
                'SELECT input_tokens, output_tokens, messages_count FROM sessions
                 WHERE user_id = ? AND id = ? FOR UPDATE'
            );
            $stmt->execute([$userId, $sessionId]);
            $row = $stmt->fetch();
            if ($row === false) {
                return;
            }
            // 归档与删除在同一事务内完成，重复删除不会重复累计
            try {
                $pdo->prepare(
                    'INSERT INTO usage_archives (user_id, input_tokens, output_tokens, messages, sessions)
                     VALUES (?, ?, ?, ?, 1)
                     ON DUPLICATE KEY UPDATE
                        input_tokens = input_tokens + VALUES(input_tokens),
                        output_tokens = output_tokens + VALUES(output_tokens),
                        messages = messages + VALUES(messages),
                        sessions = sessions + 1'
                )->execute([
                    $userId,
                    (int) $row['input_tokens'],
                    (int) $row['output_tokens'],
                    (int) $row['messages_count'],
                ]);
            } catch (\Throwable) {
                // 归档失败不影响删除流程
            }
            $pdo->prepare('DELETE FROM message_files WHERE session_id = ?')->execute([$sessionId]);
            $pdo->prepare('DELETE FROM messages WHERE session_id = ?')->execute([$sessionId]);
            $pdo->prepare('DELETE FROM session_files WHERE user_id = ? AND session_id = ?')->execute([$userId, $sessionId]);
            $pdo->prepare('DELETE FROM sessions WHERE user_id = ? AND id = ?')->execute([$userId, $sessionId]);
        });
        self::cleanupOrphans($userId);
    }

    public static function cleanupOrphans(string $userId): void
    {
        $stmt = Database::pdo()->prepare(
            'SELECT f.id FROM files f
             LEFT JOIN session_files sf ON sf.user_id = f.user_id AND sf.file_id = f.id
             WHERE f.user_id = ? AND sf.file_id IS NULL'
        );
        $stmt->execute([$userId]);
        $orphans = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if ($orphans === []) {
            return;
        }
        $delete = Database::pdo()->prepare('DELETE FROM files WHERE user_id = ? AND id = ?');
        foreach ($orphans as $fileId) {
            $delete->execute([$userId, (string) $fileId]);
            FileStore::removeFile($userId, (string) $fileId);
        }
    }
}
