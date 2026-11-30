<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Model\Entity\Event;
use App\Model\Entity\EventFine;
use App\Service\BankingService;
use App\Service\EventScoringService;
use App\Service\GoalPenaltyService;
use App\Service\TournamentFineService;
use Cake\Chronos\Chronos;
use Cake\I18n\DateTime;
use Cake\I18n\FrozenTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * A clan event lists every member of the clan while it ran, scorers or not,
 * and an administrator fines players by hand: in Silver, or by a percentage of
 * the weekly chest goal of the next cycle. Fines add up, and so do several
 * manual goal penalties of a player in one cycle.
 */
class EventFinesAndRosterTest extends TestCase
{
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    /**
     * @var list<string>
     */
    protected array $fixtures = [
        'app.Users',
        'app.Roles',
        'app.RolesUsers',
        'app.Config',
        'app.Members',
        'app.MemberPowerSnapshots',
        'app.Events',
        'app.EventChests',
        'app.EventRewards',
        'app.EventStandings',
        'app.EventRewardAllocations',
        'app.CollectedChests',
        'app.StandardChests',
        'app.BankAccounts',
        'app.BankTransactions',
        'app.BankApprovalLogs',
        'app.EventFines',
        'app.GameTournaments',
        'app.PlayerCycleSummaries',
        'app.ManualGoalPenalties',
    ];

    /**
     * @var array<string, int> Name => member id.
     */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableCsrfToken();
        $this->enableRetainFlashMessages();
        $this->fetchTable('StandardChests')->deleteAll([]);
        $this->fetchTable('CollectedChests')->deleteAll([]);

        // Ann and Bob were in the clan all along, Cid joined on the 5th and Dan
        // left after the 3rd; Eve left before the event and Fay came after it.
        $members = $this->fetchTable('Members');
        // Twelve more were there all along: a list counts as the whole clan when
        // it holds most of it.
        $others = array_map(fn (int $i): string => sprintf('Zed%02d', $i), range(1, 12));
        foreach (['Ann' => 1, 'Bob' => 1, 'Cid' => 1, 'Dan' => 0, 'Eve' => 0, 'Fay' => 1] + array_fill_keys($others, 1) as $name => $active) {
            $member = $members->newEmptyEntity();
            $member->set(['player' => $name, 'power' => 1, 'guards' => 9, 'specialists' => 9, 'monsters' => 9,
                'engineers' => 9, 'active' => $active], ['guard' => false]);
            $members->saveOrFail($member);
            $this->ids[$name] = (int)$member->id;
        }
        $lists = [
            '2026-10-30' => ['Ann', 'Bob', 'Dan', 'Eve'],
            '2026-11-03' => ['Ann', 'Bob', 'Dan'],
            '2026-11-05' => ['Ann', 'Bob', 'Cid'],
            '2026-11-09' => ['Ann', 'Bob', 'Cid'],
            '2026-11-12' => ['Ann', 'Bob', 'Cid', 'Fay'],
        ];
        $snapshots = $this->fetchTable('MemberPowerSnapshots');
        foreach ($lists as $day => $names) {
            foreach (array_merge($names, $others) as $name) {
                $snapshots->saveOrFail($snapshots->newEntity([
                    'member_id' => $this->ids[$name], 'snapshot_date' => $day, 'power' => 1,
                    'source' => 'member_list', 'recorded_at' => new DateTime($day . ' 12:00:00'),
                ]));
            }
        }

