<?php
// Единые расчёты отчётности по билетам и транзакциям.

if (!function_exists('reporting_segment_label')) {
    function reporting_segment_label($segment): string
    {
        $labels = [
            'adult' => 'Взрослый',
            'child' => 'Детский',
            'children' => 'Детский',
            'student' => 'Студенческий',
            'senior' => 'Пенсионный',
            'pensioner' => 'Пенсионный',
            'vip' => 'VIP',
            'manual' => 'Ручная скидка',
        ];
        $key = strtolower(trim((string)$segment));
        return $labels[$key] ?? ($key !== '' ? $key : 'Не указан');
    }
}

if (!function_exists('reporting_format_date')) {
    function reporting_format_date($value, bool $withTime = false): string
    {
        $timestamp = is_int($value) ? $value : strtotime((string)$value);
        if ($timestamp === false) {
            return '';
        }
        $months = [
            1 => 'янв.', 2 => 'февр.', 3 => 'март', 4 => 'апр.',
            5 => 'май', 6 => 'июнь', 7 => 'июль', 8 => 'авг.',
            9 => 'сен.', 10 => 'окт.', 11 => 'нояб.', 12 => 'дек.',
        ];
        $formatted = date('d', $timestamp) . ' ' . $months[(int)date('n', $timestamp)] . ' ' . date('Y', $timestamp);
        if ($withTime) {
            $formatted .= ' ' . date('H:i', $timestamp);
        }
        return $formatted;
    }
}

if (!function_exists('reporting_format_date_range')) {
    function reporting_format_date_range($from, $to): string
    {
        $fromFormatted = reporting_format_date($from);
        $toFormatted = reporting_format_date($to);
        if ($fromFormatted === '' || $toFormatted === '') {
            return trim((string)$from . ' — ' . (string)$to);
        }
        return $fromFormatted . ' — ' . $toFormatted;
    }
}

if (!function_exists('reporting_payment_label')) {
    function reporting_payment_label($method, $channel = ''): string
    {
        $method = strtolower(trim((string)$method));
        $channel = strtolower(trim((string)$channel));
        if (
            $method !== ''
            && (strpos($method, 'card') !== false
                || strpos($method, 'visa') !== false
                || strpos($method, 'master') !== false
                || $method === 'bcc')
        ) {
            return 'Карта';
        }
        if (in_array($method, ['cash', 'nal', 'cashier'], true) || $channel === 'kassa') {
            return 'Наличные';
        }
        if (in_array($channel, ['web', 'online', 'mobile'], true)) {
            return 'Карта';
        }
        return $method !== '' ? $method : 'Другое';
    }
}

if (!function_exists('reporting_source_options')) {
    function reporting_source_options(): array
    {
        return [
            'cash_cash' => 'Касса наличные',
            'cash_card' => 'Касса картой',
            'online' => 'Онлайн',
        ];
    }
}

if (!function_exists('reporting_source_key')) {
    function reporting_source_key($method, $channel): string
    {
        $method = strtolower(trim((string)$method));
        $channel = strtolower(trim((string)$channel));
        if ($channel !== 'kassa') {
            return 'online';
        }

        $isCard = strpos($method, 'card') !== false
            || in_array($method, ['bcc', 'terminal', 'visa', 'master', 'mastercard'], true);
        return $isCard ? 'cash_card' : 'cash_cash';
    }
}

if (!function_exists('reporting_source_label')) {
    function reporting_source_label($method, $channel): string
    {
        $options = reporting_source_options();
        return $options[reporting_source_key($method, $channel)] ?? 'Онлайн';
    }
}

if (!function_exists('reporting_normalize_source_filter')) {
    function reporting_normalize_source_filter($raw, bool $isProvided = false): array
    {
        $options = reporting_source_options();
        if (!$isProvided) {
            return array_keys($options);
        }

        if (!is_array($raw)) {
            $raw = [$raw];
        }

        return array_values(array_intersect(array_keys($options), array_map('strval', $raw)));
    }
}

