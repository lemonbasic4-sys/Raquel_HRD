<?php
require_once '../includes/session-check.php';
checkRole(['HR Manager']);
require_once '../includes/functions.php';
$positionOptions = $conn->query("SELECT jt.job_title_id, jt.job_title, jt.department_id, jt.rank_category_id, jt.reports_to, jt.is_active, d.department_name, rc.rank_name, rc.level_order
    FROM job_titles jt LEFT JOIN departments d ON d.department_id = jt.department_id
    LEFT JOIN rank_categories rc ON rc.rank_category_id = jt.rank_category_id
    ORDER BY d.department_name, jt.job_title")->fetch_all(MYSQLI_ASSOC);
$positions = array_column($positionOptions, null, 'job_title_id');
$rawChildren = [];
foreach ($positions as $id => $position) {
    $parent = (int)$position['reports_to'];
    $rawChildren[isset($positions[$parent]) ? $parent : 0][] = $id;
}

// Merge title levels within the same reporting branch, including levels that report to each other.
$flowNodes = $flowChildren = $groupIds = $visitedPositions = [];
$groupPosition = function ($id, $parentGroup) use (&$groupPosition, &$flowNodes, &$flowChildren, &$groupIds, &$visitedPositions, $positions, $rawChildren) {
    if (isset($visitedPositions[$id])) return;
    $visitedPositions[$id] = true;
    $position = $positions[$id];
    $title = preg_replace('/\s+(?:[IVX]+|[0-9]+)$/i', '', trim($position['job_title']));
    $family = $position['department_id'].'/'.$position['rank_category_id'].'/'.strtolower($title);
    if ($parentGroup && $flowNodes[$parentGroup]['family'] === $family) {
        $group = $parentGroup;
    } else {
        $group = $groupIds[$parentGroup][$family] ?? $id;
        if (!isset($flowNodes[$group])) {
            $groupIds[$parentGroup][$family] = $group;
            $position['job_title'] = $title;
            $position['family'] = $family;
            $flowNodes[$group] = $position;
            $flowChildren[$parentGroup][] = $group;
        }
    }
    if ($position['is_active']) $flowNodes[$group]['is_active'] = true;
    foreach ($rawChildren[$id] ?? [] as $child) $groupPosition($child, $group);
};
foreach ($rawChildren[0] ?? [] as $root) $groupPosition($root, 0);

$renderFlow = function ($id, $expanded = false) use (&$renderFlow, $flowNodes, $flowChildren) {
    $node = $flowNodes[$id];
    $children = $flowChildren[$id] ?? [];
    ?>
    <li>
        <?php if ($children): ?><details <?= $expanded ? 'open' : '' ?>><summary class="flow-position" data-level="<?= (int)$node['level_order'] ?>"><?php else: ?><div class="flow-position" data-level="<?= (int)$node['level_order'] ?>"><?php endif; ?>
            <small class="flow-rank"><?= e($node['rank_name'] ?? 'Unassigned rank') ?></small>
            <strong><?= e($node['job_title']) ?></strong>
            <small><?= e($node['department_name'] ?? 'Unassigned department') ?><?= $node['is_active'] ? '' : ' (inactive)' ?></small>
        <?php if ($children): ?>
            <small class="flow-count"><?= count($children) ?> reporting position<?= count($children) === 1 ? '' : 's' ?></small>
            </summary><ul><?php foreach ($children as $child) $renderFlow($child); ?></ul></details>
        <?php else: ?></div><?php endif; ?>
    </li>
<?php }; ?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Evaluation Flow | Raquel HRIS</title>
<style>
* { box-sizing: border-box; }
body { margin: 0; height: 100vh; height: 100dvh; display: flex; flex-direction: column; font: 1rem/1.45 system-ui, sans-serif; color: #20341d; }
header, .controls { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
header { justify-content: space-between; padding: .8rem 1rem; border-bottom: 1px solid #ccd6c8; }
h1, p { margin: 0; }
h1 { font-size: 1.3rem; }
button { padding: .45rem .8rem; border: 1px solid #b7c6af; background: #fff; color: #20341d; border-radius: .5rem; cursor: pointer; font: inherit; }
button:disabled { opacity: .45; }
output { min-width: 4ch; text-align: center; }

main { flex: 1; padding: 1rem; background: radial-gradient(#d7dfd2 1px, transparent 1px) 0 0 / 14px 14px, #fafcf8; overflow: auto; }
.flow-tree, .flow-tree ul { display: flex; justify-content: center; list-style: none; margin: 0; padding: 0; }
.flow-tree { width: max-content; min-width: 100%; }
.flow-tree li { position: relative; text-align: center; padding: 0 .35rem; }
.flow-tree ul { position: relative; padding-top: 1rem; }
.flow-tree ul > li { padding-top: 1rem; }
.flow-tree ul::before, .flow-tree ul > li::after { content: ''; position: absolute; top: 0; height: 1rem; left: 50%; border-left: 2px solid #86977c; }
.flow-tree ul > li::before { content: ''; position: absolute; left: 0; right: 0; top: 0; border-top: 2px solid #86977c; }
.flow-tree ul > li:first-child::before { left: 50%; }
.flow-tree ul > li:last-child::before { right: 50%; }
.flow-position { display: block; width: 11rem; margin: auto; padding: .65rem; background: var(--wash, #f5f6f7); border: 1px solid #c8cec9; border-top: 4px solid var(--ink, #49545c); border-radius: .6rem; color: #20341d; }
.flow-position[data-level="1"] { --ink: #20523c; --wash: #e4f2e8; }
.flow-position[data-level="2"] { --ink: #654081; --wash: #f2eafa; }
.flow-position[data-level="3"] { --ink: #245583; --wash: #e7f1fa; }
.flow-position[data-level="4"] { --ink: #80501a; --wash: #fff1d7; }
.flow-position[data-level="5"] { --ink: #146260; --wash: #e1f3f1; }
.flow-rank { color: var(--ink, #49545c); font-size: .7rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; }
.flow-position small { display: block; }
summary.flow-position { cursor: pointer; }
summary.flow-position:hover, details[open] > .flow-position { box-shadow: 0 0 0 1px var(--ink, #49545c); }
.flow-count { color: var(--ink, #49545c); margin-top: .35rem; text-decoration: underline; }
</style>
</head><body>
<header><div><h1>Evaluation Flow</h1><p>Follow the lines upward to the immediate head. Select a position to expand its team.</p></div>
<div class="controls" role="group" aria-label="Chart controls">
<button id="smaller" aria-label="Zoom out">&minus;</button><output id="scale">100%</output><button id="larger" aria-label="Zoom in">+</button>
<button id="fullscreen" hidden>Full screen</button></div></header>
<main aria-label="Position reporting structure" tabindex="0">
            <?php if (!$positions): ?><p>No positions configured.</p><?php endif; ?>
            <ul class="flow-tree">
                <?php foreach ($flowChildren[0] ?? [] as $id) $renderFlow($id, true); ?>
            </ul>
            <?php if (count($visitedPositions) < count($positions)): ?>
                <p class="alert alert-warning">Some positions have circular reporting links. Check their Reports To settings.</p>
            <?php endif; ?>
</main>
<script>
const tree = document.querySelector('.flow-tree');
const smaller = document.getElementById('smaller');
const larger = document.getElementById('larger');
let percent = 100;
function zoom(step) {
    percent = Math.max(25, Math.min(200, percent + step));
    tree.style.zoom = percent / 100;
    document.getElementById('scale').value = percent + '%';
    smaller.disabled = percent === 25;
    larger.disabled = percent === 200;
}
smaller.onclick = () => zoom(-25);
larger.onclick = () => zoom(25);
const screenButton = document.getElementById('fullscreen');
screenButton.hidden = !document.fullscreenEnabled;
screenButton.onclick = () => document.fullscreenElement ? document.exitFullscreen() : document.documentElement.requestFullscreen();
document.addEventListener('fullscreenchange', () => {
    screenButton.textContent = document.fullscreenElement ? 'Exit full screen' : 'Full screen';
});
</script></body></html>
