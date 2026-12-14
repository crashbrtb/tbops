<?php
/**
 * One tournament of the game's Tournaments window, with the game's own banner,
 * icons, the clan's place, the best clans, the clan's players and the rewards of
 * each place, and what the clan site says of it (goal, prize policy, last prize).
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\LiveTournament $live
 * @var array{tournament: \App\Model\Entity\GameTournament|null, last_event: \App\Model\Entity\Event|null} $site
 * @var array<int, string> $itemIcons item id => icon name
 * @var bool|null $isAdmin
 */

use App\Model\Entity\EventReward;
use App\Service\EventGoal;

$isAdmin = !empty($isAdmin);
$image = fn (?string $name): ?string => $this->GameImage->url($name);
$tournament = $site['tournament'];
$lastEvent = $site['last_event'];
$goal = $tournament !== null ? EventGoal::fromEntity($tournament) : null;
$selection = $tournament?->prizeSelection() ?? [];
$ruleLabels = EventReward::ruleOptions();
$tiers = $live->rewardTiers();
$clanTiersFor = $live->rewardsOf($live->clan_place);
$members = $live->memberList();
$topClans = $live->topClans();
$historyUrl = ['controller' => 'Events', 'action' => 'history', '?' => ['tournament' => $live->game_type, 'variant' => $live->variant]];
$when = $live->isActive() ? $live->ends_at : $live->starts_at;
// The catalogue's name (or the one the clan gave it) when the entry is this very
// tournament; the game's own otherwise ("Dark Omens", not the name of one of its rankings).
$sameTournament = $tournament !== null
    && \App\Service\LiveTournamentService::nameKey($tournament->gameName()) === \App\Service\LiveTournamentService::nameKey((string)$live->name);