if (!function_exists('reporting_source_sql')) {
    function reporting_source_sql(array $selectedSources): string
    {
        $selectedSources = array_values(array_intersect(array_keys(reporting_source_options()), $selectedSources));
        if ($selectedSources === []) {
            return ' AND 1 = 0 ';
        }

        $cardMethodSql = "LOWER(COALESCE(tx.payment_method, ''))";
        $cardMethodCondition = sprintf(
            "(%1\$s LIKE '%%card%%' OR %1\$s IN ('bcc', 'terminal', 'visa', 'master', 'mastercard'))",
            $cardMethodSql
        );
        $conditions = [];

        if (in_array('cash_cash', $selectedSources, true)) {
            $conditions[] = "(t.channel = 'kassa' AND NOT {$cardMethodCondition})";
        }
        if (in_array('cash_card', $selectedSources, true)) {
            $conditions[] = "(t.channel = 'kassa' AND {$cardMethodCondition})";
        }
        if (in_array('online', $selectedSources, true)) {
            $conditions[] = "(COALESCE(t.channel, '') <> 'kassa')";
        }

        return $conditions === [] ? ' AND 1 = 0 ' : ' AND (' . implode(' OR ', $conditions) . ') ';
    }
}

if (!function_exists('reporting_discount_label')) {
    function reporting_discount_label(array $row): string
    {
        $discountAmount = is_numeric($row['discount_amount'] ?? null) ? (float)$row['discount_amount'] : 0.0;
        $segment = (string)($row['customer_segment'] ?? '');
        if ($discountAmount <= 0) {
            return 'Без скидки';
        }
        if ($discountAmount > 0 && $segment === 'manual') {
            return 'Ручная скидка';
        }
        $promoCode = trim((string)($row['promo_code'] ?? ''));
        if ($discountAmount > 0 && $promoCode !== '') {
            return 'Промокод ' . $promoCode;
        }
        if ($discountAmount > 0 && $segment !== '') {
            return 'По типу: ' . reporting_segment_label($segment);
        }
        return 'Скидка';
    }
}

if (!function_exists('reporting_ticket_financials')) {
    function reporting_ticket_financials(array $row): array
    {
        $canonicalOriginal = is_numeric($row['original_price'] ?? null) ? (float)$row['original_price'] : 0.0;
        $canonicalFinal = is_numeric($row['final_price'] ?? null) ? (float)$row['final_price'] : 0.0;
        $canonicalDiscount = is_numeric($row['discount_amount'] ?? null) ? (float)$row['discount_amount'] : 0.0;
        if ($canonicalOriginal > 0 || $canonicalFinal > 0 || $canonicalDiscount > 0) {
            $paid = max(0.0, $canonicalFinal);
            $original = max($paid, $canonicalOriginal > 0 ? $canonicalOriginal : $paid + $canonicalDiscount);
            $discount = max(0.0, $canonicalDiscount > 0 ? $canonicalDiscount : $original - $paid);
            return [
                'original' => round($original, 2),
                'discount' => round($discount, 2),
                'paid' => round($paid, 2),
            ];
        }

        return [
            'original' => round($canonicalOriginal, 2),
            'discount' => round($canonicalDiscount, 2),
            'paid' => round($canonicalFinal, 2),
        ];
    }
}

if (!function_exists('reporting_normalize_datetime_bound')) {
    /**
     * Приводит дату вида Y-m-d или полную дату-время к границе SQL-диапазона.
     */
    function reporting_normalize_datetime_bound(string $value, bool $isEnd = false): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return $value . ($isEnd ? ' 23:59:59' : ' 00:00:00');
        }
        return $value;
    }
}

