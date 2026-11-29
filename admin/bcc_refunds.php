<?php
require_once __DIR__ . '/../init.php';
require_once __DIR__ . '/../includes/reporting.php';
require_once __DIR__ . '/../includes/payment/bcc_refund.php';

require_login();

if (!is_admin()) {
    http_response_code(403);
    exit('Доступ запрещён.');
}

$use_sidebar = true;
$active_menu = 'bcc_refunds';
$page_title_meta = 'Возвраты BCC';
$panel_title = 'Возвраты BCC по заказам';
$panel_subtitle = 'Возврат оплаченных онлайн-заказов через API BCC (включая отменённые и удалённые сеансы)';
$page_styles = ['/assets/css/refunds.css'];

$scope = trim((string)($_GET['scope'] ?? 'problem'));
if (!in_array($scope, ['problem', 'unrefunded', 'all'], true)) {
    $scope = 'problem';
}
$scheduleFilter = max(0, (int)($_GET['schedule_id'] ?? 0));
$searchQuery = trim((string)($_GET['q'] ?? ''));

$runResults = [];
$runSummary = null;
$formError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['action'] ?? '') === 'run_refunds') {
    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        $formError = 'Сессия истекла или неверный CSRF-токен. Обновите страницу и повторите.';
    } else {
        $selectedOrders = isset($_POST['orders']) && is_array($_POST['orders']) ? $_POST['orders'] : [];
        $manualRaw = trim((string)($_POST['manual_orders'] ?? ''));
        $manualOrders = $manualRaw !== '' ? (preg_split('/[\s,;]+/', $manualRaw) ?: []) : [];

        $orderQueue = [];
        foreach (array_merge($selectedOrders, $manualOrders) as $rawOrder) {
            $orderNum = trim((string)$rawOrder);
            if ($orderNum !== '' && !isset($orderQueue[$orderNum])) {
                $orderQueue[$orderNum] = $orderNum;
            }
        }

        if (empty($orderQueue)) {
            $formError = 'Выберите хотя бы один заказ в таблице или укажите номера заказов вручную.';
        } else {
            $runSummary = [
                'total' => count($orderQueue),
                'refunded' => 0,
                'processing' => 0,
                'skipped' => 0,
                'failed' => 0,
                'refunded_amount_cents' => 0,
            ];

            $sessionLookupStmt = $pdo->prepare(
                "SELECT ps.*, COALESCE(e.title, '') AS event_title, s.start_time AS schedule_start, s.status AS schedule_status
                 FROM payment_sessions ps
                 LEFT JOIN schedules s ON s.id = ps.session_id
                 LEFT JOIN events e ON e.id = COALESCE(s.event_id, ps.event_id)
                 WHERE ps.order_number = :order_number
                 LIMIT 1"
            );
            $ticketsBySessionStmt = $pdo->prepare(
                'SELECT id, ticket_uid, final_price, refund_status, status
                 FROM tickets
                 WHERE payment_session_id = :payment_session_id
                 ORDER BY id ASC'
            );

            foreach ($orderQueue as $orderNumber) {
                $sessionLookupStmt->execute([':order_number' => $orderNumber]);
                $sessionRow = $sessionLookupStmt->fetch(PDO::FETCH_ASSOC);

                if (!$sessionRow) {
                    $runSummary['failed']++;
                    $runResults[] = [
                        'order_number' => $orderNumber,
                        'customer' => '—',
                        'event_title' => '—',
                        'amount_cents' => 0,
                        'state' => 'failed',
                        'message' => 'Заказ с таким номером не найден в payment_sessions.',
                        'action_code' => '',
                        'rc' => '',
                        'rrn' => '',
                    ];
                    continue;
                }

                $amountCents = (int)($sessionRow['amount_cents'] ?? 0);
                $customerLabel = trim((string)($sessionRow['customer_name'] ?? ''));
                if (!empty($sessionRow['customer_email'])) {
                    $customerLabel = ($customerLabel !== '' ? $customerLabel . ' ' : '') . '(' . $sessionRow['customer_email'] . ')';
                }
                if ($customerLabel === '') {
                    $customerLabel = (string)($sessionRow['customer_phone'] ?? '—');
                }
                $eventLabel = trim((string)($sessionRow['event_title'] ?? ''));
                if ((int)($sessionRow['session_id'] ?? 0) > 0) {
                    $eventLabel = ($eventLabel !== '' ? $eventLabel : 'Сеанс') . ' #' . (int)$sessionRow['session_id'];
                }

                if ((string)($sessionRow['provider'] ?? '') !== 'bcc') {
                    $runSummary['skipped']++;
                    $runResults[] = [
                        'order_number' => $orderNumber,
                        'customer' => $customerLabel,
                        'event_title' => $eventLabel ?: '—',
                        'amount_cents' => $amountCents,
                        'state' => 'skipped',
                        'message' => 'Провайдер заказа не BCC (' . (string)($sessionRow['provider'] ?? '—') . ').',
                        'action_code' => '',
                        'rc' => '',
                        'rrn' => '',
                    ];
                    continue;
                }

                if ((string)($sessionRow['status'] ?? '') !== 'paid') {
                    $runSummary['skipped']++;
                    $runResults[] = [
                        'order_number' => $orderNumber,
                        'customer' => $customerLabel,
                        'event_title' => $eventLabel ?: '—',
                        'amount_cents' => $amountCents,
                        'state' => 'skipped',
                        'message' => 'Заказ не в статусе paid (текущий статус: ' . (string)($sessionRow['status'] ?? '—') . ').',
                        'action_code' => '',
                        'rc' => '',
                        'rrn' => '',
                    ];
                    continue;
                }

                $ticketsBySessionStmt->execute([':payment_session_id' => (int)$sessionRow['id']]);
                $tickets = $ticketsBySessionStmt->fetchAll(PDO::FETCH_ASSOC);
                $ticketStatuses = array_column($tickets, 'refund_status');

                if (bcc_order_refund_exists($pdo, $sessionRow, $tickets)) {
                    $runSummary['skipped']++;
                    $runResults[] = [
                        'order_number' => $orderNumber,
                        'customer' => $customerLabel,
                        'event_title' => $eventLabel ?: '—',
                        'amount_cents' => $amountCents,
                        'state' => 'skipped',
                        'message' => 'Возврат по этому заказу уже выполнен или находится в обработке.',
                        'action_code' => '',
                        'rc' => '',
                        'rrn' => '',
                    ];
                    continue;
                }

                if (in_array('refunded', $ticketStatuses, true)) {
                    $runSummary['skipped']++;
                    $runResults[] = [
                        'order_number' => $orderNumber,
                        'customer' => $customerLabel,
                        'event_title' => $eventLabel ?: '—',
                        'amount_cents' => $amountCents,
                        'state' => 'skipped',
                        'message' => 'В заказе уже есть возвращённые билеты; требуется ручная проверка.',
                        'action_code' => '',
                        'rc' => '',
                        'rrn' => '',
                    ];
                    continue;
                }

                $originalResponse = json_decode((string)($sessionRow['provider_response'] ?? ''), true);
                if (!is_array($originalResponse)) {
                    $originalResponse = [];
                }

                try {
                    $refund = bcc_process_refund_request(
                        $pdo,
                        $sessionRow,
                        $tickets,
                        $originalResponse,
                        'admin_bcc_order_refund'
                    );
                    $state = (string)($refund['state'] ?? 'rejected');
                    $resp = is_array($refund['response'] ?? null) ? $refund['response'] : [];
                    if ($state === 'refunded') {
                        $runSummary['refunded']++;
                        $runSummary['refunded_amount_cents'] += $amountCents;
                    } elseif ($state === 'processing') {
                        $runSummary['processing']++;
                    } else {
                        $runSummary['failed']++;
                    }
                    $runResults[] = [
                        'order_number' => $orderNumber,
                        'customer' => $customerLabel,
                        'event_title' => $eventLabel ?: '—',
                        'amount_cents' => $amountCents,
                        'state' => $state,
                        'message' => (string)($refund['message'] ?? ''),
                        'action_code' => (string)($resp['ACTION'] ?? ''),
                        'rc' => (string)($resp['RC'] ?? ''),
                        'rrn' => (string)($resp['RRN'] ?? ($originalResponse['RRN'] ?? '')),
                    ];
                } catch (Throwable $exception) {
                    $runSummary['failed']++;
                    error_log('[ADMIN BCC REFUND] Order ' . $orderNumber . ': ' . $exception->getMessage());
                    $runResults[] = [
                        'order_number' => $orderNumber,
                        'customer' => $customerLabel,
                        'event_title' => $eventLabel ?: '—',
                        'amount_cents' => $amountCents,
                        'state' => 'failed',
                        'message' => $exception->getMessage(),
                        'action_code' => '',
                        'rc' => '',
                        'rrn' => (string)($originalResponse['RRN'] ?? ''),
                    ];
                }
            }

            if (function_exists('audit_log_event')) {
                audit_log_event($pdo, 'admin.bcc_bulk_refund', 'payment_session', null, 'Массовый возврат BCC', [], [
                    'orders' => array_values($orderQueue),
                    'summary' => $runSummary,
                ]);
            }
        }
    }
}

