<?php
// Trợ thủ kiểm tra trùng lịch đặt sân & lịch bảo trì

require_once __DIR__ . '/pitch_links.php';

function format_pitch_display_label(string $nameOrId, bool $capitalize = true): string {
    $clean = trim(preg_replace('/\s+/', ' ', $nameOrId) ?? '');
    $clean = preg_replace('/^(?:Sân\s+)+/iu', 'Sân ', $clean) ?? $clean;
    if ($clean === '') {
        return $capitalize ? 'Sân bóng' : 'sân bóng';
    }
    if (preg_match('/^Sân\b/iu', $clean)) {
        return $capitalize ? ('Sân' . mb_substr($clean, 3, null, 'UTF-8')) : ('sân' . mb_substr($clean, 3, null, 'UTF-8'));
    }
    return ($capitalize ? 'Sân ' : 'sân ') . $clean;
}

function parse_time_to_minutes(string $hhmm): ?int {
    if (!preg_match('/^(\d{1,2}):(\d{2})$/', trim($hhmm), $m)) {
        return null;
    }
    $h = (int)$m[1];
    $min = (int)$m[2];
    if ($h < 0 || $h > 23 || $min < 0 || $min > 59) {
        return null;
    }
    return ($h * 60) + $min;
}

function parse_slot_time_range(string $slotTime): ?array {
    if (preg_match('/(\d{1,2}:\d{2})\s*-\s*(\d{1,2}:\d{2})/', $slotTime, $m)) {
        $s = parse_time_to_minutes($m[1]);
        $e = parse_time_to_minutes($m[2]);
        if ($s !== null && $e !== null && $e > $s) {
            return ['startMin' => $s, 'endMin' => $e, 'start' => $m[1], 'end' => $m[2]];
        }
    }
    return null;
}

function time_ranges_overlap(int $aStart, int $aEnd, int $bStart, int $bEnd): bool {
    return ($aStart < $bEnd) && ($bStart < $aEnd);
}

function booking_occurrence_dates(array $booking): array {
    $startDate = (string)($booking['booking_date'] ?? $booking['date'] ?? '');
    $start = DateTimeImmutable::createFromFormat('!Y-m-d', $startDate);
    if (!$start || $start->format('Y-m-d') !== $startDate) {
        throw new InvalidArgumentException('Ngày bắt đầu đơn đặt sân không hợp lệ.');
    }
    $weeks = max(1, (int)($booking['weeks_count'] ?? $booking['weeksCount'] ?? 1));
    $dates = [];
    for ($week = 0; $week < $weeks; $week++) {
        $dates[] = $start->modify('+' . ($week * 7) . ' days')->format('Y-m-d');
    }
    return $dates;
}

function booking_date_condition_sql(string $alias = 'b'): string {
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $alias)) {
        throw new InvalidArgumentException('Bí danh bảng đặt sân không hợp lệ.');
    }
    return "(DATEDIFF(?, {$alias}.booking_date) BETWEEN 0 AND 7 * (GREATEST(1, COALESCE({$alias}.weeks_count, 1)) - 1)"
        . " AND MOD(DATEDIFF(?, {$alias}.booking_date), 7) = 0)";
}

function booking_conflict_query_sql(int $pitchCount = 1): string {
    $dateCondition = booking_date_condition_sql('b');
    $pitchPlaceholders = implode(', ', array_fill(0, max(1, $pitchCount), '?'));
    return "SELECT b.code
            FROM bookings b
            JOIN time_slots occupied_slot ON occupied_slot.id = b.slot_id
            JOIN time_slots requested_slot ON requested_slot.id = ?
            WHERE b.pitch_id IN ({$pitchPlaceholders})
              AND {$dateCondition}
              AND TIME(occupied_slot.start_time) < TIME(requested_slot.end_time)
              AND TIME(requested_slot.start_time) < TIME(occupied_slot.end_time)
              AND b.code <> ?
              AND b.status NOT IN ('Đã hủy', 'Khách chưa đến')
              AND b.payment_status NOT IN ('Đã hủy', 'Tịch thu cọc 30%', 'Đã hoàn cọc 100%', 'Đã hoàn cọc 50%', 'Chờ hoàn cọc 100%', 'Chờ hoàn cọc 50%', 'Bảo lưu cọc 30%', 'Phạt 50% cọc')
            LIMIT 1";
}

