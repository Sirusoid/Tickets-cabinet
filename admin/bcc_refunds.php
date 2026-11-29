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
$eventTitleFilter = trim((string)($_GET['event_title'] ?? ''));
$eventDateFilter = trim((string)($_GET['event_date'] ?? ''));
if ($eventDateFilter !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $eventDateFilter)) {
    $eventDateFilter = '';
}
$searchQuery = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$requestedPerPage = (int)($_GET['per_page'] ?? 25);
$perPage = in_array($requestedPerPage, [25, 50, 100, 500], true) ? $requestedPerPage : 25;

/**
 * Собирает уникальные номера заказов из чекбоксов таблицы и текстового поля.
 */
function admin_bcc_collect_order_queue(array $post): array
{
    $selectedOrders = isset($post['orders']) && is_array($post['orders']) ? $post['orders'] : [];
    $manualRaw = trim((string)($post['manual_orders'] ?? ''));
    $manualOrders = $manualRaw !== '' ? (preg_split('/[\s,;]+/', $manualRaw) ?: []) : [];

    $orderQueue = [];
    foreach (array_merge($selectedOrders, $manualOrders) as $rawOrder) {
        $orderNum = trim((string)$rawOrder);
        if ($orderNum !== '' && !isset($orderQueue[$orderNum])) {
            $orderQueue[$orderNum] = $orderNum;
        }
    }
    return array_values($orderQueue);
}

/**
 * Подготавливает строку заказа для HTML и JSON выдачи.
 */
function admin_bcc_format_order_row(array $order): array
{
    $isDeletedSchedule = empty($order['existing_schedule_id']);
    $isCancelledSchedule = !$isDeletedSchedule && (string)($order['schedule_status'] ?? '') === 'cancelled';
    $scheduleStateText = $isDeletedSchedule
        ? 'Сеанс удалён'
        : ($isCancelledSchedule ? 'Сеанс отменён' : 'Статус: ' . (string)($order['schedule_status'] ?? '—'));
    $scheduleBadgeClass = ($isDeletedSchedule || $isCancelledSchedule) ? 'is-danger' : 'is-pending';

    $refundStateLabels = [
        'pending' => ['Не возвращён', 'is-danger'],
        'processing' => ['Ожидает ответа', 'is-pending'],
        'partial' => ['Частичный возврат', 'is-pending'],
        'refunded' => ['Возвращён', 'is-success'],
        'dismissed' => ['Убран из проблемных', 'is-pending'],
    ];
    [$stateLabel, $stateClass] = $refundStateLabels[$order['refund_state']] ?? [$order['refund_state'], 'is-pending'];

    $ticketsLabel = (int)$order['total_tickets_in_db'] > 0
        ? ((int)$order['total_tickets_in_db'] . ' шт. в tickets')
        : ('Удалены (было ' . (int)$order['expected_tickets'] . ' шт.)');

    $effectiveStart = (string)($order['effective_schedule_start'] ?? '');
    $customerSub = trim(
        ((string)($order['customer_email'] ?? ''))
        . (!empty($order['customer_phone']) ? (!empty($order['customer_email']) ? ' · ' : '') . $order['customer_phone'] : '')
    );

    return [
        'order_number' => (string)$order['order_number'],
        'created_at_formatted' => reporting_format_date($order['created_at'], true),
        'session_id' => (int)$order['session_id'],
        'event_title' => ($order['event_title'] !== '' ? (string)$order['event_title'] : 'Мероприятие') . ' (#' . (int)$order['session_id'] . ')',
        'schedule_state_text' => $scheduleStateText,
        'schedule_badge_class' => $scheduleBadgeClass,
        'schedule_start_formatted' => $effectiveStart !== '' ? reporting_format_date($effectiveStart, true) : '',
        'customer_name' => (string)($order['customer_name'] ?: '—'),
        'customer_sub' => $customerSub,
        'tickets_label' => $ticketsLabel,
        'amount_cents' => (int)$order['amount_cents'],
        'amount_formatted' => number_format((int)$order['amount_cents'] / 100, 2, '.', ' ') . ' тг',
        'rrn' => (string)$order['rrn'],
        'int_ref' => (string)$order['int_ref'],
        'refund_state' => (string)$order['refund_state'],
        'state_label' => $stateLabel,
        'state_class' => $stateClass,
        'can_refund' => !empty($order['can_refund']),
        'can_dismiss' => !empty($order['can_dismiss']),
    ];
}

