<?php
declare(strict_types=1);

/**
 * Helper kiểm tra và tự động đóng các tin tìm đối / ghép kèo đã qua giờ đá (Asia/Ho_Chi_Minh).
 */

function parse_matchmaking_slot_start_minutes(string $slotTime): ?int {
    if (!preg_match('/(\d{1,2}):(\d{2})/', trim($slotTime), $m)) {
        return null;
    }
    $h = (int)$m[1];
    $min = (int)$m[2];
    if ($h < 0 || $h > 23 || $min < 0 || $min > 59) {
        return null;
    }
    return ($h * 60) + $min;
}

function is_matchmaking_slot_past(string $matchDate, string $slotTime, ?int $nowTs = null): bool {
    $cleanDate = substr(trim($matchDate), 0, 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $cleanDate)) {
        return true;
    }
    $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
    $now = $nowTs !== null
        ? (new DateTimeImmutable('@' . $nowTs))->setTimezone($tz)
        : new DateTimeImmutable('now', $tz);
    $today = $now->format('Y-m-d');
    if ($cleanDate < $today) {
        return true;
    }
    if ($cleanDate > $today) {
        return false;
    }
    $startMin = parse_matchmaking_slot_start_minutes($slotTime);
    if ($startMin === null) {
        return true;
    }
    $nowMin = ((int)$now->format('H') * 60) + (int)$now->format('i');
    return $startMin <= $nowMin;
}

function close_expired_matchmaking_posts(PDO $pdo, ?int $nowTs = null): int {
    $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
    $now = $nowTs !== null
        ? (new DateTimeImmutable('@' . $nowTs))->setTimezone($tz)
        : new DateTimeImmutable('now', $tz);
    $today = $now->format('Y-m-d');
    $closedCount = 0;

    $pastStmt = $pdo->prepare("
        UPDATE matchmaking_posts
        SET status = 'closed'
        WHERE status IN ('open', 'pending')
          AND match_date < ?
    ");
    $pastStmt->execute([$today]);
    $closedCount += $pastStmt->rowCount();

    $todayStmt = $pdo->prepare("
        SELECT id, match_date, slot_time
        FROM matchmaking_posts
        WHERE status IN ('open', 'pending')
          AND match_date = ?
    ");
    $todayStmt->execute([$today]);
    $expiredIds = [];
    foreach ($todayStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        if (is_matchmaking_slot_past((string)$row['match_date'], (string)($row['slot_time'] ?? ''), $now->getTimestamp())) {
            $expiredIds[] = (int)$row['id'];
        }
    }
    if (!empty($expiredIds)) {
        $ph = implode(',', array_fill(0, count($expiredIds), '?'));
        $updToday = $pdo->prepare("UPDATE matchmaking_posts SET status = 'closed' WHERE id IN ({$ph}) AND status IN ('open', 'pending')");
        $updToday->execute($expiredIds);
        $closedCount += $updToday->rowCount();
    }

    return $closedCount;
}

function sanitize_matchmaking_public_name(string $name): string {
    $cleaned = preg_replace('/\s*\([a-zA-Z0-9_.-]{3,30}\)\s*/u', ' ', trim($name));
    $cleaned = preg_replace('/\s{2,}/u', ' ', (string)$cleaned);
    return trim((string)$cleaned);
}

function mask_matchmaking_public_note(string $note): string {
    if ($note === '') {
        return '';
    }
    $masked = preg_replace_callback(
        '/(?<!\d)(?:\+?84|0)(?:[\s.\-_]*\d){8,10}(?!\d)/u',
        static function (array $m): string {
            $digits = preg_replace('/\D+/', '', $m[0]) ?? '';
            if (strlen($digits) === 11 && str_starts_with($digits, '84')) {
                $digits = '0' . substr($digits, 2);
            }
            if (strlen($digits) < 9 || strlen($digits) > 11) {
                return $m[0];
            }
            return substr($digits, 0, 4) . '***' . substr($digits, -3);
        },
        $note
    );
    return $masked !== null ? $masked : $note;
}
