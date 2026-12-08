<?php
$birthdayToday = new DateTimeImmutable('today', new DateTimeZone('Asia/Manila'));
$birthdayMonthCounts = array_fill(1, 12, 0);
$birthdayMonthRows = annualQuery($conn, "SELECT MONTH(date_of_birth) AS birth_month, COUNT(*) AS employees
    FROM employees WHERE is_active=1 AND deleted_at IS NULL AND date_of_birth <= ?
    AND MONTH(date_of_birth)>0 AND DAY(date_of_birth)>0 GROUP BY MONTH(date_of_birth)", [$birthdayToday->format('Y-m-d')]);
foreach ($birthdayMonthRows as $monthRow) {
    $birthdayMonthCounts[(int)$monthRow['birth_month']] = (int)$monthRow['employees'];
}
$birthdaySearch = is_string($_GET['birthday_name'] ?? null) ? trim($_GET['birthday_name']) : '';
$birthdayMonth = filter_var($_GET['birthday_month'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]);
$birthdayFilters = array_filter($_GET, 'is_string');
unset($birthdayFilters['birthday_name'], $birthdayFilters['birthday_month']);
$birthdayFilters['tab'] = 'demographics';
$birthdayArgs = [$birthdayToday->format('Y-m-d')];
$birthdayCondition = '';
if ($birthdayMonth) {
    $birthdaySearch = '';
    $birthdayCondition = ' AND MONTH(e.date_of_birth) = ?';
    $birthdayArgs[] = $birthdayMonth;
} elseif ($birthdaySearch !== '') {
    $birthdayCondition = " AND LOCATE(?, CONCAT_WS(' ', e.first_name, e.last_name)) > 0";
    $birthdayArgs[] = $birthdaySearch;
}
$birthdayArgs[] = $birthdayMonth ? '01-01' : $birthdayToday->format('m-d');
$birthdayRows = annualQuery($conn, "SELECT e.first_name,e.last_name,d.department_name,YEAR(e.date_of_birth) AS birth_year,
        DATE_FORMAT(e.date_of_birth,'%m-%d') AS birthday_key,
        DATE_FORMAT(e.date_of_birth,'%b') AS birthday_month, DAY(e.date_of_birth) AS birthday_day
    FROM employees e LEFT JOIN departments d ON d.department_id=e.department_id
    WHERE e.is_active=1 AND e.deleted_at IS NULL AND e.date_of_birth <= ?
        AND MONTH(e.date_of_birth)>0 AND DAY(e.date_of_birth)>0 $birthdayCondition
    ORDER BY (birthday_key < ?), birthday_key, e.last_name,e.first_name,e.employee_id", $birthdayArgs);
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/analytics-birthdays.css">
<section class="birthday-panel mb-4" aria-labelledby="upcoming-birthdays">
    <header class="page-hero fadeup birthday-header">
        <div>
            <h2 id="upcoming-birthdays">Upcoming Birthdays</h2>
    <?php if ($birthdayMonth): ?>
        <p class="birthday-summary"><?= count($birthdayRows) ?> celebrating in <?= $birthdayToday->setDate(2000, $birthdayMonth, 1)->format('F') ?></p>
    <?php elseif ($birthdaySearch !== ''): ?>
        <p class="birthday-summary"><?= count($birthdayRows) ?> <?= count($birthdayRows) === 1 ? 'match' : 'matches' ?> across all months</p>
    <?php else: ?>
    <p class="birthday-summary"><?= count($birthdayRows) ?> active <?= count($birthdayRows) === 1 ? 'employee' : 'employees' ?> with a recorded birthday</p>
    <?php endif; ?>
        </div>
        <i class="fas fa-birthday-cake birthday-emblem" aria-hidden="true"></i>
    </header>
    <div class="birthday-content">
    <h3 class="h6">Active employee birthdays by month</h3>
    <nav class="birthday-months" aria-label="Filter birthdays by month">
        <?php foreach ($birthdayMonthCounts as $monthNumber => $employeeCount):
            $monthDate = $birthdayToday->setDate(2000, $monthNumber, 1);
            $monthQuery = http_build_query($birthdayFilters + ['birthday_month' => $monthNumber]);
        ?>
            <a href="?<?= e($monthQuery) ?>#upcoming-birthdays"
               aria-label="<?= $monthDate->format('F') ?> birthdays (<?= $employeeCount ?>)"
               <?= $birthdayMonth === $monthNumber ? 'aria-current="true"' : '' ?>>
                <span><?= $monthDate->format('M') ?></span>
                <strong><?= $employeeCount ?></strong>
            </a>
        <?php endforeach; ?>
    </nav>
    <form method="get" action="analytics.php#upcoming-birthdays" class="mb-3">
        <?php foreach ($birthdayFilters as $key => $value): ?>
            <input type="hidden" name="<?= e($key) ?>" value="<?= e($value) ?>">
        <?php endforeach; ?>
        <label class="form-label" for="birthday-name">Search employee birthdays across all months</label>
        <div class="birthday-controls">
            <input class="form-control" type="search" id="birthday-name" name="birthday_name" placeholder="First name, last name, or full name" value="<?= e($birthdaySearch) ?>">
            <button class="btn btn-primary" type="submit">Search</button>
            <?php if ($birthdaySearch !== '' || $birthdayMonth): ?>
                <a class="btn btn-outline-secondary" href="?<?= e(http_build_query($birthdayFilters)) ?>#upcoming-birthdays">Clear</a>
            <?php endif; ?>
        </div>
    </form>
    <?php if ($birthdayRows): ?>
        <ul class="birthday-list">
        <?php foreach ($birthdayRows as $birthdayEmployee):
            $birthdayYear = (int)$birthdayToday->format('Y');
            if ($birthdayEmployee['birthday_key'] < $birthdayToday->format('m-d')) {
                $birthdayYear++;
            }
            if ($birthdayEmployee['birthday_key'] === '02-29') {
                while (!checkdate(2, 29, $birthdayYear)) $birthdayYear++;
            }
            $birthdayAge = $birthdayYear - (int)$birthdayEmployee['birth_year'];
        ?>
            <li>
                <span class="birthday-date">
                    <span><?= e($birthdayEmployee['birthday_month']) ?></span>
                    <strong><?= (int)$birthdayEmployee['birthday_day'] ?></strong>
                </span>
                <div class="birthday-person">
                    <strong><?= e(trim($birthdayEmployee['first_name'].' '.$birthdayEmployee['last_name'])) ?></strong>
                    <span><?= e($birthdayEmployee['department_name'] ?: 'Unassigned') ?> &middot; Turns <?= $birthdayAge ?> in <?= $birthdayYear ?></span>
                </div>
                <?php if ($birthdayEmployee['birthday_key'] === $birthdayToday->format('m-d')): ?>
                    <strong class="birthday-today">Today</strong>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
        </ul>
    <?php else: ?>
        <p class="birthday-empty"><?= $birthdaySearch === '' ? 'No birthdays recorded for this period.' : 'No matching active employees with a recorded birthday.' ?></p>
    <?php endif; ?>
    </div>
</section>
