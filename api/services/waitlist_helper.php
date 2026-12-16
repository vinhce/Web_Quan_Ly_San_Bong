<?php
// Tính năng danh sách chờ (Waitlist) đã tắt — giữ chữ ký hàm no-op để không lỗi caller

function trigger_waitlist_notification(?PDO $pdo, string $pitchId, string $bookingDate, string $slotId, string $slotTime = '', ?array $actor = null, ?string $releasedCode = null): ?array {
    return null;
}

function expire_stale_waitlist_holds(?PDO $pdo): array {
    return ['expired_count' => 0, 'promoted_count' => 0];
}
