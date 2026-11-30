<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Cake\ORM\Entity;

/**
 * A fine of a player in an event.
 *
 * Listed from the tournament's rule when its result is published (a player who
 * missed the goal), or added by an administrator with a reason (`manual`). A
 * player can have several in the same event, and they add up.
 *
 * - kind silver: `amount` millions of Silver, charged to the clan bank;
 * - kind chests: the player's weekly chest goal (`target`) grows by `percent`
 *   in the cycle after the fine (`cycle_start_date`), through a manual goal
 *   penalty (`manual_goal_penalty_id`, see ChestFineService); `amount` is 0
 *   and nothing goes through the bank.
 *
 * @property int $id
 * @property int $event_id
 * @property int|null $member_id
 * @property string $player
 * @property string $kind silver or chests
 * @property float|string|null $percent Chest fines: goal increase in percent
 * @property string|null $target Chest fines: total, epic or both
 * @property \Cake\I18n\Date|string|null $cycle_start_date Chest fines: the cycle raised
 * @property int|null $manual_goal_penalty_id Chest fines: the penalty that carries it
 * @property bool $manual Added by an administrator
 * @property string|null $reason Why (manual fines)
 * @property int $points
 * @property int $goal
 * @property int $amount
 * @property int|null $lost_amount What was still owed when it was given up as lost
 * @property string $status pending, waived, charged, refunded or lost
 * @property string|null $note
 * @property int|null $bank_transaction_id
 * @property int|null $user_id
 * @property \Cake\I18n\DateTime|null $created
 * @property \Cake\I18n\DateTime|null $modified
 *
 * @property \App\Model\Entity\Member|null $member
 * @property \App\Model\Entity\Event $event
 */
class EventFine extends Entity
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_WAIVED = 'waived';
    public const STATUS_CHARGED = 'charged';
    public const STATUS_REFUNDED = 'refunded';
    public const STATUS_LOST = 'lost';

    public const KIND_SILVER = 'silver';
    public const KIND_CHESTS = 'chests';

    /**
     * Longest reason of a manual fine.
     */
    public const MAX_REASON = 100;

    /**
     * Largest goal increase of one chest fine, in percent.
     */
    public const MAX_PERCENT = 1000;

    /**
     * Written by TournamentFineService only.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [];

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            self::STATUS_PENDING => __('Pending'),
            self::STATUS_WAIVED => __('Waived'),
            self::STATUS_CHARGED => __('Charged'),
            self::STATUS_REFUNDED => __('Refunded'),
            self::STATUS_LOST => __('Lost'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function kindOptions(): array
    {
        return [
            self::KIND_SILVER => __('Silver'),
            self::KIND_CHESTS => __('Weekly chest goal (%)'),
        ];
    }

    /**
     * Whether it is paid by a higher weekly chest goal in the next cycle.
     *
     * @return bool
     */
    public function isChests(): bool
    {
        return $this->kind === self::KIND_CHESTS;
    }

    /**
     * The start of the cycle a chest fine raises, as dd/mm/yyyy.
     *
     * @return string|null
     */
    public function cycleLabel(): ?string
    {
        $cycle = $this->cycle_start_date;
        if ($cycle === null || $cycle === '') {
            return null;
        }
        if (is_object($cycle) && method_exists($cycle, 'format')) {
            return $cycle->format('d/m/Y');
        }
        $time = strtotime(substr((string)$cycle, 0, 10));

        return $time !== false ? date('d/m/Y', $time) : null;
    }

    /**
     * The goal increase of a chest fine, in percent.
     *
     * @return float
     */
    public function percentValue(): float
    {
        return $this->isChests() ? (float)$this->percent : 0.0;
    }

    /**
     * How much of the goal the player reached, in percent.
     *
     * @return int
     */
    public function reachedPercent(): int
    {
        return $this->goal > 0 ? (int)floor(100 * min($this->points, $this->goal) / $this->goal) : 0;
    }
}
