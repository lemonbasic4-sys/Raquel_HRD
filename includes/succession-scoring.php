<?php

/**
 * Computes optional credential/achievement extra points (0-20) for Succession Planning.
 * Purely read-only and additive: official evaluation scores are never altered, and
 * candidates with no recorded achievements/licenses receive +0 with no penalty.
 */
function successionComputeCredentialBonus(mysqli $conn, array $employeeIds): array
{
    $employeeIds = array_values(array_unique(array_filter(array_map('intval', $employeeIds), static fn($id) => $id > 0)));
    if (empty($employeeIds)) {
        return [];
    }

    $idList = implode(',', $employeeIds);
    $stats  = [];
    foreach ($employeeIds as $eid) {
        $stats[$eid] = [
            'license_count'    => 0,
            'college_count'    => 0,
            'grad_count'       => 0,
            'honor_count'      => 0,
            'recognition_count'=> 0,
            'training_count'   => 0,
            'training_hours'   => 0.0,
            'skill_count'      => 0,
            'membership_count' => 0,
            'voluntary_count'  => 0,
        ];
    }

    $applyRows = static function (mysqli $conn, string $sql, callable $assign): void {
        $res = $conn->query($sql);
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $assign((int) $r['employee_id'], $r);
            }
        }
    };

    $applyRows($conn, "SELECT employee_id, COUNT(*) AS cnt FROM employee_eligibility WHERE employee_id IN ({$idList}) GROUP BY employee_id",
        static function (int $eid, array $r) use (&$stats): void { $stats[$eid]['license_count'] = (int) $r['cnt']; });

    $applyRows($conn, "SELECT employee_id,
            SUM(CASE WHEN LOWER(education_level) LIKE '%college%' THEN 1 ELSE 0 END) AS college_cnt,
            SUM(CASE WHEN LOWER(education_level) LIKE '%graduate%' THEN 1 ELSE 0 END) AS grad_cnt,
            SUM(CASE WHEN TRIM(COALESCE(honors_received, '')) <> '' THEN 1 ELSE 0 END) AS honor_cnt
        FROM employee_education WHERE employee_id IN ({$idList}) GROUP BY employee_id",
        static function (int $eid, array $r) use (&$stats): void {
            $stats[$eid]['college_count'] = (int) $r['college_cnt'];
            $stats[$eid]['grad_count']    = (int) $r['grad_cnt'];
            $stats[$eid]['honor_count']   = (int) $r['honor_cnt'];
        });

    $applyRows($conn, "SELECT employee_id, COUNT(*) AS cnt FROM employee_recognitions WHERE employee_id IN ({$idList}) GROUP BY employee_id",
        static function (int $eid, array $r) use (&$stats): void { $stats[$eid]['recognition_count'] = (int) $r['cnt']; });

    $applyRows($conn, "SELECT employee_id, COUNT(*) AS cnt, COALESCE(SUM(no_of_hours), 0) AS hrs FROM employee_trainings WHERE employee_id IN ({$idList}) GROUP BY employee_id",
        static function (int $eid, array $r) use (&$stats): void {
            $stats[$eid]['training_count'] = (int) $r['cnt'];
            $stats[$eid]['training_hours'] = round((float) $r['hrs'], 1);
        });

    $applyRows($conn, "SELECT employee_id, COUNT(*) AS cnt FROM employee_skills WHERE employee_id IN ({$idList}) GROUP BY employee_id",
        static function (int $eid, array $r) use (&$stats): void { $stats[$eid]['skill_count'] = (int) $r['cnt']; });

    $applyRows($conn, "SELECT employee_id, COUNT(*) AS cnt FROM employee_memberships WHERE employee_id IN ({$idList}) GROUP BY employee_id",
        static function (int $eid, array $r) use (&$stats): void { $stats[$eid]['membership_count'] = (int) $r['cnt']; });

    $applyRows($conn, "SELECT employee_id, COUNT(*) AS cnt FROM employee_voluntary_work WHERE employee_id IN ({$idList}) GROUP BY employee_id",
        static function (int $eid, array $r) use (&$stats): void { $stats[$eid]['voluntary_count'] = (int) $r['cnt']; });

    $results = [];
    foreach ($stats as $eid => $s) {
        $licensePts = $s['license_count'] >= 2 ? 7 : ($s['license_count'] === 1 ? 5 : 0);
        $eduPts     = $s['grad_count'] > 0 ? 5 : ($s['college_count'] > 0 ? 3 : 0);
        $awardsTotal = $s['recognition_count'] + $s['honor_count'];
        $awardPts   = $awardsTotal >= 2 ? 4 : ($awardsTotal === 1 ? 2 : 0);
        $trainPts   = $s['training_hours'] >= 40 ? 3 : ($s['training_hours'] >= 16 ? 2 : ($s['training_count'] > 0 ? 1 : 0));
        $involvPts  = ($s['skill_count'] > 0 || $s['membership_count'] > 0 || $s['voluntary_count'] > 0) ? 1 : 0;

        $totalBonus = $licensePts + $eduPts + $awardPts + $trainPts + $involvPts;

        $results[$eid] = [
            'extra_points'      => $totalBonus,
            'max_extra_points'  => 20,
            'license_count'     => $s['license_count'],
            'award_count'       => $awardsTotal,
            'training_count'    => $s['training_count'],
            'training_hours'    => $s['training_hours'],
            'has_college'       => $s['college_count'] > 0,
            'has_grad'          => $s['grad_count'] > 0,
            'skill_count'       => $s['skill_count'],
            'membership_count'  => $s['membership_count'],
            'voluntary_count'   => $s['voluntary_count'],
            'breakdown'         => [
                'licenses'     => $licensePts,
                'education'    => $eduPts,
                'achievements' => $awardPts,
                'trainings'    => $trainPts,
                'involvement'  => $involvPts,
            ],
        ];
    }

    return $results;
}