if (!function_exists('reporting_allocate_cents')) {
    /**
     * Распределяет общую сумму в тиынах между элементами без потери точности.
     *
     * @param int $totalCents
     * @param array<int, int> $weightsCents
     * @return array<int, int>
     */
    function reporting_allocate_cents(int $totalCents, array $weightsCents): array
    {
        $count = count($weightsCents);
        if ($count <= 0) {
            return [];
        }
        if ($totalCents <= 0) {
            return array_fill(0, $count, 0);
        }

        $weightSum = array_sum(array_map(static function ($w) {
            return max(0, (int)$w);
        }, $weightsCents));

        if ($weightSum === $totalCents) {
            return array_map(static function ($w) {
                return max(0, (int)$w);
            }, $weightsCents);
        }

        $result = [];
        $allocated = 0;
        if ($weightSum > 0) {
            foreach ($weightsCents as $idx => $weight) {
                if ($idx === $count - 1) {
                    $share = max(0, $totalCents - $allocated);
                } else {
                    $share = (int)round($totalCents * (max(0, (int)$weight) / $weightSum));
                    $share = max(0, min($share, $totalCents - $allocated));
                }
                $result[] = $share;
                $allocated += $share;
            }
            return $result;
        }

        $base = intdiv($totalCents, $count);
        for ($i = 0; $i < $count; $i++) {
            $share = ($i === $count - 1) ? ($totalCents - $allocated) : $base;
            $result[] = $share;
            $allocated += $share;
        }
        return $result;
    }
}

