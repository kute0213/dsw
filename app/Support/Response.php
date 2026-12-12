<?php
declare(strict_types=1);

namespace App\Support;

final class Response
{
    public static function json(mixed $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function error(string $message, int $status = 400, array $extra = []): never
    {
        self::json(['error' => array_merge(['message' => $message], $extra)], $status);
    }

    public static function noContent(): never
    {
        http_response_code(204);
        exit;
    }

    /**
     * 输出文件：磁盘名是雪花 ID，这里按数据库里的原始文件名还原 Content-Disposition，
     * 浏览器下载 / 另存时拿到的就是用户上传时的名字与扩展名。
     */
    public static function file(string $path, string $mime, string $name, bool $inline = true): never
    {
        if (!is_file($path)) {
            throw new HttpError('文件不存在', 404);
        }
        header('Content-Type: ' . ($mime !== '' ? $mime : 'application/octet-stream'));
        header('Content-Length: ' . (string) filesize($path));
        $disposition = $inline ? 'inline' : 'attachment';
        $fallback = preg_replace('/[^\x20-\x7E]/', '_', $name) ?: 'file';
        $fallback = str_replace(['"', '\\'], '_', $fallback);
        header(sprintf(
            'Content-Disposition: %s; filename="%s"; filename*=UTF-8\'\'%s',
            $disposition,
            $fallback,
            rawurlencode($name)
        ));
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }
}
