<?php
/**
 * Published result of a game tournament: the ranking and what each player
 * receives of every reward.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\Event $event
 * @var array $result
 * @var bool $isAdmin
 * @var bool $canManageBank
 */

use App\Model\Entity\EventAsset;
use App\Model\Entity\EventReward;

$this->assign('title', __('Event #{0} - {1}', $event->event_number, $event->name));

$rows = $result['rows'];
$rewards = $result['rewards'];
$champion = null;
foreach ($rows as $row) {
    if ($row['standing']->eligible) {
        $champion = $row['standing'];
        break;
    }
}
// The event's own banner first, then the tournament's image from the catalogue.
$bannerUrl = match (true) {
    $event->has_custom_banner => $this->Url->build(['action' => 'banner', $event->id]),
    $event->game_tournament !== null && $event->game_tournament->has_image => $this->Url->build([
        'controller' => 'GameTournaments', 'action' => 'image', $event->game_tournament->id,
        '?' => ['v' => $event->game_tournament->modified?->getTimestamp()],
    ]),
    default => $this->Url->build(['action' => 'asset', EventAsset::SLUG_NO_EVENT]),
};
$fmt = fn ($n) => $this->Number->format((int)$n);
$goal = $event->goal();
$showGoal = $goal->isActive();
$goalMet = 0;
foreach ($rows as $row) {
    $goalMet += $row['standing']->goal_met ? 1 : 0;
}
?>
<style>
    .js-sortable th[data-sort] {
        cursor: pointer;
        user-select: none;
        white-space: nowrap;
    }
    .js-sortable th[data-sort]::after {
        content: "\f0dc";
        font-family: "Font Awesome 5 Free";
        font-weight: 900;
        margin-left: .35rem;
        opacity: .35;
    }
    .js-sortable th[data-dir="asc"]::after {
        content: "\f0de";
        opacity: .9;
    }
    .js-sortable th[data-dir="desc"]::after {
        content: "\f0dd";
        opacity: .9;
    }
