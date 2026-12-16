<?php

/**
 * Tra về danh sách mã sân có xung đột vật lý với $pitchId (bao gồm chính $pitchId).
 *
 * Ví dụ: Sân 11 ghép (P11-GH) được ghép từ Sân 7-A (P7-A) và Sân 7-B (P7-B),
 * nên đặt P11-GH sẽ khóa cả P7-A/P7-B và ngược lại.
 *
 * @param string $pitchId
 * @return string[]
 */
function get_conflicting_pitch_ids(string $pitchId): array {
    $pitchId = trim($pitchId);
    if ($pitchId === '') {
        return [];
    }

    static $linkMap = [
        'P11-GH' => ['P7-A', 'P7-B'],
        'P7-A'   => ['P11-GH'],
        'P7-B'   => ['P11-GH'],
        'P11-B'  => ['P7-C', 'P7-D'],
        'P7-C'   => ['P11-B'],
        'P7-D'   => ['P11-B'],
    ];

    $upperId = strtoupper($pitchId);
    $ids = [$pitchId];
    if (isset($linkMap[$upperId])) {
        foreach ($linkMap[$upperId] as $linked) {
            if (!in_array($linked, $ids, true)) {
                $ids[] = $linked;
            }
        }
    }
    return $ids;
}

/**
 * Tạo chuỗi placeholder (?, ?, ...) cho câu lệnh SQL IN (...).
 *
 * @param array $items
 * @return string
 */
function sql_in_placeholders(array $items): string {
    $count = count($items);
    if ($count <= 0) {
        return '?';
    }
    return implode(', ', array_fill(0, $count, '?'));
}

function is_test_pitch_record(array $pitch): bool {
    $name = (string)($pitch['name'] ?? '');
    $id = (string)($pitch['id'] ?? '');
    return preg_match('/\[\s*TEST\s*\]/iu', $name) === 1
        || preg_match('/(?:^|[-_])(?:QAV\d*|TEST\d*)(?:$|[-_])/i', $id) === 1;
}
