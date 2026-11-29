<?php
// ajax/schedule.php
// Универсальный обработчик AJAX для расписаний (create / update / list / delete).
// Использует $pdo из init.php. Включает безопасную проверку CSRF.

require_once __DIR__ . '/../init.php';
require_once __DIR__ . '/../includes/general_admission.php';
require_once __DIR__ . '/../includes/gift_promotion.php';
require_login();
header('Content-Type: application/json; charset=utf-8');

$action = $_REQUEST['action'] ?? '';

function json_resp($ok, $msg = '', $data = []) {
    echo json_encode(array_merge(['success' => $ok, 'message' => $msg], $data));
    exit;
}

function check_csrf($token) {
    if (function_exists('validate_csrf')) {
        try {
            return (bool) validate_csrf($token);
        } catch (Throwable $e) {
            return false;
        }
    }
    if (!session_id()) @session_start();
    $sess = $_SESSION['csrf_token'] ?? '';
    if (!$sess || !$token) return false;
    if (function_exists('hash_equals')) {
        return hash_equals((string)$sess, (string)$token);
    }
    return ((string)$sess === (string)$token);
}

function compact_json_encode($data) {
    $s = json_encode($data, JSON_UNESCAPED_UNICODE);
    if ($s === false) return null;
    return $s;
}

// Колонки с CHECK (json_valid(...)) не принимают пустую строку: пустое значение сохраняем как NULL.
function schedule_json_or_null($raw): ?string
{
    if ($raw === null) return null;
    $raw = trim((string)$raw);
    if ($raw === '') return null;
    json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        json_resp(false, 'Неверный формат price_ranges JSON');
    }
    return $raw;
}

function schedule_hall_has_seating(PDO $pdo, int $hallId): bool
{
    $stmt = $pdo->prepare('SELECT seat_map FROM halls WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $hallId]);
    $seatMap = $stmt->fetchColumn();
    if ($seatMap === false) {
        throw new InvalidArgumentException('Выбранный зал не найден.');
    }
    return general_admission_layout_has_seats($seatMap);
}

function schedule_capacity_for_save(PDO $pdo, int $hallId, array $payload, ?int $scheduleId = null): ?int
{
    $hallHasSeating = schedule_hall_has_seating($pdo, $hallId);
    $previousGeneralAdmission = false;
    $occupiedCount = 0;

    if ($scheduleId !== null) {
        $currentStmt = $pdo->prepare(
            'SELECT s.*, h.seat_map AS hall_seatmap
             FROM schedules s LEFT JOIN halls h ON h.id = s.hall_id
             WHERE s.id = :id LIMIT 1'
        );
        $currentStmt->execute([':id' => $scheduleId]);
        $currentSession = $currentStmt->fetch(PDO::FETCH_ASSOC);
        if (!$currentSession) {
            throw new InvalidArgumentException('Сеанс не найден.');
        }
        $previousGeneralAdmission = general_admission_is_session($currentSession);

        $soldStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM tickets
             WHERE schedule_id = :id AND status <> 'cancelled'
               AND payment_status = 'paid'
               AND COALESCE(refund_status, 'none') <> 'refunded'"
        );
        $soldStmt->execute([':id' => $scheduleId]);
        $occupiedCount = (int)$soldStmt->fetchColumn();
        $heldStmt = $pdo->prepare(
            'SELECT COUNT(DISTINCT seat_key) FROM cash_holds WHERE session_id = :id AND expires_at > NOW()'
        );
        $heldStmt->execute([':id' => $scheduleId]);
        $occupiedCount += (int)$heldStmt->fetchColumn();
    }

    $targetGeneralAdmission = !$hallHasSeating;
    if (
        $scheduleId !== null
        && $previousGeneralAdmission !== $targetGeneralAdmission
        && $occupiedCount > 0
    ) {
        throw new InvalidArgumentException('Нельзя менять режим рассадки после продажи или резерва мест.');
    }

    if (!$targetGeneralAdmission) {
        return null;
    }

    $capacity = filter_var($payload['capacity'] ?? null, FILTER_VALIDATE_INT);
    if ($capacity === false || $capacity === null || $capacity < 1 || $capacity > 50000) {
        throw new InvalidArgumentException('Для зала без рассадки укажите вместимость от 1 до 50000 мест.');
    }
    $basePrice = filter_var($payload['base_price'] ?? null, FILTER_VALIDATE_INT);
    if ($basePrice === false || $basePrice === null || $basePrice < 1) {
        throw new InvalidArgumentException('Для продажи мест без рассадки укажите базовую цену билета.');
    }

    if ($capacity < $occupiedCount) {
        throw new InvalidArgumentException('Вместимость нельзя уменьшить ниже количества проданных и зарезервированных мест (' . $occupiedCount . ').');
    }

    return $capacity;
}

