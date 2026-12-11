<?php
declare(strict_types=1);

namespace App\Admin;

use App\Services\AdminService;
use App\Services\DownloadService;
use App\Services\ShareService;
use App\Services\SiteSettings;
use App\Support\HttpError;
use App\Support\Request;
use App\Support\Response;

/** 后台 JSON 接口：写操作与会话消息分页。 */
final class AdminApi
{
    public static function handle(array $segments, array $user): never
    {
        $resource = (string) ($segments[1] ?? '');
        if ($resource === 'action' && Request::method() === 'POST') {
            $body = Request::json();
            if (!hash_equals((string) $user['csrf_token'], (string) ($body['csrf'] ?? ''))) {
                Response::error(t('admin.flash.csrf'), 419);
            }
            try {
                Response::json(AdminAction::run((string) ($body['action'] ?? ''), $body, $user));
            } catch (HttpError $error) {
                Response::error($error->getMessage(), $error->status);
            }
        }
        // APP 安装包：multipart 上传，CSRF 随表单一起提交
        if ($resource === 'downloads' && Request::method() === 'POST') {
            // 超过 post_max_size 时 PHP 会清空 $_POST/$_FILES，避免误报 CSRF
            if ($_POST === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                Response::error(t('admin.downloads.too_large'), 422);
            }
            if (!hash_equals((string) $user['csrf_token'], (string) ($_POST['csrf'] ?? ''))) {
                Response::error(t('admin.flash.csrf'), 419);
            }
            try {
                $action = (string) ($_POST['action'] ?? 'download_version_create');
                if ($action === 'download_chunk') {
                    // 大文件分片：每个请求都很小，不受 post_max_size 限制
                    $received = DownloadService::saveChunk($_POST, $_FILES['chunk'] ?? null);
                    Response::json(['ok' => true, 'received' => $received]);
                }
                if ($action === 'download_version_update') {
                    DownloadService::updateVersion(
                        (string) ($_POST['id'] ?? ''),
                        $_POST,
                        $_FILES['file'] ?? null
                    );
                    $message = t('admin.flash.download_updated');
                } elseif ($action === 'download_version_create') {
                    DownloadService::createVersion($_POST, $_FILES['file'] ?? null);
                    $message = t('admin.flash.download_uploaded');
                } else {
                    Response::error(t('admin.flash.unknown'), 400);
                }
            } catch (HttpError $error) {
                Response::error($error->getMessage(), $error->status);
            }
            Response::json([
                'ok' => true,
                'message' => $message,
                'redirect' => admin_url(['page' => 'downloads']),
            ]);
        }
        if ($resource === 'sessions' && Request::method() === 'GET' && ($segments[3] ?? '') === 'messages') {
            $session = AdminService::getSession((string) ($segments[2] ?? ''));
            if ($session === null) {
                Response::error(t('admin.flash.session_not_found'), 404);
            }
            $limit = (int) (Request::query('limit') ?? SiteSettings::get('session_page_size', '20'));
            $limit = max(1, min(100, $limit));
            $after = (string) (Request::query('after') ?? '');
            Response::json(ShareService::page(
                is_array($session['data'] ?? null) ? $session['data'] : [],
                $limit,
                $after
            ));
        }
        Response::error('接口不存在', 404);
    }
}