</style>
<div class="content-page-wrap">

    <div class="score-toolbar">
        <div class="score-title-group">
            <h1 class="score-title">
                <i class="fas fa-gamepad text-warning"></i> <?= __('Tournament Result') ?>
            </h1>
            <p class="cycle-subtitle"><?= __('Ranking read from the game and the rewards each player receives') ?></p>
        </div>
        <div class="toolbar-actions d-flex flex-wrap" style="gap: 8px;">
            <?= $this->Html->link(
                '<i class="fas fa-history mr-1"></i>' . __('Event History'),
                ['action' => 'history'],
                ['class' => 'btn btn-outline-primary btn-sm', 'escape' => false]
            ) ?>
            <?php if ($isAdmin): ?>
                <?= $this->Html->link(
                    '<i class="fas fa-clipboard-check mr-1"></i>' . __('Review'),
                    ['action' => 'review', $event->id],
                    ['class' => 'btn btn-outline-primary btn-sm', 'escape' => false]
                ) ?>
                <?= $this->Html->link(
                    '<i class="fas fa-coins mr-1"></i>' . __('Edit rewards'),
                    ['action' => 'edit', $event->id],
                    ['class' => 'btn btn-outline-primary btn-sm', 'escape' => false]
                ) ?>
                <?= $this->Html->link(
                    '<i class="fas fa-file-csv mr-1"></i>' . __('Export CSV'),
                    ['action' => 'export', $event->id],
                    ['class' => 'btn btn-outline-success btn-sm', 'escape' => false]
                ) ?>
            <?php endif; ?>
        </div>
    </div>

    <div class="event-hero is-finished">
        <div class="event-hero-inner">
            <div class="event-hero-main">
                <span class="event-hero-eyebrow">
                    <i class="fas fa-flag-checkered"></i> <?= __('Finished') ?>
                    <span>&middot;</span>
                    <?= __('Event #{0}', $event->event_number) ?>
                </span>
                <h1><?= h($event->name) ?></h1>
                <?php if (!empty($event->description)): ?>
                    <p class="event-hero-description"><?= h($event->description) ?></p>
                <?php endif; ?>
                <div class="event-hero-meta">
                    <span class="event-chip">
                        <i class="fas fa-calendar"></i>
                        <?= h($event->starts_at->format('d/m/Y H:i')) ?> &rarr; <?= h($event->ends_at->format('d/m/Y H:i')) ?> UTC
                    </span>
                    <span class="event-chip"><i class="fas fa-certificate"></i>
                        <?= __('Published {0} UTC', $event->published_at->format('d/m/Y H:i')) ?>
                    </span>
                </div>
            </div>
            <div class="event-hero-banner">
                <img src="<?= h($bannerUrl) ?>" alt="<?= h($event->name) ?>">
            </div>
        </div>
    </div>

    <div class="event-stats">
        <div class="event-stat is-champion">
            <div class="event-stat-label"><i class="fas fa-crown"></i> <?= __('Champion') ?></div>
            <div class="event-stat-value"><?= $champion ? h($champion->player) : '—' ?></div>
            <div class="event-stat-note"><?= $champion ? __('{0} points', $fmt($champion->points)) : '' ?></div>
        </div>
        <div class="event-stat">
            <div class="event-stat-label"><i class="fas fa-users"></i> <?= __('Participants') ?></div>
            <div class="event-stat-value"><?= $fmt($result['players']) ?></div>
            <div class="event-stat-note"><?= __('{0} receive a reward', $fmt($result['recipients'])) ?></div>
        </div>
        <div class="event-stat">
            <div class="event-stat-label"><i class="fas fa-chart-bar"></i> <?= __('Clan Total') ?></div>
            <div class="event-stat-value"><?= $fmt($result['points']) ?></div>
            <div class="event-stat-note"><?= __('points in the tournament') ?></div>
        </div>
    </div>

    <div class="event-info-grid">
        <div class="event-info-card is-prize">
            <h3><i class="fas fa-coins"></i> <?= __('Rewards') ?></h3>
            <?php if ($rewards): ?>
                <ul class="review-reward-list">
                    <?php foreach ($rewards as $reward): ?>
                        <li>
                            <strong><?= $reward->rule === EventReward::RULE_POSITION ? h($reward->summary()) : $fmt($result['totals'][$reward->id] ?? 0) . ' &times; ' . h($reward->item_name) ?></strong>
                            <span class="text-muted">&middot; <?= h(EventReward::ruleOptions()[$reward->rule] ?? $reward->rule) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p class="text-muted"><?= __('This tournament has no rewards.') ?></p>
            <?php endif; ?>
        </div>
        <?php if ($showGoal): ?>
            <?= $this->element('event_goal_summary', [
                'goal' => $goal,
                'metCount' => $goalMet,
                'playerCount' => count($rows),
            ]) ?>
        <?php endif; ?>
        <div class="event-info-card is-contact">
            <h3><i class="fas fa-user-check"></i> <?= __('Who hands out the rewards') ?></h3>
            <p><?= h($event->contact_player) ?></p>
            <p class="text-muted mt-2" style="font-size: 0.82rem;">
                <?= __('Rewards are delivered in the game. Look for this player if yours has not arrived.') ?>
            </p>
        </div>
    </div>

    <?php if ($canManageBank && isset($fines)): ?>
        <?= $this->element('event_fines', ['event' => $event, 'fines' => $fines, 'fineRule' => $fineRule, 'finePlayers' => $finePlayers ?? [], 'fineTargets' => $fineTargets ?? [], 'fineCycle' => $fineCycle ?? null]) ?>
    <?php endif; ?>
    <?php if ($canManageBank && !empty($payouts)): ?>
        <?= $this->element('event_payouts', ['event' => $event, 'payouts' => $payouts]) ?>
    <?php endif; ?>

    <div class="event-standings-card">
        <div class="event-standings-header">
            <h2 class="event-standings-title">
                <i class="fas fa-list-ol text-primary"></i> <?= __('Player Ranking') ?>
                <span class="event-highlight is-top" style="margin-left: 6px;">
                    <i class="fas fa-certificate"></i> <?= __('Official result') ?>
                </span>
            </h2>
            <div class="event-search">
                <i class="fas fa-search"></i>
                <input type="text" id="eventSearch" placeholder="<?= __('Search player...') ?>" onkeyup="filterEventStandings(this.value)">
            </div>
        </div>
        <?php if ($event->ranking_top): ?>
            <p class="text-muted mb-2" style="font-size: 0.8rem;">
                <i class="fas fa-info-circle"></i>
                <?= __('The game only gives the top {0} of this tournament: whoever is not in that list has the score set to zero.', $this->Number->format($event->ranking_top)) ?>
            </p>
        <?php endif; ?>

        <div class="event-table-wrap">
            <table class="event-table js-sortable" id="eventStandingsTable">
                <thead>
                    <tr>
                        <th style="width: 80px;" data-sort="num" data-first="asc" data-dir="asc"><?= __('Position') ?></th>
                        <th data-sort="text" data-first="asc"><?= __('Player') ?></th>
                        <th style="width: 160px;" data-sort="num"><?= __('Points') ?></th>
                        <th style="width: 90px;" data-sort="num"><?= __('Share') ?></th>
                        <?php if ($showGoal): ?>
                            <th style="width: 150px;" data-sort="num"><?= __('Goal') ?></th>
                        <?php endif; ?>
                        <?php foreach ($rewards as $reward): ?>
                            <th style="width: 130px;" data-sort="num" title="<?= h($reward->summary()) ?>"><?= $reward->get('is_silver') ? '<i class="fas fa-coins text-warning mr-1"></i>' : '' ?><?= h($reward->item_name) ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row): ?>
                        <?php
                        $standing = $row['standing'];
                        $position = (int)$standing->position;
                        $rowClass = match ($position) {
                            1 => 'is-first',
                            2 => 'is-second',
                            3 => 'is-third',
                            default => '',
                        };
                        ?>
                        <tr class="<?= $rowClass ?> <?= $standing->eligible ? '' : 'is-excluded' ?>" data-player="<?= h(mb_strtolower($standing->player)) ?>">
                            <td data-value="<?= $position ?>"><span class="event-position <?= $position <= 3 ? 'rank-' . $position : '' ?>"><?= $position ?></span></td>
                            <td data-value="<?= h(mb_strtolower($standing->player)) ?>">
                                <?= h($standing->player) ?><?= $this->PlayerTitles->forName((string)$standing->player) ?>
                                <?php if (!$standing->eligible): ?>
                                    <span class="event-highlight" style="margin-left: 6px;">
                                        <i class="fas fa-user-shield"></i> <?= __('No reward') ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td class="event-points" data-value="<?= (int)$standing->points ?>"><?= $standing->points_unknown
                                ? '<span class="text-muted" title="' . h(__('The game did not give this score: counted as 0 for the goal and the prizes')) . '">' . __('N/D') . '</span>'
                                : $fmt($standing->points) ?></td>
                            <td data-value="<?= $standing->eligible ? (float)$standing->participation : -1 ?>"><?= $standing->eligible ? $this->Number->format($standing->participation, ['places' => 2]) . '%' : '—' ?></td>
                            <?php if ($showGoal): ?>
                                <?php // Met first, then by how far the player got. ?>
                                <td data-value="<?= ($standing->goal_met ? 1 : 0) . '.' . str_pad((string)max(0, (int)$standing->points), 15, '0', STR_PAD_LEFT) ?>"><?= $this->element('event_goal_cell', [
                                    'value' => $standing->goal,
                                    'met' => $standing->goal_met,
                                    'level' => (int)$standing->guard_level,
                                    'byGuard' => $goal->isByGuard(),
                                ]) ?></td>
                            <?php endif; ?>
                            <?php foreach ($rewards as $reward): ?>
                                <?php $amount = $row['amounts'][$reward->id] ?? 0; ?>
                                <td class="review-amount <?= $amount > 0 ? '' : 'is-zero' ?>" data-value="<?= (float)$amount ?>"><?= $this->rewardAmount($reward, $amount) ?></td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php $this->start('script'); ?>