function schedule_audit_event_title(PDO $pdo, ?int $eventId = null, ?int $scheduleId = null): ?string
{
    try {
        if ($eventId !== null && $eventId > 0) {
            $stmt = $pdo->prepare('SELECT title FROM events WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $eventId]);
            $title = trim((string)$stmt->fetchColumn());
            return $title !== '' ? $title : null;
        }
        if ($scheduleId !== null && $scheduleId > 0) {
            $stmt = $pdo->prepare(
                'SELECT e.title
                 FROM schedules s
                 INNER JOIN events e ON e.id = s.event_id
                 WHERE s.id = :id
                 LIMIT 1'
            );
            $stmt->execute([':id' => $scheduleId]);
            $title = trim((string)$stmt->fetchColumn());
            return $title !== '' ? $title : null;
        }
    } catch (Throwable $e) {
        return null;
    }
    return null;
}

function schedule_blocking_paid_sales(PDO $pdo, array $scheduleIds): array
{
    $ids = array_values(array_filter(array_unique(array_map('intval', $scheduleIds)), static function ($id) {
        return $id > 0;
    }));
    if (empty($ids)) {
        return [];
    }

    $ph = implode(',', array_fill(0, count($ids), '?'));
    $blocked = [];

    $ticketStmt = $pdo->prepare(
        "SELECT schedule_id, COUNT(*) AS cnt
         FROM tickets
         WHERE schedule_id IN ($ph)
           AND payment_status = 'paid'
           AND status <> 'cancelled'
           AND COALESCE(refund_status, 'none') <> 'refunded'
         GROUP BY schedule_id"
    );
    $ticketStmt->execute($ids);
    while ($row = $ticketStmt->fetch(PDO::FETCH_ASSOC)) {
        $blocked[(int)$row['schedule_id']] = (int)$row['cnt'];
    }

    $sessionStmt = $pdo->prepare(
        "SELECT ps.session_id AS schedule_id, COUNT(*) AS cnt
         FROM payment_sessions ps
         WHERE ps.session_id IN ($ph)
           AND ps.status = 'paid'
           AND NOT EXISTS (
               SELECT 1
               FROM tickets t
               WHERE t.payment_session_id = ps.id
           )
           AND NOT EXISTS (
               SELECT 1
               FROM cash_transactions ct
               WHERE ct.type = 'refund'
                 AND ct.session_id = ps.session_id
                 AND (ct.payload LIKE CONCAT('%\"ORDER\":\"', ps.order_number, '\"%')
                      OR ct.payload LIKE CONCAT('%\"order\":\"', ps.order_number, '\"%'))
           )
         GROUP BY ps.session_id"
    );
    $sessionStmt->execute($ids);
    while ($row = $sessionStmt->fetch(PDO::FETCH_ASSOC)) {
        $sid = (int)$row['schedule_id'];
        if (!isset($blocked[$sid])) {
            $blocked[$sid] = (int)$row['cnt'];
        }
    }

    return $blocked;
}

global $pdo;

/*
  CREATE action
*/
if ($action === 'create') {
    $csrf = $_POST['csrf_token'] ?? '';
    if (!check_csrf($csrf)) {
        json_resp(false, 'CSRF token invalid');
    }

    $event_id = isset($_POST['event_id']) ? (int)$_POST['event_id'] : null;
    $hall_id = isset($_POST['hall_id']) ? (int)$_POST['hall_id'] : null;
    $start_time = isset($_POST['start_time']) ? trim($_POST['start_time']) : '';
    $end_time = isset($_POST['end_time']) ? trim($_POST['end_time']) : '';

    // Новые поля: начало/окончание продаж (опционально)
    $sales_start_time = isset($_POST['sales_start_time']) ? trim($_POST['sales_start_time']) : null;
    $sales_end_time = isset($_POST['sales_end_time']) ? trim($_POST['sales_end_time']) : null;

    if (!$event_id || !$hall_id || !$start_time || !$end_time) {
        json_resp(false, 'Заполните обязательные поля');
    }

    $seat_map_raw = $_POST['seat_map'] ?? '';
    $seat_map_compact = null;
    if ($seat_map_raw !== '') {
        $decoded = json_decode($seat_map_raw, true);
        if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
            json_resp(false, 'Неверный формат seat_map JSON');
        } else {
            $seat_map_compact = compact_json_encode($decoded);
        }
    }

    $price_ranges_raw = schedule_json_or_null($_POST['price_ranges'] ?? '');

    $notes = $_POST['notes'] ?? '';
    $base_price = (isset($_POST['base_price']) && $_POST['base_price'] !== '') ? (int)$_POST['base_price'] : null;
    $status = $_POST['status'] ?? null;

    try {
        $promotion = gift_promotion_normalize_config(
            $_POST['promotion_enabled'] ?? '0',
            $_POST['promotion_gift_name'] ?? '',
            $_POST['promotion_gift_price'] ?? 0
        );
        if (!isset($pdo) || !$pdo) {
            if (function_exists('db_connect')) {
                $pdo = db_connect();
            }
        }
        if (!isset($pdo) || !$pdo) {
            throw new RuntimeException('Database connection not available');
        }

        $capacity = schedule_capacity_for_save($pdo, $hall_id, $_POST);
        if ($capacity !== null) {
            $seat_map_compact = null;
            $price_ranges_raw = null;
        }

        // ВАЖНО: не включаем price_ranges_count в INSERT, чтобы избежать ошибок при несовпадении схемы.
        $sql = "INSERT INTO schedules
                (event_id, hall_id, capacity, start_time, end_time, sales_start_time, sales_end_time, base_price, price_ranges, seat_map, notes, promotion_enabled, promotion_gift_name, promotion_gift_price, status, created_at, updated_at)
                VALUES
                (:event_id, :hall_id, :capacity, :start_time, :end_time, :sales_start_time, :sales_end_time, :base_price, :price_ranges, :seat_map, :notes, :promotion_enabled, :promotion_gift_name, :promotion_gift_price, :status, NOW(), NOW())";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':event_id' => $event_id,
            ':hall_id' => $hall_id,
            ':capacity' => $capacity,
            ':start_time' => $start_time,
            ':end_time' => $end_time,
            ':sales_start_time' => $sales_start_time !== '' ? $sales_start_time : null,
            ':sales_end_time' => $sales_end_time !== '' ? $sales_end_time : null,
            ':base_price' => $base_price,
            ':price_ranges' => $price_ranges_raw,
            ':seat_map' => $seat_map_compact,
            ':notes' => $notes,
            ':promotion_enabled' => $promotion['enabled'],
            ':promotion_gift_name' => $promotion['name'],
            ':promotion_gift_price' => $promotion['price'],
            ':status' => $status
        ]);

        $newId = (int)$pdo->lastInsertId();
        if (function_exists('audit_log_event')) {
            audit_log_event($pdo, 'schedule.create', 'schedule', $newId, schedule_audit_event_title($pdo, $event_id), [], ['event_id' => $event_id, 'hall_id' => $hall_id, 'start_time' => $start_time]);
        }
        json_resp(true, 'Сеанс создан', ['id' => $newId]);
    } catch (Throwable $e) {
        error_log('Schedule create error: ' . $e->getMessage());
        json_resp(false, 'Ошибка создания на сервере: ' . $e->getMessage());
    }
}

