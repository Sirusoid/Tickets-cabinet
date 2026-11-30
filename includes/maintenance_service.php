<?php
// includes/maintenance_service.php
// Сервис системного обслуживания, автотестов, резервного копирования и очисток.

require_once __DIR__ . '/settings_manager.php';
require_once __DIR__ . '/excel.php';
require_once __DIR__ . '/payment/bcc.php';
require_once __DIR__ . '/payment/bcc_refund.php';

if (!function_exists('maintenance_root_dir')) {
    function maintenance_root_dir(): string
    {
        return defined('APP_ROOT') && APP_ROOT ? (string)APP_ROOT : dirname(__DIR__);
    }
}

if (!function_exists('maintenance_backups_dir')) {
    /**
     * Возвращает путь к защищённому каталогу резервных копий и гарантирует его защиту.
     */
    function maintenance_backups_dir(): string
    {
        $dir = rtrim(maintenance_root_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'backups';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $htaccessPath = $dir . DIRECTORY_SEPARATOR . '.htaccess';
        if (is_dir($dir) && !is_file($htaccessPath)) {
            @file_put_contents(
                $htaccessPath,
                "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n"
            );
        }
        return $dir;
    }
}

if (!function_exists('maintenance_format_bytes')) {
    function maintenance_format_bytes(float $bytes): string
    {
        $bytes = max(0.0, $bytes);
        $units = ['Б', 'КБ', 'МБ', 'ГБ', 'ТБ'];
        $idx = 0;
        while ($bytes >= 1024 && $idx < count($units) - 1) {
            $bytes /= 1024;
            $idx++;
        }
        return number_format($bytes, $idx === 0 ? 0 : 2, '.', ' ') . ' ' . $units[$idx];
    }
}

if (!function_exists('maintenance_dir_stats')) {
    /**
     * Подсчитывает количество файлов и их общий размер в каталоге.
     */
    function maintenance_dir_stats(string $dir, ?string $extension = null, array $ignoreNames = ['.htaccess', '.gitkeep', 'index.html']): array
    {
        $count = 0;
        $bytes = 0;
        if (!is_dir($dir)) {
            return ['exists' => false, 'writable' => false, 'count' => 0, 'bytes' => 0];
        }

        $items = @scandir($dir);
        if (is_array($items)) {
            foreach ($items as $name) {
                if ($name === '.' || $name === '..' || in_array($name, $ignoreNames, true)) {
                    continue;
                }
                $full = $dir . DIRECTORY_SEPARATOR . $name;
                if (!is_file($full)) {
                    continue;
                }
                if ($extension !== null && strtolower((string)pathinfo($name, PATHINFO_EXTENSION)) !== strtolower($extension)) {
                    continue;
                }
                $count++;
                $bytes += (int)(@filesize($full) ?: 0);
            }
        }

        return [
            'exists' => true,
            'writable' => is_writable($dir),
            'count' => $count,
            'bytes' => $bytes,
        ];
    }
}

if (!function_exists('maintenance_safe_scalar_query')) {
    function maintenance_safe_scalar_query(PDO $pdo, string $sql, $default = 0)
    {
        try {
            $val = $pdo->query($sql)->fetchColumn();
            return $val !== false && $val !== null ? $val : $default;
        } catch (Throwable $e) {
            return $default;
        }
    }
}

if (!function_exists('maintenance_find_orphan_pdfs')) {
    /**
     * Находит PDF-файлы билетов в uploads/tickets, для которых нет активного билета.
     */
    function maintenance_find_orphan_pdfs(PDO $pdo): array
    {
        $pdfDir = function_exists('ticket_pdf_dir')
            ? ticket_pdf_dir()
            : maintenance_root_dir() . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'tickets';
        if (!is_dir($pdfDir)) {
            return ['dir' => $pdfDir, 'files' => [], 'bytes' => 0];
        }

        $activeSafeUids = [];
        try {
            $stmt = $pdo->query(
                "SELECT ticket_uid
                 FROM tickets
                 WHERE ticket_uid IS NOT NULL
                   AND ticket_uid <> ''
                   AND status <> 'cancelled'
                   AND COALESCE(refund_status, 'none') <> 'refunded'"
            );
            while ($uid = $stmt->fetchColumn()) {
                $safe = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string)$uid);
                $safe = trim((string)$safe, '_-');
                if ($safe !== '') {
                    $activeSafeUids[$safe] = true;
                }
            }
        } catch (Throwable $e) {
            return ['dir' => $pdfDir, 'files' => [], 'bytes' => 0];
        }

        $orphans = [];
        $totalBytes = 0;
        $items = @scandir($pdfDir);
        if (is_array($items)) {
            foreach ($items as $name) {
                if ($name === '.' || $name === '..' || strtolower((string)pathinfo($name, PATHINFO_EXTENSION)) !== 'pdf') {
                    continue;
                }
                $base = (string)pathinfo($name, PATHINFO_FILENAME);
                if (!isset($activeSafeUids[$base])) {
                    $full = $pdfDir . DIRECTORY_SEPARATOR . $name;
                    if (is_file($full)) {
                        $size = (int)(@filesize($full) ?: 0);
                        $orphans[] = ['name' => $name, 'path' => $full, 'bytes' => $size];
                        $totalBytes += $size;
                    }
                }
            }
        }

        return ['dir' => $pdfDir, 'files' => $orphans, 'bytes' => $totalBytes];
    }
}

