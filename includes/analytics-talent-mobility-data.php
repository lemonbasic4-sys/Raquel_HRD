<?php
// Applied career events in the selected period. All-time results are grouped by year.
$mobility_period = in_array($_GET['mobility_period'] ?? '', ['6m', '12m', 'all'], true)
    ? $_GET['mobility_period'] : '6m';
$mobility_period_label = match ($mobility_period) {
    '12m' => 'Last 12 calendar months',
    'all' => 'All recorded years',
    default => 'Last 6 calendar months'
};
$mobility_month_count = $mobility_period === '12m' ? 12 : 6;
$mobility_start = $mobility_period === 'all' ? null
    : date('Y-m-01', strtotime('-' . ($mobility_month_count - 1) . ' months'));
$mobility_end = date('Y-m-01', strtotime('+1 month'));
$movement_months = [];
$movement_types = ['Promotion' => [], 'Transfer' => [], 'Demotion' => [], 'Role Change' => []];
$movement_employee_ids = [];
if ($mobility_start !== null) {
    for ($monthOffset = $mobility_month_count - 1; $monthOffset >= 0; $monthOffset--) {
        $monthDate = strtotime(date('Y-m-01') . " -$monthOffset months");
        $monthKey = date('Y-m', $monthDate);
        $movement_months[$monthKey] = date('M Y', $monthDate);
        foreach ($movement_types as &$series) $series[$monthKey] = 0;
        unset($series);
    }
}
$record_mobility = static function (string $type, string $eventDate, int $employeeId) use
    (&$movement_months, &$movement_types, &$movement_employee_ids, $mobility_period): void {
    $key = substr($eventDate, 0, $mobility_period === 'all' ? 4 : 7);
    if (!isset($movement_months[$key])) {
        $movement_months[$key] = $mobility_period === 'all' ? $key : date('M Y', strtotime($eventDate));
        foreach ($movement_types as &$series) $series[$key] = 0;
        unset($series);
    }
    $movement_types[$type][$key]++;
    $movement_employee_ids[$employeeId] = true;
};

$legacy_promotions = [];
$promotion_events = [];
$date_filter = $mobility_start === null ? '' : ' AND cm.effective_date >= ? AND cm.effective_date < ?';
$career_stmt = $conn->prepare("SELECT cm.employee_id, cm.movement_type, cm.new_position,
        cm.effective_date AS event_date
    FROM career_movements cm
    WHERE cm.approval_status = 'Approved' AND cm.is_applied = 1
    $date_filter");
if ($mobility_start !== null) $career_stmt->bind_param('ss', $mobility_start, $mobility_end);
$career_stmt->execute();
foreach ($career_stmt->get_result() as $event) {
    if ($event['movement_type'] === 'Promotion') {
        $legacy_promotions[] = $event;
        continue;
    }
    $record_mobility($event['movement_type'], $event['event_date'], (int)$event['employee_id']);
}
$career_stmt->close();

$succession_table_ready = $conn->query("SHOW TABLES LIKE 'succession_endorsements'")->num_rows > 0;
if ($succession_table_ready) {
    $promotion_date_filter = $mobility_start === null ? '' : ' AND se.applied_at >= ? AND se.applied_at < ?';
    $promotion_stmt = $conn->prepare("SELECT se.employee_id, jt.job_title AS target_position,
            DATE(se.applied_at) AS event_date
        FROM succession_endorsements se
        JOIN job_titles jt ON jt.job_title_id = se.target_job_title_id
        WHERE se.status = 'Approved' AND se.applied_at IS NOT NULL
        $promotion_date_filter");
    if ($mobility_start !== null) $promotion_stmt->bind_param('ss', $mobility_start, $mobility_end);
    $promotion_stmt->execute();
    foreach ($promotion_stmt->get_result() as $event) {
        $record_mobility('Promotion', $event['event_date'], (int)$event['employee_id']);
        $promotion_events[(int)$event['employee_id'] . '|' . strtolower(trim($event['target_position']))][] = $event['event_date'];
    }
    $promotion_stmt->close();
}
foreach ($legacy_promotions as $event) {
    $key = (int)$event['employee_id'] . '|' . strtolower(trim($event['new_position']));
    $same_promotion = false;
    foreach ($promotion_events[$key] ?? [] as $appliedDate) {
        if (abs(strtotime($event['event_date']) - strtotime($appliedDate)) <= 31 * 86400) {
            $same_promotion = true;
            break;
        }
    }
    if ($same_promotion) continue;
    $record_mobility('Promotion', $event['event_date'], (int)$event['employee_id']);
}

$sorted_keys = array_keys($movement_months);
sort($sorted_keys);
$sorted_months = [];
foreach ($sorted_keys as $key) $sorted_months[] = $movement_months[$key];
$movement_summary = ['employees' => count($movement_employee_ids)];
foreach ($movement_types as $type => &$series) {
    $movement_summary[$type] = array_sum($series);
    $series = array_map(static fn($key) => $series[$key] ?? 0, $sorted_keys);
}
unset($series);
$movement_months = $sorted_months;
$movement_total = array_sum(array_intersect_key($movement_summary, $movement_types));