/*
  UPDATE action
*/
if ($action === 'update') {
    $csrf = $_POST['csrf_token'] ?? '';
    if (!check_csrf($csrf)) {
        json_resp(false, 'CSRF token invalid');
    }

    $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
    if (!$id) json_resp(false, 'Missing id');

    $event_id = isset($_POST['event_id']) ? (int)$_POST['event_id'] : null;
    $hall_id = isset($_POST['hall_id']) ? (int)$_POST['hall_id'] : null;
    $start_time = isset($_POST['start_time']) ? trim($_POST['start_time']) : '';
    $end_time = isset($_POST['end_time']) ? trim($_POST['end_time']) : '';

    // Новые поля: начало/окончание продаж (опционально)
    $sales_start_time = isset($_POST['sales_start_time']) ? trim($_POST['sales_start_time']) : null;
    $sales_end_time = isset($_POST['sales_end_time']) ? trim($_POST['sales_end_time']) : null;

    if (!$event_id || !$hall_id || !$start_time || !$end_time) {
        json_resp(false, 'Заполните обязательные поля');
    }

    $seat_map_raw = $_POST['seat_map'] ?? '';
    $seat_map_compact = null;
    if ($seat_map_raw !== '') {
        $decoded = json_decode($seat_map_raw, true);
        if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
            json_resp(false, 'Неверный формат seat_map JSON');
        } else {
            $seat_map_compact = compact_json_encode($decoded);
        }
    }

    $price_ranges_raw = schedule_json_or_null($_POST['price_ranges'] ?? '');
    $notes = $_POST['notes'] ?? '';
    $base_price = (isset($_POST['base_price']) && $_POST['base_price'] !== '') ? (int)$_POST['base_price'] : null;
    $status = $_POST['status'] ?? null;

    try {
        $promotion = gift_promotion_normalize_config(
            $_POST['promotion_enabled'] ?? '0',
            $_POST['promotion_gift_name'] ?? '',
            $_POST['promotion_gift_price'] ?? 0
        );
        if (!isset($pdo) || !$pdo) {
            if (function_exists('db_connect')) $pdo = db_connect();
        }
        if (!isset($pdo) || !$pdo) {
            throw new RuntimeException('Database connection not available');
        }

        $pdo->beginTransaction();
        $lockedSchedule = $pdo->prepare('SELECT id FROM schedules WHERE id = :id FOR UPDATE');
        $lockedSchedule->execute([':id' => $id]);
        if (!$lockedSchedule->fetchColumn()) {
            throw new InvalidArgumentException('Сеанс не найден.');
        }
        $capacity = schedule_capacity_for_save($pdo, $hall_id, $_POST, $id);
        if ($capacity !== null) {
            $seat_map_compact = null;
            $price_ranges_raw = null;
        }

        $sql = "UPDATE schedules
                SET event_id = :event_id,
                    hall_id = :hall_id,
                    capacity = :capacity,
                    start_time = :start_time,
                    end_time = :end_time,
                    sales_start_time = :sales_start_time,
                    sales_end_time = :sales_end_time,
                    base_price = :base_price,
                    price_ranges = :price_ranges,
                    seat_map = :seat_map,
                    notes = :notes,
                    promotion_enabled = :promotion_enabled,
                    promotion_gift_name = :promotion_gift_name,
                    promotion_gift_price = :promotion_gift_price,
                    status = :status,
                    updated_at = NOW()
                WHERE id = :id";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':event_id' => $event_id,
            ':hall_id' => $hall_id,
            ':capacity' => $capacity,
            ':start_time' => $start_time,
            ':end_time' => $end_time,
            ':sales_start_time' => $sales_start_time !== '' ? $sales_start_time : null,
            ':sales_end_time' => $sales_end_time !== '' ? $sales_end_time : null,
            ':base_price' => $base_price,
            ':price_ranges' => $price_ranges_raw,
            ':seat_map' => $seat_map_compact,
            ':notes' => $notes,
            ':promotion_enabled' => $promotion['enabled'],
            ':promotion_gift_name' => $promotion['name'],
            ':promotion_gift_price' => $promotion['price'],
            ':status' => $status,
            ':id' => $id
        ]);
        $pdo->commit();

        if (function_exists('audit_log_event')) {
            audit_log_event($pdo, 'schedule.update', 'schedule', $id, schedule_audit_event_title($pdo, $event_id), [], ['event_id' => $event_id, 'hall_id' => $hall_id, 'start_time' => $start_time]);
        }
        json_resp(true, 'Сеанс сохранён', ['id' => $id]);
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Schedule update error: ' . $e->getMessage());
        json_resp(false, 'Ошибка сохранения на сервере: ' . $e->getMessage());
    }
}

