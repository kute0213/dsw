<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\DownloadService;
use App\Support\HttpError;
use App\Support\Response;

final class DownloadController
{
    /** 公开下载列表：平台分类 + 各分类下的版本 */
    public function index(array $params): void
    {
        header('Cache-Control: no-store');
        Response::json(['platforms' => DownloadService::publicTree()]);
    }

    /** 安装包下载：磁盘文件名为雪花 ID，响应头使用自定义下载文件名 */
    public function file(array $params): void
    {
        $id = (string) ($params['id'] ?? '');
        $row = $id === '' ? null : DownloadService::findVersion($id);
        if ($row === null) {
            throw new HttpError('文件不存在', 404);
        }

        $path = DownloadService::filePath($row);
        if (!is_file($path)) {
            throw new HttpError('文件不存在', 404);
        }

        DownloadService::recordDownload($id);

        $name = str_replace(["\r", "\n"], '', DownloadService::downloadName($row));
        if ($name === '') {
            $name = (string) $row['file_name'];
        }
        // 非 ASCII 文件名走 RFC 5987；ASCII 回退值仅用于不支持 filename* 的旧客户端
        $fallback = preg_replace('/[^\x20-\x7E]/', '_', $name) ?? '';
        $fallback = str_replace(['"', '\\'], '_', $fallback);
        if (trim($fallback) === '') {
            $fallback = (string) $row['file_name'];
        }
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . (string) filesize($path));
        header(sprintf(
            'Content-Disposition: attachment; filename="%s"; filename*=UTF-8\'\'%s',
            $fallback,
            rawurlencode($name)
        ));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=0, must-revalidate');
        readfile($path);
        exit;
    }
}
