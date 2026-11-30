<?php
require_once __DIR__ . '/../init.php';
require_once __DIR__ . '/../includes/maintenance_service.php';

require_login();

if (!is_admin()) {
    http_response_code(403);
    exit('Доступ запрещён.');
}

function maintenance_send_file_headers(string $filename, string $contentType, ?int $size = null): void
{
    @set_time_limit(0);
    @ini_set('zlib.output_compression', 'Off');
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    header('Content-Type: ' . $contentType);
    header('Content-Disposition: attachment; filename="' . str_replace('"', '', $filename) . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    if ($size !== null && $size >= 0) {
        header('Content-Length: ' . $size);
    }
}

$flashSuccess = '';
$flashError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = (string)($_POST['csrf_token'] ?? '');
    $postAction = trim((string)($_POST['action'] ?? ''));

    if (!validate_csrf($csrf)) {
        if ($postAction === 'run_tests_ajax') {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Неверный CSRF-токен. Обновите страницу.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $flashError = 'Сессия истекла или неверный CSRF-токен. Обновите страницу.';
    } else {
        try {
            if ($postAction === 'run_tests_ajax') {
                $tests = maintenance_run_all_tests($pdo, true);
                if (function_exists('audit_log_event')) {
                    audit_log_event($pdo, 'admin.maintenance_action', 'system', null, 'run_tests', [], [
                        'total' => count($tests),
                        'fail' => count(array_filter($tests, static fn($t) => $t['status'] === 'fail')),
                        'warn' => count(array_filter($tests, static fn($t) => $t['status'] === 'warn')),
                    ]);
                }
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => true, 'tests' => $tests], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                exit;
            }

            if ($postAction === 'download_db_sql') {
                $filename = 'zhassahna_db_' . date('Ymd_His') . '.sql';
                if (function_exists('audit_log_event')) {
                    audit_log_event($pdo, 'admin.backup_downloaded', 'backup', null, $filename, [], ['kind' => 'database_sql']);
                }
                maintenance_send_file_headers($filename, 'application/sql; charset=utf-8');
                maintenance_write_sql_dump($pdo, static function (string $chunk): void {
                    echo $chunk;
                });
                exit;
            }

            if ($postAction === 'download_db_gz') {
                if (!function_exists('gzopen')) {
                    throw new RuntimeException('Расширение zlib недоступно на сервере.');
                }
                $filename = 'zhassahna_db_' . date('Ymd_His') . '.sql.gz';
                $tmpPath = tempnam(sys_get_temp_dir(), 'zh_dump_');
                if ($tmpPath === false) {
                    throw new RuntimeException('Не удалось создать временный файл для сжатия.');
                }
                try {
                    $gz = @gzopen($tmpPath, 'wb6');
                    if (!$gz) {
                        throw new RuntimeException('Не удалось открыть gzip-поток.');
                    }
                    try {
                        maintenance_write_sql_dump($pdo, static function (string $chunk) use ($gz): void {
                            gzwrite($gz, $chunk);
                        });
                    } finally {
                        gzclose($gz);
                    }
                    if (function_exists('audit_log_event')) {
                        audit_log_event($pdo, 'admin.backup_downloaded', 'backup', null, $filename, [], ['kind' => 'database_gz']);
                    }
                    $size = (int)(@filesize($tmpPath) ?: 0);
                    maintenance_send_file_headers($filename, 'application/gzip', $size);
                    readfile($tmpPath);
                } finally {
                    @unlink($tmpPath);
                }
                exit;
            }

            if ($postAction === 'download_settings_json') {
                $filename = 'zhassahna_settings_' . date('Ymd_His') . '.json';
                $json = maintenance_export_settings_json($pdo, false);
                if (function_exists('audit_log_event')) {
                    audit_log_event($pdo, 'admin.backup_downloaded', 'backup', null, $filename, [], ['kind' => 'settings_json']);
                }
                maintenance_send_file_headers($filename, 'application/json; charset=utf-8', strlen($json));
                echo $json;
                exit;
            }

            if ($postAction === 'download_backup_file') {
                $name = basename(trim((string)($_POST['filename'] ?? '')));
                if ($name === '' || !preg_match('/^[A-Za-z0-9._-]+\.(?:sql|sql\.gz|json)$/', $name)) {
                    throw new InvalidArgumentException('Некорректное имя файла резервной копии.');
                }
                $full = maintenance_backups_dir() . DIRECTORY_SEPARATOR . $name;
                if (!is_file($full)) {
                    throw new RuntimeException('Файл резервной копии не найден.');
                }
                if (function_exists('audit_log_event')) {
                    audit_log_event($pdo, 'admin.backup_downloaded', 'backup', null, $name);
                }
                $size = (int)(@filesize($full) ?: 0);
                maintenance_send_file_headers($name, 'application/octet-stream', $size);
                readfile($full);
                exit;
            }

            $res = maintenance_execute_action($pdo, $postAction, $_POST);
            $flashSuccess = (string)($res['message'] ?? 'Операция выполнена.');
        } catch (Throwable $e) {
            if ($postAction === 'run_tests_ajax') {
                header('Content-Type: application/json; charset=utf-8');
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $flashError = $e->getMessage();
            error_log('[ADMIN MAINTENANCE] ' . $postAction . ': ' . $e->getMessage());
        }
    }
}

$overview = maintenance_collect_overview($pdo);
$initialTests = maintenance_run_all_tests($pdo, false);
$backups = maintenance_list_backups();
$counters = $overview['counters'];
$appRoot = rtrim(maintenance_root_dir(), DIRECTORY_SEPARATOR);

$testCounts = ['pass' => 0, 'warn' => 0, 'fail' => 0];
$testsByCategory = [];
foreach ($initialTests as $t) {
    $st = $t['status'];
    if (isset($testCounts[$st])) {
        $testCounts[$st]++;
    }
    $testsByCategory[$t['category']][] = $t;
}

$anomalyTotal = $counters['problem_bcc_orders']
    + $counters['expired_holds']
    + $counters['stale_pending_payments']
    + $counters['stale_occupancy']
    + $counters['past_open_schedules']
    + $counters['unsynced_refund_tickets']
    + $counters['orphan_pdfs_count'];

$maintenanceTasks = [
    [
        'action' => 'refresh_schedule_statuses',
        'title' => 'Обновить статусы расписания',
        'desc' => 'Переводит прошедшие сеансы (upcoming/active -> archive) так же, как cron_refresh_schedule_statuses.php.',
        'badge' => 'К обновлению: ' . $counters['past_open_schedules'],
        'badge_class' => $counters['past_open_schedules'] > 0 ? 'maint-pill--warn' : 'maint-pill--pass',
        'btn_text' => 'Обновить статусы',
        'btn_class' => 'btn-secondary',
        'confirm' => 'Обновить статусы всех прошедших сеансов в расписании?',
    ],
    [
        'action' => 'cleanup_expired_holds',
        'title' => 'Очистить просроченные ручные резервы',
        'desc' => 'Удаляет истёкшие ручные резервы в cash_holds (аналог cron_cleanup_holds.php), не затрагивая активные оплаты.',
        'badge' => 'Просрочено: ' . $counters['expired_holds'],
        'badge_class' => $counters['expired_holds'] > 0 ? 'maint-pill--warn' : 'maint-pill--pass',
        'btn_text' => 'Очистить резервы',
        'btn_class' => 'btn-secondary',
        'confirm' => 'Удалить все просроченные ручные резервы из cash_holds?',
    ],
    [
        'action' => 'cleanup_stale_pending_payments',
        'title' => 'Закрыть зависшие pending-платежи BCC',
        'desc' => 'Переводит payment_sessions в статусе pending старше 60 минут в failed и освобождает связанные холды мест.',
        'badge' => 'Зависших: ' . $counters['stale_pending_payments'],
        'badge_class' => $counters['stale_pending_payments'] > 0 ? 'maint-pill--warn' : 'maint-pill--pass',
        'btn_text' => 'Закрыть и освободить',
        'btn_class' => 'btn-secondary',
        'confirm' => 'Перевести зависшие pending-сеансы старше 60 минут в failed и освободить их холды?',
    ],
    [
        'action' => 'cleanup_stale_occupancy',
        'title' => 'Очистить лишние блокировки мест (seat_occupancy)',
        'desc' => 'Удаляет записи занятости мест по отменённым, возвращённым или уже удалённым билетам.',
        'badge' => 'Лишних: ' . $counters['stale_occupancy'],
        'badge_class' => $counters['stale_occupancy'] > 0 ? 'maint-pill--warn' : 'maint-pill--pass',
        'btn_text' => 'Освободить места',
        'btn_class' => 'btn-secondary',
        'confirm' => 'Удалить устаревшие записи seat_occupancy по отменённым/возвращённым билетам?',
    ],
    [
        'action' => 'sync_refunded_tickets_status',
        'title' => 'Синхронизировать статусы возвращённых билетов',
        'desc' => 'Выставляет status = cancelled для билетов, у которых refund_status = refunded, но статус остался issued/used.',
        'badge' => 'Расхождений: ' . $counters['unsynced_refund_tickets'],
        'badge_class' => $counters['unsynced_refund_tickets'] > 0 ? 'maint-pill--warn' : 'maint-pill--pass',
        'btn_text' => 'Синхронизировать',
        'btn_class' => 'btn-secondary',
        'confirm' => 'Перевести все билеты с refund_status=refunded в статус cancelled?',
    ],
    [
        'action' => 'cleanup_orphan_pdfs',
        'title' => 'Очистить лишние PDF-билеты',
        'desc' => 'Удаляет из uploads/tickets/ PDF-файлы отменённых, возвращённых и удалённых билетов.',
        'badge' => 'Файлов: ' . $counters['orphan_pdfs_count'] . ' (' . maintenance_format_bytes($counters['orphan_pdfs_bytes']) . ')',
        'badge_class' => $counters['orphan_pdfs_count'] > 0 ? 'maint-pill--warn' : 'maint-pill--pass',
        'btn_text' => 'Удалить лишние PDF',
        'btn_class' => 'btn-secondary',
        'confirm' => 'Удалить лишние/отменённые PDF-файлы из uploads/tickets/? Активные билеты не затрагиваются.',
    ],
    [
        'action' => 'cleanup_error_logs_retention',
        'title' => 'Очистить старые логи ошибок (error_logs)',
        'desc' => 'Удаляет записи старше срока хранения из Настроек (' . (int)$overview['error_retention_days'] . ' дн.), как cron_cleanup_error_logs.php.',
        'badge' => 'Старше срока: ' . $counters['old_error_logs'],
        'badge_class' => $counters['old_error_logs'] > 0 ? 'maint-pill--warn' : 'maint-pill--pass',
        'btn_text' => 'Очистить error_logs',
        'btn_class' => 'btn-secondary',
        'confirm' => 'Удалить записи error_logs старше ' . (int)$overview['error_retention_days'] . ' дней?',
    ],
    [
        'action' => 'cleanup_old_file_logs',
        'title' => 'Очистить старые .log файлы в logs/',
        'desc' => 'Удаляет файловые логи старше 30 дней в каталоге logs/ (защитный .htaccess сохраняется).',
        'badge' => 'Всего .log: ' . $overview['storage']['logs']['count'] . ' (' . maintenance_format_bytes($overview['storage']['logs']['bytes']) . ')',
        'badge_class' => 'maint-pill--neutral',
        'btn_text' => 'Очистить логи >30 дн.',
        'btn_class' => 'btn-secondary',
        'confirm' => 'Удалить .log файлы старше 30 дней из каталога logs/?',
    ],
    [
        'action' => 'optimize_tables',
        'title' => 'Оптимизировать таблицы БД (OPTIMIZE TABLE)',
        'desc' => 'Уплотняет индексы и освобождает фрагментированное место в рабочих таблицах tickets, payment_sessions, logs и др.',
        'badge' => 'Размер БД: ' . maintenance_format_bytes($overview['db']['total_bytes']),
        'badge_class' => 'maint-pill--neutral',
        'btn_text' => 'Оптимизировать БД',
        'btn_class' => 'btn-primary',
        'confirm' => 'Выполнить OPTIMIZE TABLE для основных таблиц базы данных?',
    ],
];

$use_sidebar = true;
$active_menu = 'maintenance';
$page_title_meta = 'Обслуживание системы';
$panel_title = 'Обслуживание системы';
$panel_subtitle = 'Автотесты, диагностика, резервные копии, очистка и контроль состояния кабинета';
$page_styles = ['/assets/css/maintenance.css'];

require __DIR__ . '/../includes/header.php';
require __DIR__ . '/../includes/panel.php';
?>

<div class="page container-full maint-page">
    <?php if ($flashSuccess !== ''): ?>
        <div class="card" style="margin-bottom:14px;padding:13px 16px;color:#166534;background:#f0fdf4;border:1px solid #bbf7d0;">
            <?= h($flashSuccess) ?>
        </div>
    <?php endif; ?>
    <?php if ($flashError !== ''): ?>
        <div class="card" style="margin-bottom:14px;padding:13px 16px;color:#991b1b;background:#fef2f2;border:1px solid #fecaca;">
            <?= h($flashError) ?>
        </div>
    <?php endif; ?>

    <nav class="maint-nav" aria-label="Разделы обслуживания">
        <a class="maint-nav__link" href="#maint-overview">Обзор</a>
        <a class="maint-nav__link" href="#maint-tests">Автотесты (<?= (int)$testCounts['pass'] ?> / <?= count($initialTests) ?>)</a>
        <a class="maint-nav__link" href="#maint-backups">Резервы (<?= count($backups) ?>)</a>
        <a class="maint-nav__link" href="#maint-actions">Очистка и обслуживание</a>
        <a class="maint-nav__link" href="#maint-db">Таблицы БД и Cron</a>
    </nav>

    <!-- 1. Обзор и быстрые действия -->
    <section id="maint-overview" class="maint-kpi-grid">
        <div class="card maint-kpi">
            <div>
                <div class="maint-kpi__label">Витрина и режим обслуживания</div>
                <div class="maint-kpi__value">
                    <span class="maint-pill <?= $overview['maintenance_enabled'] ? 'maint-pill--warn' : 'maint-pill--pass' ?>">
                        <?= $overview['maintenance_enabled'] ? 'Пауза включена' : 'Работает штатно' ?>
                    </span>
                </div>
                <div class="maint-kpi__meta" style="margin-top:8px;">
                    Окружение: <strong><?= h($overview['app_env']) ?></strong><br>
                    Проблемных заказов BCC: <strong><?= (int)$counters['problem_bcc_orders'] ?></strong>
                </div>
            </div>
            <div class="maint-kpi__actions">
                <form method="post" data-confirm-submit="<?= h($overview['maintenance_enabled'] ? 'Выключить режим обслуживания и открыть витрину для покупателей?' : 'Включить режим обслуживания на публичной витрине (афиша и покупка покажут заглушку)?') ?>">
                    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
                    <input type="hidden" name="action" value="toggle_maintenance_mode">
                    <button type="submit" class="btn btn-sm <?= $overview['maintenance_enabled'] ? 'btn-primary' : 'btn-secondary' ?>">
                        <?= $overview['maintenance_enabled'] ? 'Выключить паузу' : 'Включить паузу' ?>
                    </button>
                </form>
                <?php if ($counters['problem_bcc_orders'] > 0): ?>
                    <a class="btn btn-sm btn-danger" href="/admin/bcc_refunds.php">Возвраты BCC (<?= (int)$counters['problem_bcc_orders'] ?>)</a>
                <?php endif; ?>
            </div>
        </div>

        <div class="card maint-kpi">
            <div>
                <div class="maint-kpi__label">База данных</div>
                <div class="maint-kpi__value"><?= h(maintenance_format_bytes($overview['db']['total_bytes'])) ?></div>
                <div class="maint-kpi__meta" style="margin-top:8px;">
                    БД: <strong><?= h($overview['db']['name']) ?></strong><br>
                    Сервер: <?= h($overview['db']['version']) ?><br>
                    Таблиц: <strong><?= count($overview['db']['tables']) ?></strong> · Аномалий: <strong><?= (int)$anomalyTotal ?></strong>
                </div>
            </div>
            <div class="maint-kpi__actions">
                <a class="btn btn-sm btn-ghost" href="#maint-db">Размеры таблиц</a>
            </div>
        </div>

        <div class="card maint-kpi">
            <div>
                <div class="maint-kpi__label">Хранилище и файлы</div>
                <div class="maint-kpi__value"><?= h($overview['storage']['tickets_pdf']['count'] . ' PDF') ?></div>
                <div class="maint-kpi__meta" style="margin-top:8px;">
                    PDF билетов: <?= h(maintenance_format_bytes($overview['storage']['tickets_pdf']['bytes'])) ?><br>
                    Изображения: <?= (int)$overview['storage']['images']['count'] ?> (<?= h(maintenance_format_bytes($overview['storage']['images']['bytes'])) ?>)<br>
                    Свободно на диске: <strong><?= $overview['disk_free'] !== null ? h(maintenance_format_bytes($overview['disk_free'])) : '—' ?></strong>
                </div>
            </div>
            <div class="maint-kpi__actions">
                <a class="btn btn-sm btn-ghost" href="#maint-backups">Резервы (<?= count($backups) ?>)</a>
            </div>
        </div>

        <div class="card maint-kpi">
            <div>
                <div class="maint-kpi__label">PHP и OPcache</div>
                <div class="maint-kpi__value">PHP <?= h($overview['php_version']) ?></div>
                <div class="maint-kpi__meta" style="margin-top:8px;">
                    Память / время: <?= h($overview['memory_limit']) ?> / <?= h($overview['max_execution_time']) ?>с<br>
                    OPcache: <strong><?= $overview['opcache_enabled'] ? 'включён (' . maintenance_format_bytes($overview['opcache_memory_used']) . ')' : 'выключен' ?></strong><br>
                    <?php if (!$overview['opcache_enabled'] && !empty($overview['opcache_reason'])): ?>
                        <span style="color:var(--color-text-muted, #888);font-size:12px;">Причина: <?= h($overview['opcache_reason']) ?></span><br>
                    <?php endif; ?>
                    Время PHP: <?= h($overview['php_now']) ?>
                </div>
            </div>
            <div class="maint-kpi__actions">
                <form method="post" data-confirm-submit="Сбросить кэш байткода PHP OPcache?">
                    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
                    <input type="hidden" name="action" value="reset_opcache">
                    <button type="submit" class="btn btn-sm btn-secondary" <?= $overview['opcache_can_reset'] ? '' : 'disabled' ?>>Сбросить OPcache</button>
                </form>
            </div>
        </div>
    </section>

    <!-- 2. Автотесты и диагностика -->
    <section id="maint-tests" class="card maint-section">
        <div class="maint-section__header">
            <div>
                <h2 class="maint-section__title">Автотесты и самодиагностика</h2>
                <p class="maint-section__subtitle">Безопасные проверки PHP, безопасности, библиотек PDF/QR/XLSX, настроек BCC/Email и целостности БД без изменения рабочих данных</p>
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:8px;">
                <a class="btn btn-ghost btn-sm" href="/admin/email_test.php">Тест Email</a>
                <button type="button" id="runFullTestsBtn" class="btn btn-primary btn-sm">Запустить полный тест (включая сеть BCC)</button>
            </div>
        </div>

        <div id="maintTestsSummary" class="maint-test-summary">
            <span class="maint-pill maint-pill--pass">Пройдено: <?= (int)$testCounts['pass'] ?></span>
            <span class="maint-pill maint-pill--warn">Предупреждений: <?= (int)$testCounts['warn'] ?></span>
            <span class="maint-pill maint-pill--fail">Ошибок: <?= (int)$testCounts['fail'] ?></span>
            <span class="maint-pill maint-pill--neutral">Сетевой тест BCC выполняется по кнопке</span>
        </div>

        <div id="maintTestsContainer">
            <?php foreach ($testsByCategory as $catName => $catTests): ?>
                <div class="maint-test-group">
                    <h3 class="maint-test-group__title"><?= h($catName) ?></h3>
                    <div class="maint-table-wrap table-shell">
                        <table class="admin-table maint-table">
                            <thead>
                                <tr>
                                    <th style="width:32%;">Проверка</th>
                                    <th style="width:120px;">Статус</th>
                                    <th>Результат</th>
                                    <th style="width:110px;">Перейти</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($catTests as $t):
                                    $pillClass = $t['status'] === 'pass' ? 'maint-pill--pass' : ($t['status'] === 'warn' ? 'maint-pill--warn' : 'maint-pill--fail');
                                    $pillLabel = $t['status'] === 'pass' ? 'OK' : ($t['status'] === 'warn' ? 'Внимание' : 'Ошибка');
                                ?>
                                    <tr>
                                        <td><strong><?= h($t['name']) ?></strong></td>
                                        <td><span class="maint-pill <?= $pillClass ?>"><?= h($pillLabel) ?></span></td>
                                        <td style="text-align:left;"><?= h($t['detail']) ?></td>
                                        <td>
                                            <?php if ($t['link'] !== ''): ?>
                                                <a class="btn btn-ghost btn-xs" href="<?= h($t['link']) ?>">Открыть</a>
                                            <?php else: ?>
                                                —
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- 3. Резервное копирование -->
    <section id="maint-backups" class="card maint-section">
        <div class="maint-section__header">
            <div>
                <h2 class="maint-section__title">Резервное копирование (БД и настройки)</h2>
                <p class="maint-section__subtitle">Серверные копии сохраняются в защищённый каталог <code>backups/</code> (закрыт через <code>.htaccess</code> и <code>.gitignore</code>). При скачивании настроек JSON секретные ключи BCC маскируются.</p>
            </div>
        </div>

        <div class="maint-backup-buttons">
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
                <input type="hidden" name="action" value="download_db_sql">
                <button type="submit" class="btn btn-primary btn-sm">Скачать SQL-дамп БД (.sql)</button>
            </form>
            <?php if (function_exists('gzopen')): ?>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
                    <input type="hidden" name="action" value="download_db_gz">
                    <button type="submit" class="btn btn-secondary btn-sm">Скачать сжатый дамп (.sql.gz)</button>
                </form>
            <?php endif; ?>
            <form method="post" data-confirm-submit="Создать и сохранить резервную копию всей базы данных в каталог backups/ на сервере?">
                <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
                <input type="hidden" name="action" value="create_server_db_backup">
                <button type="submit" class="btn btn-secondary btn-sm">Сохранить бэкап БД на сервере</button>
            </form>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
                <input type="hidden" name="action" value="download_settings_json">
                <button type="submit" class="btn btn-ghost btn-sm">Скачать настройки и права (.json)</button>
            </form>
            <form method="post" data-confirm-submit="Сохранить резервный снимок настроек и матрицы прав в backups/ на сервере?">
                <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
                <input type="hidden" name="action" value="create_server_settings_backup">
                <button type="submit" class="btn btn-ghost btn-sm">Сохранить настройки на сервере</button>
            </form>
        </div>

        <div class="maint-table-wrap table-shell">
            <table class="admin-table maint-table">
                <thead>
                    <tr>
                        <th>Файл в backups/</th>
                        <th>Тип</th>
                        <th>Размер</th>
                        <th>Дата создания</th>
                        <th style="width:200px;">Действия</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($backups)): ?>
                        <tr><td colspan="5" style="text-align:center;color:#64748b;padding:24px;">Сохранённых резервных копий на сервере пока нет.</td></tr>
                    <?php else: foreach ($backups as $b): ?>
                        <tr>
                            <td><strong><?= h($b['name']) ?></strong></td>
                            <td><?= h($b['type']) ?></td>
                            <td><?= h(maintenance_format_bytes($b['bytes'])) ?></td>
                            <td><?= h(date('d.m.Y H:i:s', $b['mtime'])) ?></td>
                            <td>
                                <div style="display:flex;gap:6px;justify-content:center;">
                                    <form method="post" style="margin:0;">
                                        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
                                        <input type="hidden" name="action" value="download_backup_file">
                                        <input type="hidden" name="filename" value="<?= h($b['name']) ?>">
                                        <button type="submit" class="btn btn-ghost btn-xs">Скачать</button>
                                    </form>
                                    <form method="post" style="margin:0;" data-confirm-submit="<?= h('Удалить резервную копию ' . $b['name'] . ' с сервера?') ?>">
                                        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
                                        <input type="hidden" name="action" value="delete_backup">
                                        <input type="hidden" name="filename" value="<?= h($b['name']) ?>">
                                        <button type="submit" class="btn btn-danger btn-xs">Удалить</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- 4. Задачи обслуживания и очистки -->
    <section id="maint-actions" class="card maint-section">
        <div class="maint-section__header">
            <div>
                <h2 class="maint-section__title">Обслуживание и безопасная очистка</h2>
                <p class="maint-section__subtitle">Ручной запуск регламентных задач и устранение накопившихся временных данных; каждое действие записывается в журнал аудита</p>
            </div>
        </div>

        <div class="maint-actions-grid">
            <?php foreach ($maintenanceTasks as $task): ?>
                <div class="maint-action-card">
                    <div class="maint-action-card__top">
                        <div>
                            <h3 class="maint-action-card__title"><?= h($task['title']) ?></h3>
                            <p class="maint-action-card__desc"><?= h($task['desc']) ?></p>
                        </div>
                        <span class="maint-pill <?= h($task['badge_class']) ?>"><?= h($task['badge']) ?></span>
                    </div>
                    <div class="maint-action-card__footer">
                        <span></span>
                        <form method="post" data-confirm-submit="<?= h($task['confirm']) ?>">
                            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
                            <input type="hidden" name="action" value="<?= h($task['action']) ?>">
                            <button type="submit" class="btn btn-sm <?= h($task['btn_class']) ?>"><?= h($task['btn_text']) ?></button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- 5. Таблицы БД и Cron -->
    <section id="maint-db" class="card maint-section">
        <div class="maint-section__header">
            <div>
                <h2 class="maint-section__title">Таблицы базы данных и команды Cron</h2>
                <p class="maint-section__subtitle">Размеры таблиц в MariaDB/MySQL и готовые команды планировщика для Plesk/Linux</p>
            </div>
        </div>

        <div class="maint-cron-list" style="margin-bottom:18px;">
            <?php
            $cronJobs = [
                ['title' => 'Очистка просроченных ручных резервов (рекомендуется каждые 5 минут)', 'cmd' => '*/5 * * * * /usr/bin/php ' . $appRoot . '/tools/cron_cleanup_holds.php'],
                ['title' => 'Обновление статусов расписания (рекомендуется каждые 5–10 минут)', 'cmd' => '*/10 * * * * /usr/bin/php ' . $appRoot . '/tools/cron_refresh_schedule_statuses.php'],
                ['title' => 'Очистка старых error_logs по сроку хранения (раз в сутки в 03:30)', 'cmd' => '30 3 * * * /usr/bin/php ' . $appRoot . '/tools/cron_cleanup_error_logs.php'],
            ];
            foreach ($cronJobs as $job): ?>
                <div class="maint-cron-item">
                    <div style="flex:1 1 420px;min-width:0;">
                        <div class="maint-cron-item__title"><?= h($job['title']) ?></div>
                        <code><?= h($job['cmd']) ?></code>
                    </div>
                    <button type="button" class="btn btn-ghost btn-xs js-copy-cron" data-copy="<?= h($job['cmd']) ?>">Копировать</button>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="maint-table-wrap table-shell">
            <table class="admin-table maint-table">
                <thead>
                    <tr>
                        <th>Таблица</th>
                        <th>Движок</th>
                        <th>Строк (оценка)</th>
                        <th>Данные</th>
                        <th>Индексы</th>
                        <th>Всего</th>
                        <th>Свободно (Data_free)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($overview['db']['tables'] as $tbl): ?>
                        <tr>
                            <td><strong><?= h($tbl['name']) ?></strong></td>
                            <td><?= h($tbl['engine']) ?></td>
                            <td><?= number_format($tbl['rows'], 0, '.', ' ') ?></td>
                            <td><?= h(maintenance_format_bytes($tbl['data_bytes'])) ?></td>
                            <td><?= h(maintenance_format_bytes($tbl['index_bytes'])) ?></td>
                            <td><strong><?= h(maintenance_format_bytes($tbl['total_bytes'])) ?></strong></td>
                            <td><?= h(maintenance_format_bytes($tbl['free_bytes'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<script>
(function () {
    var runBtn = document.getElementById('runFullTestsBtn');
    var summaryEl = document.getElementById('maintTestsSummary');
    var containerEl = document.getElementById('maintTestsContainer');
    var csrfToken = <?= json_encode((string)($_SESSION['csrf_token'] ?? '')) ?>;

    function escapeHtml(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (char) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char];
        });
    }

    function renderTests(tests) {
        var counts = { pass: 0, warn: 0, fail: 0 };
        var groups = {};
        (tests || []).forEach(function (t) {
            if (counts[t.status] !== undefined) counts[t.status]++;
            if (!groups[t.category]) groups[t.category] = [];
            groups[t.category].push(t);
        });

        if (summaryEl) {
            summaryEl.innerHTML =
                '<span class="maint-pill maint-pill--pass">Пройдено: ' + counts.pass + '</span>' +
                '<span class="maint-pill maint-pill--warn">Предупреждений: ' + counts.warn + '</span>' +
                '<span class="maint-pill maint-pill--fail">Ошибок: ' + counts.fail + '</span>' +
                '<span class="maint-pill maint-pill--neutral">Обновлено: ' + escapeHtml(new Date().toLocaleTimeString('ru-RU')) + '</span>';
        }

        if (!containerEl) return;
        containerEl.innerHTML = Object.keys(groups).map(function (cat) {
            var rowsHtml = groups[cat].map(function (t) {
                var pillClass = t.status === 'pass' ? 'maint-pill--pass' : (t.status === 'warn' ? 'maint-pill--warn' : 'maint-pill--fail');
                var pillLabel = t.status === 'pass' ? 'OK' : (t.status === 'warn' ? 'Внимание' : 'Ошибка');
                var linkHtml = t.link ? '<a class="btn btn-ghost btn-xs" href="' + escapeHtml(t.link) + '">Открыть</a>' : '—';
                return '<tr>' +
                    '<td><strong>' + escapeHtml(t.name) + '</strong></td>' +
                    '<td><span class="maint-pill ' + pillClass + '">' + pillLabel + '</span></td>' +
                    '<td style="text-align:left;">' + escapeHtml(t.detail) + '</td>' +
                    '<td>' + linkHtml + '</td>' +
                    '</tr>';
            }).join('');

            return '<div class="maint-test-group">' +
                '<h3 class="maint-test-group__title">' + escapeHtml(cat) + '</h3>' +
                '<div class="maint-table-wrap table-shell">' +
                '<table class="admin-table maint-table">' +
                '<thead><tr><th style="width:32%;">Проверка</th><th style="width:120px;">Статус</th><th>Результат</th><th style="width:110px;">Перейти</th></tr></thead>' +
                '<tbody>' + rowsHtml + '</tbody>' +
                '</table></div></div>';
        }).join('');
    }

    if (runBtn) {
        runBtn.addEventListener('click', function () {
            var prevText = runBtn.textContent;
            runBtn.disabled = true;
            runBtn.textContent = 'Проверка...';

            var body = new URLSearchParams();
            body.set('action', 'run_tests_ajax');
            body.set('csrf_token', csrfToken);

            fetch('/admin/maintenance.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString()
            })
            .then(function (r) { return r.json(); })
            .then(function (payload) {
                if (!payload || !payload.success) {
                    throw new Error(payload && payload.message ? payload.message : 'Не удалось выполнить проверки');
                }
                renderTests(payload.tests || []);
                if (typeof window.showToast === 'function') {
                    window.showToast('Все автотесты выполнены.', 'success');
                }
            })
            .catch(function (err) {
                if (typeof window.showToast === 'function') {
                    window.showToast(err.message, 'error');
                }
            })
            .finally(function () {
                runBtn.disabled = false;
                runBtn.textContent = prevText;
            });
        });
    }

    Array.prototype.forEach.call(document.querySelectorAll('.js-copy-cron'), function (btn) {
        btn.addEventListener('click', function () {
            var text = btn.getAttribute('data-copy') || '';
            if (!text) return;
            if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
                navigator.clipboard.writeText(text).then(function () {
                    if (typeof window.showToast === 'function') {
                        window.showToast('Команда скопирована.', 'success');
                    }
                });
            }
        });
    });
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