/*
  LIST action
  Возвращаем: id, event_title, hall_name, start_time, end_time, sales_start_time, sales_end_time, base_price, price_ranges, promotion, status
*/
if ($action === 'list') {
    try {
        // Попробуем выполнить корректный JOIN, чтобы получить названия события и зала
        if (!isset($pdo) || !$pdo) {
            if (function_exists('db_connect')) $pdo = db_connect();
        }

        $requestedPage = max(1, (int)($_GET['page'] ?? 1));
        $requestedPerPage = (int)($_GET['per_page'] ?? 25);
        $perPage = in_array($requestedPerPage, [25, 50, 100, 500], true) ? $requestedPerPage : 25;

        $countStmt = $pdo->query('SELECT COUNT(*) FROM schedules');
        $total = (int)$countStmt->fetchColumn();
        $totalPages = max(1, (int)ceil($total / $perPage));
        $page = min($requestedPage, $totalPages);
        $offset = ($page - 1) * $perPage;

        $sql = "SELECT
                    s.id,
                    COALESCE(e.title, '') AS event_title,
                    COALESCE(h.name, '') AS hall_name,
                    s.start_time,
                    s.end_time,
                    s.sales_start_time,
                    s.sales_end_time,
                    s.base_price,
                    s.price_ranges,
                    s.promotion_enabled,
                    s.promotion_gift_name,
                    s.promotion_gift_price,
                    s.status
                FROM schedules s
                LEFT JOIN events e ON e.id = s.event_id
                LEFT JOIN halls h ON h.id = s.hall_id
                ORDER BY s.start_time DESC
                LIMIT " . (int)$perPage . " OFFSET " . (int)$offset;

        $stmt = $pdo->query($sql);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        json_resp(true, '', [
            'data' => $rows,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => $totalPages,
        ]);
    } catch (Throwable $e) {
        error_log('Schedule list error: ' . $e->getMessage());
        json_resp(false, 'Ошибка получения списка: ' . $e->getMessage());
    }
}