$orders = [];
$loadError = '';
try {
    $conditions = ["ps.provider = 'bcc'", "ps.status = 'paid'"];
    $params = [];

    if ($scheduleFilter > 0) {
        $conditions[] = 'ps.session_id = :schedule_id';
        $params[':schedule_id'] = $scheduleFilter;
    }
    if ($searchQuery !== '') {
        $conditions[] = '(ps.order_number LIKE :q OR ps.customer_email LIKE :q OR ps.customer_name LIKE :q OR ps.customer_phone LIKE :q OR e.title LIKE :q)';
        $params[':q'] = '%' . $searchQuery . '%';
    }
    if ($scope === 'problem') {
        $conditions[] = "(s.id IS NULL OR s.status = 'cancelled')";
    }

    $whereSql = implode(' AND ', $conditions);
    $sql = "SELECT ps.id, ps.session_id, ps.event_id, ps.order_number, ps.merch_rn_id,
                   ps.amount_cents, ps.currency, ps.provider_response, ps.customer_name,
                   ps.customer_phone, ps.customer_email, ps.seats_payload, ps.ticket_uids,
                   ps.created_at,
                   s.id AS existing_schedule_id, s.start_time AS schedule_start, s.status AS schedule_status,
                   COALESCE(e.title, '') AS event_title
            FROM payment_sessions ps
            LEFT JOIN schedules s ON s.id = ps.session_id
            LEFT JOIN events e ON e.id = COALESCE(s.event_id, ps.event_id)
            WHERE {$whereSql}
            ORDER BY ps.id DESC
            LIMIT 300";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rawOrders = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($rawOrders)) {
        $psIds = array_map(static fn($r) => (int)$r['id'], $rawOrders);
        $ph = implode(',', array_fill(0, count($psIds), '?'));
        $tStmt = $pdo->prepare(
            "SELECT payment_session_id,
                    COUNT(*) AS total_tickets,
                    SUM(CASE WHEN refund_status = 'refunded' THEN 1 ELSE 0 END) AS refunded_tickets,
                    SUM(CASE WHEN refund_status = 'requested' THEN 1 ELSE 0 END) AS requested_tickets
             FROM tickets
             WHERE payment_session_id IN ($ph)
             GROUP BY payment_session_id"
        );
        $tStmt->execute($psIds);
        $ticketStats = [];
        while ($tRow = $tStmt->fetch(PDO::FETCH_ASSOC)) {
            $ticketStats[(int)$tRow['payment_session_id']] = $tRow;
        }

        $sessionIds = array_values(array_unique(array_filter(array_map(static fn($r) => (int)$r['session_id'], $rawOrders), static fn($id) => $id > 0)));
        $refundedOrderNumbers = [];
        if (!empty($sessionIds)) {
            $sph = implode(',', array_fill(0, count($sessionIds), '?'));
            $refundTxStmt = $pdo->prepare(
                "SELECT session_id, payload
                 FROM cash_transactions
                 WHERE type = 'refund'
                   AND session_id IN ($sph)"
            );
            $refundTxStmt->execute($sessionIds);
            while ($txRow = $refundTxStmt->fetch(PDO::FETCH_ASSOC)) {
                $txPayload = json_decode((string)($txRow['payload'] ?? ''), true);
                if (is_array($txPayload)) {
                    $txOrder = trim((string)($txPayload['ORDER'] ?? $txPayload['order'] ?? ''));
                    if ($txOrder !== '') {
                        $refundedOrderNumbers[$txOrder] = true;
                    }
                }
            }
        }

        foreach ($rawOrders as $row) {
            $psId = (int)$row['id'];
            $orderNum = (string)$row['order_number'];
            $stats = $ticketStats[$psId] ?? null;
            $totalTicketsInDb = $stats ? (int)$stats['total_tickets'] : 0;
            $refundedInDb = $stats ? (int)$stats['refunded_tickets'] : 0;
            $requestedInDb = $stats ? (int)$stats['requested_tickets'] : 0;

            $seatsArr = json_decode((string)($row['seats_payload'] ?? '[]'), true);
            $expectedTickets = is_array($seatsArr) ? count($seatsArr) : 0;
            if ($expectedTickets === 0) {
                $uidArr = json_decode((string)($row['ticket_uids'] ?? '[]'), true);
                $expectedTickets = is_array($uidArr) ? count($uidArr) : 0;
            }

            $refundState = 'pending';
            if (isset($refundedOrderNumbers[$orderNum]) || ($totalTicketsInDb > 0 && $refundedInDb === $totalTicketsInDb)) {
                $refundState = 'refunded';
            } elseif ($requestedInDb > 0) {
                $refundState = 'processing';
            } elseif ($refundedInDb > 0) {
                $refundState = 'partial';
            }

            if ($scope !== 'all' && $refundState === 'refunded') {
                continue;
            }

            $provResp = json_decode((string)($row['provider_response'] ?? ''), true);
            if (!is_array($provResp)) {
                $provResp = [];
            }
            $rrn = trim((string)($provResp['RRN'] ?? ''));
            $intRef = trim((string)($provResp['INT_REF'] ?? ''));

            $row['total_tickets_in_db'] = $totalTicketsInDb;
            $row['expected_tickets'] = $expectedTickets;
            $row['refund_state'] = $refundState;
            $row['rrn'] = $rrn;
            $row['int_ref'] = $intRef;
            $row['can_refund'] = ($refundState === 'pending' && $rrn !== '' && $intRef !== '' && (int)$row['amount_cents'] > 0);
            $orders[] = $row;
        }
    }
} catch (Throwable $e) {
    $loadError = 'Не удалось загрузить заказы BCC: ' . $e->getMessage();
    error_log('[ADMIN BCC REFUNDS] ' . $e->getMessage());
}
?>

