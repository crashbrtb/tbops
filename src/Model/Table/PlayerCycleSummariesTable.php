<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Model\Entity\JobRun;
use App\Service\ChestGoalService;
use App\Service\GoalPenaltyService;
use Cake\I18n\FrozenTime;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\RulesChecker;
use Cake\ORM\TableRegistry;
use Cake\Validation\Validator;

/**
 * PlayerCycleSummaries Model
 *
 * @method \App\Model\Entity\PlayerCycleSummary newEmptyEntity() 
 * @method \App\Model\Entity\PlayerCycleSummary newEntity(array $data, array $options = [])
 * @method \App\Model\Entity\PlayerCycleSummary[] newEntities(array $data, array $options = [])
 * @method \App\Model\Entity\PlayerCycleSummary get($primaryKey, $options = [])
 * @method \App\Model\Entity\PlayerCycleSummary findOrCreate($search, ?callable $callback = null, $options = [])
 * @method \App\Model\Entity\PlayerCycleSummary patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 * @method \App\Model\Entity\PlayerCycleSummary[] patchEntities(iterable $entities, array $data, array $options = [])
 * @method \App\Model\Entity\PlayerCycleSummary|false save(\Cake\Datasource\EntityInterface $entity, $options = [])
 * @method \App\Model\Entity\PlayerCycleSummary saveOrFail(\Cake\Datasource\EntityInterface $entity, $options = [])
 * @method \App\Model\Entity\PlayerCycleSummary[]|\Cake\Datasource\ResultSetInterface|false saveMany(iterable $entities, $options = [])
 * @method \App\Model\Entity\PlayerCycleSummary[]|\Cake\Datasource\ResultSetInterface saveManyOrFail(iterable $entities, $options = [])
 * @method \App\Model\Entity\PlayerCycleSummary[]|\Cake\Datasource\ResultSetInterface|false deleteMany(iterable $entities, $options = [])
 * @method \App\Model\Entity\PlayerCycleSummary[]|\Cake\Datasource\ResultSetInterface deleteManyOrFail(iterable $entities, $options = [])
 *
 * @mixin \Cake\ORM\Behavior\TimestampBehavior
 */
