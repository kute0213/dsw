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

    /** 安装包下载：文件名固定为雪花 ID + 原后缀 */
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

        $name = (string) $row['file_name'];
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . (string) filesize($path));
        header(sprintf(
            'Content-Disposition: attachment; filename="%s"; filename*=UTF-8\'\'%s',
            $name,
            rawurlencode($name)
        ));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=0, must-revalidate');
        readfile($path);
        exit;
    }
}
