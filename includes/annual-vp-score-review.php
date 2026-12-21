<?php
if (!annualCeoCanAdjustVp($conn, $actor, $member)) return;
$reviewScores = annualCandidate($conn, $member);
if ($reviewScores['peer_count'] < annualExpectedPeers($conn, (int)$member['cycle_id'], (int)$member['employee_id'])) {
    echo '<p class="text-muted">Score adjustments will be available after all required peer ratings are submitted.</p>';
    return;
}
?>
<fieldset class="border rounded p-3 mb-3" id="vpScoreReview">
    <legend class="float-none w-auto fs-6 fw-bold">CEO score adjustments</legend>
    <p class="small text-muted">Leave a field blank to retain its rating. Behavior adjustments apply to the combined 360 score for each item.</p>
    <?php foreach (annualKraRows($conn, $evaluationId) as $item): ?>
        <label class="d-flex justify-content-between align-items-center gap-3 mb-2">
            <span><?= e($item['criterion_name']) ?> (<?= (float)$item['weight'] ?>%)</span>
            <input class="form-control" style="max-width:7rem" type="number" min="1" max="4" step=".01"
                name="vp_kra[<?= (int)$item['score_id'] ?>]" data-weight="<?= (float)$item['weight'] ?>" placeholder="<?= number_format($item['rating'],2) ?>">
        </label>
    <?php endforeach; ?>
    <hr>
    <?php foreach ($behaviorItems as $index=>$item): ?>
        <label class="d-flex justify-content-between align-items-center gap-3 mb-2">
            <?= e($item['name']) ?>
            <input class="form-control" style="max-width:7rem" type="number" min="1" max="4" step=".01"
                name="vp_core[<?= (int)$index ?>]" data-average="<?= (float)$reviewScores['item_averages'][$index] ?>" placeholder="<?= number_format($reviewScores['item_averages'][$index],2) ?>">
        </label>
    <?php endforeach; ?>
    <strong>Proposed final score <output><?= number_format($reviewScores['total'],2) ?></output> / 4.00</strong>
</fieldset>
<script>
document.getElementById('vpScoreReview').addEventListener('input', function () {
    const round = value => Math.round((value + Number.EPSILON) * 100) / 100;
    let kra = 0;
    for (const field of this.querySelectorAll('[data-weight]')) {
        kra += round(Number(field.value || field.placeholder) * Number(field.dataset.weight) / 100);
    }
    const core = [...this.querySelectorAll('[data-average]')];
    const changed = core.some(field => field.value !== '');
    const sum = core.reduce((total, field) => total + Number(field.value || (changed ? field.placeholder : field.dataset.average)), 0);
    this.querySelector('output').value = round(kra * .8 + round(sum / core.length) * .2).toFixed(2);
});
</script>