$runResults = [];
$runSummary = null;
$dismissNotice = '';
$formError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postAction = (string)($_POST['action'] ?? '');
    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        $formError = 'Сессия истекла или неверный CSRF-токен. Обновите страницу и повторите.';
    } elseif ($postAction === 'dismiss_orders') {
        $orderQueue = admin_bcc_collect_order_queue($_POST);
        if (empty($orderQueue)) {
            $formError = 'Выберите хотя бы один заказ для удаления из проблемных.';
        } else {
            try {
                $placeholders = implode(',', array_fill(0, count($orderQueue), '?'));
                $dismissStmt = $pdo->prepare(
                    "UPDATE payment_sessions
                     SET status = 'cancelled', updated_at = NOW()
                     WHERE provider = 'bcc'
                       AND status = 'paid'
                       AND order_number IN ($placeholders)"
                );
                $dismissStmt->execute($orderQueue);
                $affected = (int)$dismissStmt->rowCount();

                if (function_exists('audit_log_event')) {
                    audit_log_event($pdo, 'admin.bcc_problem_dismissed', 'payment_session', null, 'Удаление заказов из проблемных BCC', [], [
                        'orders' => $orderQueue,
                        'affected' => $affected,
                    ]);
                }
                $dismissNotice = 'Удалено из проблемных заказов: ' . $affected . '.';
            } catch (Throwable $e) {
                $formError = 'Не удалось удалить выбранные заказы из проблемных: ' . $e->getMessage();
                error_log('[ADMIN BCC DISMISS] ' . $e->getMessage());
            }
        }
    } elseif ($postAction === 'run_refunds') {
        $orderQueue = admin_bcc_collect_order_queue($_POST);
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
                    'orders' => $orderQueue,
                    'summary' => $runSummary,
                ]);
            }
        }
    }
}

$filteredOrders = [];
$total = 0;
$totalPages = 1;
$orders = [];
$loadError = '';