if (!function_exists('maintenance_collect_overview')) {
    /**
     * Собирает общую сводку состояния приложения, БД, файлов и счётчиков обслуживания.
     */
    function maintenance_collect_overview(PDO $pdo): array
    {
        $root = maintenance_root_dir();
        $diskFree = @disk_free_space($root);
        $diskTotal = @disk_total_space($root);

        $opcacheAvailable = function_exists('opcache_get_status');
        $opcacheStatus = $opcacheAvailable ? @opcache_get_status(false) : false;
        $opcacheEnabled = is_array($opcacheStatus) && !empty($opcacheStatus['opcache_enabled']);

        // Диагностика: почему OPcache не активен (расширение / opcache.enable / restrict_api / рестарт PHP).
        $opcacheLoaded = extension_loaded('Zend OPcache') || extension_loaded('opcache');
        $opcacheIniEnable = $opcacheLoaded ? (string)ini_get('opcache.enable') : '';
        $opcacheRestrictApi = $opcacheLoaded ? trim((string)ini_get('opcache.restrict_api')) : '';
        $opcacheReason = '';
        if (!$opcacheEnabled) {
            if (!$opcacheLoaded) {
                $opcacheReason = 'расширение не загружено в этот PHP (' . PHP_SAPI . ')';
            } elseif (!in_array(strtolower($opcacheIniEnable), ['1', 'on', 'true', 'yes'], true)) {
                $opcacheReason = 'расширение загружено, но opcache.enable = ' . ($opcacheIniEnable === '' ? '0' : $opcacheIniEnable);
            } elseif ($opcacheRestrictApi !== '') {
                $opcacheReason = 'статус недоступен: opcache.restrict_api = ' . $opcacheRestrictApi;
            } elseif (!$opcacheAvailable) {
                $opcacheReason = 'функция opcache_get_status отключена (disable_functions)';
            } elseif (is_array($opcacheStatus) && empty($opcacheStatus['opcache_enabled'])) {
                $opcacheReason = 'OPcache отключился (нехватка памяти/ошибка SHM) — перезапустите PHP';
            } else {
                $opcacheReason = 'opcache.enable = 1, но процессы PHP не перезапущены — перезапустите PHP';
            }
        }

        $dbInfo = [
            'version' => (string)maintenance_safe_scalar_query($pdo, 'SELECT VERSION()', '—'),
            'now' => (string)maintenance_safe_scalar_query($pdo, 'SELECT NOW()', '—'),
            'timezone' => (string)maintenance_safe_scalar_query($pdo, 'SELECT @@session.time_zone', '—'),
            'name' => (string)maintenance_safe_scalar_query($pdo, 'SELECT DATABASE()', '—'),
            'total_bytes' => 0,
            'tables' => [],
        ];

        try {
            $tblStmt = $pdo->query(
                "SELECT table_name, engine, table_rows, data_length, index_length, data_free
                 FROM information_schema.TABLES
                 WHERE table_schema = DATABASE()
                 ORDER BY (data_length + index_length) DESC, table_name ASC"
            );
            while ($row = $tblStmt->fetch(PDO::FETCH_ASSOC)) {
                $size = (int)($row['data_length'] ?? 0) + (int)($row['index_length'] ?? 0);
                $dbInfo['total_bytes'] += $size;
                $dbInfo['tables'][] = [
                    'name' => (string)($row['table_name'] ?? ''),
                    'engine' => (string)($row['engine'] ?? ''),
                    'rows' => (int)($row['table_rows'] ?? 0),
                    'data_bytes' => (int)($row['data_length'] ?? 0),
                    'index_bytes' => (int)($row['index_length'] ?? 0),
                    'total_bytes' => $size,
                    'free_bytes' => (int)($row['data_free'] ?? 0),
                ];
            }
        } catch (Throwable $e) {
            // Keep partial overview if information_schema is restricted.
        }

        $retentionDays = (int)settings_get_value($pdo, 'system.error_log_retention_days', 90);
        $retentionDays = max(1, min(3650, $retentionDays));
        $retentionCutoff = (new DateTimeImmutable('now'))->modify('-' . $retentionDays . ' days')->format('Y-m-d H:i:s');

        $stalePendingCount = (int)maintenance_safe_scalar_query(
            $pdo,
            "SELECT COUNT(*) FROM payment_sessions WHERE status = 'pending' AND created_at < DATE_SUB(NOW(), INTERVAL 60 MINUTE)",
            0
        );
        $expiredHoldsCount = (int)maintenance_safe_scalar_query(
            $pdo,
            "SELECT COUNT(*) FROM cash_holds WHERE expires_at IS NOT NULL AND expires_at <= NOW() AND (meta IS NULL OR meta = '')",
            0
        );
        $staleOccupancyCount = (int)maintenance_safe_scalar_query(
            $pdo,
            "SELECT COUNT(*)
             FROM seat_occupancy so
             LEFT JOIN tickets t ON t.id = so.ticket_id
             WHERE so.ticket_id IS NOT NULL
               AND (t.id IS NULL OR t.status = 'cancelled' OR COALESCE(t.refund_status, 'none') = 'refunded')",
            0
        );
        $pastOpenSchedulesCount = (int)maintenance_safe_scalar_query(
            $pdo,
            "SELECT COUNT(*) FROM schedules WHERE status IN ('upcoming', 'active') AND end_time IS NOT NULL AND end_time < NOW()",
            0
        );
        $unsyncedRefundTicketsCount = (int)maintenance_safe_scalar_query(
            $pdo,
            "SELECT COUNT(*) FROM tickets WHERE refund_status = 'refunded' AND status <> 'cancelled'",
            0
        );
        $problemBccOrdersCount = (int)maintenance_safe_scalar_query(
            $pdo,
            "SELECT COUNT(*)
             FROM payment_sessions ps
             LEFT JOIN schedules s ON s.id = ps.session_id
             WHERE ps.provider = 'bcc'
               AND ps.status = 'paid'
               AND (s.id IS NULL OR s.status = 'cancelled')
               AND NOT EXISTS (
                   SELECT 1 FROM cash_transactions ct
                   WHERE ct.type = 'refund'
                     AND ct.session_id = ps.session_id
                     AND (ct.payload LIKE CONCAT('%\"ORDER\":\"', ps.order_number, '\"%')
                          OR ct.payload LIKE CONCAT('%\"order\":\"', ps.order_number, '\"%'))
               )
               AND NOT EXISTS (
                   SELECT 1 FROM tickets t
                   WHERE t.payment_session_id = ps.id
                     AND t.refund_status = 'refunded'
               )",
            0
        );
        $oldErrorLogsCount = 0;
        try {
            $errStmt = $pdo->prepare('SELECT COUNT(*) FROM error_logs WHERE created_at < :cutoff');
            $errStmt->execute([':cutoff' => $retentionCutoff]);
            $oldErrorLogsCount = (int)$errStmt->fetchColumn();
        } catch (Throwable $e) {
            $oldErrorLogsCount = 0;
        }

        $orphanPdfs = maintenance_find_orphan_pdfs($pdo);
        $pdfDir = function_exists('ticket_pdf_dir') ? ticket_pdf_dir() : $root . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'tickets';

        return [
            'php_version' => PHP_VERSION,
            'php_sapi' => PHP_SAPI,
            'app_env' => defined('APP_ENV') ? (string)APP_ENV : 'production',
            'php_timezone' => date_default_timezone_get(),
            'php_now' => date('Y-m-d H:i:s'),
            'memory_limit' => (string)ini_get('memory_limit'),
            'max_execution_time' => (string)ini_get('max_execution_time'),
            'upload_max_filesize' => (string)ini_get('upload_max_filesize'),
            'post_max_size' => (string)ini_get('post_max_size'),
            'opcache_enabled' => $opcacheEnabled,
            'opcache_can_reset' => function_exists('opcache_reset'),
            'opcache_reason' => $opcacheReason,
            'opcache_memory_used' => is_array($opcacheStatus) ? (int)($opcacheStatus['memory_usage']['used_memory'] ?? 0) : 0,
            'disk_free' => $diskFree !== false ? (float)$diskFree : null,
            'disk_total' => $diskTotal !== false ? (float)$diskTotal : null,
            'maintenance_enabled' => app_setting_enabled($pdo, 'system.maintenance_enabled', false),
            'maintenance_title' => (string)app_setting_value($pdo, 'system.maintenance_title', 'Мы скоро вернёмся'),
            'error_retention_days' => $retentionDays,
            'db' => $dbInfo,
            'storage' => [
                'tickets_pdf' => maintenance_dir_stats($pdfDir, 'pdf'),
                'images' => maintenance_dir_stats($root . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'images'),
                'logs' => maintenance_dir_stats($root . DIRECTORY_SEPARATOR . 'logs', 'log'),
                'backups' => maintenance_dir_stats(maintenance_backups_dir()),
            ],
            'counters' => [
                'problem_bcc_orders' => $problemBccOrdersCount,
                'expired_holds' => $expiredHoldsCount,
                'stale_pending_payments' => $stalePendingCount,
                'stale_occupancy' => $staleOccupancyCount,
                'past_open_schedules' => $pastOpenSchedulesCount,
                'unsynced_refund_tickets' => $unsyncedRefundTicketsCount,
                'orphan_pdfs_count' => count($orphanPdfs['files']),
                'orphan_pdfs_bytes' => (int)$orphanPdfs['bytes'],
                'old_error_logs' => $oldErrorLogsCount,
            ],
        ];
    }
}

