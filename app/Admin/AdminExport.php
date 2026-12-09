<?php
declare(strict_types=1);

namespace App\Admin;

use App\Services\AdminService;

/** 后台 CSV 导出：只处理导出格式，页面路由不关心字段细节。 */
final class AdminExport
{
    public static function users(string $q): never
    {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="users-' . date('Ymd-His') . '.csv"');
        $out = fopen('php://output', 'wb');
        if ($out === false) {
            exit;
        }
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, [
            'ID',
            t('admin.common.username'),
            t('admin.common.role'),
            t('admin.common.status'),
            'API Key',
            t('admin.common.sessions'),
            t('admin.common.created'),
            t('admin.common.last_login'),
        ]);
        foreach (AdminService::listUsers($q, 1, 10000)['rows'] as $row) {
            fputcsv($out, [
                $row['id'],
                $row['username'],
                $row['role'],
                (int) $row['status'] === 1 ? t('admin.common.enabled') : t('admin.common.disabled'),
                $row['api_key'] ?? '',
                (int) $row['sessions_count'],
                fmt_ms((int) $row['created_ms']),
                fmt_ms($row['last_login_ms'] !== null ? (int) $row['last_login_ms'] : null),
            ]);
        }
        fclose($out);
        exit;
    }
}
