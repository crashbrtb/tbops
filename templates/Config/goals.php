<?php
/**
 * The chest goals (global or by guard level) and the goal penalty of each one.
 *
 * @var \App\View\AppView $this
 * @var array{mode: string, global: array<string, int>, by_guard: array<string, array<int, int>>} $goalSettings
 * @var array<int, array<string, int>> $guardGoalTable Guard level => target => goal, as resolved now
 * @var list<int> $guardLevels Guard levels that can carry a goal of their own
 * @var array{enabled: bool, switched_on: bool, percents: array<string, float>, targets: list<string>} $penaltySettings
 */

use App\Service\ChestGoalService;
use App\Service\EventGoal;

$this->assign('title', __('Chest goals'));
$this->Breadcrumbs->add([
    ['title' => __('Home'), 'url' => '/'],
    ['title' => __('Chests')],
    ['title' => __('Goals')],
]);

$byGuard = $goalSettings['mode'] === ChestGoalService::MODE_GUARD;
$targets = ChestGoalService::targetLabels();
// What each goal counts: the first two are points, the monster goal is a number of chests
$units = [
    ChestGoalService::TARGET_TOTAL => __('points'),
    ChestGoalService::TARGET_EPIC => __('points'),
    ChestGoalService::TARGET_MONSTER => __('chests'),
];
$icons = [
    ChestGoalService::TARGET_TOTAL => 'fa-box-open text-primary',
    ChestGoalService::TARGET_EPIC => 'fa-gem text-purple',
    ChestGoalService::TARGET_MONSTER => 'fa-dragon text-danger',
];
?>

