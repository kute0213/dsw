<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\AppDownloadService;
use App\Support\HttpError;
use App\Support\Response;

final class DownloadController
{
    /** 公开的 APP 版本列表；APP 端由前端隐藏入口，接口本身仍可访问。 */
    public function index(): void
    {
        header('Cache-Control: no-store');
        Response::json(['items' => AppDownloadService::publicAll()]);
    }

    /** 下载安装包：文件名使用后台手动设置的名字，内容始终按附件下载。 */
    public function file(array $params): void
    {
        $id = (string) ($params['id'] ?? '');
        $item = AppDownloadService::find($id);
        if ($item === null) {
            throw new HttpError('安装包不存在', 404);
        }
        $path = AppDownloadService::path($item);
        AppDownloadService::recordDownload($id);

        $name = (string) $item['fileName'];
        $fallback = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?: 'app';
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . (string) filesize($path));
        header(sprintf(
            'Content-Disposition: attachment; filename="%s"; filename*=UTF-8\'\'%s',
            $fallback,
            rawurlencode($name)
        ));
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }
}