<?php require __DIR__ . '/../includes/header.php'; ?>
<?php require __DIR__ . '/../includes/panel.php'; ?>

<div class="page container-full refunds-page">
    <?php if ($formError !== ''): ?>
        <div class="card alert alert--danger" style="margin-bottom:14px;padding:14px 16px;color:#991b1b;background:#fef2f2;border:1px solid #fecaca;">
            <?= h($formError) ?>
        </div>
    <?php endif; ?>

    <?php if ($runSummary !== null): ?>
        <div class="card" style="margin-bottom:16px;padding:16px;">
            <h3 style="margin:0 0 10px;font-size:16px;">Отчёт по выполненному запуску возвратов BCC</h3>
            <div style="display:flex;flex-wrap:wrap;gap:14px;margin-bottom:12px;font-size:13px;color:#334155;">
                <span>Всего в запуске: <strong><?= (int)$runSummary['total'] ?></strong></span>
                <span style="color:#166534;">Подтверждено банком: <strong><?= (int)$runSummary['refunded'] ?></strong> (<?= number_format($runSummary['refunded_amount_cents'] / 100, 2, '.', ' ') ?> тг)</span>
                <span style="color:#92400e;">В обработке: <strong><?= (int)$runSummary['processing'] ?></strong></span>
                <span style="color:#475569;">Пропущено: <strong><?= (int)$runSummary['skipped'] ?></strong></span>
                <span style="color:#991b1b;">Ошибок: <strong><?= (int)$runSummary['failed'] ?></strong></span>
            </div>
            <div class="table-shell" style="overflow-x:auto;">
                <table class="admin-table">
                    <thead>
                        <tr>
                            <th>Заказ</th>
                            <th>Сеанс / спектакль</th>
                            <th>Покупатель</th>
                            <th>Сумма</th>
                            <th>Статус</th>
                            <th>Код BCC (ACTION / RC / RRN)</th>
                            <th>Сообщение</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($runResults as $res):
                            $resBadgeClass = $res['state'] === 'refunded'
                                ? 'is-success'
                                : ($res['state'] === 'processing' || $res['state'] === 'skipped' ? 'is-pending' : 'is-danger');
                            $resLabels = [
                                'refunded' => 'Возвращён',
                                'processing' => 'В обработке',
                                'skipped' => 'Пропущен',
                                'failed' => 'Ошибка',
                                'rejected' => 'Отклонён',
                            ];
                            $bccCodes = array_filter([
                                $res['action_code'] !== '' ? 'ACTION=' . $res['action_code'] : '',
                                $res['rc'] !== '' ? 'RC=' . $res['rc'] : '',
                                $res['rrn'] !== '' ? 'RRN=' . $res['rrn'] : '',
                            ]);
                        ?>
                            <tr>
                                <td><strong><?= h($res['order_number']) ?></strong></td>
                                <td><?= h($res['event_title']) ?></td>
                                <td><?= h($res['customer']) ?></td>
                                <td><?= number_format($res['amount_cents'] / 100, 2, '.', ' ') ?> тг</td>
                                <td><span class="refunds-status <?= $resBadgeClass ?>"><?= h($resLabels[$res['state']] ?? $res['state']) ?></span></td>
                                <td><?= h($bccCodes ? implode(', ', $bccCodes) : '—') ?></td>
                                <td style="text-align:left;"><?= h($res['message']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

    <div class="card refunds-filters">
        <form method="get" class="refunds-filters__form">
            <div>
                <label for="bcc-scope">Режим выборки</label>
                <select id="bcc-scope" name="scope" class="form-control">
                    <option value="problem" <?= $scope === 'problem' ? 'selected' : '' ?>>Проблемные (сеанс удалён / отменён, без возврата)</option>
                    <option value="unrefunded" <?= $scope === 'unrefunded' ? 'selected' : '' ?>>Все оплаченные без возврата</option>
                    <option value="all" <?= $scope === 'all' ? 'selected' : '' ?>>Все оплаченные заказы BCC</option>
                </select>
            </div>
            <div>
                <label for="bcc-schedule-id">ID сеанса (schedule)</label>
                <input id="bcc-schedule-id" type="number" min="1" name="schedule_id" class="form-control" value="<?= $scheduleFilter > 0 ? (int)$scheduleFilter : '' ?>" placeholder="Например: 114">
            </div>
            <div>
                <label for="bcc-search">Поиск (заказ, клиент, спектакль)</label>
                <input id="bcc-search" type="search" name="q" class="form-control" value="<?= h($searchQuery) ?>" placeholder="Номер заказа, email, название">
            </div>
            <div class="refunds-filters__actions">
                <a class="btn btn-ghost" href="/admin/bcc_refunds.php">Сбросить</a>
                <button class="btn btn-primary" type="submit">Показать</button>
            </div>
        </form>
    </div>

    <?php if ($loadError !== ''): ?>
        <div class="card alert alert--danger" style="padding:14px 16px;color:#991b1b;background:#fef2f2;border:1px solid #fecaca;">
            <?= h($loadError) ?>
        </div>
    <?php else: ?>
        <form id="adminBccRefundForm" method="post">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
            <input type="hidden" name="action" value="run_refunds">

            <div class="card" style="margin-bottom:14px;padding:16px;">
                <div style="display:flex;flex-wrap:wrap;gap:14px;align-items:flex-end;justify-content:space-between;">
                    <div style="flex:1 1 360px;">
                        <label for="manual_orders" style="display:block;margin-bottom:5px;color:#52647e;font-size:12px;font-weight:600;">
                            Номера заказов вручную (необязательно — через запятую или с новой строки)
                        </label>
                        <textarea id="manual_orders" name="manual_orders" rows="2" class="form-control" style="min-height:56px;" placeholder="202611131334187869, 202611131543592882..."></textarea>
                    </div>
                    <div style="display:flex;flex-direction:column;align-items:flex-end;gap:8px;">
                        <div id="bccSelectedSummary" style="font-size:13px;color:#475569;">
                            Выбрано в таблице: <strong>0</strong> (0.00 тг)
                        </div>
                        <button type="submit" id="runBccRefundsBtn" class="btn btn-danger">
                            Выполнить возврат через BCC
                        </button>
                    </div>
                </div>
            </div>

            <div class="refunds-summary">Найдено заказов: <strong><?= count($orders) ?></strong></div>
            <div class="card table-shell refunds-table-wrap">
                <table class="admin-table refunds-table">
                    <thead>
                        <tr>
                            <th style="width:40px;"><input type="checkbox" id="bccSelectAll" aria-label="Выбрать все доступные"></th>
                            <th>Заказ / дата оплаты</th>
                            <th>Спектакль / сеанс</th>
                            <th>Покупатель</th>
                            <th>Билеты</th>
                            <th>Сумма</th>
                            <th>Банковские реквизиты</th>
                            <th>Статус возврата</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($orders)): ?>
                            <tr><td colspan="8" class="refunds-empty">Подходящих заказов BCC не найдено.</td></tr>
                        <?php else: foreach ($orders as $order):
                            $isDeletedSchedule = empty($order['existing_schedule_id']);
                            $isCancelledSchedule = !$isDeletedSchedule && (string)$order['schedule_status'] === 'cancelled';
                            $scheduleStateText = $isDeletedSchedule
                                ? 'Сеанс удалён'
                                : ($isCancelledSchedule ? 'Сеанс отменён' : 'Статус: ' . (string)$order['schedule_status']);
                            $scheduleBadgeClass = $isDeletedSchedule || $isCancelledSchedule ? 'is-danger' : 'is-pending';
                            $refundStateLabels = [
                                'pending' => ['Не возвращён', 'is-danger'],
                                'processing' => ['Ожидает ответа', 'is-pending'],
                                'partial' => ['Частичный возврат', 'is-pending'],
                                'refunded' => ['Возвращён', 'is-success'],
                            ];
                            [$stateLabel, $stateClass] = $refundStateLabels[$order['refund_state']] ?? [$order['refund_state'], 'is-pending'];
                            $ticketsLabel = (int)$order['total_tickets_in_db'] > 0
                                ? ((int)$order['total_tickets_in_db'] . ' шт. в tickets')
                                : ('Удалены (было ' . (int)$order['expected_tickets'] . ' шт.)');
                        ?>
                            <tr>
                                <td>
                                    <input
                                        type="checkbox"
                                        class="bcc-order-checkbox"
                                        name="orders[]"
                                        value="<?= h($order['order_number']) ?>"
                                        data-amount-cents="<?= (int)$order['amount_cents'] ?>"
                                        <?= $order['can_refund'] ? '' : 'disabled' ?>
                                    >
                                </td>
                                <td>
                                    <strong><?= h($order['order_number']) ?></strong>
                                    <small><?= h(reporting_format_date($order['created_at'], true)) ?></small>
                                </td>
                                <td>
                                    <?= h(($order['event_title'] !== '' ? $order['event_title'] : 'Мероприятие') . ' (#' . (int)$order['session_id'] . ')') ?>
                                    <small>
                                        <span class="refunds-status <?= $scheduleBadgeClass ?>"><?= h($scheduleStateText) ?></span>
                                        <?= !empty($order['schedule_start']) ? ' · ' . h(reporting_format_date($order['schedule_start'], true)) : '' ?>
                                    </small>
                                </td>
                                <td>
                                    <?= h($order['customer_name'] ?: '—') ?>
                                    <small><?= h(trim(($order['customer_email'] ?: '') . ($order['customer_phone'] ? ' · ' . $order['customer_phone'] : ''))) ?></small>
                                </td>
                                <td><?= h($ticketsLabel) ?></td>
                                <td><strong><?= number_format((int)$order['amount_cents'] / 100, 2, '.', ' ') ?> тг</strong></td>
                                <td>
                                    <?= $order['rrn'] !== '' ? 'RRN: ' . h($order['rrn']) : 'RRN: —' ?>
                                    <small><?= $order['int_ref'] !== '' ? 'INT_REF: ' . h($order['int_ref']) : 'INT_REF: —' ?></small>
                                </td>
                                <td><span class="refunds-status <?= $stateClass ?>"><?= h($stateLabel) ?></span></td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </form>
    <?php endif; ?>