if (!function_exists('maintenance_test_result')) {
    function maintenance_test_result(string $category, string $name, string $status, string $detail, string $link = ''): array
    {
        return [
            'category' => $category,
            'name' => $name,
            'status' => $status, // pass | warn | fail
            'detail' => $detail,
            'link' => $link,
        ];
    }
}

if (!function_exists('maintenance_run_all_tests')) {
    /**
     * Запускает полный набор безопасных автотестов и проверок целостности.
     */
    function maintenance_run_all_tests(PDO $pdo, bool $checkBccNetwork = true): array
    {
        $results = [];
        $root = maintenance_root_dir();

        // 1. Среда PHP, расширения и безопасность
        $phpOk = version_compare(PHP_VERSION, '8.4.0', '>=');
        $results[] = maintenance_test_result(
            'PHP и безопасность',
            'Версия PHP (>= 8.4)',
            $phpOk ? 'pass' : 'warn',
            'Текущая версия: ' . PHP_VERSION
        );

        foreach (['pdo_mysql', 'mbstring', 'openssl', 'curl', 'gd', 'zip', 'xml', 'json'] as $ext) {
            $loaded = extension_loaded($ext);
            $results[] = maintenance_test_result(
                'PHP и безопасность',
                'Расширение PHP: ' . $ext,
                $loaded ? 'pass' : 'fail',
                $loaded ? 'Подключено' : 'Отсутствует (требуется для работы системы)'
            );
        }

        $displayErrors = ini_get('display_errors');
        $isDisplayOff = in_array(strtolower((string)$displayErrors), ['', '0', 'off', 'false'], true);
        $results[] = maintenance_test_result(
            'PHP и безопасность',
            'Скрытие display_errors в вебе',
            $isDisplayOff ? 'pass' : 'warn',
            $isDisplayOff ? 'Выключено (display_errors = 0)' : 'Включено (' . (string)$displayErrors . ') — в production рекомендуется выключить'
        );

        $secret = function_exists('ticket_public_secret') ? ticket_public_secret() : '';
        $secretOk = strlen($secret) >= 24 && strpos($secret, 'default') === false;
        $tokenVerified = false;
        $badTokenRejected = false;
        if ($secret !== '' && function_exists('ticket_public_token') && function_exists('ticket_public_token_verify')) {
            $probeToken = ticket_public_token('maintenance-probe');
            $tokenVerified = ticket_public_token_verify('maintenance-probe', $probeToken);
            $badTokenRejected = !ticket_public_token_verify('maintenance-probe', 'invalid-token-000');
        }
        $results[] = maintenance_test_result(
            'PHP и безопасность',
            'Секрет и HMAC-подпись публичных ссылок билетов',
            ($secretOk && $tokenVerified && $badTokenRejected) ? 'pass' : ($tokenVerified && $badTokenRejected ? 'warn' : 'fail'),
            ($tokenVerified && $badTokenRejected)
                ? 'Подпись и верификация работают корректно (длина секрета: ' . strlen($secret) . ' симв.)'
                : 'Проблема с ZHASSAHNA_TICKET_PUBLIC_SECRET или проверкой токена'
        );

        // 2. Файловая система и защита .htaccess
        $dirsToCheck = [
            'uploads' => $root . DIRECTORY_SEPARATOR . 'uploads',
            'uploads/tickets' => function_exists('ticket_pdf_dir') ? ticket_pdf_dir() : $root . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'tickets',
            'uploads/images' => $root . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'images',
            'logs' => $root . DIRECTORY_SEPARATOR . 'logs',
            'backups' => maintenance_backups_dir(),
        ];
        foreach ($dirsToCheck as $label => $path) {
            $ok = is_dir($path) && is_writable($path);
            $results[] = maintenance_test_result(
                'Файлы и защита',
                'Доступность записи: ' . $label,
                $ok ? 'pass' : 'fail',
                $ok ? 'Каталог существует и доступен для записи' : 'Каталог отсутствует или нет прав на запись: ' . $path
            );
        }

        $htaccessList = [
            '.htaccess' => $root . DIRECTORY_SEPARATOR . '.htaccess',
            'uploads/.htaccess' => $root . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . '.htaccess',
            'includes/.htaccess' => $root . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . '.htaccess',
            'sql/.htaccess' => $root . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . '.htaccess',
            'logs/.htaccess' => $root . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . '.htaccess',
            'tools/.htaccess' => $root . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . '.htaccess',
            'tests/.htaccess' => $root . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . '.htaccess',
            'backups/.htaccess' => maintenance_backups_dir() . DIRECTORY_SEPARATOR . '.htaccess',
        ];
        $missingHtaccess = [];
        foreach ($htaccessList as $label => $path) {
            if (!is_file($path)) {
                $missingHtaccess[] = $label;
            }
        }
        $results[] = maintenance_test_result(
            'Файлы и защита',
            'Защитные файлы .htaccess',
            empty($missingHtaccess) ? 'pass' : 'warn',
            empty($missingHtaccess)
                ? 'Все ' . count($htaccessList) . ' файлов .htaccess присутствуют'
                : 'Отсутствуют: ' . implode(', ', $missingHtaccess)
        );

        // 3. Smoke-тесты генерации PDF, QR и XLSX (в памяти)
        if (function_exists('ticket_pdf_autoload') && ticket_pdf_autoload() && class_exists('\Dompdf\Dompdf')) {
            try {
                if (class_exists('\Dompdf\Options')) {
                    $options = new \Dompdf\Options();
                    $tmpDir = sys_get_temp_dir();
                    $options->setTempDir($tmpDir);
                    $options->setFontCache($tmpDir);
                    $dompdf = new \Dompdf\Dompdf($options);
                } else {
                    $dompdf = new \Dompdf\Dompdf();
                }
                $dompdf->setPaper('A4', 'portrait');
                $dompdf->loadHtml('<!doctype html><html><meta charset="utf-8"><body><p>Test PDF</p></body></html>');
                $dompdf->render();
                $pdfBytes = $dompdf->output();
                $isPdf = is_string($pdfBytes) && strncmp($pdfBytes, '%PDF-', 5) === 0;
                $results[] = maintenance_test_result(
                    'Библиотеки (PDF / QR / XLSX)',
                    'Генерация PDF через Dompdf',
                    $isPdf ? 'pass' : 'fail',
                    $isPdf ? 'PDF успешно сформирован в памяти (' . maintenance_format_bytes(strlen($pdfBytes)) . ')' : 'Dompdf вернул некорректный вывод'
                );
            } catch (Throwable $e) {
                $results[] = maintenance_test_result('Библиотеки (PDF / QR / XLSX)', 'Генерация PDF через Dompdf', 'fail', $e->getMessage());
            }
        } else {
            $results[] = maintenance_test_result('Библиотеки (PDF / QR / XLSX)', 'Генерация PDF через Dompdf', 'fail', 'Dompdf или vendor/autoload.php не найдены');
        }

        if (function_exists('ticket_qr_endroid_png_data')) {
            try {
                $png = ticket_qr_endroid_png_data('ZHASSAHNA-HEALTH-CHECK', 4, 1);
                $isPng = is_string($png) && strlen($png) > 50 && strncmp($png, "\x89PNG", 4) === 0;
                $results[] = maintenance_test_result(
                    'Библиотеки (PDF / QR / XLSX)',
                    'Генерация QR-кода (Endroid QR)',
                    $isPng ? 'pass' : 'fail',
                    $isPng ? 'PNG QR-код сформирован (' . maintenance_format_bytes(strlen($png)) . ')' : 'Не удалось сформировать PNG QR-код'
                );
            } catch (Throwable $e) {
                $results[] = maintenance_test_result('Библиотеки (PDF / QR / XLSX)', 'Генерация QR-кода (Endroid QR)', 'fail', $e->getMessage());
            }
        }

        if (function_exists('excel_autoload') && excel_autoload()) {
            try {
                $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
                $spreadsheet->getActiveSheet()->setCellValue('A1', 'Health Check');
                $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
                ob_start();
                $writer->save('php://output');
                $xlsx = (string)ob_get_clean();
                $spreadsheet->disconnectWorksheets();
                $isZip = strlen($xlsx) > 100 && strncmp($xlsx, "PK", 2) === 0;
                $results[] = maintenance_test_result(
                    'Библиотеки (PDF / QR / XLSX)',
                    'Генерация Excel (.xlsx) через PhpSpreadsheet',
                    $isZip ? 'pass' : 'fail',
                    $isZip ? 'XLSX успешно сформирован в памяти (' . maintenance_format_bytes(strlen($xlsx)) . ')' : 'Некорректный формат XLSX'
                );
            } catch (Throwable $e) {
                if (ob_get_level() > 0) {
                    @ob_end_clean();
                }
                $results[] = maintenance_test_result('Библиотеки (PDF / QR / XLSX)', 'Генерация Excel (.xlsx) через PhpSpreadsheet', 'fail', $e->getMessage());
            }
        } else {
            $results[] = maintenance_test_result('Библиотеки (PDF / QR / XLSX)', 'Генерация Excel (.xlsx) через PhpSpreadsheet', 'fail', 'PhpSpreadsheet не загружен (проверьте vendor и расширение zip)');
        }

        // 4. Эквайринг BCC и Email
        $cfg = bcc_config($pdo);
        $bccMode = strtolower(trim((string)($cfg['mode'] ?? 'test')));
        $macKeyLen = strlen(trim((string)($cfg['mac_key'] ?? '')));
        $backrefUrl = function_exists('bcc_backref_url') ? bcc_backref_url($cfg) : '';
        $notifyUrl = function_exists('bcc_notify_url') ? bcc_notify_url($cfg) : '';
        $cfgValid = !empty($cfg['enabled']) && $macKeyLen >= 16 && str_starts_with($backrefUrl, 'https://') && str_starts_with($notifyUrl, 'https://');
        $results[] = maintenance_test_result(
            'BCC и Email',
            'Конфигурация BCC эквайринга',
            $cfgValid ? 'pass' : 'warn',
            'Режим: ' . $bccMode . ', MERCHANT: ' . ($cfg['merchant'] ?? '—') . ', TERMINAL: ' . ($cfg['terminal'] ?? '—') . ', MAC key: ' . ($macKeyLen > 0 ? $macKeyLen . ' симв.' : 'не задан'),
            '/settings/payment.php'
        );

        $macStr = bcc_build_mac_string([
            'AMOUNT' => '100.00',
            'CURRENCY' => '398',
            'ORDER' => '2026112900000001',
            'MERCHANT' => (string)($cfg['merchant'] ?? ''),
            'TERMINAL' => (string)($cfg['terminal'] ?? ''),
            'MERCH_GMT' => bcc_merchant_gmt($cfg),
            'TIMESTAMP' => bcc_timestamp(),
            'TRTYPE' => '1',
            'NONCE' => 'ABCDEF0123456789ABCDEF0123456789',
        ]);
        $pSign = $macKeyLen > 0 ? bcc_sign($macStr, trim((string)$cfg['mac_key'])) : '';
        $signOk = preg_match('/^[0-9A-F]{40}$/', $pSign) === 1;
        $results[] = maintenance_test_result(
            'BCC и Email',
            'Расчёт исходящей подписи BCC (HMAC-SHA1 P_SIGN)',
            $signOk ? 'pass' : ($macKeyLen === 0 ? 'warn' : 'fail'),
            $signOk ? 'Подпись сформирована корректно (40 hex uppercase)' : 'Ключ MAC отсутствует или подпись некорректна'
        );

        if ($checkBccNetwork && function_exists('curl_init')) {
            $endpoint = bcc_endpoint($cfg);
            $ch = curl_init($endpoint);
            if ($ch !== false) {
                $t0 = microtime(true);
                curl_setopt_array($ch, [
                    CURLOPT_NOBODY => true,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_CONNECTTIMEOUT => 3,
                    CURLOPT_TIMEOUT => 4,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                ]);
                curl_exec($ch);
                $errNo = curl_errno($ch);
                $errStr = curl_error($ch);
                $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $ms = (int)round((microtime(true) - $t0) * 1000);
                curl_close($ch);
                $reachable = ($errNo === 0 && $httpCode > 0);
                $results[] = maintenance_test_result(
                    'BCC и Email',
                    'Сетевая доступность и TLS шлюза BCC',
                    $reachable ? 'pass' : 'warn',
                    $reachable
                        ? 'Шлюз ' . $endpoint . ' отвечает (HTTP ' . $httpCode . ', ' . $ms . ' мс)'
                        : 'Нет соединения с ' . $endpoint . ': ' . ($errStr ?: 'код ' . $errNo)
                );
            }
        }

        $emailSettings = function_exists('order_email_settings') ? order_email_settings($pdo) : ['enabled' => false, 'from' => ''];
        $emailValid = function_exists('mail') && filter_var((string)($emailSettings['from'] ?? ''), FILTER_VALIDATE_EMAIL) !== false;
        $results[] = maintenance_test_result(
            'BCC и Email',
            'Настройки отправки Email',
            $emailValid ? 'pass' : 'warn',
            'Отправитель: ' . (($emailSettings['from'] ?? '') ?: 'не задан') . ', автоотправка: ' . (!empty($emailSettings['enabled']) ? 'включена' : 'выключена'),
            '/admin/email_test.php'
        );

        // 5. Целостность базы данных
        $timeDiff = (int)maintenance_safe_scalar_query(
            $pdo,
            "SELECT ABS(TIMESTAMPDIFF(SECOND, NOW(), '" . date('Y-m-d H:i:s') . "'))",
            -1
        );
        $results[] = maintenance_test_result(
            'Целостность БД',
            'Синхронизация времени PHP и MariaDB/MySQL',
            ($timeDiff >= 0 && $timeDiff <= 60) ? 'pass' : 'warn',
            $timeDiff >= 0 ? 'Расхождение: ' . $timeDiff . ' сек.' : 'Не удалось проверить время БД'
        );

        $overview = maintenance_collect_overview($pdo);
        $cnt = $overview['counters'];

        $results[] = maintenance_test_result(
            'Целостность БД',
            'Проблемные заказы BCC (удалённые/отменённые сеансы без возврата)',
            $cnt['problem_bcc_orders'] === 0 ? 'pass' : 'fail',
            $cnt['problem_bcc_orders'] === 0 ? 'Проблемных заказов не найдено' : 'Найдено заказов без возврата: ' . $cnt['problem_bcc_orders'],
            $cnt['problem_bcc_orders'] > 0 ? '/admin/bcc_refunds.php' : ''
        );

        $paidWithoutTickets = (int)maintenance_safe_scalar_query(
            $pdo,
            "SELECT COUNT(*)
             FROM payment_sessions ps
             LEFT JOIN schedules s ON s.id = ps.session_id
             WHERE ps.status = 'paid'
               AND s.id IS NOT NULL
               AND NOT EXISTS (SELECT 1 FROM tickets t WHERE t.payment_session_id = ps.id)
               AND NOT EXISTS (
                   SELECT 1 FROM cash_transactions ct
                   WHERE ct.type = 'refund'
                     AND ct.session_id = ps.session_id
                     AND (ct.payload LIKE CONCAT('%\"ORDER\":\"', ps.order_number, '\"%')
                          OR ct.payload LIKE CONCAT('%\"order\":\"', ps.order_number, '\"%'))
               )",
            0
        );
        $results[] = maintenance_test_result(
            'Целостность БД',
            'Оплаченные заказы на активных сеансах без билетов в tickets',
            $paidWithoutTickets === 0 ? 'pass' : 'fail',
            $paidWithoutTickets === 0 ? 'Расхождений не найдено' : 'Найдено оплаченных заказов без билетов: ' . $paidWithoutTickets,
            $paidWithoutTickets > 0 ? '/admin/bcc_refunds.php?scope=unrefunded' : ''
        );

        $results[] = maintenance_test_result(
            'Целостность БД',
            'Зависшие pending-платежи (> 60 мин)',
            $cnt['stale_pending_payments'] === 0 ? 'pass' : 'warn',
            $cnt['stale_pending_payments'] === 0 ? 'Зависших платежей нет' : 'Найдено: ' . $cnt['stale_pending_payments'] . ' (можно очистить в разделе обслуживания)'
        );

        $results[] = maintenance_test_result(
            'Целостность БД',
            'Просроченные ручные резервы (cash_holds)',
            $cnt['expired_holds'] === 0 ? 'pass' : 'warn',
            $cnt['expired_holds'] === 0 ? 'Просроченных резервов нет' : 'Найдено: ' . $cnt['expired_holds'] . ' (проверьте cron_cleanup_holds.php или очистите вручную)'
        );

        $results[] = maintenance_test_result(
            'Целостность БД',
            'Зависшая занятость мест (seat_occupancy по отменённым билетам)',
            $cnt['stale_occupancy'] === 0 ? 'pass' : 'warn',
            $cnt['stale_occupancy'] === 0 ? 'Лишних блокировок мест нет' : 'Найдено: ' . $cnt['stale_occupancy']
        );

        $results[] = maintenance_test_result(
            'Целостность БД',
            'Прошедшие сеансы с незакрытым статусом (upcoming/active)',
            $cnt['past_open_schedules'] === 0 ? 'pass' : 'warn',
            $cnt['past_open_schedules'] === 0 ? 'Все прошедшие сеансы актуализированы' : 'Требуют обновления статуса: ' . $cnt['past_open_schedules']
        );

        $results[] = maintenance_test_result(
            'Целостность БД',
            'Согласованность возвращённых билетов (refund_status = refunded -> cancelled)',
            $cnt['unsynced_refund_tickets'] === 0 ? 'pass' : 'warn',
            $cnt['unsynced_refund_tickets'] === 0 ? 'Все возвращённые билеты в статусе cancelled' : 'Требуют синхронизации: ' . $cnt['unsynced_refund_tickets']
        );

        $results[] = maintenance_test_result(
            'Файлы и защита',
            'Лишние / осиротевшие PDF в uploads/tickets',
            $cnt['orphan_pdfs_count'] === 0 ? 'pass' : 'warn',
            $cnt['orphan_pdfs_count'] === 0
                ? 'Лишних PDF-файлов нет'
                : 'Найдено файлов: ' . $cnt['orphan_pdfs_count'] . ' (' . maintenance_format_bytes($cnt['orphan_pdfs_bytes']) . ')'
        );

        return $results;
    }
}