function find_booking_conflict(PDO $pdo, string $pitchId, string $date, string $slotId, string $excludeCode = ''): ?array {
    if (!$pdo->inTransaction()) {
        throw new LogicException('Kiểm tra trùng lịch phải nằm trong giao dịch đã khóa sân.');
    }
    $conflictIds = get_conflicting_pitch_ids($pitchId);
    $stmt = $pdo->prepare(booking_conflict_query_sql(count($conflictIds)) . ' FOR UPDATE');
    $stmt->execute(array_merge([$slotId], $conflictIds, [$date, $date, $excludeCode]));
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function find_active_maintenance_for_slot(?PDO $pdo, string $pitchId, string $date, string $slotTime = ''): ?array {
    if (!$pdo || $pitchId === '' || $date === '') {
        return null;
    }
    try {
        $conflictIds = get_conflicting_pitch_ids($pitchId);
        $ph = sql_in_placeholders($conflictIds);
        $stmt = $pdo->prepare("
            SELECT id, pitch_id, start_date, end_date, start_time, end_time, reason, status
            FROM pitch_maintenance
            WHERE pitch_id IN ({$ph})
              AND status IN ('scheduled', 'in_progress')
              AND ? BETWEEN start_date AND end_date
            ORDER BY id DESC
        ");
        $stmt->execute(array_merge($conflictIds, [$date]));
        $rows = $stmt->fetchAll();
        if (empty($rows)) {
            return null;
        }
        $slotRange = parse_slot_time_range($slotTime);
        foreach ($rows as $row) {
            if ($slotRange === null) {
                return $row;
            }
            $mStart = parse_time_to_minutes((string)($row['start_time'] ?? '05:30')) ?? (5 * 60 + 30);
            $mEnd   = parse_time_to_minutes((string)($row['end_time'] ?? '23:00')) ?? (23 * 60);
            if ($mEnd <= $mStart) {
                return $row;
            }
            if (time_ranges_overlap($slotRange['startMin'], $slotRange['endMin'], $mStart, $mEnd)) {
                return $row;
            }
        }
        return null;
    } catch (Exception $e) {
        error_log("[MAINTENANCE CHECK WARN] " . $e->getMessage());
        return null;
    }
}

function get_pitch_maintenance_detail(PDO $pdo, string $pitchId, string $date, string $slotTime = '', ?string $slotId = null): ?array {
    try {
        $conflictIds = get_conflicting_pitch_ids($pitchId);
        $ph = sql_in_placeholders($conflictIds);

        $pStmt = $pdo->prepare("SELECT id, name, status FROM pitches WHERE id IN ({$ph}) AND status = 'Bảo trì' LIMIT 1");
        $pStmt->execute($conflictIds);
        $maintPitch = $pStmt->fetch(PDO::FETCH_ASSOC);
        if ($maintPitch) {
            return [
                'source'     => 'pitch_status',
                'pitch_id'   => $maintPitch['id'],
                'pitch_name' => $maintPitch['name'] ?? $maintPitch['id'],
                'start_date' => $date,
                'end_date'   => $date,
                'start_time' => '05:30',
                'end_time'   => '23:00',
                'reason'     => format_pitch_display_label((string)($maintPitch['name'] ?? $maintPitch['id']), true) . ' đang ở trạng thái Bảo trì',
                'status'     => 'in_progress'
            ];
        }

        if ($slotTime === '' && $slotId !== null && $slotId !== '') {
            $sStmt = $pdo->prepare("SELECT slot_time FROM time_slots WHERE id = ? LIMIT 1");
            $sStmt->execute([$slotId]);
            $slotTime = (string)($sStmt->fetchColumn() ?: '');
        }

        $row = find_active_maintenance_for_slot($pdo, $pitchId, $date, $slotTime);
        if ($row) {
            $row['source'] = 'pitch_maintenance';
            return $row;
        }
        return null;
    } catch (Exception $e) {
        error_log("[PITCH MAINTENANCE DETAIL WARN] " . $e->getMessage());
        return null;
    }
}

function is_pitch_in_maintenance(PDO $pdo, string $pitchId, string $date, string $slotTime = '', ?string $slotId = null): bool {
    return get_pitch_maintenance_detail($pdo, $pitchId, $date, $slotTime, $slotId) !== null;
}

function get_booking_maintenance_detail(PDO $pdo, array $bookingRow): ?array {
    if (!empty($bookingRow['maintenance_affected'])) {
        return [
            'source' => 'booking_flag',
            'reason' => trim((string)($bookingRow['maintenance_reason'] ?? '')) ?: 'Sân bóng có lịch bảo trì trùng khung giờ đặt',
        ];
    }
    $pitchId = trim((string)($bookingRow['pitch_id'] ?? ''));
    if ($pitchId === '') {
        return null;
    }
    $slotTime = (string)($bookingRow['slot_time'] ?? '');
    $slotId   = isset($bookingRow['slot_id']) ? (string)$bookingRow['slot_id'] : null;
    $dates    = booking_occurrence_dates($bookingRow);
    foreach ($dates as $d) {
        $detail = get_pitch_maintenance_detail($pdo, $pitchId, $d, $slotTime, $slotId);
        if ($detail !== null) {
            return $detail;
        }
    }
    return null;
}

function find_maintenance_affected_bookings(PDO $pdo, string $pitchId, string $startDate, string $endDate, string $startTime = '05:30', string $endTime = '23:00'): array {
    try {
        $mStart = parse_time_to_minutes($startTime) ?? (5 * 60 + 30);
        $mEnd   = parse_time_to_minutes($endTime) ?? (23 * 60);
        $conflictIds = get_conflicting_pitch_ids($pitchId);
        $ph = sql_in_placeholders($conflictIds);
        $hasMaintCols = function_exists('db_table_has_column') && db_table_has_column($pdo, 'bookings', 'maintenance_affected');
        $extraSelect = $hasMaintCols ? ', maintenance_affected, maintenance_reason' : '';
        $stmt = $pdo->prepare("
            SELECT id, code, customer_name, phone, pitch_id, booking_date, slot_id, slot_time, status, payment_status, total_price, deposit_amount, paid_amount, weeks_count{$extraSelect}
            FROM bookings
            WHERE pitch_id IN ({$ph})
              AND booking_date BETWEEN ? AND ?
              AND status NOT IN ('Đã hủy', 'Khách chưa đến', 'Hoàn thành')
              AND payment_status NOT IN ('Đã hủy', 'Tịch thu cọc 30%', 'Đã hoàn cọc 100%', 'Đã hoàn cọc 50%', 'Chờ hoàn cọc 100%', 'Chờ hoàn cọc 50%', 'Bảo lưu cọc 30%', 'Phạt 50% cọc')
            ORDER BY booking_date ASC, slot_time ASC
        ");
        $stmt->execute(array_merge($conflictIds, [$startDate, $endDate]));
        $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $affected = [];
        foreach ($candidates as $row) {
            $slotRange = parse_slot_time_range((string)($row['slot_time'] ?? ''));
            if ($slotRange === null || $mEnd <= $mStart || time_ranges_overlap($slotRange['startMin'], $slotRange['endMin'], $mStart, $mEnd)) {
                $paidAmt = (int)($row['paid_amount'] ?? 0);
                $paySt   = (string)($row['payment_status'] ?? '');
                $isPaid  = $paidAmt > 0 || (mb_stripos($paySt, 'Đã cọc') !== false) || in_array($paySt, ['Đã thanh toán đủ', 'Đã thanh toán 100%', 'deposited', 'completed', 'paid'], true);
                $affected[] = [
                    'id'                  => (int)$row['id'],
                    'code'                => $row['code'],
                    'pitchId'             => $row['pitch_id'],
                    'customerName'        => $row['customer_name'],
                    'phone'               => $row['phone'],
                    'bookingDate'         => $row['booking_date'],
                    'slotId'              => $row['slot_id'],
                    'slotTime'            => $row['slot_time'],
                    'status'              => $row['status'],
                    'paymentStatus'       => $row['payment_status'],
                    'totalPrice'          => (int)($row['total_price'] ?? 0),
                    'depositAmount'       => (int)($row['deposit_amount'] ?? 0),
                    'paidAmount'          => $paidAmt,
                    'weeksCount'          => (int)($row['weeks_count'] ?? 1),
                    'isPaid'              => $isPaid,
                    'maintenanceAffected' => !empty($row['maintenance_affected']),
                    'maintenanceReason'   => $row['maintenance_reason'] ?? null,
                ];
            }
        }
        return $affected;
    } catch (Exception $e) {
        error_log("[MAINTENANCE AFFECTED WARN] " . $e->getMessage());
        return [];
    }
}