<div class="content-page-wrap">
    <div class="score-toolbar">
        <div class="score-title-group">
            <h1 class="score-title">
                <i class="fas fa-bullseye text-info mr-2"></i><?= __('Chest goals') ?>
            </h1>
            <p class="cycle-subtitle">
                <?= __('The goals every player has to reach in the weekly chest cycle, and the penalty for missing them.') ?>
            </p>
        </div>
        <div class="toolbar-actions">
            <?= $this->Html->link(
                '<i class="fas fa-arrow-up mr-1"></i> ' . __('Goal Penalties'),
                ['controller' => 'GoalPenalties', 'action' => 'index'],
                ['class' => 'btn btn-outline-warning btn-sm', 'escape' => false]
            ) ?>
            <?= $this->Html->link(
                '<i class="fas fa-chart-line mr-1"></i> ' . __('Scoreboard'),
                '/score',
                ['class' => 'btn btn-default btn-sm', 'escape' => false]
            ) ?>
        </div>
    </div>

    <!-- Goals -->
    <div class="card card-outline card-info">
        <div class="card-header">
            <h3 class="card-title font-weight-bold">
                <i class="fas fa-bullseye text-info mr-2"></i><?= __('Goals') ?>
            </h3>
        </div>
        <?= $this->Form->create(null, ['url' => ['action' => 'chestGoals'], 'id' => 'chest-goals-form']) ?>
        <div class="card-body">
            <div class="form-group">
                <label class="font-weight-bold d-block"><?= __('How goals are set') ?></label>
                <div class="custom-control custom-radio">
                    <input type="radio" class="custom-control-input" id="goal-mode-global" name="mode"
                           value="<?= h(ChestGoalService::MODE_GLOBAL) ?>"<?= $byGuard ? '' : ' checked' ?>>
                    <label class="custom-control-label font-weight-normal" for="goal-mode-global">
                        <?= __('Global goal: the same goal for every player') ?>
                    </label>
                </div>
                <div class="custom-control custom-radio">
                    <input type="radio" class="custom-control-input" id="goal-mode-guard" name="mode"
                           value="<?= h(ChestGoalService::MODE_GUARD) ?>"<?= $byGuard ? ' checked' : '' ?>>
                    <label class="custom-control-label font-weight-normal" for="goal-mode-guard">
                        <?= __('Individual goal by guard level: each player gets the goal of their guards (G1 to G9) from the member profile') ?>
                    </label>
                </div>
            </div>

            <div class="row">
                <?php foreach ($targets as $target => $label): ?>
                    <div class="col-md-4">
                        <div class="form-group">
                            <label for="global-<?= h($target) ?>" class="font-weight-bold">
                                <i class="fas <?= h($icons[$target]) ?> mr-1"></i><?= __('Global {0}', $label) ?>
                            </label>
                            <div class="input-group">
                                <input type="number" min="0" step="1" required class="form-control"
                                       id="global-<?= h($target) ?>"
                                       name="global[<?= h($target) ?>]"
                                       value="<?= h((string)$goalSettings['global'][$target]) ?>">
                                <div class="input-group-append"><span class="input-group-text"><?= h($units[$target]) ?></span></div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <p class="small text-muted">
                <i class="fas fa-info-circle mr-1"></i>
                <?= __('The Epic Monster Chest Goal counts chests, not points: every chest of a standard chest marked as monster counts as one. 0 means no goal.') ?>
                <span class="js-guard-only"><?= __('With goals by guard level, the global goal is used for any level left blank below.') ?></span>
            </p>

            <div class="table-responsive js-guard-table<?= $byGuard ? '' : ' text-muted' ?>">
                <table class="table table-sm table-bordered mb-1">
                    <thead>
                        <tr>
                            <th style="width: 6rem;"><?= __('Guards') ?></th>
                            <?php foreach ($targets as $target => $label): ?>
                                <th><i class="fas <?= h($icons[$target]) ?> mr-1"></i><?= h($label) ?> <small class="text-muted">(<?= h($units[$target]) ?>)</small></th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($guardLevels as $level): ?>
                            <tr>
                                <td class="align-middle font-weight-bold"><?= EventGoal::levelLabel((int)$level) ?></td>
                                <?php foreach ($targets as $target => $label): ?>
                                    <td>
                                        <input type="number" min="0" step="1"
                                               class="form-control form-control-sm js-guard-input"
                                               name="by_guard[<?= h($target) ?>][<?= $level ?>]"
                                               aria-label="<?= h(EventGoal::levelLabel((int)$level) . ' — ' . $label) ?>"
                                               placeholder="<?= h(__('Global ({0})', $this->Number->format($goalSettings['global'][$target]))) ?>"
                                               value="<?= isset($goalSettings['by_guard'][$target][$level]) ? h((string)$goalSettings['by_guard'][$target][$level]) : '' ?>"
                                               <?= $byGuard ? '' : 'readonly' ?>>
                                    </td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                        <tr class="table-active">
                            <td class="align-middle font-weight-bold" title="<?= h(__('Guard level not identified')) ?>">G0</td>
                            <?php foreach ($targets as $target => $label): ?>
                                <td class="align-middle small">
                                    <?php if ($byGuard): ?>
                                        <?= __('Highest goal: {0}', $this->Number->format($guardGoalTable[0][$target] ?? 0)) ?>
                                    <?php else: ?>
                                        <?= __('Highest goal') ?>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p class="small text-muted mb-0">
                <i class="fas fa-info-circle mr-1"></i>
                <?= __('G0 means the guard level was never identified. Those players, and players with no member profile, get the highest goal of the table.') ?>
                <?= __('Each closed cycle keeps the goal the player had in it, so changing a level later does not rewrite history. The goal penalty raises the player\'s own goal.') ?>
            </p>
        </div>
        <div class="card-footer text-right">
            <?= $this->Form->button(
                '<i class="fas fa-save mr-1"></i> ' . __('Save Chest Goals'),
                ['class' => 'btn btn-primary', 'escapeTitle' => false]
            ) ?>
        </div>
        <?= $this->Form->end() ?>
    </div>

    <!-- Goal penalty -->
    <div class="card card-outline card-warning">
        <div class="card-header">
            <h3 class="card-title font-weight-bold">
                <i class="fas fa-arrow-up text-warning mr-2"></i><?= __('Goal penalty') ?>
            </h3>
        </div>
        <?= $this->Form->create(null, ['url' => ['action' => 'goalPenalty']]) ?>
        <div class="card-body">
            <div class="form-group">
                <div class="custom-control custom-switch">
                    <input type="hidden" name="enabled" value="0">
                    <input type="checkbox" class="custom-control-input" id="goal-penalty-enabled" name="enabled" value="1"<?= $penaltySettings['switched_on'] ? ' checked' : '' ?>>
                    <label class="custom-control-label font-weight-bold" for="goal-penalty-enabled">
                        <?= __('Automatic goal penalty on') ?>
                    </label>
                </div>
                <small class="form-text text-muted">
                    <?= __('A player who misses a goal in a cycle gets that goal raised by its percentage in the next cycle (rounded up).') ?>
                </small>
            </div>

            <div class="row">
                <?php foreach ($targets as $target => $label): ?>
                    <div class="col-md-4">
                        <div class="form-group">
                            <label for="penalty-<?= h($target) ?>" class="font-weight-bold">
                                <i class="fas <?= h($icons[$target]) ?> mr-1"></i><?= h($label) ?>
                            </label>
                            <div class="input-group">
                                <div class="input-group-prepend"><span class="input-group-text">+</span></div>
                                <input type="number" min="0" max="1000" step="any" class="form-control"
                                       id="penalty-<?= h($target) ?>"
                                       name="percents[<?= h($target) ?>]"
                                       value="<?= h((string)($penaltySettings['percents'][$target] ?? 0)) ?>">
                                <div class="input-group-append"><span class="input-group-text">%</span></div>
                            </div>
                            <?php if (($goalSettings['global'][$target] ?? 0) <= 0 && !$byGuard): ?>
                                <small class="form-text text-warning"><?= __('This goal is 0, so nobody can miss it.') ?></small>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <p class="small text-muted mb-0">
                <i class="fas fa-info-circle mr-1"></i>
                <?= __('0% leaves a goal without penalty. Each goal is judged on its own and the penalties add up: a player who missed all three goals carries all three raised goals.') ?>
                <?= __('Releases, manual penalties and the list of who carries a raised goal are on the Goal Penalties page.') ?>
            </p>
        </div>
        <div class="card-footer text-right">
            <?= $this->Form->button(
                '<i class="fas fa-save mr-1"></i> ' . __('Save Goal Penalty'),
                ['class' => 'btn btn-warning', 'escapeTitle' => false]
            ) ?>
        </div>
        <?= $this->Form->end() ?>
    </div>
</div>

<script>
    (function () {
        // The level table only matters with goals by guard level
        var form = document.getElementById('chest-goals-form');
        if (!form) {
            return;
        }
        var sync = function () {
            var byGuard = document.getElementById('goal-mode-guard').checked;
            form.querySelectorAll('.js-guard-input').forEach(function (input) {
                input.readOnly = !byGuard;
            });
            form.querySelectorAll('.js-guard-table').forEach(function (el) {
                el.classList.toggle('text-muted', !byGuard);
            });
            form.querySelectorAll('.js-guard-only').forEach(function (el) {
                el.style.display = byGuard ? '' : 'none';
            });
        };
        form.querySelectorAll('input[name="mode"]').forEach(function (radio) {
            radio.addEventListener('change', sync);
        });
        sync();
    })();
</script>