if (!function_exists('maintenance_write_sql_dump')) {
    /**
     * Потоково записывает полный SQL-дамп текущей БД через переданный callback.
     */
    function maintenance_write_sql_dump(PDO $pdo, callable $writer): void
    {
        $dbName = (string)maintenance_safe_scalar_query($pdo, 'SELECT DATABASE()', 'database');
        $writer("-- Tickets Cabinet SQL Backup\n");
        $writer("-- Database: `{$dbName}`\n");
        $writer("-- Generated at: " . date('Y-m-d H:i:s') . " (" . date_default_timezone_get() . ")\n\n");
        $writer("SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n");
        $writer("SET time_zone = \"+00:00\";\n");
        $writer("SET FOREIGN_KEY_CHECKS = 0;\n\n");

        $tables = $pdo->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"')->fetchAll(PDO::FETCH_NUM);
        foreach ($tables as $tableRow) {
            $table = (string)$tableRow[0];
            $quotedTable = '`' . str_replace('`', '``', $table) . '`';

            $createRow = $pdo->query('SHOW CREATE TABLE ' . $quotedTable)->fetch(PDO::FETCH_ASSOC);
            $createSql = $createRow['Create Table'] ?? '';
            if ($createSql === '') {
                continue;
            }

            $writer("-- --------------------------------------------------------\n");
            $writer("-- Table structure for {$quotedTable}\n");
            $writer("-- --------------------------------------------------------\n\n");
            $writer("DROP TABLE IF EXISTS {$quotedTable};\n");
            $writer($createSql . ";\n\n");

            $colsStmt = $pdo->query("SHOW COLUMNS FROM {$quotedTable}");
            $colNames = [];
            while ($col = $colsStmt->fetch(PDO::FETCH_ASSOC)) {
                $colNames[] = '`' . str_replace('`', '``', (string)$col['Field']) . '`';
            }
            if (empty($colNames)) {
                continue;
            }
            $colListSql = implode(', ', $colNames);

            $chunkSize = 400;
            $offset = 0;
            while (true) {
                $dataStmt = $pdo->prepare("SELECT * FROM {$quotedTable} LIMIT :lim OFFSET :off");
                $dataStmt->bindValue(':lim', $chunkSize, PDO::PARAM_INT);
                $dataStmt->bindValue(':off', $offset, PDO::PARAM_INT);
                $dataStmt->execute();
                $rows = $dataStmt->fetchAll(PDO::FETCH_NUM);
                if (empty($rows)) {
                    break;
                }

                $valueGroups = [];
                foreach ($rows as $row) {
                    $escaped = [];
                    foreach ($row as $val) {
                        if ($val === null) {
                            $escaped[] = 'NULL';
                        } else {
                            $escaped[] = $pdo->quote((string)$val);
                        }
                    }
                    $valueGroups[] = '(' . implode(', ', $escaped) . ')';
                }

                $writer("INSERT INTO {$quotedTable} ({$colListSql}) VALUES\n" . implode(",\n", $valueGroups) . ";\n");
                if (count($rows) < $chunkSize) {
                    break;
                }
                $offset += $chunkSize;
            }
            $writer("\n");
        }

        $writer("SET FOREIGN_KEY_CHECKS = 1;\n");
    }
}

