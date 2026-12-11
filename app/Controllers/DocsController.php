<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Support\HttpError;
use App\Support\Request;
use App\Support\Response;

/**
 * 文档读取：列表只返回元数据，正文按需通过 /api/docs/{name} 加载。
 * 只读取 docs 根目录内的 .md 文件，不接受外部路径。
 */
final class DocsController
{
    public function index(array $params, Request $request): void
    {
        $docs = [];
        foreach (self::files() as $name => $path) {
            $docs[] = self::summary($name, $path);
        }
        Response::json(['docs' => $docs]);
    }

    /** 单篇文档正文：文件名必须与 docs 目录中的文件完全一致 */
    public function show(array $params, Request $request): void
    {
        $name = (string) ($params['name'] ?? '');
        if ($name === '' || basename($name) !== $name || !str_ends_with(strtolower($name), '.md')) {
            throw new HttpError('文档不存在', 404);
        }
        $path = self::dir() . '/' . $name;
        if (!is_file($path) || !is_readable($path)) {
            throw new HttpError('文档不存在', 404);
        }
        $doc = self::summary($name, $path);
        $doc['content'] = (string) file_get_contents($path);
        Response::json(['doc' => $doc]);
    }

    /** @return array<string, string> 文件名 => 绝对路径 */
    private static function files(): array
    {
        $dir = self::dir();
        if (!is_dir($dir)) {
            return [];
        }
        $names = scandir($dir) ?: [];
        natcasesort($names);
        $files = [];
        foreach ($names as $name) {
            if (!is_string($name) || basename($name) !== $name || !str_ends_with(strtolower($name), '.md')) {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_file($path)) {
                $files[$name] = $path;
            }
        }
        return $files;
    }

    private static function dir(): string
    {
        return dirname(__DIR__, 2) . '/docs';
    }

    /** 文档元数据：文件名、双语 base 与标题（不包含正文） */
    private static function summary(string $name, string $path): array
    {
        $content = (string) file_get_contents($path);
        $lower = strtolower($name);
        $english = str_ends_with($lower, '.en.md');
        $base = $english
            ? (string) preg_replace('/\.en\.md$/i', '', $name)
            : (string) preg_replace('/\.md$/i', '', $name);
        return [
            'name' => $name,
            'base' => $base,
            'lang' => $english ? 'en-US' : 'zh-CN',
            'title' => self::title($content, $name),
        ];
    }

    /** 用正文第一个一级标题作标题，缺失时回退到文件名 */
    private static function title(string $content, string $name): string
    {
        if (preg_match('/^\s*#\s+(.+)$/m', $content, $m) === 1) {
            return trim($m[1]);
        }
        return preg_replace('/\.md$/i', '', $name) ?? $name;
    }
}