/*
  DELETE action
*/
if ($action === 'delete') {
    $csrf = $_POST['csrf_token'] ?? '';
    if (!check_csrf($csrf)) json_resp(false, 'CSRF token invalid');
    $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
    if (!$id) json_resp(false, 'Missing id');

    try {
        if (!isset($pdo) || !$pdo) {
            if (function_exists('db_connect')) $pdo = db_connect();
        }
        $blocked = schedule_blocking_paid_sales($pdo, [$id]);
        if (!empty($blocked)) {
            json_resp(false, 'Нельзя удалить сеанс #' . $id . ': по нему есть оплаченные билеты или онлайн-заказы. Отмените сеанс через «Уведомить клиентов» или сначала оформите возврат.');
        }
        $eventTitle = schedule_audit_event_title($pdo, null, $id);
        $stmt = $pdo->prepare('DELETE FROM schedules WHERE id = ?');
        $stmt->execute([$id]);
        if (function_exists('audit_log_event')) {
            audit_log_event($pdo, 'schedule.delete', 'schedule', $id, $eventTitle);
        }
        json_resp(true, 'Сеанс удалён');
    } catch (Throwable $e) {
        error_log('Schedule delete error: ' . $e->getMessage());
        json_resp(false, 'Ошибка удаления');
    }
}

