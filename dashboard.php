<?php
// Компактная рабочая панель кассира и администратора.
require_once __DIR__ . '/init.php';
require_once __DIR__ . '/includes/reporting.php';
 require_login();
 // Redirect scanner role to scanner page
 $userRole = strtolower(trim((string)($_SESSION['user']['role'] ?? '')));
 if ($userRole === 'scanner') {
     redirect('/scanner.php');
 }

$use_sidebar = true;
$active_menu = 'dashboard';
$page_title_meta = 'Панель';
$page_styles = ['/assets/css/reports.css?v=visual-performance-20260927-3'];
$page_scripts = ['/assets/js/report-drilldown.js?v=visual-performance-20260927-3'];

$todaySales = ['tickets' => 0, 'amount' => 0.0];
$todayRefunds = ['tickets' => 0, 'amount' => 0.0];
$todayDiscounts = 0.0;
$todaySalesSources = [
    'cash_cash' => ['label' => 'Наличные', 'tickets' => 0, 'amount' => 0.0, 'class' => 'reports-kpi--cash'],
    'cash_card' => ['label' => 'Картой', 'tickets' => 0, 'amount' => 0.0, 'class' => 'reports-kpi--card'],
    'online' => ['label' => 'Онлайн', 'tickets' => 0, 'amount' => 0.0, 'class' => 'reports-kpi--online'],
];
$todaySessions = [];
$dashboardError = '';

