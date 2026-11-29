<?php
// Единый журнал действий сотрудников. Таблица audit_logs уже используется проектом.

if (!function_exists('audit_log_event')) {
    function audit_log_event(
        PDO $pdo,
        string $action,
        string $entityType,
        ?int $entityId = null,
        ?string $entityName = null,
        array $before = [],
        array $after = []
    ): void {
        try {
            $user = $_SESSION['user'] ?? [];
            $userId = !empty($user['id']) ? (int)$user['id'] : null;
            $role = (string)($user['role'] ?? '');
            $performedByType = $role === 'admin' ? 'admin' : ($userId ? 'staff' : 'system');
            $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
            $userAgent = trim((string)($_SERVER['HTTP_USER_AGENT'] ?? ''));

            $stmt = $pdo->prepare(
                'INSERT INTO audit_logs
                    (user_id, performed_by_type, action, entity_type, entity_name, entity_id,
                     before_data, after_data, ip_address, user_agent, created_at)
                 VALUES
                    (:user_id, :performed_by_type, :action, :entity_type, :entity_name, :entity_id,
                     :before_data, :after_data, :ip_address, :user_agent, NOW())'
            );
            $stmt->execute([
                ':user_id' => $userId,
                ':performed_by_type' => $performedByType,
                ':action' => mb_substr($action, 0, 100),
                ':entity_type' => mb_substr($entityType, 0, 100),
                ':entity_name' => $entityName !== null ? mb_substr($entityName, 0, 255) : null,
                ':entity_id' => $entityId,
                ':before_data' => $before ? json_encode($before, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                ':after_data' => $after ? json_encode($after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                ':ip_address' => $ip !== '' ? mb_substr($ip, 0, 50) : null,
                ':user_agent' => $userAgent !== '' ? mb_substr($userAgent, 0, 255) : null,
            ]);
        } catch (Throwable $e) {
            error_log('[AUDIT] Не удалось записать действие: ' . $e->getMessage());
        }
    }

    if (!function_exists('audit_action_label')) {
        function audit_action_label($action): string
        {
            $labels = [
                'auth.login' => 'Вход в систему',
                'auth.logout' => 'Выход из системы',
                'auth.password_changed' => 'Изменение пароля',
                'auth.password_reset' => 'Восстановление пароля',
                'user.create' => 'Добавление пользователя',
                'user.update' => 'Изменение пользователя',
                'user.delete' => 'Удаление пользователя',
                'customer.create' => 'Добавление клиента',
                'customer.update' => 'Изменение клиента',
                'customer.delete' => 'Удаление клиента',
                'schedule.create' => 'Добавление расписания',
                'schedule.update' => 'Изменение расписания',
                'schedule.delete' => 'Удаление расписания',
                'schedule.notification_sent' => 'Уведомление клиентов о сеансе',
                'event.create' => 'Добавление спектакля',
                'event.update' => 'Изменение спектакля',
                'event.delete' => 'Удаление спектакля',
                'settings.update' => 'Изменение настроек',
                'sale:create' => 'Продажа в кассе',
                'hold:create' => 'Резервирование мест',
                'ticket.create' => 'Создание билета',
                'ticket.checkin' => 'Отметка входа по билету',
                'ticket.refund' => 'Возврат билета',
                'payment.sale_completed' => 'Онлайн-покупка',
                'payment.refund_completed' => 'Возврат через BCC',
                'payment.refund_rejected' => 'Отклонённый возврат BCC',
                'admin.bcc_bulk_refund' => 'Массовый возврат через BCC',
                'admin.bcc_problem_dismissed' => 'Удаление заказа из проблемных BCC',
                'admin.maintenance_action' => 'Обслуживание системы',
                'admin.backup_created' => 'Создание резервной копии',
                'admin.backup_downloaded' => 'Скачивание резервной копии',
                'admin.backup_deleted' => 'Удаление резервной копии',
                'report.export_xlsx' => 'Экспорт отчёта продаж',
                'report.ticket_export_xlsx' => 'Экспорт списка билетов',
            ];
            $key = (string)$action;
            return $labels[$key] ?? ($key !== '' ? $key : 'Системное действие');
        }
    }

    if (!function_exists('audit_enrich_schedule_names')) {
        /**
         * Дополняет записи журнала по schedule названием мероприятия,
         * если entity_name не был сохранён при записи события.
         */
        function audit_enrich_schedule_names(PDO $pdo, array $rows): array
        {
            if (empty($rows)) {
                return $rows;
            }

            $scheduleIds = [];
            $eventIds = [];
            $rowEventIds = [];

            foreach ($rows as $idx => $row) {
                if ((string)($row['entity_type'] ?? '') !== 'schedule') {
                    continue;
                }
                if (trim((string)($row['entity_name'] ?? '')) !== '') {
                    continue;
                }
                $sid = !empty($row['entity_id']) ? (int)$row['entity_id'] : 0;
                if ($sid > 0) {
                    $scheduleIds[$sid] = true;
                }
                if (!empty($row['after_data'])) {
                    $after = json_decode((string)$row['after_data'], true);
                    if (is_array($after) && !empty($after['event_id']) && is_numeric($after['event_id'])) {
                        $eid = (int)$after['event_id'];
                        if ($eid > 0) {
                            $eventIds[$eid] = true;
                            $rowEventIds[$idx] = $eid;
                        }
                    }
                }
            }

            if (empty($scheduleIds) && empty($eventIds)) {
                return $rows;
            }

            $titlesBySchedule = [];
            if (!empty($scheduleIds)) {
                $ids = array_keys($scheduleIds);
                $ph = implode(',', array_fill(0, count($ids), '?'));
                try {
                    $stmt = $pdo->prepare(
                        "SELECT s.id, e.title
                         FROM schedules s
                         INNER JOIN events e ON e.id = s.event_id
                         WHERE s.id IN ($ph)"
                    );
                    $stmt->execute($ids);
                    while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
                        $title = trim((string)($r['title'] ?? ''));
                        if ($title !== '') {
                            $titlesBySchedule[(int)$r['id']] = $title;
                        }
                    }
                } catch (Throwable $e) {
                    // Fallback below handles deleted schedules.
                }

                // Для уже удалённых сеансов пробуем взять название из прошлых записей журнала.
                $missingScheduleIds = array_values(array_diff($ids, array_keys($titlesBySchedule)));
                if (!empty($missingScheduleIds)) {
                    $mph = implode(',', array_fill(0, count($missingScheduleIds), '?'));
                    try {
                        $histStmt = $pdo->prepare(
                            "SELECT entity_id, entity_name
                             FROM audit_logs
                             WHERE entity_type = 'schedule'
                               AND entity_id IN ($mph)
                               AND entity_name IS NOT NULL
                               AND entity_name <> ''
                             ORDER BY id DESC"
                        );
                        $histStmt->execute($missingScheduleIds);
                        while ($r = $histStmt->fetch(PDO::FETCH_ASSOC)) {
                            $sid = (int)$r['entity_id'];
                            if (!isset($titlesBySchedule[$sid])) {
                                $titlesBySchedule[$sid] = trim((string)$r['entity_name']);
                            }
                        }
                    } catch (Throwable $e) {
                        // Ignore optional lookup errors.
                    }
                }
            }

            $titlesByEvent = [];
            if (!empty($eventIds)) {
                $eids = array_keys($eventIds);
                $eph = implode(',', array_fill(0, count($eids), '?'));
                try {
                    $eStmt = $pdo->prepare("SELECT id, title FROM events WHERE id IN ($eph)");
                    $eStmt->execute($eids);
                    while ($r = $eStmt->fetch(PDO::FETCH_ASSOC)) {
                        $title = trim((string)($r['title'] ?? ''));
                        if ($title !== '') {
                            $titlesByEvent[(int)$r['id']] = $title;
                        }
                    }
                } catch (Throwable $e) {
                    // Ignore optional lookup errors.
                }
            }

            foreach ($rows as $idx => $row) {
                if ((string)($row['entity_type'] ?? '') !== 'schedule') {
                    continue;
                }
                if (trim((string)($row['entity_name'] ?? '')) !== '') {
                    continue;
                }
                $sid = !empty($row['entity_id']) ? (int)$row['entity_id'] : 0;
                if ($sid > 0 && isset($titlesBySchedule[$sid])) {
                    $rows[$idx]['entity_name'] = $titlesBySchedule[$sid];
                } elseif (isset($rowEventIds[$idx]) && isset($titlesByEvent[$rowEventIds[$idx]])) {
                    $rows[$idx]['entity_name'] = $titlesByEvent[$rowEventIds[$idx]];
                }
            }

            return $rows;
        }
    }

    if (!function_exists('audit_format_entity')) {
        /**
         * Форматирует отображение столбца «Объект» в журнале действий.
         */
        function audit_format_entity(array $row): string
        {
            $type = trim((string)($row['entity_type'] ?? ''));
            $name = trim((string)($row['entity_name'] ?? ''));
            $id = !empty($row['entity_id']) ? (int)$row['entity_id'] : 0;

            if ($type === 'schedule') {
                $parts = ['schedule'];
                if ($id > 0) {
                    $parts[] = '#' . $id;
                }
                if ($name !== '') {
                    $parts[] = '"' . $name . '"';
                }
                return implode(' ', $parts);
            }

            return trim($type . ($name !== '' ? ': ' . $name : '') . ($id > 0 ? ' #' . $id : '')) ?: '—';
        }
    }
}
