<?php
// One highest recorded education row per active employee. The latest row wins ties.
$demo_edu_levels = ['Elementary', 'Secondary', 'Senior High School', 'Vocational', 'College', 'Graduate Studies'];
$demo_edu_labels = ['Elementary', 'Secondary', 'Senior High School', 'Vocational', 'College Level', 'Graduate Studies'];
$demo_edu_raw = array_fill_keys($demo_edu_levels, 0);
$demo_education_people = [];
$demo_education_result = $conn->query("SELECT ee.education_level, ee.school_name, ee.degree_course,
    ee.highest_level_units, ee.year_graduated, e.employee_code, e.first_name, e.last_name
    FROM employee_education ee
    INNER JOIN employees e ON e.employee_id = ee.employee_id
    WHERE e.is_active = 1 AND e.deleted_at IS NULL
      AND NOT EXISTS (
        SELECT 1 FROM employee_education higher
        WHERE higher.employee_id = ee.employee_id
          AND (FIELD(higher.education_level, 'Elementary', 'Secondary', 'Senior High School', 'Vocational', 'College', 'Graduate Studies')
               > FIELD(ee.education_level, 'Elementary', 'Secondary', 'Senior High School', 'Vocational', 'College', 'Graduate Studies')
            OR (higher.education_level = ee.education_level AND higher.education_id > ee.education_id))
      )
    ORDER BY FIELD(ee.education_level, 'Elementary', 'Secondary', 'Senior High School', 'Vocational', 'College', 'Graduate Studies') DESC,
             e.last_name, e.first_name");
if ($demo_education_result) {
    while ($row = $demo_education_result->fetch_assoc()) {
        $demo_edu_raw[$row['education_level']]++;
        $demo_education_people[] = $row;
    }
}
$demo_edu_counts = array_map(fn($level) => $demo_edu_raw[$level], $demo_edu_levels);