try {
    $conditions = ["ps.provider = 'bcc'"];
    $params = [];

    if ($scope === 'all') {
        $conditions[] = "ps.status IN ('paid', 'cancelled')";
    } else {
        $conditions[] = "ps.status = 'paid'";
    }
    if ($scope === 'problem') {
        $conditions[] = "(s.id IS NULL OR s.status = 'cancelled')";
    }
    if ($scheduleFilter > 0) {
        $conditions[] = 'ps.session_id = :schedule_id';
        $params[':schedule_id'] = $scheduleFilter;
    }
    if ($eventTitleFilter !== '') {
        $conditions[] = "COALESCE(e.title, '') LIKE :event_title";
        $params[':event_title'] = '%' . $eventTitleFilter . '%';
    }
    if ($eventDateFilter !== '') {
        $conditions[] = 'DATE(COALESCE(s.start_time, sn.notif_start_time)) = :event_date';
        $params[':event_date'] = $eventDateFilter;
    }
    if ($searchQuery !== '') {
        $conditions[] = '(ps.order_number LIKE :q OR ps.customer_email LIKE :q OR ps.customer_name LIKE :q OR ps.customer_phone LIKE :q OR e.title LIKE :q)';
        $params[':q'] = '%' . $searchQuery . '%';
    }

    $whereSql = implode(' AND ', $conditions);
    $sql = "SELECT ps.id, ps.session_id, ps.event_id, ps.order_number, ps.merch_rn_id,
                   ps.amount_cents, ps.currency, ps.status AS ps_status, ps.provider_response,
                   ps.customer_name, ps.customer_phone, ps.customer_email, ps.seats_payload,
                   ps.ticket_uids, ps.created_at,
                   s.id AS existing_schedule_id, s.start_time AS schedule_start, s.status AS schedule_status,
                   COALESCE(s.start_time, sn.notif_start_time) AS effective_schedule_start,
                   COALESCE(e.title, '') AS event_title
            FROM payment_sessions ps
            LEFT JOIN schedules s ON s.id = ps.session_id
            LEFT JOIN (
                SELECT schedule_id, MAX(old_start_time) AS notif_start_time
                FROM schedule_notifications
                GROUP BY schedule_id
            ) sn ON sn.schedule_id = ps.session_id
            LEFT JOIN events e ON e.id = COALESCE(s.event_id, ps.event_id)
            WHERE {$whereSql}
            ORDER BY ps.id DESC";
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
        $refundedTicketUids = [];
        if (!empty($sessionIds)) {
            $sph = implode(',', array_fill(0, count($sessionIds), '?'));
            $refundTxStmt = $pdo->prepare(
                "SELECT session_id, payload, ticket_uids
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
                $txUids = json_decode((string)($txRow['ticket_uids'] ?? '[]'), true);
                if (is_array($txUids)) {
                    foreach ($txUids as $uid) {
                        $uidStr = trim((string)$uid);
                        if ($uidStr !== '') {
                            $refundedTicketUids[$uidStr] = true;
                        }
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

            $uidArr = json_decode((string)($row['ticket_uids'] ?? '[]'), true);
            $uidArr = is_array($uidArr) ? array_values(array_filter(array_map('strval', $uidArr))) : [];
            $seatsArr = json_decode((string)($row['seats_payload'] ?? '[]'), true);
            $expectedTickets = is_array($seatsArr) && count($seatsArr) > 0 ? count($seatsArr) : count($uidArr);

            $allUidsRefundedInTx = false;
            if (!empty($uidArr)) {
                $allUidsRefundedInTx = true;
                foreach ($uidArr as $uid) {
                    if (!isset($refundedTicketUids[$uid])) {
                        $allUidsRefundedInTx = false;
                        break;
                    }
                }
            }

            if ((string)($row['ps_status'] ?? '') === 'cancelled') {
                $refundState = 'dismissed';
            } elseif (isset($refundedOrderNumbers[$orderNum]) || $allUidsRefundedInTx || ($totalTicketsInDb > 0 && $refundedInDb === $totalTicketsInDb)) {
                $refundState = 'refunded';
            } elseif ($requestedInDb > 0) {
                $refundState = 'processing';
            } elseif ($refundedInDb > 0) {
                $refundState = 'partial';
            } else {
                $refundState = 'pending';
            }

            if ($scope !== 'all' && ($refundState === 'refunded' || $refundState === 'dismissed')) {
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
            $row['can_refund'] = ($refundState === 'pending' && (string)($row['ps_status'] ?? '') === 'paid' && $rrn !== '' && $intRef !== '' && (int)$row['amount_cents'] > 0);
            $row['can_dismiss'] = ((string)($row['ps_status'] ?? '') === 'paid' && $refundState !== 'refunded');
            $filteredOrders[] = admin_bcc_format_order_row($row);
        }
    }

    $total = count($filteredOrders);
    $totalPages = max(1, (int)ceil($total / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $offset = ($page - 1) * $perPage;
    $orders = array_slice($filteredOrders, $offset, $perPage);
} catch (Throwable $e) {
    $loadError = 'Не удалось загрузить заказы BCC: ' . $e->getMessage();
    error_log('[ADMIN BCC REFUNDS] ' . $e->getMessage());
}

if (isset($_GET['format']) && $_GET['format'] === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => $loadError === '',
        'message' => $loadError,
        'rows' => $orders,
        'total' => $total,
        'page' => $page,
        'per_page' => $perPage,
        'total_pages' => $totalPages,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$queryParams = [
    'scope' => $scope,
    'schedule_id' => $scheduleFilter > 0 ? $scheduleFilter : '',
    'event_title' => $eventTitleFilter,
    'event_date' => $eventDateFilter,
    'q' => $searchQuery,
    'page' => $page,
    'per_page' => $perPage,
];
$actionQueryString = http_build_query(array_filter($queryParams, static fn($v) => $v !== '' && $v !== null));
$formActionUrl = '/admin/bcc_refunds.php' . ($actionQueryString !== '' ? '?' . $actionQueryString : '');
?>

<?php require __DIR__ . '/../includes/header.php'; ?>
<?php require __DIR__ . '/../includes/panel.php'; ?>

<div class="page container-full refunds-page">
    <?php if ($formError !== ''): ?>
        <div class="card alert alert--danger" style="margin-bottom:14px;padding:14px 16px;color:#991b1b;background:#fef2f2;border:1px solid #fecaca;">
            <?= h($formError) ?>
        </div>
    <?php endif; ?>

    <?php if ($dismissNotice !== ''): ?>
        <div class="card" style="margin-bottom:14px;padding:14px 16px;color:#166534;background:#f0fdf4;border:1px solid #bbf7d0;">
            <?= h($dismissNotice) ?>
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
        <form id="bccFiltersForm" method="get" action="/admin/bcc_refunds.php" class="refunds-filters__form bcc-filters__form">
            <div>
                <label for="bcc-scope">Режим выборки</label>
                <select id="bcc-scope" name="scope" class="form-control">
                    <option value="problem" <?= $scope === 'problem' ? 'selected' : '' ?>>Проблемные (сеанс удалён / отменён, без возврата)</option>
                    <option value="unrefunded" <?= $scope === 'unrefunded' ? 'selected' : '' ?>>Все оплаченные без возврата</option>
                    <option value="all" <?= $scope === 'all' ? 'selected' : '' ?>>Все оплаченные заказы BCC</option>
                </select>
            </div>
            <div>
                <label for="bcc-event-title">Название мероприятия</label>
                <input id="bcc-event-title" type="search" name="event_title" class="form-control" value="<?= h($eventTitleFilter) ?>" placeholder="Например: Мизери">
            </div>
            <div>
                <label for="bcc-event-date">Дата мероприятия</label>
                <input id="bcc-event-date" type="date" name="event_date" class="form-control" value="<?= h($eventDateFilter) ?>">
            </div>
            <div>
                <label for="bcc-schedule-id">ID сеанса (schedule)</label>
                <input id="bcc-schedule-id" type="number" min="1" name="schedule_id" class="form-control" value="<?= $scheduleFilter > 0 ? (int)$scheduleFilter : '' ?>" placeholder="Например: 114">
            </div>
            <div>
                <label for="bcc-search">Поиск (заказ, клиент, контакт)</label>
                <input id="bcc-search" type="search" name="q" class="form-control" value="<?= h($searchQuery) ?>" placeholder="Номер заказа, email, телефон, ФИО">
            </div>
            <div class="refunds-filters__actions">
                <a id="bccFiltersReset" class="btn btn-ghost" href="/admin/bcc_refunds.php">Сбросить</a>
            </div>
        </form>
    </div>

    <?php if ($loadError !== ''): ?>
        <div class="card alert alert--danger" style="padding:14px 16px;color:#991b1b;background:#fef2f2;border:1px solid #fecaca;">
            <?= h($loadError) ?>
        </div>
    <?php else: ?>
        <form id="adminBccRefundForm" method="post" action="<?= h($formActionUrl) ?>">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
            <input type="hidden" id="bccPostAction" name="action" value="run_refunds">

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
                            Выбрано в таблице: <strong>0</strong> (0,00 тг)
                        </div>
                        <div style="display:flex;flex-wrap:wrap;gap:8px;justify-content:flex-end;">
                            <button type="button" id="dismissBccProblemBtn" class="btn btn-secondary">
                                Убрать из проблемных
                            </button>
                            <button type="button" id="runBccRefundsBtn" class="btn btn-danger">
                                Выполнить возврат через BCC
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <div id="bccOrdersSummary" class="refunds-summary">Найдено заказов: <strong><?= number_format($total, 0, '.', ' ') ?></strong></div>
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
                    <tbody id="bccOrdersTbody">
                        <?php if (empty($orders)): ?>
                            <tr><td colspan="8" class="refunds-empty">Подходящих заказов BCC не найдено.</td></tr>
                        <?php else: foreach ($orders as $order): ?>
                            <tr>
                                <td>
                                    <input
                                        type="checkbox"
                                        class="bcc-order-checkbox"
                                        name="orders[]"
                                        value="<?= h($order['order_number']) ?>"
                                        data-amount-cents="<?= (int)$order['amount_cents'] ?>"
                                        data-can-refund="<?= $order['can_refund'] ? '1' : '0' ?>"
                                        data-can-dismiss="<?= $order['can_dismiss'] ? '1' : '0' ?>"
                                        <?= ($order['can_refund'] || $order['can_dismiss']) ? '' : 'disabled' ?>
                                    >
                                </td>
                                <td>
                                    <strong><?= h($order['order_number']) ?></strong>
                                    <small><?= h($order['created_at_formatted']) ?></small>
                                </td>
                                <td>
                                    <?= h($order['event_title']) ?>
                                    <small>
                                        <span class="refunds-status <?= h($order['schedule_badge_class']) ?>"><?= h($order['schedule_state_text']) ?></span>
                                        <?= $order['schedule_start_formatted'] !== '' ? ' · ' . h($order['schedule_start_formatted']) : '' ?>
                                    </small>
                                </td>
                                <td>
                                    <?= h($order['customer_name']) ?>
                                    <small><?= h($order['customer_sub']) ?></small>
                                </td>
                                <td><?= h($order['tickets_label']) ?></td>
                                <td><strong><?= h($order['amount_formatted']) ?></strong></td>
                                <td>
                                    <?= $order['rrn'] !== '' ? 'RRN: ' . h($order['rrn']) : 'RRN: —' ?>
                                    <small><?= $order['int_ref'] !== '' ? 'INT_REF: ' . h($order['int_ref']) : 'INT_REF: —' ?></small>
                                </td>
                                <td><span class="refunds-status <?= h($order['state_class']) ?>"><?= h($order['state_label']) ?></span></td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
                <nav id="bccPagination" class="table-pagination refunds-pagination" aria-label="Страницы заказов BCC">
                    <div id="bccPaginationSummary" class="table-pagination__summary">Найдено: <strong><?= number_format($total, 0, '.', ' ') ?></strong></div>
                    <label class="table-pagination__size">На странице
                        <select id="bccPagerPerPage" class="form-control" aria-label="Количество заказов на странице">
                            <?php foreach ([25, 50, 100, 500] as $pageSize): ?>
                                <option value="<?= $pageSize ?>" <?= $perPage === $pageSize ? 'selected' : '' ?>><?= $pageSize ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <div class="table-pagination__controls">
                        <button id="bccPrev" type="button" class="btn btn-ghost btn-sm" aria-label="Предыдущая страница" <?= $page <= 1 ? 'disabled' : '' ?>>←</button>
                        <span id="bccPageLabel"><?= (int)$page ?> / <?= (int)$totalPages ?></span>
                        <button id="bccNext" type="button" class="btn btn-ghost btn-sm" aria-label="Следующая страница" <?= $page >= $totalPages ? 'disabled' : '' ?>>→</button>
                    </div>
                </nav>
            </div>
        </form>
    <?php endif; ?>
</div>

<script>
(function () {
    var filtersForm = document.getElementById('bccFiltersForm');
    var refundForm = document.getElementById('adminBccRefundForm');
    var postActionInput = document.getElementById('bccPostAction');
    var tbody = document.getElementById('bccOrdersTbody');
    var selectAll = document.getElementById('bccSelectAll');
    var summaryEl = document.getElementById('bccSelectedSummary');
    var ordersSummaryEl = document.getElementById('bccOrdersSummary');
    var paginationSummaryEl = document.getElementById('bccPaginationSummary');
    var pagerPerPage = document.getElementById('bccPagerPerPage');
    var pageLabel = document.getElementById('bccPageLabel');
    var prevBtn = document.getElementById('bccPrev');
    var nextBtn = document.getElementById('bccNext');
    var manualInput = document.getElementById('manual_orders');
    var runBtn = document.getElementById('runBccRefundsBtn');
    var dismissBtn = document.getElementById('dismissBccProblemBtn');

    var page = <?= (int)$page ?>;
    var totalPages = <?= (int)$totalPages ?>;
    var filterTimer = null;

    function escapeHtml(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (char) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char];
        });
    }

    function notifyError(msg) {
        if (typeof window.showToast === 'function') {
            window.showToast(msg, 'error');
        } else if (typeof window.showConfirmModal === 'function') {
            window.showConfirmModal(msg, function () {});
        }
    }

    function getCheckboxes() {
        if (!refundForm) return [];
        return Array.prototype.slice.call(refundForm.querySelectorAll('.bcc-order-checkbox'));
    }

    function updateSelectionSummary() {
        var checkboxes = getCheckboxes();
        var count = 0;
        var amountCents = 0;
        var selectableCount = 0;
        var checkedSelectableCount = 0;

        checkboxes.forEach(function (cb) {
            if (!cb.disabled) {
                selectableCount++;
                if (cb.checked) {
                    checkedSelectableCount++;
                    count++;
                    amountCents += Number(cb.getAttribute('data-amount-cents') || 0);
                }
            }
        });

        if (selectAll) {
            selectAll.checked = selectableCount > 0 && checkedSelectableCount === selectableCount;
            selectAll.indeterminate = checkedSelectableCount > 0 && checkedSelectableCount < selectableCount;
        }
        if (summaryEl) {
            summaryEl.innerHTML = 'Выбрано в таблице: <strong>' + count + '</strong> (' + (amountCents / 100).toLocaleString('ru-RU', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' тг)';
        }
    }

    function renderRows(rows) {
        if (!tbody) return;
        if (!rows || !rows.length) {
            tbody.innerHTML = '<tr><td colspan="8" class="refunds-empty">Подходящих заказов BCC не найдено.</td></tr>';
            updateSelectionSummary();
            return;
        }
        tbody.innerHTML = rows.map(function (order) {
            var enabled = order.can_refund || order.can_dismiss;
            var rrnText = order.rrn ? ('RRN: ' + escapeHtml(order.rrn)) : 'RRN: —';
            var intRefText = order.int_ref ? ('INT_REF: ' + escapeHtml(order.int_ref)) : 'INT_REF: —';
            var startPart = order.schedule_start_formatted ? (' · ' + escapeHtml(order.schedule_start_formatted)) : '';

            return '<tr>' +
                '<td><input type="checkbox" class="bcc-order-checkbox" name="orders[]" value="' + escapeHtml(order.order_number) + '" data-amount-cents="' + Number(order.amount_cents || 0) + '" data-can-refund="' + (order.can_refund ? '1' : '0') + '" data-can-dismiss="' + (order.can_dismiss ? '1' : '0') + '"' + (enabled ? '' : ' disabled') + '></td>' +
                '<td><strong>' + escapeHtml(order.order_number) + '</strong><small>' + escapeHtml(order.created_at_formatted) + '</small></td>' +
                '<td>' + escapeHtml(order.event_title) + '<small><span class="refunds-status ' + escapeHtml(order.schedule_badge_class) + '">' + escapeHtml(order.schedule_state_text) + '</span>' + startPart + '</small></td>' +
                '<td>' + escapeHtml(order.customer_name) + '<small>' + escapeHtml(order.customer_sub) + '</small></td>' +
                '<td>' + escapeHtml(order.tickets_label) + '</td>' +
                '<td><strong>' + escapeHtml(order.amount_formatted) + '</strong></td>' +
                '<td>' + rrnText + '<small>' + intRefText + '</small></td>' +
                '<td><span class="refunds-status ' + escapeHtml(order.state_class) + '">' + escapeHtml(order.state_label) + '</span></td>' +
                '</tr>';
        }).join('');
        updateSelectionSummary();
    }

    function buildFilterParams(includeFormatJson) {
        var params = new URLSearchParams();
        if (filtersForm) {
            var formData = new FormData(filtersForm);
            formData.forEach(function (value, key) {
                var str = String(value || '').trim();
                if (str !== '') {
                    params.set(key, str);
                }
            });
        }
        params.set('page', String(page));
        params.set('per_page', pagerPerPage ? String(pagerPerPage.value) : '25');
        if (includeFormatJson) {
            params.set('format', 'json');
        }
        return params;
    }

    function syncFormActionUrl() {
        if (!refundForm) return;
        var cleanParams = buildFilterParams(false);
        var qs = cleanParams.toString();
        refundForm.action = '/admin/bcc_refunds.php' + (qs ? ('?' + qs) : '');
        if (window.history && typeof window.history.replaceState === 'function') {
            window.history.replaceState(null, '', '/admin/bcc_refunds.php' + (qs ? ('?' + qs) : ''));
        }
    }

    function loadOrders() {
        if (!tbody) return;
        var params = buildFilterParams(true);
        tbody.classList.add('is-loading');

        fetch('/admin/bcc_refunds.php?' + params.toString(), { credentials: 'same-origin' })
            .then(function (response) { return response.json(); })
            .then(function (payload) {
                if (!payload || !payload.success) {
                    throw new Error(payload && payload.message ? payload.message : 'Ошибка загрузки заказов');
                }
                page = Number(payload.page || 1);
                totalPages = Number(payload.total_pages || 1);
                var totalCount = Number(payload.total || 0);
                if (pagerPerPage) pagerPerPage.value = String(payload.per_page || 25);
                renderRows(payload.rows || []);
                if (ordersSummaryEl) {
                    ordersSummaryEl.innerHTML = 'Найдено заказов: <strong>' + totalCount.toLocaleString('ru-RU') + '</strong>';
                }
                if (paginationSummaryEl) {
                    paginationSummaryEl.innerHTML = 'Найдено: <strong>' + totalCount.toLocaleString('ru-RU') + '</strong>';
                }
                if (pageLabel) pageLabel.textContent = page + ' / ' + totalPages;
                if (prevBtn) prevBtn.disabled = page <= 1;
                if (nextBtn) nextBtn.disabled = page >= totalPages;
                syncFormActionUrl();
            })
            .catch(function (error) {
                tbody.innerHTML = '<tr><td colspan="8" class="refunds-empty">' + escapeHtml(error.message) + '</td></tr>';
                updateSelectionSummary();
            })
            .finally(function () {
                tbody.classList.remove('is-loading');
            });
    }

    if (filtersForm) {
        filtersForm.addEventListener('submit', function (event) {
            event.preventDefault();
            page = 1;
            loadOrders();
        });

        Array.prototype.forEach.call(filtersForm.querySelectorAll('input, select'), function (field) {
            if (field.tagName === 'SELECT' || field.type === 'date') {
                field.addEventListener('change', function () {
                    page = 1;
                    loadOrders();
                });
            } else {
                field.addEventListener('input', function () {
                    clearTimeout(filterTimer);
                    filterTimer = setTimeout(function () {
                        page = 1;
                        loadOrders();
                    }, 280);
                });
                field.addEventListener('change', function () {
                    clearTimeout(filterTimer);
                    page = 1;
                    loadOrders();
                });
            }
        });
    }

    if (pagerPerPage) {
        pagerPerPage.addEventListener('change', function () {
            page = 1;
            loadOrders();
        });
    }
    if (prevBtn) {
        prevBtn.addEventListener('click', function () {
            if (page > 1) {
                page--;
                loadOrders();
            }
        });
    }
    if (nextBtn) {
        nextBtn.addEventListener('click', function () {
            if (page < totalPages) {
                page++;
                loadOrders();
            }
        });
    }

    if (selectAll) {
        selectAll.addEventListener('change', function () {
            getCheckboxes().forEach(function (cb) {
                if (!cb.disabled) cb.checked = selectAll.checked;
            });
            updateSelectionSummary();
        });
    }

    if (tbody) {
        tbody.addEventListener('change', function (event) {
            if (event.target && event.target.classList && event.target.classList.contains('bcc-order-checkbox')) {
                updateSelectionSummary();
            }
        });
    }

    function openActionConfirmModal(actionType) {
        if (!refundForm || !postActionInput) return;
        var checked = getCheckboxes().filter(function (cb) { return !cb.disabled && cb.checked; });
        var manualText = manualInput ? manualInput.value.trim() : '';

        if (checked.length === 0 && manualText === '') {
            notifyError('Выберите заказы в таблице или введите номера заказов вручную.');
            return;
        }

        var confirmMsg = '';
        if (actionType === 'dismiss_orders') {
            confirmMsg = 'Убрать выбранные заказы из списка проблемных? '
                + (checked.length > 0 ? ('Отмечено заказов: ' + checked.length + '. ') : '')
                + (manualText !== '' ? 'Номера заказов из текстового поля также будут скрыты из проблемных. ' : '')
                + 'Возврат денег через банк при этом не выполняется.';
        } else {
            var refundEligible = checked.filter(function (cb) { return cb.getAttribute('data-can-refund') === '1'; });
            if (checked.length > 0 && refundEligible.length === 0 && manualText === '') {
                notifyError('Среди выбранных заказов нет доступных для возврата через BCC.');
                return;
            }
            var totalCents = refundEligible.reduce(function (sum, cb) {
                return sum + Number(cb.getAttribute('data-amount-cents') || 0);
            }, 0);
            confirmMsg = 'Выполнить реальный возврат средств через API банка BCC? '
                + (refundEligible.length > 0
                    ? ('Отмечено заказов: ' + refundEligible.length + ' на сумму ' + (totalCents / 100).toLocaleString('ru-RU', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' тг. ')
                    : '')
                + (manualText !== '' ? 'Также будут обработаны номера заказов из текстового поля.' : '');
        }

        var submitWithAction = function () {
            postActionInput.value = actionType;
            syncFormActionUrl();
            refundForm.submit();
        };

        if (typeof window.showConfirmModal === 'function') {
            window.showConfirmModal(confirmMsg, submitWithAction);
        } else {
            notifyError('Модальное окно подтверждения недоступно. Обновите страницу.');
        }
    }

    if (runBtn) {
        runBtn.addEventListener('click', function () {
            openActionConfirmModal('run_refunds');
        });
    }
    if (dismissBtn) {
        dismissBtn.addEventListener('click', function () {
            openActionConfirmModal('dismiss_orders');
        });
    }

    updateSelectionSummary();
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