if (!function_exists('reporting_fetch_orphan_refunds')) {
    /**
     * Возвращает побилетный список подтверждённых возвратов из cash_transactions,
     * для которых отсутствуют записи в refunds/tickets (например, после удаления сеанса).
     *
     * @param PDO $pdo
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    function reporting_fetch_orphan_refunds(PDO $pdo, array $filters = []): array
    {
        $refundFilter = trim((string)($filters['refund_filter'] ?? 'all'));
        if ($refundFilter === 'without') {
            return [];
        }

        $sourcesFilter = isset($filters['sources']) && is_array($filters['sources'])
            ? $filters['sources']
            : null;
        if ($sourcesFilter !== null && $sourcesFilter === []) {
            return [];
        }

        $segmentFilter = strtolower(trim((string)($filters['segment'] ?? '')));
        $eventFilter = (int)($filters['event_id'] ?? 0);
        $scheduleFilter = (int)($filters['schedule_id'] ?? 0);
        $dateFrom = reporting_normalize_datetime_bound((string)($filters['date_from'] ?? ''), false);
        $dateTo = reporting_normalize_datetime_bound((string)($filters['date_to'] ?? ''), true);

        $where = [
            "ct.type = 'refund'",
            "(ct.payload LIKE '%\"orphan_order_refund\":true%' OR s.id IS NULL OR ct.payment_method = 'card')",
        ];
        $params = [];
        if (!empty($filters['today_only'])) {
            $where[] = 'DATE(ct.created_at) = CURDATE()';
        }
        if ($dateFrom !== '') {
            $where[] = 'ct.created_at >= :date_from';
            $params[':date_from'] = $dateFrom;
        }
        if ($dateTo !== '') {
            $where[] = 'ct.created_at <= :date_to';
            $params[':date_to'] = $dateTo;
        }
        if ($scheduleFilter > 0) {
            $where[] = 'ct.session_id = :schedule_id';
            $params[':schedule_id'] = $scheduleFilter;
        }

        $sql = "SELECT
                ct.id, ct.session_id, ct.user_id, ct.customer_id, ct.amount_cents,
                ct.currency, ct.payment_method, ct.payload, ct.ticket_uids, ct.created_at,
                s.id AS existing_schedule_id,
                s.event_id AS schedule_event_id,
                s.start_time AS schedule_start_time,
                se.title AS schedule_event_title,
                c.full_name AS customer_full_name,
                c.email AS customer_email_db,
                c.phone AS customer_phone_db,
                u.full_name AS user_full_name,
                u.username AS user_username
            FROM cash_transactions ct
            LEFT JOIN schedules s ON s.id = ct.session_id
            LEFT JOIN events se ON se.id = s.event_id
            LEFT JOIN customers c ON c.id = ct.customer_id
            LEFT JOIN users u ON u.id = ct.user_id AND ct.user_id > 0
            WHERE " . implode(' AND ', $where) . "
            ORDER BY ct.created_at DESC, ct.id DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $txRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($txRows)) {
            return [];
        }

        $parsedRows = [];
        $orderNumbers = [];
        $allUids = [];
        $missingScheduleIds = [];

        foreach ($txRows as $tx) {
            $payload = json_decode((string)($tx['payload'] ?? ''), true);
            if (!is_array($payload)) {
                $payload = [];
            }

            $uidsRaw = json_decode((string)($tx['ticket_uids'] ?? '[]'), true);
            $uids = [];
            if (is_array($uidsRaw)) {
                foreach ($uidsRaw as $uidItem) {
                    $uidStr = trim((string)$uidItem);
                    if ($uidStr !== '') {
                        $uids[] = $uidStr;
                        $allUids[$uidStr] = true;
                    }
                }
            }
            if (!empty($payload['ticket_uid'])) {
                $singleUid = trim((string)$payload['ticket_uid']);
                if ($singleUid !== '' && !in_array($singleUid, $uids, true)) {
                    $uids[] = $singleUid;
                    $allUids[$singleUid] = true;
                }
            }

            $orderNumber = trim((string)($payload['ORDER'] ?? $payload['order'] ?? $payload['order_number'] ?? ''));
            if ($orderNumber !== '') {
                $orderNumbers[$orderNumber] = true;
            }
            $sid = (int)($tx['session_id'] ?? 0);
            if ($sid > 0 && empty($tx['schedule_start_time'])) {
                $missingScheduleIds[$sid] = true;
            }

            $parsedRows[] = [
                'tx' => $tx,
                'payload' => $payload,
                'uids' => $uids,
                'order_number' => $orderNumber,
            ];
        }

        $sessionsByOrder = [];
        if (!empty($orderNumbers)) {
            $orderList = array_keys($orderNumbers);
            $orderPh = implode(',', array_fill(0, count($orderList), '?'));
            $psStmt = $pdo->prepare(
                "SELECT ps.id, ps.session_id, ps.event_id, ps.order_number, ps.amount_cents,
                        ps.status, ps.provider, ps.provider_response, ps.customer_id,
                        ps.customer_name, ps.customer_phone, ps.customer_email,
                        ps.seats_payload, ps.ticket_uids, ps.created_at,
                        e.title AS event_title
                 FROM payment_sessions ps
                 LEFT JOIN events e ON e.id = ps.event_id
                 WHERE ps.order_number IN ($orderPh)"
            );
            $psStmt->execute($orderList);
            while ($psRow = $psStmt->fetch(PDO::FETCH_ASSOC)) {
                $sessionsByOrder[(string)$psRow['order_number']] = $psRow;
                $psUids = json_decode((string)($psRow['ticket_uids'] ?? '[]'), true);
                if (is_array($psUids)) {
                    foreach ($psUids as $uidItem) {
                        $uidStr = trim((string)$uidItem);
                        if ($uidStr !== '') {
                            $allUids[$uidStr] = true;
                        }
                    }
                }
                $psSid = (int)($psRow['session_id'] ?? 0);
                if ($psSid > 0 && empty($missingScheduleIds[$psSid])) {
                    $missingScheduleIds[$psSid] = true;
                }
            }
        }

        $ticketCountBySession = [];
        if (!empty($sessionsByOrder)) {
            $psIds = array_values(array_unique(array_map(static function ($r) {
                return (int)$r['id'];
            }, $sessionsByOrder)));
            $psPh = implode(',', array_fill(0, count($psIds), '?'));
            $tStmt = $pdo->prepare(
                "SELECT payment_session_id, COUNT(*) AS cnt
                 FROM tickets
                 WHERE payment_session_id IN ($psPh)
                 GROUP BY payment_session_id"
            );
            $tStmt->execute($psIds);
            while ($tRow = $tStmt->fetch(PDO::FETCH_ASSOC)) {
                $ticketCountBySession[(int)$tRow['payment_session_id']] = (int)$tRow['cnt'];
            }
        }

        $existingRefundUids = [];
        if (!empty($allUids)) {
            $uidList = array_keys($allUids);
            $uidPh = implode(',', array_fill(0, count($uidList), '?'));
            $rStmt = $pdo->prepare(
                "SELECT DISTINCT ticket_uid
                 FROM refunds
                 WHERE ticket_uid IN ($uidPh)"
            );
            $rStmt->execute($uidList);
            while ($uidVal = $rStmt->fetchColumn()) {
                $existingRefundUids[(string)$uidVal] = true;
            }
        }

        $notifStartBySchedule = [];
        $auditMetaBySchedule = [];
        if (!empty($missingScheduleIds)) {
            $sidList = array_keys($missingScheduleIds);
            $sidPh = implode(',', array_fill(0, count($sidList), '?'));
            try {
                $snStmt = $pdo->prepare(
                    "SELECT schedule_id, MAX(old_start_time) AS old_start_time
                     FROM schedule_notifications
                     WHERE schedule_id IN ($sidPh)
                       AND old_start_time IS NOT NULL
                     GROUP BY schedule_id"
                );
                $snStmt->execute($sidList);
                while ($snRow = $snStmt->fetch(PDO::FETCH_ASSOC)) {
                    $notifStartBySchedule[(int)$snRow['schedule_id']] = (string)$snRow['old_start_time'];
                }
            } catch (Throwable $e) {
                // Игнорируем, если таблица schedule_notifications недоступна.
            }

            try {
                $alStmt = $pdo->prepare(
                    "SELECT entity_id, entity_label, old_values_json
                     FROM audit_logs
                     WHERE entity_type = 'schedule'
                       AND entity_id IN ($sidPh)
                       AND action IN ('schedule.delete', 'schedule.cancel', 'schedule.update')
                     ORDER BY id DESC"
                );
                $alStmt->execute($sidList);
                while ($alRow = $alStmt->fetch(PDO::FETCH_ASSOC)) {
                    $eid = (int)$alRow['entity_id'];
                    if (isset($auditMetaBySchedule[$eid])) {
                        continue;
                    }
                    $oldVals = json_decode((string)($alRow['old_values_json'] ?? ''), true);
                    if (!is_array($oldVals)) {
                        $oldVals = [];
                    }
                    $parsedLabel = '';
                    $entityLabel = trim((string)($alRow['entity_label'] ?? ''));
                    if (preg_match('/"([^"]+)"/u', $entityLabel, $m)) {
                        $parsedLabel = trim((string)$m[1]);
                    }
                    $auditMetaBySchedule[$eid] = [
                        'start_time' => trim((string)($oldVals['start_time'] ?? '')),
                        'event_id' => (int)($oldVals['event_id'] ?? 0),
                        'event_title' => trim((string)($oldVals['event_title'] ?? $oldVals['title'] ?? $parsedLabel)),
                    ];
                }
            } catch (Throwable $e) {
                // Игнорируем, если audit_logs не содержит деталей расписания.
            }
        }

        $result = [];
        foreach ($parsedRows as $item) {
            $tx = $item['tx'];
            $payload = $item['payload'];
            $orderNumber = $item['order_number'];
            $ps = ($orderNumber !== '' && isset($sessionsByOrder[$orderNumber]))
                ? $sessionsByOrder[$orderNumber]
                : null;

            $isExplicitOrphan = !empty($payload['orphan_order_refund']);
            $hasMissingSessionTickets = ($ps !== null && ($ticketCountBySession[(int)$ps['id']] ?? 0) === 0);
            $isDeletedCashTicketRefund = (
                (string)($payload['action'] ?? '') === 'refund'
                && empty($tx['existing_schedule_id'])
                && !empty($item['uids'])
            );
            if (!$isExplicitOrphan && !$hasMissingSessionTickets && !$isDeletedCashTicketRefund) {
                continue;
            }

            $candidateUids = $item['uids'];
            if (empty($candidateUids) && $ps !== null) {
                $psUids = json_decode((string)($ps['ticket_uids'] ?? '[]'), true);
                if (is_array($psUids)) {
                    foreach ($psUids as $uidItem) {
                        $uidStr = trim((string)$uidItem);
                        if ($uidStr !== '') {
                            $candidateUids[] = $uidStr;
                        }
                    }
                }
            }

            $seats = [];
            if ($ps !== null && !empty($ps['seats_payload'])) {
                $decodedSeats = json_decode((string)$ps['seats_payload'], true);
                if (is_array($decodedSeats)) {
                    $seats = array_values($decodedSeats);
                }
            } elseif (!empty($payload['seat_identifier'])) {
                $seats[] = [
                    'identifier' => (string)$payload['seat_identifier'],
                    'final_price' => (float)($payload['refund_amount'] ?? ((int)$tx['amount_cents'] / 100)),
                    'original_price' => (float)($payload['refund_amount'] ?? ((int)$tx['amount_cents'] / 100)),
                    'customer_segment' => (string)($payload['customer_segment'] ?? 'adult'),
                ];
            }

            if (!empty($candidateUids)) {
                $allCoveredByRefunds = true;
                foreach ($candidateUids as $uidVal) {
                    if (!isset($existingRefundUids[$uidVal])) {
                        $allCoveredByRefunds = false;
                        break;
                    }
                }
                if ($allCoveredByRefunds) {
                    continue;
                }
            }

            $scheduleId = (int)($tx['session_id'] ?: ($ps['session_id'] ?? 0));
            $auditMeta = $auditMetaBySchedule[$scheduleId] ?? [];
            $eventId = (int)($tx['schedule_event_id'] ?: ($ps['event_id'] ?? ($auditMeta['event_id'] ?? 0)));
            if ($eventFilter > 0 && $eventId !== $eventFilter) {
                continue;
            }

            $eventTitle = trim((string)($tx['schedule_event_title'] ?? ''));
            if ($eventTitle === '' && $ps !== null) {
                $eventTitle = trim((string)($ps['event_title'] ?? ''));
            }
            if ($eventTitle === '' && $ps !== null && !empty($ps['provider_response'])) {
                $provResp = json_decode((string)$ps['provider_response'], true);
                if (is_array($provResp) && !empty($provResp['DESC'])) {
                    $descTitle = trim((string)$provResp['DESC']);
                    $descTitle = (string)preg_replace('/^Tickets\s+/i', '', $descTitle);
                    if ($descTitle !== '') {
                        $eventTitle = $descTitle;
                    }
                }
            }
            if ($eventTitle === '' && !empty($auditMeta['event_title'])) {
                $eventTitle = (string)$auditMeta['event_title'];
            }
            if ($eventTitle === '') {
                $eventTitle = $scheduleId > 0 ? ('Удалённый сеанс #' . $scheduleId) : 'Удалённый сеанс';
            }

            $sessionStart = trim((string)($tx['schedule_start_time'] ?? ''));
            if ($sessionStart === '' && !empty($notifStartBySchedule[$scheduleId])) {
                $sessionStart = $notifStartBySchedule[$scheduleId];
            }
            if ($sessionStart === '' && !empty($auditMeta['start_time'])) {
                $sessionStart = (string)$auditMeta['start_time'];
            }

            $sourceName = trim((string)($payload['source'] ?? ''));
            $txPaymentMethod = strtolower(trim((string)($tx['payment_method'] ?? 'card')));
            $isCashierTx = ((string)($payload['action'] ?? '') === 'refund')
                || $txPaymentMethod !== 'card';
            $channel = $isCashierTx ? 'kassa' : 'web';
            $sourceKey = reporting_source_key($txPaymentMethod, $channel);
            if ($sourcesFilter !== null && !in_array($sourceKey, $sourcesFilter, true)) {
                continue;
            }

            $refundMethod = $isCashierTx
                ? strtolower(trim((string)($payload['refund_method'] ?? ($txPaymentMethod === 'cash' ? 'cash' : 'noncash'))))
                : 'bank';
            if (!in_array($refundMethod, ['cash', 'noncash', 'bank'], true)) {
                $refundMethod = 'bank';
            }
            $refundProvider = $isCashierTx
                ? trim((string)($payload['refund_provider'] ?? ''))
                : trim((string)($ps['provider'] ?? 'bcc'));
            $transactionRef = trim((string)(
                $payload['RRN']
                ?? $payload['INT_REF']
                ?? $payload['refund_transaction_id']
                ?? $payload['ORDER']
                ?? $payload['order']
                ?? ''
            ));

            $processedById = (int)($tx['user_id'] ?? 0);
            $origin = ($processedById > 0 || $sourceName === 'admin_bcc_order_refund' || $channel === 'kassa')
                ? 'cashier'
                : 'client';

            $reasonText = trim((string)($payload['reason'] ?? ''));
            if ($reasonText === '') {
                if ($sourceName === 'admin_bcc_order_refund') {
                    $reasonText = 'Возврат онлайн-заказа администратором через BCC (сеанс удалён)';
                } else {
                    $reasonText = 'Возврат через BCC (данные билетов удалены)';
                }
            }

            $customerName = trim((string)(
                ($ps['customer_name'] ?? '')
                ?: ($tx['customer_full_name'] ?? '')
                ?: ($ps['customer_email'] ?? '')
                ?: ($tx['customer_email_db'] ?? '')
                ?: ($ps['customer_phone'] ?? '')
                ?: ($tx['customer_phone_db'] ?? '')
            ));
            $customerEmail = trim((string)(($ps['customer_email'] ?? '') ?: ($tx['customer_email_db'] ?? '')));
            $customerPhone = trim((string)(($ps['customer_phone'] ?? '') ?: ($tx['customer_phone_db'] ?? '')));
            $purchasedAt = trim((string)($ps['created_at'] ?? $tx['created_at'] ?? ''));
            $createdAt = (string)$tx['created_at'];

            $ticketCount = max(count($candidateUids), count($seats), 1);
            $finalWeights = [];
            $originalWeights = [];
            for ($i = 0; $i < $ticketCount; $i++) {
                $seat = $seats[$i] ?? [];
                $seatFinal = is_numeric($seat['final_price'] ?? ($seat['price'] ?? null))
                    ? (int)round((float)($seat['final_price'] ?? $seat['price']) * 100)
                    : 0;
                $seatOrig = is_numeric($seat['original_price'] ?? null)
                    ? (int)round((float)$seat['original_price'] * 100)
                    : $seatFinal;
                $finalWeights[] = max(0, $seatFinal);
                $originalWeights[] = max($seatFinal, $seatOrig, 0);
            }

            $totalCents = max(0, (int)($tx['amount_cents'] ?? 0));
            $allocatedFinalCents = reporting_allocate_cents($totalCents, $finalWeights);
            $sumOrigWeights = array_sum($originalWeights);
            $allocatedOrigCents = $sumOrigWeights >= $totalCents
                ? $originalWeights
                : $allocatedFinalCents;

            for ($i = 0; $i < $ticketCount; $i++) {
                $uid = (string)($candidateUids[$i] ?? '');
                if ($uid !== '' && isset($existingRefundUids[$uid])) {
                    continue;
                }
                $seat = $seats[$i] ?? [];
                $seatSegment = strtolower(trim((string)($seat['customer_segment'] ?? $seat['segment'] ?? $payload['customer_segment'] ?? 'adult')));
                if ($seatSegment === '') {
                    $seatSegment = 'adult';
                }
                if ($segmentFilter !== '' && $seatSegment !== $segmentFilter) {
                    continue;
                }

                $finalAmount = round($allocatedFinalCents[$i] / 100, 2);
                $origAmount = round(max($allocatedFinalCents[$i], $allocatedOrigCents[$i]) / 100, 2);
                $discountAmount = round(max(0.0, $origAmount - $finalAmount), 2);
                $seatIdentifier = trim((string)($seat['identifier'] ?? ($seat['seat_identifier'] ?? '')));

                $result[] = [
                    'is_orphan' => true,
                    'cash_transaction_id' => (int)$tx['id'],
                    'id' => 0,
                    'ticket_id' => 0,
                    'ticket_uid' => $uid !== '' ? $uid : ($orderNumber !== '' ? ($orderNumber . '#' . ($i + 1)) : ('tx_' . (int)$tx['id'])),
                    'schedule_id' => $scheduleId,
                    'event_id' => $eventId,
                    'event_title' => $eventTitle,
                    'session_start' => $sessionStart,
                    'seat_identifier' => $seatIdentifier,
                    'customer_segment' => $seatSegment,
                    'original_price' => $origAmount,
                    'discount_amount' => $discountAmount,
                    'final_price' => $finalAmount,
                    'refund_amount' => $finalAmount,
                    'refund_status' => 'refunded',
                    'refund_method' => $refundMethod,
                    'refund_provider' => $refundProvider,
                    'refund_transaction_id' => $transactionRef,
                    'approved_at' => $createdAt,
                    'created_at' => $createdAt,
                    'purchased_at' => $purchasedAt,
                    'reason' => $reasonText,
                    'processed_by' => $processedById > 0 ? $processedById : null,
                    'processed_by_name' => (string)($tx['user_full_name'] ?? ''),
                    'processed_by_username' => (string)($tx['user_username'] ?? ''),
                    'origin' => $origin,
                    'channel' => $channel,
                    'tx_payment_method' => $txPaymentMethod,
                    'source_key' => $sourceKey,
                    'order_number' => $orderNumber,
                    'customer_name' => $customerName,
                    'customer_email' => $customerEmail,
                    'customer_phone' => $customerPhone,
                    'promo_code' => '',
                    'gift_selected' => 0,
                    'gift_name' => '',
                    'gift_price' => 0,
                ];
            }
        }

        return $result;
    }
}

if (!function_exists('reporting_orphan_refund_as_ticket_row')) {
    /**
     * Преобразует запись осиротевшего возврата в структуру строки билета для отчётов и Excel.
     *
     * @param array<string, mixed> $orphanRefund
     * @return array<string, mixed>
     */
    function reporting_orphan_refund_as_ticket_row(array $orphanRefund): array
    {
        return [
            'id' => 0,
            'ticket_uid' => (string)($orphanRefund['ticket_uid'] ?? ''),
            'seat_identifier' => (string)($orphanRefund['seat_identifier'] ?? ''),
            'original_price' => (float)($orphanRefund['original_price'] ?? 0),
            'final_price' => (float)($orphanRefund['final_price'] ?? 0),
            'discount' => 0,
            'discount_amount' => (float)($orphanRefund['discount_amount'] ?? 0),
            'promo_code' => '',
            'schedule_id' => (int)($orphanRefund['schedule_id'] ?? 0),
            'customer_segment' => (string)($orphanRefund['customer_segment'] ?? 'adult'),
            'gift_selected' => 0,
            'gift_name' => '',
            'gift_price' => 0,
            'channel' => (string)($orphanRefund['channel'] ?? 'web'),
            'payment_status' => 'paid',
            'status' => 'cancelled',
            'refund_status' => 'refunded',
            'refund_at' => (string)($orphanRefund['created_at'] ?? ''),
            'payment_provider' => (string)($orphanRefund['refund_provider'] ?? 'bcc'),
            'purchased_at' => (string)($orphanRefund['purchased_at'] ?? ''),
            'seat_zone' => '',
            'seat_group' => '',
            'seat_type' => '',
            'is_checked_in' => 0,
            'customer_email' => (string)($orphanRefund['customer_email'] ?? ''),
            'customer_phone' => (string)($orphanRefund['customer_phone'] ?? ''),
            'payment_transaction_id' => (int)($orphanRefund['cash_transaction_id'] ?? 0),
            'tx_payment_method' => (string)($orphanRefund['tx_payment_method'] ?? 'card'),
            'order_number' => (string)($orphanRefund['order_number'] ?? ''),
            'customer_name' => (string)($orphanRefund['customer_name'] ?? ''),
            'event_title' => (string)($orphanRefund['event_title'] ?? ''),
            'session_start' => (string)($orphanRefund['session_start'] ?? ''),
            'refund_record_amount' => (float)($orphanRefund['refund_amount'] ?? 0),
            'refund_record_method' => (string)($orphanRefund['refund_method'] ?? 'bank'),
            'refund_record_provider' => (string)($orphanRefund['refund_provider'] ?? 'bcc'),
            'refund_record_transaction_id' => (string)($orphanRefund['refund_transaction_id'] ?? ''),
            'refund_processed_by' => $orphanRefund['processed_by'] ?? null,
            'refund_record_reason' => (string)($orphanRefund['reason'] ?? ''),
        ];
    }
}
