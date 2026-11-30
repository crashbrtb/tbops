<?php
/**
 * What a fine costs: Silver, or the increase of the weekly chest goal with the
 * cycle it lands on. With its reason when an administrator gave it.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\EventFine $fine
 * @var bool|null $withReason Show the reason under it (default true).
 */

use App\Service\ChestFineService;
use App\Service\GoalPenaltyService;

$targetLabels = [
    GoalPenaltyService::TARGET_TOTAL => __('Chest Score Goal'),
    GoalPenaltyService::TARGET_EPIC => __('Epic Chest Goal'),
    GoalPenaltyService::TARGET_BOTH => __('Both goals'),
];

if ($fine->isChests()): ?>
    <span class="font-weight-bold text-nowrap" title="<?= h(__('Weekly chest goal fine')) ?>">
        <i class="fas fa-box-open text-warning mr-1"></i>+<?= h(ChestFineService::formatPercent($fine->percentValue())) ?>%
    </span>
    <small class="text-muted d-block">
        <?= h($targetLabels[(string)$fine->target] ?? '') ?>
        <?php if ($fine->cycleLabel() !== null): ?>
            &middot; <?= h(__('Cycle of {0}', $fine->cycleLabel())) ?>
        <?php endif; ?>
    </small>
<?php else: ?>
    <span class="font-weight-bold text-nowrap"><?= $this->silver((int)$fine->amount) ?></span>
<?php endif; ?>
<?php if (($withReason ?? true) && $fine->reason): ?>
    <small class="text-muted d-block" title="<?= h(__('Reason')) ?>"><i class="fas fa-comment-alt mr-1"></i><?= h($fine->reason) ?></small>
<?php endif; ?>
