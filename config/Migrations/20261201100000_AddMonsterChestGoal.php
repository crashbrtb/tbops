<?php
declare(strict_types=1);

use Migrations\AbstractMigration;

/**
 * A third chest goal: the number of epic monster chests (standard_chests.monster
 * = 1) a player collects in the weekly cycle. Unlike the other two it counts
 * chests, not points.
 *
 * - minimum_monster_chests / monster_goal_by_guard: the global goal and the
 *   goals by guard level, like the other two goals;
 * - the goal penalty gets one percentage per goal. goal_penalty_percent keeps
 *   the chest score (total) goal, goal_penalty_epic_percent and
 *   goal_penalty_monster_percent are new; 0 leaves that goal unpenalized.
 *   goal_penalty_target is replaced by them and removed;
 * - player_cycle_summaries stores the monster chests of the cycle, the goal the
 *   player had for them and the raised one; penalty_target grows so it can
 *   name any mix of the three goals.
 */
class AddMonsterChestGoal extends AbstractMigration
{
    /**
     * @var array<string, array{value: string, description: string}>
     */
    private const PARAMS = [
        'minimum_monster_chests' => [
            'value' => '0',
            'description' => 'Epic Monster Chest Goal: how many epic monster chests each player must collect in the cycle (0 = no goal). Edited in Chests > Goals.',
        ],
        'monster_goal_by_guard' => [
            'value' => '{}',
            'description' => 'Epic Monster Chest Goal per guard level, as JSON ({"1": 5, ..., "9": 20}). A level left out uses minimum_monster_chests. Edited in Chests > Goals.',
        ],
        'goal_penalty_epic_percent' => [
            'value' => '0',
            'description' => 'Goal penalty on the Epic Chest Goal, in percent (0 = not penalized). Edited in Chests > Goals.',
        ],
        'goal_penalty_monster_percent' => [
            'value' => '0',
            'description' => 'Goal penalty on the Epic Monster Chest Goal, in percent (0 = not penalized). Edited in Chests > Goals.',
        ],
    ];

    /**
     * Up Method.
     *
     * @return void
     */
    public function up(): void
    {
        // The old single percentage moves to the goals the old target named
        $percent = $this->fetchRow("SELECT value FROM config WHERE param = 'goal_penalty_percent'");
        $target = $this->fetchRow("SELECT value FROM config WHERE param = 'goal_penalty_target'");
        $percent = $percent && is_numeric($percent['value']) ? (string)(float)$percent['value'] : '0';
        $target = $target ? strtolower(trim((string)$target['value'])) : 'total';
        $totalPercent = in_array($target, ['epic'], true) ? '0' : $percent;
        $epicPercent = in_array($target, ['epic', 'both'], true) ? $percent : '0';

        foreach (self::PARAMS as $param => $row) {
            if ($this->fetchRow(sprintf("SELECT id FROM config WHERE param = '%s'", $param))) {
                continue;
            }
            $value = $param === 'goal_penalty_epic_percent' ? $epicPercent : $row['value'];
            $this->execute(sprintf(
                "INSERT INTO config (param, value, description) VALUES ('%s', '%s', '%s')",
                $param,
                $value,
                str_replace("'", "''", $row['description'])
            ));
        }
        if ($this->fetchRow("SELECT id FROM config WHERE param = 'goal_penalty_percent'")) {
            $this->execute(sprintf(
                "UPDATE config SET value = '%s', description = '%s' WHERE param = 'goal_penalty_percent'",
                $totalPercent,
                str_replace("'", "''", 'Goal penalty on the Chest Score Goal, in percent (0 = not penalized). A player who misses a goal gets it raised by its percentage in the next cycle. Edited in Chests > Goals.')
            ));
        }
        $this->execute("DELETE FROM config WHERE param = 'goal_penalty_target'");

        $table = $this->table('player_cycle_summaries');
        if (!$table->hasColumn('monster_chests')) {
            $table
                ->addColumn('monster_chests', 'integer', [
                    'null' => false,
                    'default' => 0,
                    'after' => 'epic_crypt_score',
                    'comment' => 'Epic monster chests collected in the cycle',
                ])
                ->addColumn('monster_goal', 'integer', [
                    'null' => true,
                    'default' => null,
                    'after' => 'epic_goal',
                    'comment' => 'Epic monster chest goal before any penalty; null on rows older than this goal',
                ])
                ->addColumn('penalty_monster_goal', 'integer', [
                    'null' => true,
                    'default' => null,
                    'after' => 'penalty_epic_goal',
                    'comment' => 'Raised epic monster chest goal carried in this cycle, null when not raised',
                ])
                ->changeColumn('penalty_target', 'string', [
                    'limit' => 20,
                    'null' => true,
                    'default' => null,
                ])
                ->update();

            // Fill the monster chests of the cycles already summarized, from the chests still kept
            try {
                // Monster chests first (few rows), then matched to the summaries: one pass, not one per summary
                $this->execute(
                    'UPDATE player_cycle_summaries u INNER JOIN ('
                    . ' SELECT s.id, COUNT(*) AS n FROM ('
                    . '  SELECT c.player, c.collected_at FROM collected_chests c'
                    . '  INNER JOIN standard_chests sc ON sc.source = c.source AND sc.monster = 1'
                    . ' ) m INNER JOIN player_cycle_summaries s ON m.player = s.player_name'
                    . '  AND m.collected_at >= s.cycle_start_date'
                    . '  AND m.collected_at < DATE_ADD(s.cycle_end_date, INTERVAL 1 DAY)'
                    . ' GROUP BY s.id'
                    . ') t ON t.id = u.id SET u.monster_chests = t.n'
                );
            } catch (\Throwable $e) {
                // History only: a server that cannot run it keeps 0 for past cycles
            }
        }
    }

    /**
     * Down Method.
     *
     * @return void
     */
    public function down(): void
    {
        $table = $this->table('player_cycle_summaries');
        if ($table->hasColumn('monster_chests')) {
            $table
                ->removeColumn('monster_chests')
                ->removeColumn('monster_goal')
                ->removeColumn('penalty_monster_goal')
                ->update();
        }

        $epic = $this->fetchRow("SELECT value FROM config WHERE param = 'goal_penalty_epic_percent'");
        $total = $this->fetchRow("SELECT value FROM config WHERE param = 'goal_penalty_percent'");
        $epicOn = $epic && (float)$epic['value'] > 0;
        $totalOn = $total && (float)$total['value'] > 0;
        $target = $epicOn && $totalOn ? 'both' : ($epicOn ? 'epic' : 'total');
        if ($epicOn && !$totalOn) {
            $this->execute(sprintf("UPDATE config SET value = '%s' WHERE param = 'goal_penalty_percent'", (string)(float)$epic['value']));
        }
        if (!$this->fetchRow("SELECT id FROM config WHERE param = 'goal_penalty_target'")) {
            $this->execute(sprintf(
                "INSERT INTO config (param, value, description) VALUES ('goal_penalty_target', '%s', '%s')",
                $target,
                'Goal penalty: which goal it applies to. "total" / "epic" / "both".'
            ));
        }
        foreach (array_keys(self::PARAMS) as $param) {
            $this->execute(sprintf("DELETE FROM config WHERE param = '%s'", $param));
        }
    }
}