class PlayerCycleSummariesTable extends AppTable
{
    /**
     * Initialize method
     *
     * @param array $config The configuration for the Table.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('player_cycle_summaries');
        $this->setDisplayField('id');
        $this->setPrimaryKey('id');

        $this->addBehavior('Timestamp');
    }

    /**
     * Default validation rules.
     *
     * @param \Cake\Validation\Validator $validator Validator instance.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->scalar('player_name')
            ->maxLength('player_name', 255)
            ->requirePresence('player_name', 'create')
            ->notEmptyString('player_name');

        $validator
            ->date('cycle_start_date')
            ->requirePresence('cycle_start_date', 'create')
            ->notEmptyDate('cycle_start_date');

        $validator
            ->date('cycle_end_date')
            ->requirePresence('cycle_end_date', 'create')
            ->notEmptyDate('cycle_end_date');

        $validator
            ->integer('total_chests')
            ->notEmptyString('total_chests');

        $validator
            ->integer('total_score')
            ->notEmptyString('total_score');

        $validator
            ->integer('epic_crypt_score')
            ->notEmptyString('epic_crypt_score');

        $validator
            ->boolean('goal_achieved')
            ->notEmptyString('goal_achieved');

        $validator
            ->boolean('fine_due')
            ->notEmptyString('fine_due');

        $validator
            ->boolean('fine_paid')
            ->notEmptyString('fine_paid');

        return $validator;
    }

    /**
     * Returns a rules checker object that will be used for validating
     * application integrity.
     *
     * @param \Cake\ORM\RulesChecker $rules The rules object to be modified.
     * @return \Cake\ORM\RulesChecker
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        // Adiciona uma regra para garantir que player_name e cycle_start_date sejam únicos juntos
        $rules->add($rules->isUnique(['player_name', 'cycle_start_date']), [
            'errorField' => 'player_name',
            'message' => 'This player already has a summary for this cycle start date.'
        ]);

        return $rules;
    }

    /**
     * Process cycle summaries for a given date range.
     *
     * Calculates player scores from collected chests within the cycle period
     * and saves summary records to the player_cycle_summaries table.
     *
     * This method is shared by both the web controller (manual processing)
     * and the DailyMaintenanceCommand (automated processing).
     *
     * @param \Cake\I18n\FrozenTime $cycleStart Start of the cycle period.
     * @param \Cake\I18n\FrozenTime $cycleEnd End of the cycle period.
     * @param int $minimumRequiredScore Unused: each player is judged by their own chest score goal
     *   (ChestGoalService, by guard level when so configured), or by the raised goal when the goal
     *   penalty applies to it. Kept so existing callers do not break.
     * @param bool $forceReprocess If true, deletes existing summaries for this cycle before reprocessing.
     * @return array{processed: int, errors: int, skipped: bool} Result of the processing.
     */
    public function processCycleForDateRange(
        FrozenTime $cycleStart,
        FrozenTime $cycleEnd,
        int $minimumRequiredScore,
        bool $forceReprocess = false
    ): array {
        // Check if this cycle has already been processed
        $existingCount = $this->find()
            ->where(['cycle_start_date' => $cycleStart->format('Y-m-d')])
            ->count();

        if ($existingCount > 0 && !$forceReprocess) {
            return ['processed' => 0, 'errors' => 0, 'skipped' => true];
        }

        // If force reprocess, clear existing records for this cycle
        if ($forceReprocess && $existingCount > 0) {
            $this->deleteAll(['cycle_start_date' => $cycleStart->format('Y-m-d')]);
        }

        $playerSummaries = $this->scoresForDateRange($cycleStart, $cycleEnd);

        // Each player's goal (by guard level when so configured); players who missed the goal
        // in the previous cycle, or got a manual penalty, carry a raised one in this cycle
        $goals = new ChestGoalService();
        $penalties = (new GoalPenaltyService($goals))->penaltiesForCycle($cycleStart);

        // Save summaries
        $processedCount = 0;
        $errorCount = 0;

        foreach ($playerSummaries as $playerName => $data) {
            $playerName = (string)$playerName;
            $raised = $penalties[$playerName]['goals'] ?? [];
            $baseGoals = $goals->goalsFor($playerName);
            $requiredScore = $raised[GoalPenaltyService::TARGET_TOTAL] ?? $baseGoals[ChestGoalService::TARGET_TOTAL];
            $goalAchieved = $data['total_score'] >= $requiredScore;
            $fineDue = !$goalAchieved;

            $summary = $this->newEntity([
                'player_name' => $playerName,
                'cycle_start_date' => $cycleStart->format('Y-m-d'),
                'cycle_end_date' => $cycleEnd->format('Y-m-d'),
                'total_chests' => $data['total_chests'],
                'total_score' => $data['total_score'],
                'epic_crypt_score' => $data['epic_crypt_score'],
                'monster_chests' => $data['monster_chests'],
                'guard_level' => $goals->guardLevel($playerName),
                'chest_goal' => $baseGoals[ChestGoalService::TARGET_TOTAL],
                'epic_goal' => $baseGoals[ChestGoalService::TARGET_EPIC],
                'monster_goal' => $baseGoals[ChestGoalService::TARGET_MONSTER],
                'penalty_goal' => $raised[GoalPenaltyService::TARGET_TOTAL] ?? null,
                'penalty_epic_goal' => $raised[GoalPenaltyService::TARGET_EPIC] ?? null,
                'penalty_monster_goal' => $raised[GoalPenaltyService::TARGET_MONSTER] ?? null,
                'penalty_target' => GoalPenaltyService::targetLabel($raised),
                'penalty_reason' => $penalties[$playerName]['automatic_reason'] ?? null,
                'goal_achieved' => $goalAchieved,
                'fine_due' => $fineDue,
                'fine_paid' => false,
            ]);

            if ($this->save($summary)) {
                $processedCount++;
            } else {
                $errorCount++;
            }
        }

        return ['processed' => $processedCount, 'errors' => $errorCount, 'skipped' => false];
    }

    /**
     * How long past its end a cycle waits for the collector before it is closed anyway.
     *
     * A clan gift expires in the game 20 hours after it was generated. Past
     * that, a chest of the cycle the collector has not brought is lost: no
     * later run can bring it, so waiting longer cannot change the result.
     */
    public const CLOSE_WAIT_LIMIT_HOURS = 20;

