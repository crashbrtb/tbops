<?php
/**
 * The fines of an event, for an administrator or a banker: the ones listed from
 * a tournament's rule, and the ones given by hand - in Silver or as a raise of
 * the weekly chest goal in the next cycle - with the actions to give one, waive,
 * charge, refund or remove them. A player can have several, and they add up.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\Event $event
 * @var list<\App\Model\Entity\EventFine> $fines
 * @var array{0: string, 1: int, 2: list<array{from: int, to: int, amount: int}>} $fineRule [mode, amount, ranges]
 * @var array<string, string> $finePlayers `m<member id>` or `p<name>` => name
 * @var array<string, string> $fineTargets Weekly goals a chest fine can raise
 * @var string|null $fineCycle Start of the next cycle (dd/mm/yyyy), where chest fines land
 */

use App\Model\Entity\EventFine;
use App\Service\TournamentFineService;

[$mode] = $fineRule;
$statusLabels = EventFine::statusOptions();
$badges = [
    EventFine::STATUS_PENDING => 'badge-warning',
    EventFine::STATUS_CHARGED => 'badge-danger',
    EventFine::STATUS_WAIVED => 'badge-secondary',
    EventFine::STATUS_REFUNDED => 'badge-info',
    EventFine::STATUS_LOST => 'badge-dark',
];
// Only Silver goes through the bank; a chest fine raises the next weekly goal.
$pending = array_filter($fines, fn (EventFine $f): bool => $f->status === EventFine::STATUS_PENDING && !$f->isChests());
$pendingTotal = array_sum(array_map(fn (EventFine $f): int => (int)$f->amount, $pending));
$button = 'btn btn-outline-secondary btn-xs';
$formId = 'fine-form-' . (int)$event->id;
?>
<div class="event-standings-card" id="fines">
    <div class="event-standings-header">
        <h2 class="event-standings-title">
            <i class="fas fa-gavel text-danger"></i> <?= __('Fines') ?>
            <?php if ($event->is_imported): ?>
                <small class="text-muted" style="font-size: .8rem;">
                    &middot; <?= $this->element('fine_rule', ['rule' => $fineRule, 'inline' => true]) ?>
                </small>
            <?php endif; ?>
        </h2>
        <div class="d-flex flex-wrap" style="gap: 6px;">
            <button type="button" class="btn btn-outline-danger btn-sm" data-toggle="collapse" data-target="#<?= $formId ?>">
                <i class="fas fa-plus mr-1"></i><?= __('Fine a player') ?>
            </button>
            <?= $this->Html->link(
                '<i class="fas fa-history mr-1"></i>' . __('Fine history'),
                ['controller' => 'EventFines', 'action' => 'index', '?' => ['event_id' => $event->id]],
                ['class' => 'btn btn-outline-secondary btn-sm', 'escape' => false]
            ) ?>
            <?php if ($event->is_imported): ?>
                <?= $this->Form->postLink(
                    '<i class="fas fa-sync-alt mr-1"></i>' . __('List again'),
                    ['controller' => 'EventFines', 'action' => 'propose', $event->id],
                    ['class' => 'btn btn-outline-primary btn-sm', 'escape' => false,
                     'title' => __('Lists the pending fines again from the result and the tournament\'s current rule. The fines given by hand stay.')]
                ) ?>
            <?php endif; ?>
            <?php if ($pending !== []): ?>
                <?= $this->Form->postLink(
                    '<i class="fas fa-coins mr-1"></i>' . __('Charge {0} fine(s) ({1})', count($pending), $this->silver($pendingTotal)),
                    ['controller' => 'EventFines', 'action' => 'charge', $event->id],
                    ['class' => 'btn btn-danger btn-sm', 'escape' => false,
                     'confirm' => __('Debit the pending fines from the players\' accounts in the clan bank? A balance may go below zero: the player pays it by depositing.')]
                ) ?>
            <?php endif; ?>
        </div>
    </div>

    <div class="collapse border-bottom" id="<?= $formId ?>">
        <?= $this->Form->create(null, [
            'url' => ['controller' => 'EventFines', 'action' => 'add', $event->id],
            'class' => 'p-3',
        ]) ?>
        <div class="form-row align-items-end">
            <div class="col-md-3 mb-2">
                <label class="small mb-1" for="<?= $formId ?>-who"><?= __('Player') ?></label>
                <?= $this->Form->select('who', $finePlayers ?? [], [
                    'id' => $formId . '-who', 'empty' => __('Choose...'), 'required' => true,
                    'class' => 'form-control form-control-sm',
                ]) ?>
            </div>
            <div class="col-md-2 mb-2">
                <label class="small mb-1" for="<?= $formId ?>-kind"><?= __('Fine in') ?></label>
                <?= $this->Form->select('kind', EventFine::kindOptions(), [
                    'id' => $formId . '-kind', 'class' => 'form-control form-control-sm js-fine-kind',
                ]) ?>
            </div>
            <div class="col-md-2 mb-2 js-fine-silver">
                <label class="small mb-1" for="<?= $formId ?>-amount"><?= __('Millions of Silver') ?></label>
                <?= $this->Form->text('amount', [
                    'id' => $formId . '-amount', 'type' => 'number', 'min' => 1, 'step' => 1,
                    'class' => 'form-control form-control-sm', 'placeholder' => '500',
                ]) ?>
            </div>
            <div class="col-md-2 mb-2 js-fine-chests" style="display: none;">
                <label class="small mb-1" for="<?= $formId ?>-target"><?= __('Weekly goal') ?></label>
                <?= $this->Form->select('target', $fineTargets ?? [], [
                    'id' => $formId . '-target', 'class' => 'form-control form-control-sm',
                ]) ?>
            </div>
            <div class="col-md-2 mb-2 js-fine-chests" style="display: none;">
                <label class="small mb-1" for="<?= $formId ?>-percent" title="<?= h(__('Added to the player\'s weekly chest goal in the next cycle, not in the one running now.')) ?>">
                    <?= __('Goal increase (%)') ?> <i class="fas fa-info-circle text-muted"></i>
                </label>
                <?= $this->Form->text('percent', [
                    'id' => $formId . '-percent', 'type' => 'number', 'min' => 0.01, 'max' => EventFine::MAX_PERCENT, 'step' => 0.01,
                    'class' => 'form-control form-control-sm', 'placeholder' => '10',
                ]) ?>
            </div>
            <div class="col-md mb-2">
                <label class="small mb-1" for="<?= $formId ?>-reason"><?= __('Reason') ?></label>
                <?= $this->Form->text('reason', [
                    'id' => $formId . '-reason', 'maxlength' => EventFine::MAX_REASON, 'required' => true,
                    'class' => 'form-control form-control-sm',
                ]) ?>
            </div>
            <div class="col-md-auto mb-2">
                <?= $this->Form->button('<i class="fas fa-gavel mr-1"></i>' . __('Fine'), [
                    'class' => 'btn btn-danger btn-sm', 'escapeTitle' => false,
                ]) ?>
            </div>
        </div>
        <small class="text-muted">
            <?= __('Fines add up: a player can be fined several times in the same event, in Silver and in chests. A chest fine raises the player\'s weekly chest goal in the next cycle, never in the one running now, and the player sees its reason.') ?>
            <?php if (!empty($fineCycle)): ?>
                <?= h(__('Next cycle: {0}.', $fineCycle)) ?>
            <?php endif; ?>
        </small>
        <?= $this->Form->end() ?>
    </div>

    <?php if ($fines === []): ?>
        <p class="text-muted p-3 mb-0">
            <?php if (!$event->is_imported): ?>
                <?= __('Nobody is fined in this event.') ?>
            <?php elseif ($mode === TournamentFineService::MODE_NONE): ?>
                <?= __('Set a fine on the tournament\'s page in the catalogue, then list the fines again.') ?>
            <?php else: ?>
                <?= __('Every player reached the goal: nobody is fined.') ?>
            <?php endif; ?>
        </p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm mb-0 js-sortable">
                <thead>
                    <tr>
                        <th data-sort="text" data-first="asc"><?= __('Player') ?></th>
                        <th class="text-right" data-sort="num"><?= __('Points') ?></th>
                        <th class="text-right" data-sort="num"><?= __('Goal') ?></th>
                        <th class="text-right" data-sort="num"><?= __('Fine') ?></th>
                        <th data-sort="text" data-first="asc"><?= __('Status') ?></th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($fines as $fine): ?>
                        <tr>
                            <td data-value="<?= h(mb_strtolower((string)$fine->player)) ?>">
                                <?= h($fine->player) ?><?= $this->PlayerTitles->forName((string)$fine->player) ?>
                                <?php if ($fine->manual): ?>
                                    <span class="badge badge-light border ml-1" title="<?= h(__('Given by an administrator')) ?>"><?= __('manual') ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="text-right" data-value="<?= (int)$fine->points ?>"><?= $this->Number->format($fine->points) ?><?php if ($fine->goal > 0): ?> <small class="text-muted">(<?= $fine->reachedPercent() ?>%)</small><?php endif; ?></td>
                            <td class="text-right" data-value="<?= (int)$fine->goal ?>"><?= $fine->goal > 0 ? $this->Number->format($fine->goal) : '&mdash;' ?></td>
                            <td class="text-right" data-value="<?= $fine->isChests() ? 0 : (int)$fine->amount ?>"><?= $this->element('fine_amount', ['fine' => $fine]) ?></td>
                            <td data-value="<?= h(mb_strtolower($statusLabels[$fine->status] ?? (string)$fine->status)) ?>">
                                <span class="badge <?= $badges[$fine->status] ?? 'badge-light' ?>"><?= h($statusLabels[$fine->status] ?? $fine->status) ?></span>
                                <?php if ($fine->note): ?>
                                    <small class="text-muted d-block"><?= h($fine->note) ?></small>
                                <?php endif; ?>
                            </td>
                            <td class="text-right text-nowrap">
                                <?php if ($fine->status === EventFine::STATUS_PENDING): ?>
                                    <?= $this->Form->postLink(__('Waive'), ['controller' => 'EventFines', 'action' => 'waive', $fine->id], ['class' => $button]) ?>
                                <?php elseif ($fine->status === EventFine::STATUS_WAIVED): ?>
                                    <?= $this->Form->postLink(__('Fine again'), ['controller' => 'EventFines', 'action' => 'waive', $fine->id, '?' => ['undo' => 1]], ['class' => $button]) ?>
                                <?php elseif ($fine->status === EventFine::STATUS_CHARGED): ?>
                                    <?= $this->Form->postLink(__('Refund'), ['controller' => 'EventFines', 'action' => 'refund', $fine->id], [
                                        'class' => $button, 'confirm' => __('Give {0} back to {1}?', $this->silver($fine->amount), $fine->player),
                                    ]) ?>
                                <?php endif; ?>
                                <?php if ($fine->manual && in_array($fine->status, [EventFine::STATUS_PENDING, EventFine::STATUS_WAIVED], true)): ?>
                                    <?= $this->Form->postLink('<i class="fas fa-trash"></i>', ['controller' => 'EventFines', 'action' => 'delete', $fine->id], [
                                        'class' => 'btn btn-outline-danger btn-xs', 'escape' => false, 'title' => __('Remove'),
                                        'confirm' => __('Remove this fine of {0}?', $fine->player),
                                    ]) ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<script>
    // Silver takes an amount, chests a percentage: only the field of the chosen kind shows.
    (function () {
        var form = document.getElementById('<?= $formId ?>');
        if (!form) {
            return;
        }
        var kind = form.querySelector('.js-fine-kind');
        function sync() {
            var chests = kind.value === '<?= EventFine::KIND_CHESTS ?>';
            form.querySelector('.js-fine-silver').style.display = chests ? 'none' : '';
            form.querySelectorAll('.js-fine-chests').forEach(function (el) {
                el.style.display = chests ? '' : 'none';
            });
            form.querySelector('[name="amount"]').required = !chests;
            form.querySelector('[name="percent"]').required = chests;
        }
        kind.addEventListener('change', sync);
        sync();
    })();
</script>
