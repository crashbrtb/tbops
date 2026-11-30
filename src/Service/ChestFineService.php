<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Entity\Event;
use App\Model\Entity\EventFine;
use Cake\I18n\FrozenTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use InvalidArgumentException;

/**
 * Event fines paid in chests: the player's weekly chest goal grows by a
 * percentage in the cycle after the one the fine was given in - never in the
 * cycle running now.
 *
 * The raise is an ordinary manual goal penalty (manual_goal_penalties), so it
 * shows on the score page, on the goal penalties page and on the player's
 * history like any other, with the fine's reason and its event. A player can
 * carry several in the same cycle: they add up (GoalPenaltyService).
 *
 * Waiving or removing the fine removes its penalty; taking the waiver back
 * puts it back in the same cycle.
 */
class ChestFineService
{
    use LocatorAwareTrait;

    private GoalPenaltyService $penalties;

    /**
     * @param \App\Service\GoalPenaltyService|null $penalties Goal penalties.
     */
    public function __construct(?GoalPenaltyService $penalties = null)
    {
        $this->penalties = $penalties ?? new GoalPenaltyService();
    }

    /**
     * The goals a chest fine can raise: total, epic or both, among those that
     * are not 0 in the configs.
     *
     * @return array<string, string>
     */
    public function targetOptions(): array
    {
        $goals = $this->penalties->goals();
        $options = [];
        if ($goals->hasGoal(GoalPenaltyService::TARGET_TOTAL)) {
            $options[GoalPenaltyService::TARGET_TOTAL] = __('Chest Score Goal');
        }
        if ($goals->hasGoal(GoalPenaltyService::TARGET_EPIC)) {
            $options[GoalPenaltyService::TARGET_EPIC] = __('Epic Chest Goal');
        }
        if (count($options) === 2) {
            $options[GoalPenaltyService::TARGET_BOTH] = __('Both goals');
        }

        return $options;
    }

    /**
     * Start of the cycle after the current one: where a chest fine given now lands.
     *
     * @return \Cake\I18n\FrozenTime|null Null when the cycles are not set up.
     */
    public function nextCycleStart(): ?FrozenTime
    {
        return $this->penalties->cycleStart(-1);
    }

    /**
     * Raise the player's goal for a new chest fine: its target and cycle are
     * set and its manual goal penalty is written. Saving the fine is the
     * caller's.
     *
     * @param \App\Model\Entity\EventFine $fine Chest fine, not saved yet, with `percent` and `reason`.
     * @param \App\Model\Entity\Event $event Its event.
     * @param string $target GoalPenaltyService::TARGET_*.
     * @param int $userId Administrator.
     * @return void
     * @throws \InvalidArgumentException With what is wrong, ready to show.
     */
    public function prepare(EventFine $fine, Event $event, string $target, int $userId): void
    {
        if (!array_key_exists($target, $this->targetOptions())) {
            throw new InvalidArgumentException(__('Choose the chest goal the fine raises.'));
        }
        $cycle = $this->nextCycleStart();
        if ($cycle === null) {
            throw new InvalidArgumentException(__('The chest cycle is not set up in the configs, so there is no next cycle to fine.'));
        }
        $fine->set(['target' => $target, 'cycle_start_date' => $cycle->format('Y-m-d')], ['guard' => false]);
        $this->apply($fine, $event, $userId);
    }

    /**
     * Write the manual goal penalty of a chest fine in its cycle.
     *
     * @param \App\Model\Entity\EventFine $fine Chest fine with target and cycle.
     * @param \App\Model\Entity\Event $event Its event.
     * @param int|null $userId Administrator.
     * @return void
     */
    public function apply(EventFine $fine, Event $event, ?int $userId): void
    {
        $penalties = $this->fetchTable('ManualGoalPenalties');
        $penalty = $penalties->newEntity([
            'player_name' => $fine->player,
            'cycle_start_date' => $this->cycleOf($fine),
            'target' => (string)$fine->target,
            'percent' => (float)$fine->percent,
            'reason' => self::penaltyReason($event, (string)$fine->reason),
            'user_id' => $userId,
        ]);
        $penalties->saveOrFail($penalty);
        $fine->set('manual_goal_penalty_id', $penalty->id, ['guard' => false]);
        $this->sync($fine);
    }

    /**
     * Remove the manual goal penalty of a chest fine (waived or removed).
     *
     * @param \App\Model\Entity\EventFine $fine Chest fine.
     * @return void
     */
    public function lift(EventFine $fine): void
    {
        if ($fine->manual_goal_penalty_id) {
            $this->fetchTable('ManualGoalPenalties')->deleteAll(['id' => $fine->manual_goal_penalty_id]);
        }
        $fine->set('manual_goal_penalty_id', null, ['guard' => false]);
        $this->sync($fine);
    }

    /**
     * The reason the player sees: the event, then why. At most the length a
     * goal penalty reason takes; the event's name gives way first.
     *
     * @param \App\Model\Entity\Event $event Event.
     * @param string $reason Why.
     * @return string
     */
    public static function penaltyReason(Event $event, string $reason): string
    {
        $max = GoalPenaltyService::REASON_MAX_LENGTH;
        $reason = trim($reason);
        $room = $max - mb_strlen($reason) - 2;
        if ($room < 4) {
            return mb_substr($reason, 0, $max);
        }
        $name = (string)$event->name;
        if (mb_strlen($name) > $room) {
            $name = rtrim(mb_substr($name, 0, $room - 1)) . '…';
        }

        return $name . ': ' . $reason;
    }

    /**
     * A percentage without needless decimals: 10, 12.5.
     *
     * @param float $percent Percent.
     * @return string
     */
    public static function formatPercent(float $percent): string
    {
        return rtrim(rtrim(number_format($percent, 2, '.', ''), '0'), '.');
    }

    /**
     * @param \App\Model\Entity\EventFine $fine Chest fine.
     * @return string Y-m-d.
     */
    private function cycleOf(EventFine $fine): string
    {
        $cycle = $fine->cycle_start_date;

        return is_object($cycle) && method_exists($cycle, 'format') ? $cycle->format('Y-m-d') : substr((string)$cycle, 0, 10);
    }

    /**
     * Bring the cycle's summary in line, when that cycle was already summarized.
     *
     * @param \App\Model\Entity\EventFine $fine Chest fine.
     * @return void
     */
    private function sync(EventFine $fine): void
    {
        $this->penalties->syncSummary((string)$fine->player, new FrozenTime($this->cycleOf($fine)));
    }
}
