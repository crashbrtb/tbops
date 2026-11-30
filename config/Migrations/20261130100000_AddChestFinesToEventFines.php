<?php
declare(strict_types=1);

use Migrations\AbstractMigration;

/**
 * Manual fines, fines paid in chests, and several manual goal penalties per
 * player and cycle.
 *
 * event_fines:
 * - kind: `silver` (charged to the clan bank, as before) or `chests` (the
 *   player's weekly chest goal grows by `percent` in the cycle after the fine:
 *   a row of manual_goal_penalties, `manual_goal_penalty_id`, in
 *   `cycle_start_date`, on the goal `target`).
 * - manual: written by an administrator, with a `reason`, instead of listed
 *   from the tournament's rule. Listing the fines again leaves them alone.
 * - A player can have several fines in the same event, so the unique index on
 *   (event, player) becomes a plain one. It is added first: the foreign key on
 *   event_id leans on an index that starts with it.
 *
 * manual_goal_penalties: a player can have several in the same cycle (they add
 * up), so its unique index on (player, cycle) goes; the index on the cycle
 * stays for the lookups.
 */
class AddChestFinesToEventFines extends AbstractMigration
{
    /**
     * Up Method.
     *
     * @return void
     */
    public function up(): void
    {
        $table = $this->table('event_fines');
        if (!$table->hasColumn('kind')) {
            $table
                ->addColumn('kind', 'string', [
                    'limit' => 10,
                    'null' => false,
                    'default' => 'silver',
                    'after' => 'player',
                    'comment' => 'silver or chests',
                ])
                ->addColumn('percent', 'decimal', [
                    'precision' => 6,
                    'scale' => 2,
                    'null' => true,
                    'default' => null,
                    'after' => 'lost_amount',
                    'comment' => 'Chest fines: how much the weekly chest goal grows, in percent',
                ])
                ->addColumn('target', 'string', [
                    'limit' => 10,
                    'null' => true,
                    'default' => null,
                    'after' => 'percent',
                    'comment' => 'Chest fines: the goal raised (total, epic or both)',
                ])
                ->addColumn('cycle_start_date', 'date', [
                    'null' => true,
                    'default' => null,
                    'after' => 'target',
                    'comment' => 'Chest fines: the cycle whose goal is raised',
                ])
                ->addColumn('manual_goal_penalty_id', 'integer', [
                    'null' => true,
                    'default' => null,
                    'after' => 'cycle_start_date',
                    'comment' => 'Chest fines: the manual goal penalty that carries it (none while waived)',
                ])
                ->addColumn('manual', 'boolean', [
                    'null' => false,
                    'default' => false,
                    'after' => 'manual_goal_penalty_id',
                    'comment' => 'Added by an administrator rather than listed from the rule',
                ])
                ->addColumn('reason', 'string', [
                    'limit' => 100,
                    'null' => true,
                    'default' => null,
                    'after' => 'manual',
                ])
                ->update();
        }

        $table = $this->table('event_fines');
        if (!$table->hasIndexByName('event_fines_event_player')) {
            $table->addIndex(['event_id', 'player'], ['name' => 'event_fines_event_player'])->update();
        }
        $table = $this->table('event_fines');
        if ($table->hasIndexByName('event_fines_event_player_unique')) {
            $table->removeIndexByName('event_fines_event_player_unique')->update();
        }

        $penalties = $this->table('manual_goal_penalties');
        if ($penalties->hasIndexByName('manual_goal_penalties_player_cycle_unique')) {
            $penalties->removeIndexByName('manual_goal_penalties_player_cycle_unique')->update();
        }
    }

    /**
     * Down Method. The chest fines, the extra fines of a player in one event and
     * the extra manual penalties of a player in one cycle are dropped: the
     * unique indexes cannot hold them.
     *
     * @return void
     */
    public function down(): void
    {
        $this->execute('DELETE FROM manual_goal_penalties WHERE id IN (SELECT manual_goal_penalty_id FROM event_fines WHERE manual_goal_penalty_id IS NOT NULL)');
        $this->execute('DELETE FROM manual_goal_penalties WHERE id NOT IN (SELECT keep FROM (SELECT MIN(id) AS keep FROM manual_goal_penalties GROUP BY player_name, cycle_start_date) AS kept)');
        $penalties = $this->table('manual_goal_penalties');
        if (!$penalties->hasIndexByName('manual_goal_penalties_player_cycle_unique')) {
            $penalties->addIndex(['player_name', 'cycle_start_date'], ['unique' => true, 'name' => 'manual_goal_penalties_player_cycle_unique'])->update();
        }

        $this->execute("DELETE FROM event_fines WHERE kind = 'chests' OR manual = 1");
        $table = $this->table('event_fines');
        if (!$table->hasIndexByName('event_fines_event_player_unique')) {
            $table->addIndex(['event_id', 'player'], ['unique' => true, 'name' => 'event_fines_event_player_unique'])->update();
        }
        $table = $this->table('event_fines');
        if ($table->hasIndexByName('event_fines_event_player')) {
            $table->removeIndexByName('event_fines_event_player')->update();
        }
        foreach (['reason', 'manual', 'manual_goal_penalty_id', 'cycle_start_date', 'target', 'percent', 'kind'] as $column) {
            $table = $this->table('event_fines');
            if ($table->hasColumn($column)) {
                $table->removeColumn($column)->update();
            }
        }
    }
}