try {
    $todaySalesRow = db_fetch_one("SELECT COUNT(*) AS tickets,
            COALESCE(SUM(t.final_price), 0) AS amount,
            COALESCE(SUM(t.discount_amount), 0) AS discounts
        FROM tickets t
        WHERE DATE(t.purchased_at) = CURDATE()
            AND t.payment_status = 'paid'
            AND t.status <> 'cancelled'
            AND COALESCE(t.refund_status, 'none') NOT IN ('refunded')");
    $todaySales = [
        'tickets' => (int)($todaySalesRow['tickets'] ?? 0),
        'amount' => (float)($todaySalesRow['amount'] ?? 0),
    ];
    $todayDiscounts = (float)($todaySalesRow['discounts'] ?? 0);

    $todaySourceRows = db_fetch_all("SELECT
            t.final_price,
            t.channel,
            COALESCE(tx.payment_method, CASE WHEN t.channel IN ('web', 'mobile') THEN 'card' ELSE 'cash' END) AS payment_method
        FROM tickets t
        LEFT JOIN cash_transactions tx ON tx.id = t.payment_transaction_id
        WHERE DATE(t.purchased_at) = CURDATE()
            AND t.payment_status = 'paid'
            AND t.status <> 'cancelled'
            AND COALESCE(t.refund_status, 'none') NOT IN ('refunded')");
    foreach ($todaySourceRows as $sourceRow) {
        $sourceKey = reporting_source_key($sourceRow['payment_method'] ?? '', $sourceRow['channel'] ?? '');
        if (isset($todaySalesSources[$sourceKey])) {
            $todaySalesSources[$sourceKey]['tickets']++;
            $todaySalesSources[$sourceKey]['amount'] += (float)($sourceRow['final_price'] ?? 0);
        }
    }

    $todayRefundRow = db_fetch_one("SELECT COUNT(*) AS tickets, COALESCE(SUM(t.final_price), 0) AS amount
        FROM tickets t
        WHERE DATE(t.refund_at) = CURDATE()
            AND t.payment_status = 'paid'
            AND t.refund_status = 'refunded'");
    $todayRefunds = [
        'tickets' => (int)($todayRefundRow['tickets'] ?? 0),
        'amount' => (float)($todayRefundRow['amount'] ?? 0),
    ];
    if (!function_exists('reporting_fetch_orphan_refunds')) {
        require_once __DIR__ . '/includes/reporting.php';
    }
    foreach (reporting_fetch_orphan_refunds($pdo, ['today_only' => true]) as $orphanRefund) {
        $todayRefunds['tickets']++;
        $todayRefunds['amount'] += (float)($orphanRefund['refund_amount'] ?? 0);
    }

    $todaySessions = db_fetch_all("SELECT
            s.id,
            s.start_time,
            e.title AS event_title,
            h.name AS hall_name,
            COUNT(CASE WHEN t.payment_status = 'paid'
                AND t.status <> 'cancelled'
                AND COALESCE(t.refund_status, 'none') <> 'refunded' THEN 1 END) AS sold_tickets,
            COALESCE(SUM(CASE WHEN t.payment_status = 'paid'
                AND t.status <> 'cancelled'
                AND COALESCE(t.refund_status, 'none') <> 'refunded' THEN t.final_price ELSE 0 END), 0) AS sold_amount,
            COUNT(CASE WHEN t.refund_status = 'refunded' THEN 1 END) AS refund_tickets,
            COALESCE(SUM(CASE WHEN t.refund_status = 'refunded' THEN t.final_price ELSE 0 END), 0) AS refund_amount
        FROM schedules s
        LEFT JOIN events e ON e.id = s.event_id
        LEFT JOIN halls h ON h.id = s.hall_id
        LEFT JOIN tickets t ON t.schedule_id = s.id
            AND t.payment_status = 'paid'
            AND t.status <> 'cancelled'
        WHERE s.start_time >= NOW()
            AND s.start_time < DATE_ADD(NOW(), INTERVAL 14 DAY)
            AND s.status IN ('upcoming', 'active')
        GROUP BY s.id, s.start_time, e.title, h.name
        ORDER BY s.start_time ASC");
} catch (Throwable $e) {
    $dashboardError = 'Не удалось загрузить сводку за сегодня.';
}

require __DIR__ . '/includes/header.php';
?>

<div class="reports-page page container-full">
    <?php if ($dashboardError !== ''): ?>
        <div class="card reports-alert reports-alert--danger"><?= h($dashboardError) ?></div>
    <?php endif; ?>

    <div class="reports-toolbar card dashboard-toolbar">
        <div class="reports-toolbar__intro">
            <div class="reports-eyebrow">Рабочий день</div>
            <h3>Сегодня, <?= h(reporting_format_date(date('Y-m-d'))) ?></h3>
            <p>Основные показатели кассы и сеансы на ближайшие 14 дней.</p>
        </div>
        <div class="dashboard-actions">
            <a class="btn btn-primary" href="/cash/index.php">Открыть кассу</a>
            <a class="btn btn-secondary" href="/reports/sales.php?date_from=<?= h(date('Y-m-d')) ?>&date_to=<?= h(date('Y-m-d')) ?>">Отчёт за сегодня</a>
        </div>
    </div>

    <div class="reports-kpi-grid dashboard-kpi-grid">
        <div class="card reports-kpi reports-kpi--accent">
            <span>Продано сегодня</span>
            <strong><?= number_format($todaySales['tickets'], 0, '.', ' ') ?></strong>
            <small>билетов</small>
        </div>
        <div class="card reports-kpi reports-kpi--success">
            <span>Выручка сегодня</span>
            <strong><?= number_format($todaySales['amount'], 2, '.', ' ') ?> <em>тг</em></strong>
            <small>после скидок</small>
        </div>
        <div class="card reports-kpi reports-kpi--discount">
            <span>Скидки сегодня</span>
            <strong>-<?= number_format($todayDiscounts, 2, '.', ' ') ?> <em>тг</em></strong>
            <small>за выбранные продажи</small>
        </div>
        <div class="card reports-kpi reports-kpi--dark">
            <span>Возвраты сегодня</span>
            <strong><?= number_format($todayRefunds['amount'], 2, '.', ' ') ?> <em>тг</em></strong>
            <small><?= number_format($todayRefunds['tickets'], 0, '.', ' ') ?> билетов</small>
        </div>
        <div class="card reports-kpi">
            <span>Чистый итог</span>
            <strong><?= number_format(max(0.0, $todaySales['amount'] - $todayRefunds['amount']), 2, '.', ' ') ?> <em>тг</em></strong>
            <small>продажи минус возвраты</small>
        </div>
        <?php foreach ($todaySalesSources as $source): ?>
            <div class="card reports-kpi <?= h($source['class']) ?>">
                <span><?= h($source['label']) ?></span>
                <strong><?= number_format((float)$source['amount'], 2, '.', ' ') ?> <em>тг</em></strong>
                <small><?= number_format((float)$source['tickets'], 0, '.', ' ') ?> билетов</small>
            </div>
        <?php endforeach; ?>
    </div>

    <section class="card reports-section reports-section--wide">
        <div class="reports-section__head">
            <div>
                <h3>Ближайшие сеансы</h3>
                <p>Продажи сгруппированы по спектаклю и времени сеанса. Excel выгружается отдельно по каждому сеансу.</p>
            </div>
        </div>
        <div class="reports-table-wrap">
            <table class="admin-table table--compact reports-table reports-table--wide">
                <thead>
                    <tr>
                        <th>Дата и время</th>
                        <th>Спектакль</th>
                        <th>Зал</th>
                        <th>Продано</th>
                        <th>Выручка</th>
                        <th>Возвраты</th>
                        <th>Действие</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$todaySessions): ?>
                        <tr><td colspan="7" class="reports-empty">На ближайшие 14 дней сеансов нет.</td></tr>
                    <?php else: foreach ($todaySessions as $session): ?>
                        <tr class="reports-session-row" data-report-url="/reports/performance.php?session_id=<?= (int)$session['id'] ?>" tabindex="0" role="link">
                            <td><?= h(reporting_format_date($session['start_time'], true)) ?></td>
                            <td><a class="reports-performance-link" href="/reports/performance.php?session_id=<?= (int)$session['id'] ?>"><strong><?= h($session['event_title'] ?? 'Без названия') ?></strong></a></td>
                            <td><?= h($session['hall_name'] ?? '—') ?></td>
                            <td><?= number_format((int)$session['sold_tickets'], 0, '.', ' ') ?></td>
                            <td><?= number_format((float)$session['sold_amount'], 2, '.', ' ') ?> тг</td>
                            <td><?= number_format((float)$session['refund_amount'], 2, '.', ' ') ?> тг</td>
                            <td>
                                <div class="dashboard-row-actions">
                                    <a class="btn btn-ghost btn-sm" href="/cash/sell.php?session_id=<?= (int)$session['id'] ?>">Касса</a>
                                    <a class="btn btn-secondary btn-sm" href="/reports/session_export_excel.php?session_id=<?= (int)$session['id'] ?>">Excel</a>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
