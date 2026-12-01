<?php
// Compare each employee's two most recent reportable results in the selected evaluation group.
$performance_movement = ['improved' => 0, 'declined' => 0, 'unchanged' => 0, 'comparable' => 0];
$latest_rating_snapshot = ['Outstanding' => 0, 'Exceeds Expectations' => 0,
    'Meets Expectations' => 0, 'Needs Improvement' => 0];
$declining_employees = [];
$movement_q = $conn->prepare("SELECT CONCAT(e.first_name, ' ', e.last_name) AS employee_name,
        recent.latest_score, recent.latest_level, recent.previous_score, recent.latest_date
    FROM (
        SELECT ranked.employee_id,
            MAX(CASE WHEN ranked.result_rank = 1 THEN ranked.total_score END) AS latest_score,
            MAX(CASE WHEN ranked.result_rank = 1 THEN ranked.performance_level END) AS latest_level,
            MAX(CASE WHEN ranked.result_rank = 2 THEN ranked.total_score END) AS previous_score,
            MAX(CASE WHEN ranked.result_rank = 1 THEN ranked.report_date END) AS latest_date
        FROM (
            SELECT ev.employee_id, ev.total_score, ev.performance_level,
                $reportDate AS report_date,
                ROW_NUMBER() OVER (PARTITION BY ev.employee_id
                    ORDER BY COALESCE($reportDate, ev.evaluation_period_end) DESC, ev.evaluation_id DESC) AS result_rank
            FROM evaluations ev
            $where AND ev.employee_id NOT IN
                (SELECT employee_id FROM users WHERE role = 'Admin' AND employee_id IS NOT NULL)
        ) ranked
        WHERE ranked.result_rank <= 2
        GROUP BY ranked.employee_id
    ) recent
    JOIN employees e ON e.employee_id = recent.employee_id
    WHERE e.deleted_at IS NULL
    ORDER BY recent.latest_score ASC, employee_name ASC");
$movement_q->execute();
foreach ($movement_q->get_result() as $row) {
    $latest_level = $row['latest_level'] ?: getPerformanceLevel((float)$row['latest_score']);
    if (isset($latest_rating_snapshot[$latest_level])) $latest_rating_snapshot[$latest_level]++;
    if ($row['previous_score'] !== null) {
        $performance_movement['comparable']++;
        $difference = round((float)$row['latest_score'] - (float)$row['previous_score'], 2);
        if ($difference > 0) $performance_movement['improved']++;
        elseif ($difference < 0) {
            $performance_movement['declined']++;
            $row['score_change'] = $difference;
            $declining_employees[] = $row;
        }
        else $performance_movement['unchanged']++;
    }
}
$movement_q->close();
usort($declining_employees, static fn($a, $b) => $a['score_change'] <=> $b['score_change']);