$shownName = ($sameTournament || (string)$live->name === '') ? ($tournament?->displayName() ?? (string)$live->name) : (string)$live->name;
$itemIcon = function (array $item) use ($image, $itemIcons): string {
    $icon = $item['icon'] ?? ($itemIcons[(int)($item['item_id'] ?? 0)] ?? null);

    return $icon ? '<img src="' . h($image($icon)) . '" alt="" class="live-item-icon" loading="lazy">' : '';
};
?>
<article class="live-tournament<?= $live->isActive() ? ' is-active' : ' is-upcoming' ?>">
    <div class="live-tournament-banner"
       style="<?= $live->banner ? 'background-image: url(' . h($image($live->banner)) . ');' : '' ?>">
        <span class="live-tournament-heading">
            <?php if ($live->icon): ?>
                <img src="<?= h($image($live->icon)) ?>" alt="" class="live-tournament-icon" loading="lazy">
            <?php endif; ?>
            <span>
                <strong class="live-tournament-name"><?= h($shownName) ?></strong>
                <?php if ($when !== null): ?>
                    <span class="live-tournament-when" data-countdown="<?= $when->getTimestamp() ?>">
                        <?= $live->isActive() ? h(__('Ends {0} UTC', $when->format('d/m H:i'))) : h(__('Starts {0} UTC', $when->format('d/m H:i'))) ?>
                    </span>
                <?php endif; ?>
                <?php if ($live->isActive() && $live->clan_points): ?>
                    <span class="live-tournament-stat"><?= h(__('Clan points: {0}', $this->Number->format($live->clan_points))) ?></span>
                <?php endif; ?>
                <?php if ($live->isActive() && $topClans !== []): ?>
                    <span class="live-tournament-stat">
                        <?= $live->clan_place ? h(__('Clan place: #{0}', $live->clan_place)) : h(__('Clan place: 100+')) ?>
                    </span>
                <?php endif; ?>
            </span>
            <?php if ($isAdmin && $tournament !== null): ?>
                <span class="ml-auto align-self-start pt-1">
                    <?= $this->Html->link(
                        '<i class="fas fa-pen"></i>',
                        ['controller' => 'GameTournaments', 'action' => 'view', $tournament->id],
                        [
                            'class' => 'btn btn-outline-light btn-xs',
                            'escape' => false,
                            'title' => __('Edit tournament'),
                            'style' => 'background: rgba(0,0,0,0.4); border-color: rgba(255,255,255,0.6); padding: 3px 7px; border-radius: 4px;'
                        ]
                    ) ?>
                </span>
            <?php endif; ?>
        </span>
    </div>

    <div class="live-tournament-body">
        <?php if ($tiers !== []): ?>
            <details class="live-tournament-section">
                <summary><i class="fas fa-trophy text-warning"></i> <?= __('Clan rewards') ?>
                    <?php if ($clanTiersFor !== []): ?>
                        &middot; <?= __('the clan\'s place now:') ?>
                        <?php foreach ($clanTiersFor as $item): ?>
                            <span class="live-prize" title="<?= h($item['name']) ?>"><?= $itemIcon($item) ?><?= $this->gameNumber((int)$item['amount']) ?></span>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </summary>
                <table class="table table-sm live-table">
                    <tbody>
                        <?php foreach ($tiers as $tier): ?>
                            <tr class="<?= $live->clan_place && $live->clan_place >= $tier['from'] && $live->clan_place <= $tier['to'] ? 'is-clan' : '' ?>">
                                <td class="text-nowrap"><?= $tier['from'] === $tier['to'] ? h(__('#{0}', $tier['from'])) : h(__('#{0} to #{1}', $tier['from'], $tier['to'])) ?></td>
                                <td>
                                    <?php foreach ((array)$tier['items'] as $item): ?>
                                        <span class="live-prize" title="<?= h($item['name']) ?>"><?= $itemIcon($item) ?><?= $this->gameNumber((int)$item['amount']) ?></span>
                                    <?php endforeach; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </details>
        <?php endif; ?>

        <?php if ($topClans !== []): ?>
            <details class="live-tournament-section">
                <summary><i class="fas fa-flag text-primary"></i> <?= __('Best clans') ?></summary>
                <table class="table table-sm live-table">
                    <tbody>
                        <?php foreach ($topClans as $clan): ?>
                            <tr>
                                <td class="text-nowrap">#<?= (int)$clan['position'] ?></td>
                                <td><?= $clan['tag'] !== '' ? '[' . h($clan['tag']) . '] ' : '' ?><?= h($clan['name'] ?: '#' . $clan['clan_id']) ?></td>
                                <td class="text-right"><?= $this->Number->format((int)$clan['points']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </details>
        <?php endif; ?>

        <?php if ($members !== [] && array_filter($members, fn ($m): bool => (int)$m['points'] > 0)): ?>
            <details class="live-tournament-section">
                <summary><i class="fas fa-users text-primary"></i> <?= __('Clan ranking') ?>
                    <span class="text-muted">&middot; <?= h(__('{0} player(s) with points', count(array_filter($members, fn ($m): bool => (int)$m['points'] > 0)))) ?></span>
                </summary>
                <table class="table table-sm live-table">
                    <tbody>
                        <?php foreach ($members as $member): ?>
                            <?php if ((int)$member['points'] <= 0) {
                                continue;
                            } ?>
                            <tr>
                                <td class="text-nowrap">#<?= (int)$member['position'] ?></td>
                                <td><?= h($member['name'] ?: '#' . $member['player_id']) ?><?= $this->PlayerTitles->forGameId($member['player_id'] ?? null) ?></td>
                                <td class="text-right"><?= $this->Number->format((int)$member['points']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </details>
        <?php endif; ?>

        <?php
        $hasClanGoal = ($goal !== null && $goal->isActive());
        $hasClanPrizes = ($selection !== []);
        ?>
        <?php if ($hasClanGoal || $hasClanPrizes): ?>
            <details class="live-tournament-section">
                <summary><i class="fas fa-bullseye text-primary"></i> <?= __('Clan rewards and goals') ?></summary>
                <div class="live-tournament-site mt-2 pl-3 border-left">
                    <?php if ($hasClanGoal): ?>
                        <div class="mb-2">
                            <strong><i class="fas fa-bullseye text-primary mr-1"></i><?= __('Goal') ?>:</strong>
                            <?php if ($goal->isByGuard()): ?>
                                <?= __('Goal by guard level') ?>:
                                <div class="mt-1 d-flex flex-wrap" style="gap: 4px;">
                                    <?php foreach ($goal->shownLevels() as $level => $points): ?>
                                        <span class="badge badge-light border"><?= \App\Service\EventGoal::levelLabel((int)$level) ?> <?= $this->Number->format($points) ?></span>
                                    <?php endforeach; ?>
                                </div>
                                <small class="text-muted d-block mt-1"><?= __('Players without an identified level are evaluated by the highest goal.') ?></small>
                            <?php else: ?>
                                <?= h(__('Goal: {0} points', $this->Number->format($goal->points))) ?>
                            <?php endif; ?>
                            <?= $goal->isRequired() ? '<span class="text-muted ml-1">(' . h(__('required for rewards')) . ')</span>' : '' ?>
                        </div>
                    <?php endif; ?>
                    <?php if ($hasClanPrizes): ?>
                        <div class="mb-2">
                            <strong><i class="fas fa-gift text-primary mr-1"></i><?= __('Prizes split among the players') ?>:</strong>
                            <div class="mt-1">
                                <?php foreach ($selection as $prize): ?>
                                    <span class="live-prize" title="<?= h($prize['name']) ?>">
                                        <?= $itemIcon($prize) ?><?= h($prize['name']) ?>
                                        <small class="text-muted">(<?= h(mb_strtolower($ruleLabels[$prize['rule']] ?? $prize['rule'])) ?>)</small>
                                    </span>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                    <?php if ($lastEvent !== null && $lastEvent->event_rewards): ?>
                        <div class="mb-2">
                            <strong><i class="fas fa-history text-primary mr-1"></i><?= h(__('Last prize split ({0})', $lastEvent->ends_at->format('d/m/Y'))) ?>:</strong>
                            <div class="mt-1">
                                <?php foreach ($lastEvent->event_rewards as $reward): ?>
                                    <span class="live-prize" title="<?= h($reward->item_name) ?>">
                                        <?= $itemIcon(['item_id' => (int)$reward->get('game_item_id')]) ?>
                                        <?= h($reward->item_name) ?> x<?= $this->rewardAmount($reward, (int)$reward->quantity) ?>
                                    </span>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            </details>
        <?php endif; ?>

        <?= $this->Html->link(
            '<i class="fas fa-history text-primary"></i> ' . __('View history'),
            $historyUrl,
            ['class' => 'live-tournament-section d-block', 'escape' => false]
        ) ?>
    </div>
</article>