/*
  DELETE_MANY action
  Удаляет выбранные сеансы одной транзакцией.
*/
if ($action === 'delete_many') {
    $csrf = $_POST['csrf_token'] ?? '';
    if (!check_csrf($csrf)) json_resp(false, 'CSRF token invalid');

    $ids = isset($_POST['ids']) && is_array($_POST['ids']) ? $_POST['ids'] : [];
    $ids = array_values(array_filter(array_unique(array_map('intval', $ids)), static function ($id) {
        return $id > 0;
    }));
    if (empty($ids)) json_resp(false, 'Выберите хотя бы один сеанс');

    try {
        if (!isset($pdo) || !$pdo) {
            if (function_exists('db_connect')) $pdo = db_connect();
        }
        if (!isset($pdo) || !$pdo) throw new RuntimeException('Database connection not available');

        $blocked = schedule_blocking_paid_sales($pdo, $ids);
        if (!empty($blocked)) {
            $blockedIds = implode(', #', array_keys($blocked));
            json_resp(false, 'Нельзя удалить сеансы с оплаченными билетами или онлайн-заказами (#' . $blockedIds . '). Сначала отмените их через «Уведомить клиентов» или оформите возврат.');
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $titlesById = [];
        $titleStmt = $pdo->prepare(
            'SELECT s.id, e.title
             FROM schedules s
             LEFT JOIN events e ON e.id = s.event_id
             WHERE s.id IN (' . $placeholders . ')'
        );
        $titleStmt->execute($ids);
        while ($titleRow = $titleStmt->fetch(PDO::FETCH_ASSOC)) {
            $title = trim((string)($titleRow['title'] ?? ''));
            if ($title !== '') {
                $titlesById[(int)$titleRow['id']] = $title;
            }
        }

        $pdo->beginTransaction();
        $stmt = $pdo->prepare('DELETE FROM schedules WHERE id IN (' . $placeholders . ')');
        $stmt->execute($ids);
        $deleted = (int)$stmt->rowCount();
        if (function_exists('audit_log_event')) {
            foreach ($ids as $id) {
                audit_log_event($pdo, 'schedule.delete', 'schedule', $id, $titlesById[$id] ?? null);
            }
        }
        $pdo->commit();
        json_resp(true, 'Удалено сеансов: ' . $deleted, ['deleted' => $deleted]);
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
        error_log('Schedule bulk delete error: ' . $e->getMessage());
        json_resp(false, 'Ошибка удаления выбранных сеансов');
    }
}

/*
  DUPLICATE action
  Копирует запись schedules -> создаёт новую с теми же полями.
  Опционально можно принимать overrides: start_time, end_time, hall_id, event_id, status
*/
if ($action === 'duplicate') {
    $csrf = $_POST['csrf_token'] ?? '';
    if (!check_csrf($csrf)) json_resp(false, 'CSRF token invalid');

    $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
    if (!$id) json_resp(false, 'Missing id');

    // Optional overrides (если хотите дать возможность менять при дублировании)
    $override_start = isset($_POST['start_time']) ? trim($_POST['start_time']) : null;
    $override_end = isset($_POST['end_time']) ? trim($_POST['end_time']) : null;
    $override_hall = isset($_POST['hall_id']) && $_POST['hall_id'] !== '' ? (int)$_POST['hall_id'] : null;
    $override_event = isset($_POST['event_id']) && $_POST['event_id'] !== '' ? (int)$_POST['event_id'] : null;
    $override_status = isset($_POST['status']) ? trim($_POST['status']) : null;

    try {
        if (!isset($pdo) || !$pdo) {
            if (function_exists('db_connect')) $pdo = db_connect();
        }
        // fetch existing schedule
        $stmt = $pdo->prepare("SELECT event_id, hall_id, capacity, start_time, end_time, sales_start_time, sales_end_time, base_price, price_ranges, seat_map, notes, promotion_enabled, promotion_gift_name, promotion_gift_price, status FROM schedules WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) json_resp(false, 'Сеанс не найден');

        // apply overrides if provided
        $new_event_id = $override_event !== null ? $override_event : $row['event_id'];
        $new_hall_id = $override_hall !== null ? $override_hall : $row['hall_id'];
        $new_capacity = $row['capacity'];
        $new_start = $override_start !== null ? $override_start : $row['start_time'];
        $new_end = $override_end !== null ? $override_end : $row['end_time'];
        $new_sales_start = $row['sales_start_time'];
        $new_sales_end = $row['sales_end_time'];
        $new_base_price = $row['base_price'];
        $new_price_ranges = $row['price_ranges'];
        $new_seat_map = $row['seat_map'];
        $new_notes = $row['notes'];
        $new_promotion_enabled = $row['promotion_enabled'];
        $new_promotion_gift_name = $row['promotion_gift_name'];
        $new_promotion_gift_price = $row['promotion_gift_price'];
        $new_status = $override_status !== null ? $override_status : $row['status'];

        // Basic validation: require start/end
        if (!$new_start || !$new_end) {
            json_resp(false, 'Невозможно дублировать: отсутствует время начала/окончания');
        }
        if (schedule_hall_has_seating($pdo, (int)$new_hall_id)) {
            $new_capacity = null;
        } elseif ((int)$new_capacity <= 0) {
            json_resp(false, 'Для дублирования в зал без схемы рассадки укажите вместимость нового сеанса.');
        }

        // Insert new schedule in transaction
        $pdo->beginTransaction();
        $ins = $pdo->prepare("INSERT INTO schedules
            (event_id, hall_id, capacity, start_time, end_time, sales_start_time, sales_end_time, base_price, price_ranges, seat_map, notes, promotion_enabled, promotion_gift_name, promotion_gift_price, status, created_at, updated_at)
            VALUES
            (:event_id, :hall_id, :capacity, :start_time, :end_time, :sales_start_time, :sales_end_time, :base_price, :price_ranges, :seat_map, :notes, :promotion_enabled, :promotion_gift_name, :promotion_gift_price, :status, NOW(), NOW())");
        $ins->execute([
            ':event_id' => $new_event_id,
            ':hall_id' => $new_hall_id,
            ':capacity' => $new_capacity,
            ':start_time' => $new_start,
            ':end_time' => $new_end,
            ':sales_start_time' => $new_sales_start !== '' ? $new_sales_start : null,
            ':sales_end_time' => $new_sales_end !== '' ? $new_sales_end : null,
            ':base_price' => $new_base_price,
            ':price_ranges' => $new_price_ranges,
            ':seat_map' => $new_seat_map,
            ':notes' => $new_notes,
            ':promotion_enabled' => $new_promotion_enabled,
            ':promotion_gift_name' => $new_promotion_gift_name,
            ':promotion_gift_price' => $new_promotion_gift_price,
            ':status' => $new_status
        ]);
        $newId = (int)$pdo->lastInsertId();
        $pdo->commit();

        if (function_exists('audit_log_event')) {
            audit_log_event($pdo, 'schedule.create', 'schedule', $newId, schedule_audit_event_title($pdo, (int)$new_event_id), [], ['event_id' => (int)$new_event_id, 'hall_id' => (int)$new_hall_id, 'start_time' => $new_start, 'duplicated_from' => $id]);
        }

        json_resp(true, 'Сеанс дублирован', ['id' => $newId]);
    } catch (Throwable $e) {
        try { $pdo->rollBack(); } catch (Exception $_) {}
        error_log('Schedule duplicate error: ' . $e->getMessage());
        json_resp(false, 'Ошибка дублирования: ' . $e->getMessage());
    }
}

/*
  CHECK_OVERLAP action
  Проверяет пересечение по hall_id и временам start_time/end_time.
  Ожидает POST: start_time, end_time, hall_id, exclude_id (optional)
  Возвращает JSON: success, overlap (bool), conflicting (optional)
*/
if ($action === 'check_overlap') {
    $csrf = $_POST['csrf_token'] ?? '';
    if (!check_csrf($csrf)) json_resp(false, 'CSRF token invalid');

    $start_time = isset($_POST['start_time']) ? trim($_POST['start_time']) : '';
    $end_time = isset($_POST['end_time']) ? trim($_POST['end_time']) : '';
    $hall_id = isset($_POST['hall_id']) ? (int)$_POST['hall_id'] : 0;
    $exclude_id = isset($_POST['exclude_id']) ? (int)$_POST['exclude_id'] : 0;

    if (!$start_time || !$end_time || !$hall_id) {
        json_resp(false, 'Missing parameters');
    }

    try {
        if (!isset($pdo) || !$pdo) {
            if (function_exists('db_connect')) $pdo = db_connect();
        }

        // Overlap condition: existing.start_time < new_end AND existing.end_time > new_start
        // Also ensure same hall_id
        $sql = "SELECT s.id, s.start_time, s.end_time, s.event_id, COALESCE(e.title, '') AS event_title
                FROM schedules s
                LEFT JOIN events e ON e.id = s.event_id
                WHERE s.hall_id = :hall_id
                  AND s.start_time < :end_time
                  AND s.end_time > :start_time";
        $params = [
            ':hall_id' => $hall_id,
            ':start_time' => $start_time,
            ':end_time' => $end_time
        ];
        if ($exclude_id) {
            $sql .= " AND s.id != :exclude_id";
            $params[':exclude_id'] = $exclude_id;
        }
        $sql .= " ORDER BY s.start_time ASC LIMIT 1";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            json_resp(true, '', ['overlap' => true, 'conflicting' => [
                'id' => (int)$row['id'],
                'start_time' => $row['start_time'],
                'end_time' => $row['end_time'],
                'event_id' => isset($row['event_id']) ? (int)$row['event_id'] : null,
                'event_title' => $row['event_title'] ?? ''
            ]]);
        } else {
            json_resp(true, '', ['overlap' => false]);
        }
    } catch (Throwable $e) {
        error_log('Schedule check_overlap error: ' . $e->getMessage());
        json_resp(false, 'Ошибка проверки пересечений');
    }
}

json_resp(false, 'Unknown action');
