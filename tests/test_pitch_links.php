<?php
declare(strict_types=1);

require_once __DIR__ . '/../api/services/pitch_links.php';

$passed = 0;
$failed = 0;

function assert_eq($actual, $expected, string $label): void {
    global $passed, $failed;
    if ($actual === $expected) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label} | expected=" . json_encode($expected) . " actual=" . json_encode($actual) . "\n";
    }
}

assert_eq(get_conflicting_pitch_ids('P11-GH'), ['P11-GH', 'P7-A', 'P7-B'], 'P11-GH maps to P7-A and P7-B');
assert_eq(get_conflicting_pitch_ids('P7-A'), ['P7-A', 'P11-GH'], 'P7-A maps to P11-GH');
assert_eq(get_conflicting_pitch_ids('P7-B'), ['P7-B', 'P11-GH'], 'P7-B maps to P11-GH');
assert_eq(get_conflicting_pitch_ids('p7-a'), ['p7-a', 'P11-GH'], 'Case-insensitive lookup keeps original pitch id first');
assert_eq(get_conflicting_pitch_ids('P5-A'), ['P5-A'], 'Unlinked pitch returns only itself');
assert_eq(get_conflicting_pitch_ids(''), [], 'Empty pitch id returns empty array');
assert_eq(sql_in_placeholders(['P11-GH', 'P7-A', 'P7-B']), '?, ?, ?', 'SQL IN placeholders for 3 items');

echo "\nSummary: {$passed} PASS, {$failed} FAIL\n";
exit($failed > 0 ? 1 : 0);