    /**
     * Why the cycle that ends at $cycleEnd must not be summarized yet, or null when it can be.
     *
     * collected_at is when the game generated the gift, on the collector's
     * clock, not when the chest reached this table. When the collector is late
     * or down, it brings the chests generated before the end of the cycle only
     * after the end. A summary written before then leaves them out of every
     * cycle, because the next cycle starts after $cycleEnd. On 2026-12-04 and
     * 2026-12-10 the cycle was summarized while the collector was down, and
     * players who had reached the goal were fined.
     *
     * The cycle waits for two things:
     * - a chest generated after $cycleEnd. It is on the same clock as
     *   collected_at, so the comparison holds whatever time zone the collector
     *   runs in, and the collector reads every gift waiting in the game on each
     *   run, so once a newer chest has arrived the older ones have too;
     * - the newest collector run succeeded, when collector runs are recorded.
     *   A run still going, failed or partial may have left chests in the game.
     *
     * After CLOSE_WAIT_LIMIT_HOURS, the lifetime of a gift in the game, the
     * cycle is closed anyway: whatever the collector has not brought by then
     * has expired and is lost.
     *
     * @param \Cake\I18n\FrozenTime $cycleEnd Last second of the cycle, as the cycle queries compare it.
     * @return string|null Reason to wait, ready to show; null when the cycle can be summarized.
     */
    public function closingBlocker(FrozenTime $cycleEnd): ?string
    {
        if (FrozenTime::now()->greaterThan($cycleEnd->addHours(self::CLOSE_WAIT_LIMIT_HOURS))) {
            return null;
        }

        $newer = TableRegistry::getTableLocator()->get('CollectedChests')->find()
            ->where(['collected_at >' => $cycleEnd])
            ->count();
        if ($newer === 0) {
            return __('No chest generated after {0} has been collected yet: the collector has not caught up with the end of the cycle.', $cycleEnd->format('Y-m-d H:i:s'));
        }

        /** @var \App\Model\Table\JobRunsTable $jobRuns */
        $jobRuns = TableRegistry::getTableLocator()->get('JobRuns');
        $last = $jobRuns->latest('collector');
        if ($last !== null && $last->status !== JobRun::STATUS_SUCCESS) {
            return __('The last collector run ({0}) ended as "{1}", so chests may still be waiting in the game.', $last->started_at?->format('Y-m-d H:i'), $last->status);
        }

        return null;
    }

    /**
     * Chest totals and scores per player for a date range, read from collected_chests.
     *
     * The epic crypt score adds up chests whose source contains "epic", and
     * the monster chests count chests whose standard chest is an epic monster
     * one: the same rules the score page uses.
     *
     * @param \Cake\I18n\FrozenTime $cycleStart Start of the period.
     * @param \Cake\I18n\FrozenTime $cycleEnd End of the period.
     * @return array<string, array{total_chests: int, total_score: int, epic_crypt_score: int, monster_chests: int}>
     */
    public function scoresForDateRange(FrozenTime $cycleStart, FrozenTime $cycleEnd): array
    {
        $collectedChestsTable = TableRegistry::getTableLocator()->get('CollectedChests');
        $standardChestsTable = TableRegistry::getTableLocator()->get('StandardChests');

        $collectedChestsData = $collectedChestsTable->find()
            ->select(['player', 'source', 'count' => 'COUNT(*)'])
            ->where([
                'collected_at >=' => $cycleStart,
                'collected_at <=' => $cycleEnd,
            ])
            ->group(['player', 'source'])
            ->toArray();

        $chestScoresResult = $standardChestsTable->find()
            ->select(['source', 'score', 'monster'])
            ->toArray();

        $chestScores = [];
        foreach ($chestScoresResult as $row) {
            $chestScores[$row->source] = $row;
        }

        // Build player summaries
        $playerSummaries = [];
        foreach ($collectedChestsData as $chest) {
            $playerName = $chest->player;
            $sourceName = $chest->source;
            $chestCount = (int)$chest->count;

            if (!isset($playerSummaries[$playerName])) {
                $playerSummaries[$playerName] = [
                    'total_chests' => 0,
                    'total_score' => 0,
                    'epic_crypt_score' => 0,
                    'monster_chests' => 0,
                ];
            }

            $playerSummaries[$playerName]['total_chests'] += $chestCount;

            if (isset($chestScores[$sourceName])) {
                $scorePerChest = $chestScores[$sourceName]->score;
                $scoreForThisGroup = $scorePerChest * $chestCount;
                $playerSummaries[$playerName]['total_score'] += $scoreForThisGroup;

                if (stripos($sourceName, 'epic') !== false) {
                    $playerSummaries[$playerName]['epic_crypt_score'] += $scoreForThisGroup;
                }
                if (!empty($chestScores[$sourceName]->monster)) {
                    $playerSummaries[$playerName]['monster_chests'] += $chestCount;
                }
            }
        }

        return $playerSummaries;
    }
} 