<script>
    function filterEventStandings(term) {
        var needle = (term || '').toLowerCase().trim();
        document.querySelectorAll('#eventStandingsTable tbody tr').forEach(function (row) {
            var player = row.getAttribute('data-player') || '';
            row.style.display = needle === '' || player.indexOf(needle) !== -1 ? '' : 'none';
        });
    }

    // Sort a table by the header clicked; a second click reverses it. Ties keep
    // the order the table came in (the official ranking, the list of fines).
    document.querySelectorAll('table.js-sortable').forEach(function (table) {
        var body = table.tBodies[0];
        if (!body) {
            return;
        }
        Array.prototype.forEach.call(body.rows, function (row, i) { row.dataset.index = i; });
        var heads = table.querySelectorAll('th[data-sort]');
        heads.forEach(function (th) {
            th.addEventListener('click', function () {
                var col = th.cellIndex;
                var numeric = th.dataset.sort === 'num';
                var dir = th.dataset.dir ? (th.dataset.dir === 'asc' ? 'desc' : 'asc') : (th.dataset.first || 'desc');
                heads.forEach(function (o) { delete o.dataset.dir; });
                th.dataset.dir = dir;
                Array.prototype.slice.call(body.rows).sort(function (a, b) {
                    var x = a.cells[col] ? a.cells[col].dataset.value || '' : '';
                    var y = b.cells[col] ? b.cells[col].dataset.value || '' : '';
                    var r = numeric ? Number(x) - Number(y) : x.localeCompare(y);
                    if (dir === 'desc') {
                        r = -r;
                    }
                    return r !== 0 ? r : Number(a.dataset.index) - Number(b.dataset.index);
                }).forEach(function (row) { body.appendChild(row); });
            });
        });
    });
</script>
<?php $this->end(); ?>
