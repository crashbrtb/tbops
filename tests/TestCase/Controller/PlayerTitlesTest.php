<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Model\Entity\Member;
use App\Service\PlayerTitleService;
use Cake\I18n\DateTime;
use Cake\I18n\I18n;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * The players' titles: received with the Members list, shown next to the names.
 *
 * @uses \App\Controller\Api\UploaderController::members()
 * @uses \App\Service\PlayerTitleService
 * @uses \App\View\Helper\PlayerTitlesHelper
 */
class PlayerTitlesTest extends TestCase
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
        'app.CollectedChests',
        'app.ApiTokens',
        'app.Events',
        'app.JobRuns',
        'app.PlayerCycleSummaries',
        'app.ManualGoalPenalties',
        'app.GoalPenaltyWaivers',
        'app.MemberPowerSnapshots',
        'app.BankAccounts',
        'app.GameImages',
        'app.GameTitles',
        'app.MemberTitles',
    ];

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        PlayerTitleService::reset();
        $this->fetchTable('Users')->updateAll(['active' => true], ['id' => 1]);
        [, $this->token] = $this->fetchTable('ApiTokens')->issue(1, 'Clan PC');
        $this->fetchTable('Members')->deleteAll([]);
    }

    protected function tearDown(): void
    {
        PlayerTitleService::reset();
        I18n::setLocale('en_US');
        parent::tearDown();
    }

    /**
     * The list as the collector sends it: Crash BR with the five titles he held on
     * 13/12/2026, and five other players.
     *
     * @param array<string, mixed> $overrides Fields of the body.
     * @param array<int, array<string, mixed>> $member Fields of Crash BR.
     * @return array<string, mixed>
     */
    private function memberList(array $overrides = [], array $member = []): array
    {
        $others = array_map(fn (int $id): array => ['player_id' => $id, 'name' => "Player {$id}", 'power' => 1000], range(101, 105));

        return $overrides + [
            'clan' => ['id' => 936302870583, 'tag' => 'LPL', 'name' => 'LION PRIDE LEGION'],
            'read_at' => '2026-12-13T17:00:00Z',
            'client_version' => '1.1.0',
            'with_titles' => true,
            'titles' => [
                ['id' => 2, 'key' => 'n0013', 'name' => 'Senator', 'names' => ['en_US' => 'Senator', 'pt_BR' => 'Senador'],
                    'icon' => 'senator_50', 'duration' => 0, 'in_history' => true],
                ['id' => 204, 'key' => 'flame_keeper', 'name' => 'Flame Keeper',
                    'names' => ['en_US' => 'Flame Keeper', 'pt_BR' => 'Protetor das Chamas'],
                    'icon' => 'title_armageddon_2_72', 'duration' => 2592000, 'in_history' => true],
                ['id' => 377, 'key' => 'pvp_ladder.title_Level9_2', 'name' => 'Secutor — Level 9',
                    'names' => ['en_US' => 'Secutor — Level 9', 'pt_BR' => 'Secutor — Nível 9'],
                    'icon' => null, 'duration' => 604800, 'in_history' => true],
                ['id' => 160, 'key' => 'great_archaeologist', 'name' => 'Great Archaeologist',
                    'names' => ['en_US' => 'Great Archaeologist'], 'icon' => null, 'duration' => 0, 'in_history' => false],
            ],
            'members' => array_merge([$member + [
                'player_id' => 485331363759,
                'name' => 'Crash BR',
                'power' => 1577379755,
                'titles' => [
                    ['id' => 2, 'acquired_at' => '2026-12-12T17:02:18Z'],
                    ['id' => 204, 'acquired_at' => '2026-11-14T00:00:54Z'],
                    ['id' => 377, 'acquired_at' => '2026-12-13T16:21:33Z'],
                ],
                'title_history' => [['id' => 2, 'count' => 65], ['id' => 204, 'count' => 1], ['id' => 160, 'count' => 525]],
            ]], $others),
        ];
    }

    private function send(array $body): void
    {
        $this->configRequest(['headers' => [
            'Accept' => 'application/json', 'Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $this->token,
        ]]);
        $this->post('/api/v1/members', json_encode($body));
    }

    private function crash(): Member
    {
        /** @var \App\Model\Entity\Member */
        return $this->fetchTable('Members')->find()->where(['game_player_id' => 485331363759])->firstOrFail();
    }

    public function testTheMemberListKeepsEachMembersTitlesAndWhatTheyAre(): void
    {
        $this->send($this->memberList());

        $this->assertResponseOk();
        $body = json_decode((string)$this->_response->getBody(), true);
        $this->assertSame(['members_with_titles' => 1, 'acquired' => 3, 'catalogue' => 4], $body['titles']);

        $crash = $this->crash();
        $this->assertSame([
            ['id' => 2, 'acquired_at' => '2026-12-12T17:02:18Z', 'expires_at' => null],
            ['id' => 204, 'acquired_at' => '2026-11-14T00:00:54Z', 'expires_at' => '2026-12-14T00:00:54Z'],
            ['id' => 377, 'acquired_at' => '2026-12-13T16:21:33Z', 'expires_at' => '2026-12-20T16:21:33Z'],
        ], $crash->titles, 'each title ends when the game says it lasts');
        $this->assertSame([['id' => 2, 'count' => 65], ['id' => 204, 'count' => 1], ['id' => 160, 'count' => 525]], $crash->title_history);
        $this->assertSame('2026-12-13 17:00:00', $crash->titles_read_at->setTimezone('UTC')->format('Y-m-d H:i:s'));

        $senator = $this->fetchTable('GameTitles')->get(2);
        $this->assertSame('Senador', $senator->localName('pt_BR'));
        $this->assertSame('Senator', $senator->localName('de_DE'), 'English where the game has no name in the language');
        $this->assertSame('senator_50', $senator->icon);
        $this->assertFalse($this->fetchTable('GameTitles')->get(160)->in_history);
        $this->assertSame(3, $this->fetchTable('MemberTitles')->find()->where(['member_id' => $crash->id])->count());

        // The same reading again adds nothing to the history.
        $this->send($this->memberList(['read_at' => '2026-12-13T18:00:00Z']));
        $this->assertSame(0, json_decode((string)$this->_response->getBody(), true)['titles']['acquired']);

        // A week on: the Senator is gone, a new Secutor came. The history keeps the old ones.
        $this->send($this->memberList(['read_at' => '2026-12-20T18:00:00Z'], ['titles' => [
            ['id' => 377, 'acquired_at' => '2026-12-20T16:00:00Z'],
        ]]));
        $this->assertSame(1, json_decode((string)$this->_response->getBody(), true)['titles']['acquired']);
        $this->assertSame([377], array_column($this->crash()->titles, 'id'));
        $this->assertSame(4, $this->fetchTable('MemberTitles')->find()->where(['member_id' => $this->crash()->id])->count());
    }

    public function testAListWithoutTitlesOrOlderLeavesThemAsTheyWere(): void
    {
        $this->send($this->memberList());
        $this->assertResponseOk();

        // A collector from before the titles.
        $old = $this->memberList(['read_at' => '2026-12-14T10:00:00Z']);
        unset($old['with_titles'], $old['titles']);
        foreach ($old['members'] as &$m) {
            unset($m['titles'], $m['title_history']);
        }
        unset($m);
        $this->send($old);
        $this->assertResponseOk();
        $this->assertArrayNotHasKey('titles', json_decode((string)$this->_response->getBody(), true));
        $this->assertCount(3, $this->crash()->titles);

        // From a collector that reads them: a member sent with none holds none.
        $this->send($this->memberList(['read_at' => '2026-12-15T10:00:00Z'], ['titles' => [], 'title_history' => []]));
        $this->assertSame([], $this->crash()->titles);
    }

    public function testTheListsShowTheTitlesNextToTheNameWithTheirNameOnHover(): void
    {
        $this->send($this->memberList(['read_at' => DateTime::now()->subHours(1)->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z')], [
            'titles' => [
                ['id' => 2, 'acquired_at' => DateTime::now()->subDays(1)->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z')],
                ['id' => 377, 'acquired_at' => DateTime::now()->subDays(2)->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z')],
                // Ended: a 30-day title acquired 40 days ago.
                ['id' => 204, 'acquired_at' => DateTime::now()->subDays(40)->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z')],
            ],
        ]));
        $this->assertResponseOk();
        PlayerTitleService::reset();

        $this->session(['Auth' => ['id' => 1, 'email' => 'admin@example.com', 'created' => new DateTime('2026-01-01')]]);
        $this->cookie('locale', 'pt_BR');
        I18n::setLocale('pt_BR');
        $this->get('/members');
        $this->assertResponseOk();
        $this->assertResponseContains('class="player-title"');
        $this->assertResponseContains('title="Senador"');
        $this->assertResponseContains('title="Secutor — Nível 9"', 'a title without an image shows a crown');
        $this->assertResponseContains('player-title-none');
        $this->assertResponseNotContains('Protetor das Chamas', 'a title that ended is not shown');

        PlayerTitleService::reset();
        $this->get('/members/view/' . $this->crash()->id);
        $this->assertResponseOk();
        $this->assertResponseContains('Senador');
        // The game's history, without the titles it hides (Great Archaeologist).
        $this->assertResponseContains('&times;65');
        $this->assertResponseNotContains('Great Archaeologist');
        $this->assertResponseNotContains('&times;525');
    }
}