if (!function_exists('maintenance_export_settings_json')) {
    /**
     * Формирует резервный JSON-снимок настроек и матрицы прав (без открытых секретов по умолчанию).
     */
    function maintenance_export_settings_json(PDO $pdo, bool $includeSecrets = false): string
    {
        $secretKeys = ['payments.bcc_mac_key', 'payments.bcc_notify_password'];
        $settingsRows = $pdo->query('SELECT `key`, label, value, type, category, description, is_editable, sort_order FROM settings ORDER BY category, sort_order, id')->fetchAll(PDO::FETCH_ASSOC);
        if (!$includeSecrets) {
            foreach ($settingsRows as $idx => $row) {
                if (in_array((string)$row['key'], $secretKeys, true) && (string)($row['value'] ?? '') !== '') {
                    $settingsRows[$idx]['value'] = '[MASKED]';
                }
            }
        }

        $permissionsRows = [];
        try {
            $permissionsRows = $pdo->query('SELECT role, module_key, is_allowed FROM role_permissions ORDER BY role, module_key')->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $permissionsRows = [];
        }

        return (string)json_encode([
            'exported_at' => date('c'),
            'app_name' => defined('APP_NAME') ? APP_NAME : 'Tickets Cabinet',
            'includes_secrets' => $includeSecrets,
            'settings' => $settingsRows,
            'role_permissions' => $permissionsRows,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }
}

if (!function_exists('maintenance_list_backups')) {
    function maintenance_list_backups(): array
    {
        $dir = maintenance_backups_dir();
        if (!is_dir($dir)) {
            return [];
        }
        $files = [];
        $items = @scandir($dir);
        if (!is_array($items)) {
            return [];
        }
        foreach ($items as $name) {
            if ($name === '.' || $name === '..' || $name === '.htaccess' || $name === '.gitkeep') {
                continue;
            }
            $full = $dir . DIRECTORY_SEPARATOR . $name;
            if (!is_file($full)) {
                continue;
            }
            $ext = strtolower((string)pathinfo($name, PATHINFO_EXTENSION));
            if (!in_array($ext, ['sql', 'gz', 'json'], true)) {
                continue;
            }
            $files[] = [
                'name' => $name,
                'type' => $ext === 'json' ? 'Настройки и права (JSON)' : ($ext === 'gz' ? 'БД (SQL.GZ)' : 'БД (SQL)'),
                'bytes' => (int)(@filesize($full) ?: 0),
                'mtime' => (int)(@filemtime($full) ?: 0),
            ];
        }
        usort($files, static fn(array $a, array $b) => $b['mtime'] <=> $a['mtime']);
        return $files;
    }
}

if (!function_exists('maintenance_execute_action')) {
    /**
     * Выполняет безопасную операцию обслуживания и фиксирует её в audit_logs.
     */
    function maintenance_execute_action(PDO $pdo, string $action, array $params = []): array
    {
        switch ($action) {
            case 'toggle_maintenance_mode':
                $current = app_setting_enabled($pdo, 'system.maintenance_enabled', false);
                $nextValue = $current ? '0' : '1';
                settings_upsert_value(
                    $pdo,
                    'system.maintenance_enabled',
                    'Режим обслуживания',
                    $nextValue,
                    'bool',
                    'system',
                    'Если включено, публичная афиша и форма покупки покажут вежливое сообщение о временной паузе.',
                    1,
                    10
                );
                settings_set_value($pdo, 'system.maintenance_enabled', $nextValue);
                $msg = $nextValue === '1'
                    ? 'Режим обслуживания витрины ВКЛЮЧЁН.'
                    : 'Режим обслуживания витрины ВЫКЛЮЧЕН.';
                $details = ['maintenance_enabled' => $nextValue === '1'];
                break;

            case 'reset_opcache':
                if (!function_exists('opcache_reset')) {
                    throw new RuntimeException('Расширение OPcache недоступно или функция opcache_reset отключена на хостинге.');
                }
                $ok = @opcache_reset();
                if (!$ok) {
                    throw new RuntimeException('Не удалось сбросить OPcache (возможно, ограничение opcache.restrict_api).');
                }
                $msg = 'Кэш байткода OPcache успешно сброшен.';
                $details = ['opcache_reset' => true];
                break;

            case 'refresh_schedule_statuses':
                if (!function_exists('schedule_refresh_statuses')) {
                    throw new RuntimeException('Функция schedule_refresh_statuses() недоступна.');
                }
                $updated = (int)schedule_refresh_statuses($pdo);
                $msg = 'Статусы сеансов обновлены. Изменено записей: ' . $updated . '.';
                $details = ['updated' => $updated];
                break;

            case 'cleanup_expired_holds':
                $stmt = $pdo->prepare(
                    "DELETE FROM cash_holds
                     WHERE expires_at IS NOT NULL
                       AND expires_at <= NOW()
                       AND (meta IS NULL OR meta = '')"
                );
                $stmt->execute();
                $deleted = (int)$stmt->rowCount();
                $msg = 'Удалено просроченных ручных резервов: ' . $deleted . '.';
                $details = ['deleted' => $deleted];
                break;

            case 'cleanup_stale_pending_payments':
                $stmt = $pdo->query(
                    "SELECT id, session_id, seats_payload, order_number
                     FROM payment_sessions
                     WHERE status = 'pending'
                       AND created_at < DATE_SUB(NOW(), INTERVAL 60 MINUTE)
                     ORDER BY id ASC
                     LIMIT 200"
                );
                $staleSessions = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $closed = 0;
                $releasedHolds = 0;
                $upd = $pdo->prepare("UPDATE payment_sessions SET status = 'failed', updated_at = NOW() WHERE id = :id AND status = 'pending'");
                foreach ($staleSessions as $ps) {
                    $upd->execute([':id' => (int)$ps['id']]);
                    if ($upd->rowCount() > 0) {
                        $closed++;
                        try {
                            $releasedHolds += bcc_release_payment_holds($pdo, $ps);
                        } catch (Throwable $e) {
                            // Ignore incomplete seat payload.
                        }
                    }
                }
                $msg = 'Закрыто зависших pending-заказов: ' . $closed . ', освобождено холдов: ' . $releasedHolds . '.';
                $details = ['closed' => $closed, 'released_holds' => $releasedHolds];
                break;

            case 'cleanup_stale_occupancy':
                $stmt = $pdo->prepare(
                    "DELETE so
                     FROM seat_occupancy so
                     LEFT JOIN tickets t ON t.id = so.ticket_id
                     WHERE so.ticket_id IS NOT NULL
                       AND (t.id IS NULL OR t.status = 'cancelled' OR COALESCE(t.refund_status, 'none') = 'refunded')"
                );
                $stmt->execute();
                $deleted = (int)$stmt->rowCount();
                $msg = 'Удалено устаревших блокировок мест (seat_occupancy): ' . $deleted . '.';
                $details = ['deleted' => $deleted];
                break;

            case 'sync_refunded_tickets_status':
                $stmt = $pdo->prepare(
                    "UPDATE tickets
                     SET status = 'cancelled', updated_at = NOW()
                     WHERE refund_status = 'refunded'
                       AND status <> 'cancelled'"
                );
                $stmt->execute();
                $updated = (int)$stmt->rowCount();
                $msg = 'Синхронизировано возвращённых билетов в статус cancelled: ' . $updated . '.';
                $details = ['updated' => $updated];
                break;

            case 'cleanup_orphan_pdfs':
                $found = maintenance_find_orphan_pdfs($pdo);
                $deleted = 0;
                $freedBytes = 0;
                foreach ($found['files'] as $file) {
                    if (@unlink($file['path'])) {
                        $deleted++;
                        $freedBytes += (int)$file['bytes'];
                    }
                }
                $msg = 'Удалено лишних PDF-билетов: ' . $deleted . ' (освобождено ' . maintenance_format_bytes($freedBytes) . ').';
                $details = ['deleted' => $deleted, 'freed_bytes' => $freedBytes];
                break;

            case 'cleanup_error_logs_retention':
                $retentionDays = max(1, min(3650, (int)settings_get_value($pdo, 'system.error_log_retention_days', 90)));
                $cutoff = (new DateTimeImmutable('now'))->modify('-' . $retentionDays . ' days')->format('Y-m-d H:i:s');
                $stmt = $pdo->prepare('DELETE FROM error_logs WHERE created_at < :cutoff');
                $stmt->execute([':cutoff' => $cutoff]);
                $deleted = (int)$stmt->rowCount();
                $msg = 'Удалено старых записей error_logs (старше ' . $retentionDays . ' дн.): ' . $deleted . '.';
                $details = ['deleted' => $deleted, 'retention_days' => $retentionDays];
                break;

            case 'cleanup_old_file_logs':
                $logsDir = maintenance_root_dir() . DIRECTORY_SEPARATOR . 'logs';
                $deleted = 0;
                $freedBytes = 0;
                $cutoffTs = time() - (30 * 86400);
                if (is_dir($logsDir)) {
                    foreach ((@scandir($logsDir) ?: []) as $name) {
                        if ($name === '.' || $name === '..' || strtolower((string)pathinfo($name, PATHINFO_EXTENSION)) !== 'log') {
                            continue;
                        }
                        $full = $logsDir . DIRECTORY_SEPARATOR . $name;
                        if (is_file($full) && (@filemtime($full) ?: time()) < $cutoffTs) {
                            $size = (int)(@filesize($full) ?: 0);
                            if (@unlink($full)) {
                                $deleted++;
                                $freedBytes += $size;
                            }
                        }
                    }
                }
                $msg = 'Удалено старых .log файлов (> 30 дн.): ' . $deleted . ' (' . maintenance_format_bytes($freedBytes) . ').';
                $details = ['deleted' => $deleted, 'freed_bytes' => $freedBytes];
                break;

            case 'optimize_tables':
                $candidates = ['tickets', 'payment_sessions', 'refunds', 'cash_transactions', 'cash_holds', 'seat_occupancy', 'audit_logs', 'error_logs', 'schedules', 'customers'];
                $existing = [];
                $tblStmt = $pdo->query('SHOW TABLES');
                while ($t = $tblStmt->fetchColumn()) {
                    $existing[(string)$t] = true;
                }
                $optimized = [];
                foreach ($candidates as $tbl) {
                    if (!isset($existing[$tbl])) {
                        continue;
                    }
                    $pdo->query('OPTIMIZE TABLE `' . $tbl . '`')->fetchAll();
                    $optimized[] = $tbl;
                }
                $msg = 'Оптимизировано таблиц: ' . count($optimized) . ' (' . implode(', ', $optimized) . ').';
                $details = ['tables' => $optimized];
                break;

            case 'create_server_db_backup':
                $dir = maintenance_backups_dir();
                if (!is_dir($dir) || !is_writable($dir)) {
                    throw new RuntimeException('Каталог backups/ недоступен для записи.');
                }
                $useGz = function_exists('gzopen');
                $filename = 'db_backup_' . date('Ymd_His') . ($useGz ? '.sql.gz' : '.sql');
                $targetPath = $dir . DIRECTORY_SEPARATOR . $filename;
                if ($useGz) {
                    $gz = @gzopen($targetPath, 'wb6');
                    if (!$gz) {
                        throw new RuntimeException('Не удалось создать файл ' . $filename);
                    }
                    try {
                        maintenance_write_sql_dump($pdo, static function (string $chunk) use ($gz): void {
                            gzwrite($gz, $chunk);
                        });
                    } finally {
                        gzclose($gz);
                    }
                } else {
                    $fp = @fopen($targetPath, 'wb');
                    if (!$fp) {
                        throw new RuntimeException('Не удалось создать файл ' . $filename);
                    }
                    try {
                        maintenance_write_sql_dump($pdo, static function (string $chunk) use ($fp): void {
                            fwrite($fp, $chunk);
                        });
                    } finally {
                        fclose($fp);
                    }
                }
                $size = (int)(@filesize($targetPath) ?: 0);
                if (function_exists('audit_log_event')) {
                    audit_log_event($pdo, 'admin.backup_created', 'backup', null, $filename, [], ['bytes' => $size, 'kind' => 'database']);
                }
                return [
                    'message' => 'Создана резервная копия БД: ' . $filename . ' (' . maintenance_format_bytes($size) . ').',
                    'details' => ['filename' => $filename, 'bytes' => $size],
                ];

            case 'create_server_settings_backup':
                $dir = maintenance_backups_dir();
                if (!is_dir($dir) || !is_writable($dir)) {
                    throw new RuntimeException('Каталог backups/ недоступен для записи.');
                }
                $filename = 'settings_backup_' . date('Ymd_His') . '.json';
                $targetPath = $dir . DIRECTORY_SEPARATOR . $filename;
                $json = maintenance_export_settings_json($pdo, false);
                if (@file_put_contents($targetPath, $json) === false) {
                    throw new RuntimeException('Не удалось записать файл ' . $filename);
                }
                $size = strlen($json);
                if (function_exists('audit_log_event')) {
                    audit_log_event($pdo, 'admin.backup_created', 'backup', null, $filename, [], ['bytes' => $size, 'kind' => 'settings']);
                }
                return [
                    'message' => 'Создан резервный снимок настроек и прав: ' . $filename . ' (' . maintenance_format_bytes($size) . ').',
                    'details' => ['filename' => $filename, 'bytes' => $size],
                ];

            case 'delete_backup':
                $name = basename(trim((string)($params['filename'] ?? '')));
                if ($name === '' || !preg_match('/^[A-Za-z0-9._-]+\.(?:sql|sql\.gz|json)$/', $name)) {
                    throw new InvalidArgumentException('Некорректное имя файла резервной копии.');
                }
                $target = maintenance_backups_dir() . DIRECTORY_SEPARATOR . $name;
                if (!is_file($target)) {
                    throw new RuntimeException('Файл резервной копии не найден.');
                }
                if (!@unlink($target)) {
                    throw new RuntimeException('Не удалось удалить файл ' . $name);
                }
                if (function_exists('audit_log_event')) {
                    audit_log_event($pdo, 'admin.backup_deleted', 'backup', null, $name);
                }
                return [
                    'message' => 'Резервная копия удалена: ' . $name . '.',
                    'details' => ['filename' => $name],
                ];

            default:
                throw new InvalidArgumentException('Неизвестное действие обслуживания.');
        }

        if (function_exists('audit_log_event')) {
            audit_log_event($pdo, 'admin.maintenance_action', 'system', null, $action, [], $details);
        }

        return ['message' => $msg, 'details' => $details];
    }
}
