<?php
declare(strict_types=1);

namespace App\Admin;

use App\Services\AdminService;
use App\Services\DeepSeekClient;
use App\Services\DownloadService;
use App\Services\ShareService;
use App\Services\SiteSettings;
use App\Services\UserService;
use App\Support\Auth;
use App\Support\Database;
use App\Support\HttpError;

/** 后台写操作：统一返回给前端 JSON 使用的结构。 */
final class AdminAction
{
    public static function run(string $action, array $input, array $user): array
    {
        $id = (string) ($input['id'] ?? '');
        $back = (string) ($input['back'] ?? '');
        $ok = static fn (string $message, string $page = '', array $extra = []): array => [
            'ok' => true,
            'message' => $message,
            'redirect' => $page === '' ? null : admin_url(array_merge(['page' => $page], $extra)),
        ];
        $detailBack = static fn (string $page): array => $back === 'user'
            ? admin_url(['page' => 'user', 'id' => $id])
            : admin_url(['page' => $page]);

        switch ($action) {
            case 'logout':
                Auth::logout();
                return ['ok' => true, 'message' => t('admin.logout'), 'redirect' => '/admin/', 'reload' => true];
            case 'create_user':
                $role = ($input['role'] ?? 'user') === 'admin' ? 'admin' : 'user';
                AdminService::createUser(trim((string) ($input['username'] ?? '')), (string) ($input['password'] ?? ''), $role);
                return $ok(t('admin.flash.user_created'), 'users');
            case 'user_role':
                if ($id === (string) $user['id']) {
                    throw new HttpError(t('admin.error.self_role'), 422);
                }
                AdminService::setRole($id, ($input['role'] ?? 'user') === 'admin' ? 'admin' : 'user');
                return ['ok' => true, 'message' => t('admin.flash.role_updated'), 'redirect' => $detailBack('users')];
            case 'user_status':
                AdminService::setStatus($id, ($input['status'] ?? '1') === '1');
                return ['ok' => true, 'message' => t('admin.flash.status_updated'), 'redirect' => $detailBack('users')];
            case 'user_password':
                $password = (string) ($input['password'] ?? '');
                if (strlen($password) < 8) {
                    throw new HttpError(t('admin.error.password_min'), 422);
                }
                UserService::updatePassword($id, $password);
                Auth::revokeOtherTokens($id);
                return ['ok' => true, 'message' => t('admin.flash.password_reset'), 'redirect' => $detailBack('users')];
            case 'user_clear_key':
                UserService::deleteApiKey($id);
                return ['ok' => true, 'message' => t('admin.flash.key_cleared'), 'redirect' => $detailBack('users')];
            case 'user_delete':
                if ($id === (string) $user['id']) {
                    throw new HttpError(t('admin.error.self_delete'), 422);
                }
                AdminService::deleteUser($id);
                return $ok(t('admin.flash.user_deleted'), 'users');
            case 'session_delete':
                AdminService::deleteSession($id);
                return $ok(t('admin.flash.session_deleted'), 'sessions');
            case 'share_revoke':
                ShareService::setRevoked($id, true);
                return ['ok' => true, 'message' => t('admin.flash.share_revoked'), 'redirect' => admin_url([
                    'page' => $back === 'shares' ? 'shares' : 'dashboard',
                ])];
            case 'share_restore':
                ShareService::setRevoked($id, false);
                return $ok(t('admin.flash.share_restored'), 'shares');
            case 'share_delete':
                ShareService::delete($id);
                return $ok(t('admin.flash.share_deleted'), 'shares');
            case 'settings_save':
                $fields = [
                    'site_name' => mb_substr(trim((string) ($input['site_name'] ?? '')), 0, 64),
                    'announcement' => mb_substr(trim((string) ($input['announcement'] ?? '')), 0, 2000),
                    'allow_register' => isset($input['allow_register']) ? '1' : '0',
                    'max_upload_mb' => (string) max(1, min(512, (int) ($input['max_upload_mb'] ?? 64))),
                    'max_sessions_per_user' => (string) max(0, (int) ($input['max_sessions_per_user'] ?? 0)),
                    'api_base_url' => rtrim(trim((string) ($input['api_base_url'] ?? '')), '/'),
                    'price_cache_hit' => (string) max(0, (float) ($input['price_cache_hit'] ?? 0.02)),
                    'price_cache_miss' => (string) max(0, (float) ($input['price_cache_miss'] ?? 1)),
                    'price_output' => (string) max(0, (float) ($input['price_output'] ?? 4)),
                    'max_context' => (string) max(1, (int) ($input['max_context'] ?? 128000)),
                    'message_page_size' => (string) max(1, min(50, (int) ($input['message_page_size'] ?? 10))),
                    'share_page_size' => (string) max(1, min(100, (int) ($input['share_page_size'] ?? 20))),
                    'session_page_size' => (string) max(1, min(100, (int) ($input['session_page_size'] ?? 20))),
                    'outline_page_size' => (string) max(1, min(100, (int) ($input['outline_page_size'] ?? 20))),
                ];
                if ($fields['site_name'] === '') {
                    throw new HttpError(t('admin.error.site_name'), 422);
                }
                foreach ($fields as $key => $value) {
                    SiteSettings::set($key, $value);
                }
                return $ok(t('admin.flash.settings_saved'), 'settings');
            case 'admin_api_key_save':
                $apiKey = trim((string) ($input['api_key'] ?? ''));
                if ($apiKey === '') {
                    throw new HttpError(t('admin.downloads.api_key_required'), 422);
                }
                if (!DeepSeekClient::verifyKey($apiKey)) {
                    throw new HttpError(t('admin.downloads.api_key_invalid'), 422);
                }
                UserService::saveApiKey((string) $user['id'], $apiKey);
                return $ok(t('admin.flash.admin_api_key_saved'), 'downloads');
            case 'download_ai':
                return ['ok' => true] + DownloadService::aiLocalize($user, $input);
            case 'download_platform_create':
                DownloadService::createPlatform($input);
                return $ok(t('admin.flash.download_platform_created'), 'download_platforms');
            case 'download_platform_update':
                DownloadService::updatePlatform($id, $input);
                return $ok(t('admin.flash.download_platform_updated'), 'download_platforms');
            case 'download_platform_delete':
                DownloadService::deletePlatform($id);
                return $ok(t('admin.flash.download_platform_deleted'), 'download_platforms');
            case 'download_version_create':
                // 非 JS 表单直接提交到 /admin/downloads 时的兜底
                DownloadService::createVersion($input, $_FILES['file'] ?? null);
                return $ok(t('admin.flash.download_uploaded'), 'downloads');
            case 'download_version_update':
                DownloadService::updateVersion($id, $input, $_FILES['file'] ?? null);
                return $ok(t('admin.flash.download_updated'), 'downloads');
            case 'download_version_delete':
                DownloadService::deleteVersion($id);
                return $ok(t('admin.flash.download_deleted'), 'downloads');
            case 'settings_fetch_context':
                $key = trim((string) ($user['api_key'] ?? ''));
                if ($key === '') {
                    $key = (string) Database::pdo()->query(
                        "SELECT api_key FROM users WHERE api_key IS NOT NULL AND api_key <> '' ORDER BY updated_ms DESC LIMIT 1"
                    )->fetchColumn();
                }
                if ($key === '') {
                    throw new HttpError(t('admin.error.api_key_required'), 422);
                }
                $context = DeepSeekClient::fetchContextWindow($key);
                SiteSettings::set('max_context', (string) $context);
                return $ok(t('admin.flash.context_fetched', ['value' => number_format($context)]), 'settings');
            default:
                throw new HttpError(t('admin.flash.unknown'), 400);
        }
    }
}
