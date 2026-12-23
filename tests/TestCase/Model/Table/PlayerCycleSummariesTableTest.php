<?php
declare(strict_types=1);

namespace App\Test\TestCase\Model\Table;

use App\Model\Entity\JobRun;
use App\Model\Table\PlayerCycleSummariesTable;
use Cake\I18n\FrozenTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\TestCase;

/**
 * When a finished cycle may be summarized: only once the collector has caught
 * up with its end, so no chest generated before the end arrives after the
 * summary and is left out of every cycle.
 *
 * @uses \App\Model\Table\PlayerCycleSummariesTable::closingBlocker()
 */
class PlayerCycleSummariesTableTest extends TestCase
{
    use LocatorAwareTrait;

    /**
     * @var list<string>
     */
    protected array $fixtures = [
        'app.CollectedChests',
        'app.JobRuns',
    ];

    private const END = '2026-12-10 16:59:59';

    private PlayerCycleSummariesTable $summaries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fetchTable('CollectedChests')->deleteAll([]);
        /** @var \App\Model\Table\PlayerCycleSummariesTable $summaries */
        $summaries = $this->fetchTable('PlayerCycleSummaries');
        $this->summaries = $summaries;
        // The daily job runs at 17:05 on the cycle's last day
        FrozenTime::setTestNow(new FrozenTime('2026-12-10 17:05:00'));
    }

    protected function tearDown(): void
    {
        FrozenTime::setTestNow(null);
        parent::tearDown();
    }

    private function chestAt(string $at): void
    {
        $table = $this->fetchTable('CollectedChests');
        $table->saveOrFail($table->newEntity([
            'name' => 'Scarab Chest',
            'player' => 'Player',
            'source' => 'Level 35 epic Crypt',
            'type' => 0,
            'collected_at' => new FrozenTime($at),
        ], ['validate' => false]), ['checkRules' => false]);
    }

    private function collectorRun(string $status, string $startedAt): void
    {
        $runs = $this->fetchTable('JobRuns');
        $started = new FrozenTime($startedAt);
        $runs->saveOrFail($runs->newEntity([
            'job' => 'collector',
            'status' => $status,
            'host' => 'test',
            'started_at' => $started,
            'finished_at' => $status === JobRun::STATUS_RUNNING ? null : $started->addMinutes(10),
        ]));
    }

    private function blocker(): ?string
    {
        return $this->summaries->closingBlocker(new FrozenTime(self::END));
    }

    public function testWaitsWhileNoChestFromAfterTheEndHasArrived(): void
    {
        // Gifts generated in the last hours have not been collected yet
        $this->chestAt('2026-12-10 13:46:00');
        $this->collectorRun(JobRun::STATUS_SUCCESS, '2026-12-10 16:50:00');

        $this->assertNotNull($this->blocker());
    }

    public function testClosesOnceTheCollectorBroughtAChestFromAfterTheEnd(): void
    {
        $this->chestAt('2026-12-10 13:46:00');
        $this->chestAt('2026-12-10 17:02:00');
        $this->collectorRun(JobRun::STATUS_SUCCESS, '2026-12-10 17:03:00');

        $this->assertNull($this->blocker());
    }

    public function testWaitsWhileTheLastCollectorRunFailed(): void
    {
        $this->chestAt('2026-12-10 17:02:00');
        $this->collectorRun(JobRun::STATUS_SUCCESS, '2026-12-10 16:00:00');
        $this->collectorRun(JobRun::STATUS_FAILED, '2026-12-10 16:50:00');

        $this->assertStringContainsString(JobRun::STATUS_FAILED, (string)$this->blocker());
    }

    public function testWaitsWhileACollectorRunIsStillGoing(): void
    {
        $this->chestAt('2026-12-10 17:02:00');
        $this->collectorRun(JobRun::STATUS_RUNNING, '2026-12-10 17:01:00');

        $this->assertNotNull($this->blocker());
    }

    public function testClosesWithoutCollectorHistoryOnceANewerChestArrived(): void
    {
        $this->chestAt('2026-12-10 17:02:00');

        $this->assertNull($this->blocker());
    }

    public function testKeepsWaitingWhileTheGiftsOfTheCycleCanStillBeCollected(): void
    {
        $this->collectorRun(JobRun::STATUS_FAILED, '2026-12-10 10:00:00');
        FrozenTime::setTestNow((new FrozenTime(self::END))->addHours(19));

        $this->assertNotNull($this->blocker());
    }

    public function testClosesAnywayOnceTheGiftsOfTheCycleHaveExpired(): void
    {
        // A gift lives 20 hours in the game: past that, what was not collected is lost
        $this->assertSame(20, PlayerCycleSummariesTable::CLOSE_WAIT_LIMIT_HOURS);
        $this->collectorRun(JobRun::STATUS_FAILED, '2026-12-10 10:00:00');
        FrozenTime::setTestNow((new FrozenTime(self::END))->addHours(PlayerCycleSummariesTable::CLOSE_WAIT_LIMIT_HOURS + 1));

        $this->assertNull($this->blocker());
    }
}