</div>

<script>
(function () {
    var form = document.getElementById('adminBccRefundForm');
    if (!form) return;

    var selectAll = document.getElementById('bccSelectAll');
    var checkboxes = Array.prototype.slice.call(form.querySelectorAll('.bcc-order-checkbox'));
    var summaryEl = document.getElementById('bccSelectedSummary');
    var manualInput = document.getElementById('manual_orders');

    function updateSummary() {
        var count = 0;
        var amountCents = 0;
        checkboxes.forEach(function (cb) {
            if (!cb.disabled && cb.checked) {
                count++;
                amountCents += Number(cb.getAttribute('data-amount-cents') || 0);
            }
        });
        if (summaryEl) {
            summaryEl.innerHTML = 'Выбрано в таблице: <strong>' + count + '</strong> (' + (amountCents / 100).toLocaleString('ru-RU', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' тг)';
        }
    }

    if (selectAll) {
        selectAll.addEventListener('change', function () {
            checkboxes.forEach(function (cb) {
                if (!cb.disabled) cb.checked = selectAll.checked;
            });
            updateSummary();
        });
    }

    checkboxes.forEach(function (cb) {
        cb.addEventListener('change', updateSummary);
    });

    form.addEventListener('submit', function (event) {
        var checkedCount = checkboxes.filter(function (cb) { return !cb.disabled && cb.checked; }).length;
        var manualText = manualInput ? manualInput.value.trim() : '';
        if (checkedCount === 0 && manualText === '') {
            event.preventDefault();
            if (typeof window.showToast === 'function') {
                window.showToast('Выберите заказы в таблице или введите номера заказов вручную.', 'error');
            } else {
                alert('Выберите заказы в таблице или введите номера заказов вручную.');
            }
            return;
        }
        var totalCents = checkboxes.reduce(function (sum, cb) {
            return (!cb.disabled && cb.checked) ? sum + Number(cb.getAttribute('data-amount-cents') || 0) : sum;
        }, 0);
        var confirmMsg = 'Выполнить реальный возврат средств через API банка BCC? '
            + (checkedCount > 0 ? ('Отмечено заказов: ' + checkedCount + ' на сумму ' + (totalCents / 100).toLocaleString('ru-RU') + ' тг. ') : '')
            + (manualText !== '' ? 'Также будут обработаны номера заказов из текстового поля.' : '');
        if (!window.confirm(confirmMsg)) {
            event.preventDefault();
        }
    });

    updateSummary();
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