        $collected = $this->fetchTable('CollectedChests');
        foreach (['Ann' => 3, 'Cid' => 1] as $name => $count) {
            for ($i = 0; $i < $count; $i++) {
                $collected->saveOrFail($collected->newEntity([
                    'player' => $name, 'source' => 'Gold Crypt', 'chest' => 'Gold Crypt',
                    'collected_at' => new DateTime('2026-11-06 10:00:00', 'UTC'),
                ], ['accessibleFields' => ['*' => true]]));
            }
        }
    }

    private function loginAdmin(): void
    {
        $this->session(['Auth' => ['id' => 1, 'email' => 'admin@example.com', 'created' => new DateTime('2026-01-01')]]);
    }

    /**
     * A clan event saved past the "starts in the future" rule.
     *
     * @param string $starts Start (UTC).
     * @param string $ends End (UTC).
     * @param array<string, mixed> $extra Other fields.
     * @return \App\Model\Entity\Event
     */
    private function clanEvent(string $starts, string $ends, array $extra = []): Event
    {
        $events = $this->fetchTable('Events');
        $event = $events->newEmptyEntity();
        $event->set([
            'name' => 'Chests ' . $starts, 'criteria' => Event::CRITERIA_CHEST_COUNT, 'custom_metric' => Event::METRIC_SCORE,
            'starts_at' => new DateTime($starts, 'UTC'), 'ends_at' => new DateTime($ends, 'UTC'),
            'prize' => 'x', 'contact_player' => 'x', 'status' => Event::STATUS_SCHEDULED,
            'goal_mode' => 'global', 'goal_points' => 10, 'goal_required' => false,
        ] + $extra, ['guard' => false]);
        $events->saveOrFail($event, ['checkRules' => false, 'allowNoRewards' => true]);

        return $event;
    }

    public function testEveryMemberDuringTheEventIsListed(): void
    {
        $event = $this->clanEvent('2026-11-01 00:00:00', '2026-11-10 00:00:00');
        $results = (new EventScoringService())->resultsFor($event);
        $rows = [];
        foreach ($results['rows'] as $row) {
            $rows[$row['player']] = $row;
        }

        $this->assertSame(['Ann', 'Cid', 'Bob', 'Dan'], array_values(array_filter(array_keys($rows), fn (string $n): bool => !str_starts_with($n, 'Zed'))), 'scorers first, then the others by name');
        $this->assertSame(16, count($rows), 'Eve left before, Fay came after');
        $this->assertSame(0, $rows['Bob']['points']);
        $this->assertFalse($rows['Bob']['goal_met']);
        $this->assertTrue($rows['Cid']['joined']);
        $this->assertFalse($rows['Cid']['left']);
        $this->assertTrue($rows['Dan']['left']);
        $this->assertFalse($rows['Ann']['joined'] || $rows['Ann']['left']);
        $this->assertSame(2, $results['participants'], 'only the scorers take part');
        $this->assertSame(16, $results['members']);

        $this->assertSame(16, (new EventScoringService())->finalize($event), 'the result keeps them all');
    }

    /**
     * Weekly cycles of 7 days from Thursday 2026-01-01, a goal of 1,000 chest
     * points, no automatic penalty; "now" is 2026-11-11, in the cycle that
     * started on 11-05, so the next one starts on 11-12.
     */
    private function weeklyCycles(): void
    {
        $config = $this->fetchTable('Config');
        foreach ([
            'reference_day' => '2026-01-01 00:00:00',
            'every_how_many_days' => '7',
            'minimum_chest_score' => '1000',
            'minimum_epic_chest_score' => '0',
            'chest_goal_mode' => 'global',
            'goal_penalty_enabled' => '0',
        ] as $param => $value) {
            $row = $config->find()->where(['param' => $param])->first()
                ?? $config->newEntity(['param' => $param, 'description' => $param], ['validate' => false]);
            $row->value = $value;
            $config->saveOrFail($row, ['checkRules' => false]);
        }
        Chronos::setTestNow(new Chronos('2026-11-11 10:00:00'));
    }

    protected function tearDown(): void
    {
        Chronos::setTestNow(null);
        parent::tearDown();
    }

    public function testManualFinesAddUpAndTheChestOneRaisesTheNextWeeklyGoal(): void
    {
        $this->weeklyCycles();
        (new BankingService())->addToBalance($this->ids['Bob'], 1000);
        $event = $this->clanEvent('2026-11-01 00:00:00', '2026-11-10 00:00:00');
        $who = 'm' . $this->ids['Bob'];

        $this->loginAdmin();
        $this->post("/event-fines/add/{$event->id}", ['who' => $who, 'kind' => 'silver', 'amount' => '300', 'reason' => 'Did not attack']);
        $this->loginAdmin();
        $this->post("/event-fines/add/{$event->id}", ['who' => $who, 'kind' => 'chests', 'target' => 'total', 'percent' => '10', 'reason' => 'No chests']);
        $this->assertFlashMessage('Bob is fined: +10% on the weekly chest goal of the cycle starting 12/11/2026.');
        $this->loginAdmin();
        $this->post("/event-fines/add/{$event->id}", ['who' => $who, 'kind' => 'chests', 'target' => 'total', 'percent' => '15', 'reason' => 'Again']);
        $this->loginAdmin();
        $this->post("/event-fines/add/{$event->id}", ['who' => $who, 'kind' => 'chests', 'target' => 'total', 'percent' => '', 'reason' => 'x']);
        $this->assertFlashMessage('The increase must be above 0 and at most 1000%.');
        $this->loginAdmin();
        $this->post("/event-fines/add/{$event->id}", ['who' => $who, 'kind' => 'chests', 'target' => 'epic', 'percent' => '5', 'reason' => 'x']);
        $this->assertFlashMessage('Choose the chest goal the fine raises.', 'flash', 'the epic goal is 0');
        $this->loginAdmin();
        $this->post("/event-fines/add/{$event->id}", ['who' => $who, 'kind' => 'silver', 'amount' => '10', 'reason' => '']);
        $this->assertFlashMessage('The reason is required.');

        $fines = $this->fetchTable('EventFines');
        $this->assertSame(3, $fines->find()->where(['event_id' => $event->id, 'player' => 'Bob'])->count());

        // Two manual goal penalties in the next cycle, none in the current one.
        $penalties = $this->fetchTable('ManualGoalPenalties');
        $this->assertSame(0, $penalties->find()->where(['cycle_start_date' => '2026-11-05'])->count());
        $this->assertSame(2, $penalties->find()->where(['player_name' => 'Bob', 'cycle_start_date' => '2026-11-12'])->count());

        $goals = new GoalPenaltyService();
        $this->assertSame([], $goals->penaltiesForCycle(new FrozenTime('2026-11-05')));
        $penalty = $goals->penaltiesForCycle(new FrozenTime('2026-11-12'))['Bob'];
        $this->assertSame(['total' => 1250], $penalty['goals'], '1,000 + 10% + 15%');
        $this->assertSame([$event->name . ': No chests', $event->name . ': Again'], GoalPenaltyService::reasonsOf($penalty));

        // Waived, the chest fine raises nothing; taken back, it raises again.
        $ten = $fines->find()->where(['kind' => EventFine::KIND_CHESTS, 'percent' => 10])->firstOrFail();
        $this->loginAdmin();
        $this->post("/event-fines/waive/{$ten->id}");
        $this->assertSame(['total' => 1150], (new GoalPenaltyService())->penaltiesForCycle(new FrozenTime('2026-11-12'))['Bob']['goals']);
        $this->loginAdmin();
        $this->post("/event-fines/waive/{$ten->id}?undo=1");
        $this->assertSame(['total' => 1250], (new GoalPenaltyService())->penaltiesForCycle(new FrozenTime('2026-11-12'))['Bob']['goals']);

        // Only the Silver fine goes through the bank.
        $done = (new TournamentFineService())->charge($event, 1);
        $this->assertSame(1, $done['charged']);
        $this->assertSame(300, $done['total']);
        $this->assertSame(700, (new BankingService())->getBalance($this->ids['Bob']));

        // A manual fine given by mistake goes away with its penalty; a charged one does not.
        $this->loginAdmin();
        $this->post("/event-fines/delete/{$ten->id}");
        $this->assertFalse($fines->exists(['id' => $ten->id]));
        $this->assertSame(1, $penalties->find()->where(['player_name' => 'Bob'])->count());
        $silver = $fines->find()->where(['kind' => EventFine::KIND_SILVER])->firstOrFail();
        $this->loginAdmin();
        $this->post("/event-fines/delete/{$silver->id}");
        $this->assertTrue($fines->exists(['id' => $silver->id]));
    }

    public function testSeveralManualPenaltiesForTheSamePlayerOnTheGoalPenaltiesPage(): void
    {
        $this->weeklyCycles();
        $this->fetchTable('CollectedChests')->saveOrFail($this->fetchTable('CollectedChests')->newEntity([
            'player' => 'Bob', 'source' => 'Gold Crypt', 'chest' => 'Gold Crypt',
            'collected_at' => new DateTime('2026-11-06 10:00:00', 'UTC'),
        ], ['accessibleFields' => ['*' => true]]));

        foreach ([['10', 'Missed event A'], ['5', 'Missed event B']] as [$percent, $reason]) {
            $this->loginAdmin();
            $this->post('/goal-penalties/add-manual', ['cycle' => '0', 'player_name' => 'Bob', 'target' => 'total', 'percent' => $percent, 'reason' => $reason]);
            $this->assertFlashMessage("A manual penalty of +{$percent}% was added to Bob.");
        }
        $penalty = (new GoalPenaltyService())->penaltiesForCycle(new FrozenTime('2026-11-05'))['Bob'];
        $this->assertSame(['total' => 1150], $penalty['goals']);
        $this->assertSame(['Missed event A', 'Missed event B'], GoalPenaltyService::reasonsOf($penalty));

        $this->loginAdmin();
        $this->get('/goal-penalties');
        $this->assertResponseOk();
        $this->assertResponseContains('Missed event A');
        $this->assertResponseContains('Missed event B');

        // The player sees both reasons on the score page.
        $this->get('/collected-chests/score');
        $this->assertResponseOk();
        $this->assertResponseContains('Missed event A');
        $this->assertResponseContains('Missed event B');
    }

    public function testTheFinesShowOnTheClanEventPage(): void
    {
        $event = $this->clanEvent('2026-11-01 00:00:00', '2026-11-10 00:00:00');
        $this->weeklyCycles();
        (new TournamentFineService())->addManual($event, ['member_id' => $this->ids['Bob'], 'kind' => 'chests', 'target' => 'total', 'percent' => '12.5', 'reason' => 'Late'], 1);

        $this->loginAdmin();
        $this->get("/events/view/{$event->id}");
        $this->assertResponseOk();
        $this->assertResponseContains('id="fines"');
        $this->assertResponseContains('+12.5%');
        $this->assertResponseContains('Late');
        $this->assertResponseContains('data-player="dan"');

        $this->session(['Auth' => ['id' => 2, 'email' => 'member@example.com', 'created' => new DateTime('2026-01-01')]]);
        $this->get("/events/view/{$event->id}");
        $this->assertResponseOk();
        $this->assertResponseNotContains('id="fines"');
        $this->assertResponseContains('data-player="bob"', 'everyone sees the whole clan');
    }
}
