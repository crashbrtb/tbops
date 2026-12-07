<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Model\Entity\Event;
use App\Model\Entity\EventImport;
use App\Model\Entity\EventReward;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * @uses \App\Controller\Api\UploaderController
 */
class UploaderControllerTest extends TestCase
{
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    /**
     * @var list<string>
     */
    protected array $fixtures = [
        'app.Users',
        'app.Roles',
        // User 1 holds role 1: an administrator.
        'app.RolesUsers',
        'app.Members',
        'app.CollectedChests',
        'app.ApiTokens',
        'app.Events',
        'app.EventChests',
        'app.EventRewards',
        'app.EventImports',
        'app.EventImportRows',
        'app.EventStandings',
        'app.EventRewardAllocations',
        'app.GameTournaments',
        // The last member list applied is remembered here.
        'app.JobRuns',
        // Kept by player name: they follow a member the game renames.
        'app.PlayerCycleSummaries',
        'app.ManualGoalPenalties',
        'app.GoalPenaltyWaivers',
        // One reading of each member's power a day.
        'app.MemberPowerSnapshots',
        'app.ClanTournamentResults',
        'app.AdminNotifications',
    ];

    protected string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();

        $users = $this->fetchTable('Users');
        $users->updateAll(['active' => true], ['id' => 1]);
        $member = $users->newEntity(['name' => 'Member', 'email' => 'member@example.com', 'password' => 'secret']);
        $member->set('id', 2);
        $member->set('active', true);
        $users->saveOrFail($member);

        [, $this->adminToken] = $this->fetchTable('ApiTokens')->issue(1, 'Clan PC');
    }

    /**
     * @param string|null $token Token to send, or null for none.
     * @return void
     */
    private function authorize(?string $token): void
    {
        $headers = ['Accept' => 'application/json', 'Content-Type' => 'application/json'];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }
        $this->configRequest(['headers' => $headers]);
    }

    /**
     * @return array<string, mixed>
     */
    private function body(): array
    {
        return json_decode((string)$this->_response->getBody(), true) ?? [];
    }

    /**
     * @param array<string, mixed> $overrides Fields.
     * @return \App\Model\Entity\Event
     */
    private function tournament(array $overrides = []): Event
    {
        $events = $this->fetchTable('Events');
        $event = $events->newEntity($overrides + [
            'name' => 'Rise of the Ancients',
            'criteria' => Event::CRITERIA_IMPORTED,
            'starts_at' => '2026-09-10T00:00',
            'ends_at' => '2026-09-10T23:59',
            'contact_player' => 'Naughtius',
            'event_rewards' => [['item_name' => 'Pieces', 'quantity' => 90, 'rule' => EventReward::RULE_PROPORTIONAL]],
        ]);
        $events->saveOrFail($event);

        return $event;
    }

    /**
     * @return array<string, mixed>
     */
    private function ranking(): array
    {
        return [
            'game_event_name' => 'Rise of the Ancients tournament',
            'capture_method' => 'packet',
            'client_version' => '0.2.0',
            'rows' => [
                ['position' => 1, 'name' => 'Naughtius Maximus', 'points' => 1703103642, 'player_id' => 300647954111],
                ['position' => 2, 'name' => 'Lion', 'points' => 873578580, 'player_id' => 438086712193],
                ['position' => 3, 'name' => 'Lion', 'points' => 0, 'player_id' => 4307852203038],
            ],
        ];
    }

    public function testRequestsWithoutAValidTokenAreRefused(): void
    {
        $this->authorize(null);
        $this->get('/api/v1/me');
        $this->assertResponseCode(401);
        $this->assertHeader('WWW-Authenticate', 'Bearer');
        $this->assertArrayHasKey('error', $this->body());

        $this->authorize('cct_not-a-real-token');
        $this->get('/api/v1/me');
        $this->assertResponseCode(401);
    }

    public function testRevokedAndExpiredTokensAreRefused(): void
    {
        $tokens = $this->fetchTable('ApiTokens');
        [$revoked, $plainRevoked] = $tokens->issue(1, 'old');
        $tokens->updateAll(['revoked_at' => DateTime::now()], ['id' => $revoked->id]);
        [$expired, $plainExpired] = $tokens->issue(1, 'expired');
        $tokens->updateAll(['expires_at' => DateTime::now()->subDays(1)], ['id' => $expired->id]);

        foreach ([$plainRevoked, $plainExpired] as $plain) {
            $this->authorize($plain);
            $this->get('/api/v1/me');
            $this->assertResponseCode(401);
        }
    }

    public function testTheTokenCanAlsoComeInXApiToken(): void
    {
        // For hosts that strip the Authorization header before PHP.
        $this->configRequest(['headers' => ['Accept' => 'application/json', 'X-Api-Token' => $this->adminToken]]);
        $this->get('/api/v1/me');

        $this->assertResponseOk();
    }

    public function testNonAdministratorsAreRefused(): void
    {
        [, $plain] = $this->fetchTable('ApiTokens')->issue(2, 'member');

        $this->authorize($plain);
        $this->get('/api/v1/me');

        $this->assertResponseCode(403);
    }

    public function testMeIdentifiesTheTokenAndRecordsItsUse(): void
    {
        $this->authorize($this->adminToken);
        $this->get('/api/v1/me');

        $this->assertResponseOk();
        $this->assertContentType('application/json');
        $body = $this->body();
        $this->assertSame(1, $body['user']['id']);
        $this->assertSame('Clan PC', $body['token']['name']);
        $this->assertStringStartsWith('cct_', $body['token']['prefix']);
        $this->assertNotNull($this->fetchTable('ApiTokens')->find()->first()->last_used_at);
    }

    public function testAwaitingListsOnlyUnpublishedTournaments(): void
    {
        $waiting = $this->tournament();
        $this->tournament(['name' => 'Cancelled', 'status' => Event::STATUS_CANCELLED]);
        $this->tournament(['name' => 'Chest event', 'criteria' => Event::CRITERIA_CHEST_SCORE, 'prize' => 'Gold',
            'starts_at' => '2031-01-01T00:00', 'ends_at' => '2031-01-02T00:00']);
        $published = $this->tournament(['name' => 'Done']);
        $this->fetchTable('Events')->updateAll(['published_at' => DateTime::now()], ['id' => $published->id]);

        $this->authorize($this->adminToken);
        $this->get('/api/v1/events/awaiting');

        $this->assertResponseOk();
        $events = $this->body()['events'];
        $this->assertSame([$waiting->id], array_column($events, 'id'));
        $this->assertSame('Pieces', $events[0]['rewards'][0]['item_name']);
        $this->assertStringContainsString('/events/review/' . $waiting->id, $events[0]['review_url']);
    }

    public function testUploadCreatesADraftAndARetryDoesNotDuplicateIt(): void
    {
        $event = $this->tournament();
        $this->authorize($this->adminToken);

        $this->post("/api/v1/events/{$event->id}/imports", json_encode($this->ranking()));
        $this->assertResponseCode(201);
        $body = $this->body();
        $this->assertTrue($body['created']);
        $this->assertSame(3, $body['rows']);
        $this->assertSame(3, $body['unlinked']);
        $this->assertNotEmpty($body['warnings']);

        $import = $this->fetchTable('EventImports')->get($body['import_id']);
        $this->assertSame(EventImport::STATUS_DRAFT, $import->status);
        $this->assertSame('packet', $import->capture_method);
        $this->assertNotNull($import->api_token_id);

        // Headers are consumed by each test request, so the token is sent again.
        $this->authorize($this->adminToken);
        $this->post("/api/v1/events/{$event->id}/imports", json_encode($this->ranking()));
        $this->assertResponseCode(200);
        $this->assertFalse($this->body()['created']);
        $this->assertSame(1, $this->fetchTable('EventImports')->find()->count());
    }

    public function testInvalidRankingsAreRejectedWithTheReason(): void
    {
        $event = $this->tournament();
        $ranking = $this->ranking();
        $ranking['rows'][1]['position'] = 1;
        $ranking['rows'][2]['points'] = -1;

        $this->authorize($this->adminToken);
        $this->post("/api/v1/events/{$event->id}/imports", json_encode($ranking));

        $this->assertResponseCode(422);
        $this->assertArrayHasKey('rows.2.position', $this->body()['errors']);
        $this->assertArrayHasKey('rows.3.points', $this->body()['errors']);
        $this->assertSame(0, $this->fetchTable('EventImports')->find()->count());
    }

    public function testEventsThatCannotTakeARankingAreRefused(): void
    {
        $this->authorize($this->adminToken);

        $this->post('/api/v1/events/9999/imports', json_encode($this->ranking()));
        $this->assertResponseCode(404);

        $published = $this->tournament();
        $this->fetchTable('Events')->updateAll(['published_at' => DateTime::now()], ['id' => $published->id]);
        $this->authorize($this->adminToken);
        $this->post("/api/v1/events/{$published->id}/imports", json_encode($this->ranking()));
        $this->assertResponseCode(409);

        $chests = $this->tournament(['criteria' => Event::CRITERIA_CHEST_COUNT, 'prize' => 'Gold',
            'starts_at' => '2031-01-01T00:00', 'ends_at' => '2031-01-02T00:00']);
        $this->authorize($this->adminToken);
        $this->post("/api/v1/events/{$chests->id}/imports", json_encode($this->ranking()));
        $this->assertResponseCode(422);
    }

    /**
     * @param array<string, mixed> $overrides Tournament fields.
     * @return array<string, mixed>
     */
    private function tournamentUpload(array $overrides = []): array
    {
        return $overrides + [
            'result_uid' => 'eede1d1c-3f13-481a-819d-51fdcebb1e54',
            'tournament_key' => '1024:1',
            'name' => 'Rise of the Ancients',
            'ended_at' => '2026-09-12T17:00:26Z',
        ] + $this->ranking();
    }

    public function testTheUploaderRegistersATournamentInThePast(): void
    {
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($this->tournamentUpload()));

        $this->assertResponseCode(201);
        $body = $this->body();
        $this->assertTrue($body['event_created']);
        $this->assertSame('catalog', $body['name_source'], 'the name sent is recorded in the catalogue first');
        $this->assertSame(0, $body['rewards']);
        $this->assertSame(3, $body['rows']);
        $this->assertStringContainsString('no reward', implode(' ', $body['warnings']));

        $event = $this->fetchTable('Events')->get($body['event_id'], contain: ['EventRewards']);
        $this->assertSame(Event::CRITERIA_IMPORTED, $event->criteria);
        $this->assertSame('Rise of the Ancients', $event->name);
        $this->assertSame('1024:1', $event->game_tournament_key);
        $this->assertSame('2026-09-12 17:00:26', $event->ends_at->format('Y-m-d H:i:s'));
        // No duration in the catalogue yet: one day before the end.
        $this->assertSame('2026-09-11 17:00:26', $event->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame(1024, $this->fetchTable('GameTournaments')->get($event->game_tournament_id)->game_type);
        $this->assertSame(1, $event->created_by);
        $this->assertSame(Event::STATE_AWAITING, $event->state);
        $this->assertSame(EventImport::STATUS_DRAFT, $this->fetchTable('EventImports')->current($event->id)->status);

        // Sending the same result again reaches the same event and the same draft.
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($this->tournamentUpload()));
        $this->assertResponseCode(200);
        $this->assertFalse($this->body()['event_created']);
        $this->assertFalse($this->body()['created']);
        $this->assertSame(1, $this->fetchTable('Events')->find()->count());
        $this->assertSame(1, $this->fetchTable('EventImports')->find()->count());
    }

    public function testANewResultOfAKnownTypeInheritsNameAndRewards(): void
    {
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($this->tournamentUpload()));
        $first = $this->fetchTable('Events')->get($this->body()['event_id']);

        // The administrator says once what this tournament pays.
        $rewards = $this->fetchTable('EventRewards');
        $rewards->saveOrFail($rewards->newEntity([
            'item_name' => 'Artifact pieces', 'quantity' => 500, 'rule' => EventReward::RULE_PROPORTIONAL,
            'min_points' => 10, 'remainder' => EventReward::REMAINDER_KEEP,
        ] + ['event_id' => $first->id], ['accessibleFields' => ['event_id' => true]]));

        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($this->tournamentUpload([
            'result_uid' => '8c1d0b6e-0000-4000-8000-000000000002',
            'name' => '',
            'ended_at' => '2026-09-13T17:00:31Z',
        ])));

        $this->assertResponseCode(201);
        $body = $this->body();
        $this->assertTrue($body['event_created']);
        // The first send put the name in the catalogue.
        $this->assertSame('catalog', $body['name_source']);
        $this->assertSame(1, $body['rewards_copied']);
        $this->assertSame('Rise of the Ancients', $body['event_name']);

        $second = $this->fetchTable('Events')->get($body['event_id'], contain: ['EventRewards']);
        $this->assertSame(500, $second->event_rewards[0]->quantity);
        $this->assertSame(10, $second->event_rewards[0]->min_points);
        $this->assertSame(EventReward::REMAINDER_KEEP, $second->event_rewards[0]->remainder);
        $this->assertNotSame($first->event_number, $second->event_number);

        $this->authorize($this->adminToken);
        $this->get('/api/v1/tournaments/known');
        $this->assertResponseOk();
        $known = $this->body()['tournaments'];
        $this->assertCount(1, $known);
        $this->assertSame(['1024:1', 'Rise of the Ancients'], [$known[0]['tournament_key'], $known[0]['name']]);
        $this->assertSame('Artifact pieces', $known[0]['rewards'][0]['item_name']);
    }

    public function testATypeNeverSeenWithoutANameGetsAPlaceholder(): void
    {
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($this->tournamentUpload(['name' => null, 'tournament_key' => '1007:14'])));

        $this->assertResponseCode(201);
        $this->assertSame('default', $this->body()['name_source']);
        $this->assertStringContainsString('1007:14', $this->body()['event_name']);
    }

    public function testTournamentUploadsAreValidatedBeforeAnythingIsCreated(): void
    {
        $upload = $this->tournamentUpload(['result_uid' => 'x', 'tournament_key' => 'abc', 'ended_at' => '2099-01-01T00:00:00Z']);
        $upload['rows'][0]['points'] = -3;

        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($upload));

        $this->assertResponseCode(422);
        $errors = $this->body()['errors'];
        foreach (['result_uid', 'tournament_key', 'ended_at', 'rows.1.points'] as $field) {
            $this->assertArrayHasKey($field, $errors);
        }
        $this->assertSame(0, $this->fetchTable('Events')->find()->count());
    }

    /**
     * The catalogue entry of the Rise of the Ancients, publishing on its own or not.
     *
     * @param bool $autoPublish Whether its rankings are published without review.
     * @return \App\Model\Entity\GameTournament
     */
    private function catalogueEntry(bool $autoPublish): \App\Model\Entity\GameTournament
    {
        $catalogue = $this->fetchTable('GameTournaments');
        $entry = $catalogue->touchType(1024, '1');
        $catalogue->updateAll(['auto_publish' => $autoPublish], ['id' => $entry->id]);

        return $entry;
    }

    public function testAutoPublishClosesATournamentWhereEveryoneHasANameAndMember(): void
    {
        $this->fetchTable('Members')->deleteAll([]);
        $this->catalogueEntry(true);
        $upload = $this->tournamentUpload(['auto_publish' => true]);
        $upload['rows'] = $this->rosterRows(range(101, 120));

        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($upload));

        $this->assertResponseCode(201);
        $body = $this->body();
        $this->assertTrue($body['published']);
        $this->assertNull($body['publish_blocked']);
        $this->assertSame(0, $body['unlinked']);

        $event = $this->fetchTable('Events')->get($body['event_id']);
        $this->assertNotNull($event->published_at, 'published even without rewards');
        $this->assertSame(Event::STATE_FINISHED, $event->state);
        $this->assertSame(20, $this->fetchTable('EventStandings')->find()->where(['event_id' => $event->id])->count());
        $this->assertSame(EventImport::STATUS_PUBLISHED, $this->fetchTable('EventImports')->current($event->id)->status);
    }

    public function testAutoPublishLeavesARankingWithoutAllNamesForReview(): void
    {
        $this->fetchTable('Members')->deleteAll([]);
        $this->catalogueEntry(true);
        $ids = range(101, 120);
        $upload = $this->tournamentUpload(['auto_publish' => true]);
        $upload['rows'] = $this->rosterRows($ids, [120 => 'id:120']);

        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($upload));

        $this->assertResponseCode(201);
        $this->assertFalse($this->body()['published']);
        $this->assertSame('unnamed', $this->body()['publish_blocked']);
        $event = $this->fetchTable('Events')->get($this->body()['event_id']);
        $this->assertNull($event->published_at);
        $this->assertSame(EventImport::STATUS_DRAFT, $this->fetchTable('EventImports')->current($event->id)->status);
    }

    public function testATournamentNotSetToPublishOnItsOwnWaitsForReview(): void
    {
        $this->fetchTable('Members')->deleteAll([]);
        $this->catalogueEntry(false);
        $upload = $this->tournamentUpload(['auto_publish' => true]);
        $upload['rows'] = $this->rosterRows(range(101, 120));

        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($upload));

        $this->assertResponseCode(201);
        $this->assertFalse($this->body()['published'], 'the catalogue decides, not the collector');
        $this->assertSame('auto_publish_off', $this->body()['publish_blocked']);
        $this->assertNull($this->fetchTable('Events')->get($this->body()['event_id'])->published_at);
    }

    public function testTurningOnPublishingWithoutReviewPublishesTheRankingsWaiting(): void
    {
        $this->fetchTable('Members')->deleteAll([]);
        $entry = $this->catalogueEntry(false);
        $ready = $this->tournamentUpload(['auto_publish' => true]);
        $ready['rows'] = $this->rosterRows(range(101, 120));
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($ready));
        $readyId = $this->body()['event_id'];

        $unnamed = $this->tournamentUpload(['auto_publish' => true, 'result_uid' => '9b2f6d1e-0c4a-4f7e-8a3b-5d6c7e8f9a0b',
                                            'ended_at' => '2026-11-20T17:00:00Z']);
        $unnamed['rows'] = $this->rosterRows(range(101, 121), [121 => 'id:121']);
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($unnamed));
        $waitingId = $this->body()['event_id'];
        $this->assertNotSame($readyId, $waitingId);
        $this->assertNull($this->fetchTable('Events')->get($readyId)->published_at);

        $this->enableCsrfToken();
        $this->enableRetainFlashMessages();
        $this->session(['Auth' => ['id' => 1, 'email' => 'admin@example.com']]);
        $this->post("/game-tournaments/auto-publish/{$entry->id}", ['auto_publish' => '1']);

        $this->assertRedirect(['controller' => 'GameTournaments', 'action' => 'view', $entry->id]);
        $this->assertNotNull($this->fetchTable('Events')->get($readyId)->published_at, 'the one that needs nobody');
        $this->assertSame(EventImport::STATUS_PUBLISHED, $this->fetchTable('EventImports')->current($readyId)->status);
        $this->assertNull($this->fetchTable('Events')->get($waitingId)->published_at, 'a player without a name still waits');
        $this->assertFlashMessageAt(1, '1 ranking(s) that were waiting for a review were published.');
        $this->assertFlashMessageAt(2, '1 ranking(s) still wait for a review: open them to see what is missing.');
    }

    /**
     * A clans' result as the collector sends it: the Trials of Olympus of 2026-11-06.
     *
     * @param array<string, mixed> $overrides Fields.
     * @return array<string, mixed>
     */
    private function clanResult(array $overrides = []): array
    {
        return $overrides + [
            'entry_uid' => 'c16a5e54-15d4-447c-8e9d-d05486620e29',
            'result_uid' => '1f0e3089-a073-40bd-83b0-22d490595845',
            'kind' => 'multistage_tournament_results_entry',
            'tournament_key' => '1024:1',
            'ended_at' => '2026-09-12T17:00:30Z',
            'clan_id' => 936302870583,
            'position' => 2,
            'points' => 43043175,
            'clans_listed' => 3,
            'rewards' => [
                ['item_id' => 702059, 'name' => 'Olympus Elite Chest', 'amount' => 1680],
                ['item_id' => 20, 'name' => 'Scientific Tractates', 'amount' => 500000000],
                ['item_id' => 31, 'name' => 'Dragon Coins', 'amount' => 4000000],
            ],
        ];
    }

    public function testTheClansResultsAreKeptAndSendingAgainReplacesThem(): void
    {
        $this->authorize($this->adminToken);
        $this->get('/api/v1/searches/last');
        $this->assertSame(0, $this->body()['clan_results'], 'none yet: the collector fills in the last weeks');

        $this->authorize($this->adminToken);
        $this->post('/api/v1/clan-results', json_encode(['results' => [
            $this->clanResult(),
            $this->clanResult(['entry_uid' => 'c7943f88-2856-4c50-9ec6-aa99929223c8', 'kind' => 'global_tournament_clan_result',
                'result_uid' => null, 'position' => null, 'points' => null, 'clans_listed' => 100, 'rewards' => [],
                'ended_at' => '2026-09-05T17:00:41Z']),
            ['entry_uid' => 'bad'],
        ]]));
        $this->assertResponseOk();
        $this->assertSame(2, $this->body()['created']);
        $this->assertArrayHasKey('results.2', $this->body()['errors']);

        $results = $this->fetchTable('ClanTournamentResults');
        $olympus = $results->find()->where(['entry_uid' => 'c16a5e54-15d4-447c-8e9d-d05486620e29'])->firstOrFail();
        $this->assertSame(2, $olympus->position);
        $this->assertSame(1680, $olympus->amountOf(702059));
        $outside = $results->find()->where(['entry_uid' => 'c7943f88-2856-4c50-9ec6-aa99929223c8'])->firstOrFail();
        $this->assertFalse($outside->isRanked());
        $this->assertSame(100, $outside->clans_listed);

        $this->authorize($this->adminToken);
        $this->post('/api/v1/clan-results', json_encode(['results' => [$this->clanResult(['position' => 3])]]));
        $this->assertSame(['created' => 0, 'updated' => 1], array_intersect_key($this->body(), ['created' => 0, 'updated' => 0]));
        $this->assertSame(3, $results->get($olympus->id)->position);
        $this->assertSame(2, $results->find()->count());

        $this->authorize($this->adminToken);
        $this->post('/api/v1/clan-results', json_encode(['results' => []]));
        $this->assertResponseCode(422);
    }

    public function testTheChosenClanPrizesAreSplitAmongThePlayersBesideTheHandAddedRewards(): void
    {
        $this->fetchTable('Members')->deleteAll([]);
        $entry = $this->catalogueEntry(true);
        $this->fetchTable('GameTournaments')->updateAll(['prize_items' => json_encode([
            ['item_id' => 702059, 'name' => 'Olympus Elite Chest', 'rule' => EventReward::RULE_PROPORTIONAL, 'min_points' => 1, 'remainder' => EventReward::REMAINDER_TOP_RANKED],
            ['item_id' => 31, 'name' => 'Dragon Coins', 'rule' => EventReward::RULE_EQUAL, 'min_points' => 1, 'remainder' => EventReward::REMAINDER_KEEP],
        ])], ['id' => $entry->id]);
        // The previous event of the tournament had a reward added by hand, and a clan prize.
        $previous = $this->tournament(['name' => 'Rise of the Ancients', 'ends_at' => '2026-09-05T17:00', 'starts_at' => '2026-09-04T17:00']);
        $previous->set(['game_tournament_id' => $entry->id, 'game_tournament_key' => '1024:1'], ['guard' => false]);
        $this->fetchTable('Events')->saveOrFail($previous);
        $this->fetchTable('EventRewards')->updateAll(['game_item_id' => null], ['event_id' => $previous->id]);
        $old = $this->fetchTable('EventRewards')->newEntity(['item_name' => 'Old chests', 'quantity' => 7, 'rule' => EventReward::RULE_EQUAL]);
        $old->set(['event_id' => $previous->id, 'game_item_id' => 702059], ['guard' => false]);
        $this->fetchTable('EventRewards')->saveOrFail($old);

        // The clans' result comes first, then the ranking: published at once with the prizes.
        $this->authorize($this->adminToken);
        $this->post('/api/v1/clan-results', json_encode(['results' => [$this->clanResult()]]));
        $this->assertResponseOk();

        $upload = $this->tournamentUpload(['auto_publish' => true]);
        $upload['rows'] = $this->rosterRows(range(101, 120));
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($upload));
        $this->assertResponseCode(201);
        $this->assertTrue($this->body()['published']);

        $event = $this->fetchTable('Events')->get($this->body()['event_id'], contain: ['EventRewards']);
        $lines = [];
        foreach ($event->event_rewards as $reward) {
            $lines[$reward->item_name] = [(int)$reward->quantity, $reward->rule, $reward->get('game_item_id') !== null];
        }
        $this->assertSame([
            'Pieces' => [90, EventReward::RULE_PROPORTIONAL, false],
            'Olympus Elite Chest' => [1680, EventReward::RULE_PROPORTIONAL, true],
            'Dragon Coins' => [4000000, EventReward::RULE_EQUAL, true],
        ], $lines, 'the hand-added reward is copied, the prizes come with what the clan received');

        $allocated = $this->fetchTable('EventRewardAllocations')->find()
            ->contain(['EventRewards'])
            ->where(['EventRewards.event_id' => $event->id, 'EventRewards.item_name' => 'Olympus Elite Chest'])
            ->all()
            ->sumOf('amount');
        $this->assertSame(1680, (int)$allocated);
    }

    /**
     * The Rise of the Ancients publishing on its own and splitting these prizes.
     *
     * @param list<array{0: int, 1: string}> $prizes Item id and name.
     * @return void
     */
    private function splitting(array $prizes): void
    {
        $entry = $this->catalogueEntry(true);
        $this->fetchTable('GameTournaments')->updateAll(['prize_items' => json_encode(array_map(fn (array $p): array => [
            'item_id' => $p[0], 'name' => $p[1], 'rule' => EventReward::RULE_PROPORTIONAL, 'min_points' => 1,
            'remainder' => EventReward::REMAINDER_TOP_RANKED,
        ], $prizes))], ['id' => $entry->id]);
    }

    /**
     * @return list<\App\Model\Entity\AdminNotification>
     */
    private function alerts(): array
    {
        return $this->fetchTable('AdminNotifications')->find('unread')->all()->toList();
    }

    public function testAChosenPrizeTheClanDidNotReceiveHoldsTheEventAndTellsTheAdministrators(): void
    {
        $this->fetchTable('Members')->deleteAll([]);
        $this->splitting([[31, 'Dragon Coins'], [555, 'Golden Statue']]);
        $this->authorize($this->adminToken);
        $this->post('/api/v1/clan-results', json_encode(['results' => [$this->clanResult()]]));

        $upload = $this->tournamentUpload(['auto_publish' => true]);
        $upload['rows'] = $this->rosterRows(range(101, 120));
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($upload));
        $this->assertResponseCode(201);
        $this->assertFalse($this->body()['published']);
        $this->assertSame('clan_prizes', $this->body()['publish_blocked']);
        $eventId = $this->body()['event_id'];
        $this->assertNull($this->fetchTable('Events')->get($eventId)->published_at);
        $this->assertStringContainsString('Golden Statue', implode(' ', $this->body()['warnings']), 'the review page says it');

        $alerts = $this->alerts();
        $this->assertCount(1, $alerts);
        $this->assertStringContainsString('Golden Statue', $alerts[0]->message());
        $this->assertStringNotContainsString('Dragon Coins', $alerts[0]->message());
        $this->assertSame(['controller' => 'Events', 'action' => 'review', $eventId], $alerts[0]->link());
        // The prizes that did come are there, ready for the review.
        $this->assertSame(1, $this->fetchTable('EventRewards')->find()->where(['event_id' => $eventId, 'game_item_id' => 31])->count());

        // Sent again, it is not said twice.
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($upload));
        $this->assertCount(1, $this->alerts());

        // A corrected clan result with every prize closes the alert.
        $this->authorize($this->adminToken);
        $this->post('/api/v1/clan-results', json_encode(['results' => [$this->clanResult(['rewards' => [
            ['item_id' => 31, 'name' => 'Dragon Coins', 'amount' => 4000000],
            ['item_id' => 555, 'name' => 'Golden Statue', 'amount' => 2],
        ]])]]));
        $this->assertSame([], $this->alerts());
    }

    public function testWithoutTheClansResultAnEventSplittingPrizesWaitsForReview(): void
    {
        $this->fetchTable('Members')->deleteAll([]);
        $this->splitting([[31, 'Dragon Coins']]);

        $upload = $this->tournamentUpload(['auto_publish' => true]);
        $upload['rows'] = $this->rosterRows(range(101, 120));
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($upload));
        $this->assertFalse($this->body()['published']);
        $this->assertSame('clan_prizes', $this->body()['publish_blocked']);
        $eventId = $this->body()['event_id'];

        $alerts = $this->alerts();
        $this->assertCount(1, $alerts);
        $this->assertStringContainsString('has not arrived', $alerts[0]->message());

        // Published from the review page, the alert no longer applies.
        $event = $this->fetchTable('Events')->get($eventId, contain: ['EventRewards']);
        $service = new \App\Service\EventImportService();
        $service->publish($event, $this->fetchTable('EventImports')->current($eventId));
        $this->assertSame([], $this->alerts());
    }

    public function testATournamentSplittingNoPrizeIsPublishedWithoutTheClansResult(): void
    {
        $this->fetchTable('Members')->deleteAll([]);
        $this->catalogueEntry(true);
        $upload = $this->tournamentUpload(['auto_publish' => true]);
        $upload['rows'] = $this->rosterRows(range(101, 120));
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($upload));
        $this->assertTrue($this->body()['published']);
        $this->assertSame([], $this->alerts());
    }

    public function testAClanResultArrivingLaterFillsTheDraftButNotAPublishedEvent(): void
    {
        $this->fetchTable('Members')->deleteAll([]);
        $entry = $this->catalogueEntry(false);
        $this->fetchTable('GameTournaments')->updateAll(['prize_items' => json_encode([
            ['item_id' => 31, 'name' => 'Dragon Coins', 'rule' => EventReward::RULE_PROPORTIONAL, 'min_points' => 1, 'remainder' => EventReward::REMAINDER_TOP_RANKED],
        ])], ['id' => $entry->id]);

        $upload = $this->tournamentUpload();
        $upload['rows'] = $this->rosterRows(range(101, 120));
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($upload));
        $eventId = $this->body()['event_id'];
        $rewards = $this->fetchTable('EventRewards');
        $this->assertSame(0, $rewards->find()->where(['event_id' => $eventId, 'game_item_id IS NOT' => null])->count());

        $this->authorize($this->adminToken);
        $this->post('/api/v1/clan-results', json_encode(['results' => [$this->clanResult()]]));
        $this->assertSame(1, $this->body()['events']);
        $line = $rewards->find()->where(['event_id' => $eventId, 'game_item_id' => 31])->firstOrFail();
        $this->assertSame(4000000, (int)$line->quantity);

        // Once published, a corrected result no longer changes the event.
        $this->fetchTable('Events')->updateAll(['published_at' => DateTime::now()], ['id' => $eventId]);
        $this->authorize($this->adminToken);
        $this->post('/api/v1/clan-results', json_encode(['results' => [$this->clanResult(['rewards' => [
            ['item_id' => 31, 'name' => 'Dragon Coins', 'amount' => 1],
        ]])]]));
        $this->assertSame(0, $this->body()['events']);
        $this->assertSame(4000000, (int)$rewards->get($line->id)->quantity);
    }

    public function testWithoutAutoPublishTheRankingStaysADraft(): void
    {
        $this->fetchTable('Members')->deleteAll([]);
        $upload = $this->tournamentUpload();
        $upload['rows'] = $this->rosterRows(range(101, 120));

        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($upload));

        $this->assertResponseCode(201);
        $this->assertFalse($this->body()['published']);
        $this->assertNull($this->fetchTable('Events')->get($this->body()['event_id'])->published_at);
    }

    public function testResendingTheSameTournamentNeverDuplicatesNorChangesPoints(): void
    {
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($this->tournamentUpload()));
        $eventId = $this->body()['event_id'];

        // The same result again, even with a name completed, reaches the same event.
        $named = $this->tournamentUpload();
        $named['rows'][2]['name'] = 'Lion II';
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($named));
        $this->assertResponseCode(201);
        $this->assertSame($eventId, $this->body()['event_id']);

        // Different points for it are refused.
        $changed = $this->tournamentUpload();
        $changed['rows'][1]['points'] = 999;
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($changed));
        $this->assertResponseCode(409);
        $this->assertStringContainsString('cannot change', $this->body()['error']);

        $this->assertSame(1, $this->fetchTable('Events')->find()->where(['game_result_uid IS NOT' => null])->count());
    }

    public function testLookupSaysWhichResultsTheSiteAlreadyHas(): void
    {
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($this->tournamentUpload()));
        $eventId = $this->body()['event_id'];

        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments/lookup', json_encode([
            'result_uids' => ['eede1d1c-3f13-481a-819d-51fdcebb1e54', '00000000-0000-4000-8000-000000000000', 'bad id!'],
        ]));

        $this->assertResponseOk();
        $found = $this->body()['tournaments'];
        $this->assertSame(['eede1d1c-3f13-481a-819d-51fdcebb1e54'], array_keys($found));
        $this->assertSame($eventId, $found['eede1d1c-3f13-481a-819d-51fdcebb1e54']['event_id']);
        $this->assertFalse($found['eede1d1c-3f13-481a-819d-51fdcebb1e54']['published']);
        $this->assertTrue($found['eede1d1c-3f13-481a-819d-51fdcebb1e54']['has_draft']);
    }

    public function testOnlyACompleteSearchMovesWhereTheNextOneStops(): void
    {
        $this->authorize($this->adminToken);
        $this->get('/api/v1/searches/last');
        $this->assertResponseOk();
        $this->assertNull($this->body()['covered_until']);
        $this->assertNull($this->body()['latest_ended_at']);

        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($this->tournamentUpload()));
        $this->authorize($this->adminToken);
        $this->get('/api/v1/searches/last');
        $this->assertSame('2026-09-12T17:00:26Z', $this->body()['latest_ended_at'], 'the fallback before any search');

        $this->authorize($this->adminToken);
        $this->post('/api/v1/searches', json_encode(['started_at' => '2026-09-20T10:00:00Z', 'complete' => true, 'reason' => 'older', 'sent' => 2]));
        $this->assertResponseOk();
        $this->assertSame('success', $this->body()['status']);

        // Interrupted: recorded, but the next search still goes back to the 20th.
        $this->authorize($this->adminToken);
        $this->post('/api/v1/searches', json_encode(['started_at' => '2026-09-21T10:00:00Z', 'complete' => false, 'reason' => 'stopped', 'sent' => 1]));
        $this->assertSame('partial', $this->body()['status']);

        $this->authorize($this->adminToken);
        $this->get('/api/v1/searches/last');
        $this->assertSame('2026-09-20T10:00:00Z', $this->body()['covered_until']);
        $this->assertSame('partial', $this->body()['last_run']['status']);

        // A clock in the future does not mark the future as searched.
        $this->authorize($this->adminToken);
        $this->post('/api/v1/searches', json_encode(['started_at' => '2099-01-01T00:00:00Z', 'complete' => true]));
        $this->assertLessThanOrEqual(DateTime::now()->format('Y-m-d\TH:i:s\Z'), $this->body()['covered_until']);
    }

    public function testAPublishedTournamentRefusesANewRanking(): void
    {
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($this->tournamentUpload()));
        $eventId = $this->body()['event_id'];
        $this->fetchTable('Events')->updateAll(['published_at' => DateTime::now()], ['id' => $eventId]);

        $changed = $this->tournamentUpload();
        $changed['rows'][0]['points'] = 1;
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($changed));

        $this->assertResponseCode(409);
        $this->assertSame(1, $this->fetchTable('EventImports')->find()->count());
    }

    /**
     * Twenty players with ids, so the ranking counts as the whole clan.
     *
     * @param list<int> $ids Game ids.
     * @param array<int, string> $names Names by game id.
     * @return list<array<string, mixed>>
     */
    private function rosterRows(array $ids, array $names = []): array
    {
        $rows = [];
        foreach ($ids as $i => $id) {
            $rows[] = [
                'position' => $i + 1,
                'name' => $names[$id] ?? "Player {$id}",
                'points' => 1000 - $i,
                'player_id' => $id,
                'power' => 2_500_000_000 + $id,
            ];
        }

        return $rows;
    }

    public function testTheStartComesFromTheCatalogueDuration(): void
    {
        $catalogue = $this->fetchTable('GameTournaments');
        $entry = $catalogue->touchType(1024);
        $entry->set('duration_days', 3);
        $catalogue->saveOrFail($entry);

        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($this->tournamentUpload()));

        $this->assertResponseCode(201);
        $event = $this->fetchTable('Events')->get($this->body()['event_id']);
        $this->assertSame('2026-09-09 17:00:26', $event->starts_at->format('Y-m-d H:i:s'));
    }

    public function testTheRankingKeepsTheMembersTableInStepWithTheClan(): void
    {
        $members = $this->fetchTable('Members');
        $members->deleteAll([]);
        $make = function (array $data) use ($members) {
            $member = $members->newEntity($data + ['active' => 1, 'power' => 1]);
            $members->saveOrFail($member);

            return $member;
        };
        $byId = $make(['player' => 'Old Name', 'game_player_id' => 101]);
        $byName = $make(['player' => 'Brunilda', 'active' => 0]);
        $left = $make(['player' => 'Gone', 'game_player_id' => 999]);
        $chestOnly = $make(['player' => 'Typo From OCR']);
        $twinA = $make(['player' => 'Lion']);
        $twinB = $make(['player' => 'Lion']);

        $ids = range(101, 120);
        $upload = $this->tournamentUpload();
        $upload['rows'] = $this->rosterRows($ids, [101 => 'New Name', 102 => 'Brunilda', 103 => 'Lion']);

        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($upload));
        $this->assertResponseCode(201);
        $summary = $this->body()['members'];

        $this->assertTrue($summary['applied']);
        $this->assertSame(1, $summary['renamed']);
        $this->assertSame(1, $summary['linked']);
        $this->assertSame(['Lion'], $summary['ambiguous']);
        $this->assertSame(17, $summary['created'], '20 players - 1 by id - 1 by name - 1 ambiguous');
        $this->assertSame(1, $summary['activated']);
        $this->assertSame(4, $summary['deactivated'], 'Gone, the OCR typo and the two unlinked Lions');

        $this->assertSame('New Name', $members->get($byId->id)->player);
        $this->assertSame(2_500_000_101, $members->get($byId->id)->power);
        $this->assertSame(102, $members->get($byName->id)->game_player_id);
        $this->assertSame(1, (int)$members->get($byName->id)->active);
        $this->assertSame(0, (int)$members->get($left->id)->active);
        $this->assertSame(0, (int)$members->get($chestOnly->id)->active);
        $this->assertNull($members->get($twinA->id)->game_player_id);
        $this->assertSame(1, (int)$members->find()->where(['game_player_id' => 120])->firstOrFail()->active);

        // The draft links every player by game id.
        $import = $this->fetchTable('EventImports')->current($this->body()['event_id']);
        $this->assertNotNull($import->roster_applied_at);
        $this->assertSame($byId->id, $import->event_import_rows[0]->member_id);

        // An older tournament sent afterwards does not bring anyone back.
        $older = $this->tournamentUpload([
            'result_uid' => '11111111-2222-4333-8444-555555555555',
            'ended_at' => '2026-09-01T17:00:00Z',
        ]);
        $older['rows'] = $this->rosterRows(array_merge([999], range(101, 119)));
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($older));
        $this->assertResponseCode(201);
        $this->assertFalse($this->body()['members']['applied']);
        $this->assertSame('older', $this->body()['members']['reason']);
        $this->assertSame(0, (int)$members->get($left->id)->active);
    }

    public function testARankingWithPlayersKnownOnlyByIdDoesNotDeactivateAnyone(): void
    {
        $members = $this->fetchTable('Members');
        $members->deleteAll([]);
        $member = $members->newEntity(['player' => 'Brunilda', 'active' => 1, 'power' => 1]);
        $members->saveOrFail($member);

        // The uploader got no profiles: every name is a placeholder.
        $ids = range(301, 320);
        $upload = $this->tournamentUpload();
        $upload['rows'] = $this->rosterRows($ids, array_combine($ids, array_map(fn (int $id): string => "id:{$id}", $ids)));

        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($upload));
        $this->assertResponseCode(201);
        $summary = $this->body()['members'];

        $this->assertFalse($summary['applied']);
        $this->assertSame('unnamed', $summary['reason']);
        $this->assertSame(20, $summary['unnamed']);
        $this->assertSame(1, (int)$members->get($member->id)->active);
        $this->assertNull($this->fetchTable('EventImports')->current($this->body()['event_id'])->roster_applied_at);
    }

    public function testALaterRankingWithNamesCompletesTheDraftsSentWithoutThem(): void
    {
        $members = $this->fetchTable('Members');
        $members->deleteAll([]);

        $ids = range(401, 420);
        $unnamed = $this->tournamentUpload(['result_uid' => '11111111-2222-4333-8444-000000000001', 'ended_at' => '2026-09-01T17:00:00Z']);
        $unnamed['rows'] = $this->rosterRows($ids, array_combine($ids, array_map(fn (int $id): string => "id:{$id}", $ids)));
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($unnamed));
        $this->assertResponseCode(201);
        $firstEvent = $this->body()['event_id'];
        $this->assertSame(0, $this->body()['linked']);

        $named = $this->tournamentUpload(['result_uid' => '11111111-2222-4333-8444-000000000002']);
        $named['rows'] = $this->rosterRows($ids);
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($named));
        $this->assertResponseCode(201);
        $this->assertTrue($this->body()['members']['applied']);
        $this->assertSame(20, $this->body()['drafts_completed']);

        $rows = $this->fetchTable('EventImports')->current($firstEvent)->event_import_rows;
        $this->assertSame('Player 401', $rows[0]->raw_name);
        $this->assertSame(
            $members->find()->where(['game_player_id' => 401])->firstOrFail()->id,
            $rows[0]->member_id
        );
        $this->assertSame('player_id', $rows[0]->match_type);
    }

    public function testAMemberRenamedInTheGameTakesTheirChestsAndCycleRecordsAlong(): void
    {
        $members = $this->fetchTable('Members');
        $members->deleteAll([]);
        $make = function (array $data) use ($members): void {
            $members->saveOrFail($members->newEntity($data + ['active' => 1, 'power' => 1]));
        };
        $make(['player' => 'Dumau', 'game_player_id' => 101]);
        // Two members called Lion; the game renames one of them.
        $make(['player' => 'Lion', 'game_player_id' => 102]);
        $make(['player' => 'Lion']);

        $connection = $members->getConnection();
        $chests = $this->fetchTable('CollectedChests');
        foreach (['Dumau', 'Dumau', 'Dumau', 'DUMAU', 'Lion', 'Lion', 'Xandovsky'] as $player) {
            $chests->saveOrFail($chests->newEntity([
                'name' => 'Chest', 'player' => $player, 'source' => 'Crypt', 'type' => 0, 'collected_at' => DateTime::now(),
            ], ['accessibleFields' => ['*' => true]]));
        }
        // Counted here rather than by the database, which may not tell "Dumau" from "DUMAU".
        $under = fn (string $player): int => count(array_filter(
            $connection->execute('SELECT player FROM collected_chests')->fetchAll('assoc'),
            fn (array $row): bool => $row['player'] === $player
        ));

        $summaries = $this->fetchTable('PlayerCycleSummaries');
        foreach ([['Dumau', '2026-09-01'], ['Dumau', '2026-09-08'], ['Xandovsky', '2026-09-08']] as [$player, $cycle]) {
            $summaries->saveOrFail($summaries->newEntity([
                'player_name' => $player, 'cycle_start_date' => $cycle, 'cycle_end_date' => $cycle,
                'total_chests' => 1, 'total_score' => 1, 'epic_crypt_score' => 0,
                'goal_achieved' => false, 'fine_due' => true, 'fine_paid' => false,
            ], ['accessibleFields' => ['*' => true]]));
        }
        $cyclesOf = fn (string $player): array => $summaries->find()
            ->where(['player_name' => $player])->orderBy(['cycle_start_date' => 'ASC'])->all()
            ->map(fn ($row): string => $row->cycle_start_date->format('Y-m-d'))->toList();

        $this->authorize($this->adminToken);
        $this->post('/api/v1/members', json_encode($this->memberList(range(101, 120), [101 => 'Xandovsky', 102 => 'Leo'])));

        $this->assertResponseOk();
        $this->assertSame(2, $this->body()['members']['renamed']);
        $this->assertSame(3, $this->body()['members']['chests_moved']);

        $this->assertSame([0, 4], [$under('Dumau'), $under('Xandovsky')]);
        $this->assertSame(1, $under('DUMAU'), 'only the exact spelling is moved');
        $this->assertSame([2, 0], [$under('Lion'), $under('Leo')], 'another member is still called Lion: those chests may be theirs');

        // The cycle the new name has no record of follows; the one it has stays as it was.
        $this->assertSame(['2026-09-01', '2026-09-08'], $cyclesOf('Xandovsky'));
        $this->assertSame(['2026-09-08'], $cyclesOf('Dumau'));
    }

    /**
     * The clan's Members list, as the collector sends it.
     *
     * @param list<int> $ids Game ids.
     * @param array<int, string> $names Names by game id.
     * @param array<string, mixed> $overrides Fields of the body.
     * @return array<string, mixed>
     */
    private function memberList(array $ids, array $names = [], array $overrides = []): array
    {
        return $overrides + [
            'clan' => ['id' => 936302870583, 'tag' => 'LPL', 'name' => 'LION PRIDE LEGION'],
            'read_at' => '2026-09-20T10:00:00Z',
            'client_version' => '1.0.0',
            'members' => array_map(fn (int $id): array => [
                'player_id' => $id,
                'name' => $names[$id] ?? "Player {$id}",
                'power' => 2_500_000_000 + $id,
                'rank' => 3,
                'level' => 400,
            ], $ids),
        ];
    }

    public function testTheMemberListMakesItsPlayersActiveAndEveryoneElseInactive(): void
    {
        $members = $this->fetchTable('Members');
        $members->deleteAll([]);
        $make = function (array $data) use ($members) {
            $member = $members->newEntity($data + ['active' => 1, 'power' => 1]);
            $members->saveOrFail($member);

            return $member;
        };
        $byId = $make(['player' => 'Old Name', 'game_player_id' => 101]);
        $byName = $make(['player' => 'Brunilda', 'active' => 0]);
        $left = $make(['player' => 'Gone', 'game_player_id' => 999]);
        $chestOnly = $make(['player' => 'Typo From OCR']);

        $this->authorize($this->adminToken);
        $this->post('/api/v1/members', json_encode($this->memberList(range(101, 120), [101 => 'New Name', 102 => 'Brunilda'])));

        $this->assertResponseOk();
        $body = $this->body();
        $this->assertTrue($body['members']['applied']);
        $this->assertSame(20, $body['received']);
        $this->assertSame(20, $body['active_members']);
        $this->assertSame(18, $body['members']['created']);
        $this->assertSame(1, $body['members']['renamed']);
        $this->assertSame(1, $body['members']['linked']);
        $this->assertSame(1, $body['members']['activated']);
        $this->assertSame(2, $body['members']['deactivated'], 'Gone and the name only the chests know');

        $this->assertSame('New Name', $members->get($byId->id)->player);
        $this->assertSame(2_500_000_101, $members->get($byId->id)->power);
        $this->assertSame(102, $members->get($byName->id)->game_player_id);
        $this->assertSame(1, (int)$members->get($byName->id)->active);
        $this->assertSame(0, (int)$members->get($left->id)->active);
        $this->assertSame(0, (int)$members->get($chestOnly->id)->active);
        $this->assertSame(20, $members->find()->where(['active' => 1])->count());
        $this->assertSame(0, $members->find()->where(['active' => 1, 'game_player_id IS' => null])->count());

        // The same list again changes nothing.
        $this->authorize($this->adminToken);
        $this->post('/api/v1/members', json_encode($this->memberList(range(101, 120), [101 => 'New Name', 102 => 'Brunilda'])));
        $this->assertResponseOk();
        $this->assertSame([0, 0, 0], [
            $this->body()['members']['created'], $this->body()['members']['activated'], $this->body()['members']['deactivated'],
        ]);

        // Next day: one player left, one came back.
        $this->authorize($this->adminToken);
        $this->post('/api/v1/members', json_encode($this->memberList(
            array_merge([999], range(102, 120)),
            [102 => 'Brunilda'],
            ['read_at' => '2026-09-21T10:00:00Z']
        )));
        $this->assertResponseOk();
        $this->assertSame(1, (int)$members->get($left->id)->active);
        $this->assertSame(0, (int)$members->get($byId->id)->active);
        $this->assertSame(20, $this->body()['active_members']);
    }

    public function testTheMemberListKeepsTheDaysPowerOfEachPlayer(): void
    {
        $this->fetchTable('Members')->deleteAll([]);
        $snapshots = $this->fetchTable('MemberPowerSnapshots');

        $this->authorize($this->adminToken);
        $this->post('/api/v1/members', json_encode($this->memberList(range(101, 110))));
        $this->assertResponseOk();
        $this->assertSame(10, $snapshots->find()->count());
        $first = $snapshots->find()->contain(['Members'])->where(['Members.game_player_id' => 101])->firstOrFail();
        $this->assertSame('2026-09-20', $first->snapshot_date->format('Y-m-d'));
        $this->assertSame(2_500_000_101, $first->power);
        $this->assertSame('member_list', $first->source);
        $this->assertSame(101, $first->game_player_id);

        // Later the same day: the reading of the day is replaced, not repeated.
        $later = $this->memberList(range(101, 110), [], ['read_at' => '2026-09-20T18:00:00Z']);
        $later['members'][0]['power'] = 2_600_000_000;
        $this->authorize($this->adminToken);
        $this->post('/api/v1/members', json_encode($later));
        $this->assertResponseOk();
        $this->assertSame(10, $snapshots->find()->count());
        $this->assertSame(2_600_000_000, $snapshots->get($first->id)->power);

        // Next day: a new reading.
        $this->authorize($this->adminToken);
        $this->post('/api/v1/members', json_encode($this->memberList(range(101, 110), [], ['read_at' => '2026-09-21T10:00:00Z'])));
        $this->assertResponseOk();
        $this->assertSame(20, $snapshots->find()->count());

        // A list that is not applied keeps nothing.
        $this->authorize($this->adminToken);
        $this->post('/api/v1/members', json_encode($this->memberList(range(101, 110), [], [
            'read_at' => '2026-09-22T10:00:00Z',
            'clan' => ['id' => 1, 'tag' => 'XX', 'name' => 'Other'],
        ])));
        $this->assertResponseCode(409);
        $this->assertSame(20, $snapshots->find()->count());

        $this->authorize($this->adminToken);
        $this->post('/api/v1/members', json_encode($this->memberList(range(101, 110), [], ['read_at' => '2026-09-01T10:00:00Z'])));
        $this->assertResponseCode(409);
        $this->assertSame(0, $snapshots->find()->where(['snapshot_date' => '2026-09-01'])->count());
    }

    public function testATournamentRankingKeepsThePowerOfTheDayItEnded(): void
    {
        $this->fetchTable('Members')->deleteAll([]);
        $upload = $this->tournamentUpload();
        $upload['rows'] = $this->rosterRows(range(101, 110));

        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($upload));
        $this->assertResponseCode(201);

        $snapshots = $this->fetchTable('MemberPowerSnapshots')->find()->all()->toList();
        $this->assertCount(10, $snapshots);
        $this->assertSame(['2026-09-12'], array_values(array_unique(array_map(fn ($s) => $s->snapshot_date->format('Y-m-d'), $snapshots))));
        $this->assertSame(['tournament'], array_values(array_unique(array_map(fn ($s) => $s->source, $snapshots))));
    }

    public function testAMemberWhoseNameWasReadOffTheScreenIsFoundByASimilarName(): void
    {
        $members = $this->fetchTable('Members');
        $members->deleteAll([]);
        $make = function (string $player) use ($members) {
            $member = $members->newEntity(['player' => $player, 'active' => 1, 'power' => 1]);
            $members->saveOrFail($member);

            return $member;
        };
        $glued = $make('TonyStanna');
        $unaccented = $make('Malvadao');
        $punctuated = $make('|IMPERATOR');
        // Two members that could both be KALEL: neither is taken.
        $twinA = $make('Ka-Lel');
        $twinB = $make('Ka Lel');
        // Rocco is in the list under his own name: "Roc co" does not get him.
        $exact = $make('Rocco');
        // One member, two players that look like it: not guessed either.
        $shared = $make('Zi co');
        $other = $make('Somebody Else');

        $names = [
            101 => 'Tony Stanna', 102 => 'Malvadão', 103 => 'Imperator', 104 => 'KALEL',
            105 => 'Roc co', 106 => 'Rocco', 107 => 'ZICO', 108 => 'Zico.',
        ];
        $this->authorize($this->adminToken);
        $this->post('/api/v1/members', json_encode($this->memberList(range(101, 120), $names)));

        $this->assertResponseOk();
        $summary = $this->body()['members'];
        $this->assertSame(3, $summary['similar']);
        $this->assertSame(4, $summary['linked'], 'the three similar names and Rocco');
        $this->assertSame(16, $summary['created']);
        $this->assertSame(4, $summary['deactivated'], 'the two Ka Lel, Zi co and Somebody Else');
        $this->assertSame([], $summary['ambiguous']);

        // The member keeps its history and takes the game's id and spelling.
        foreach ([[$glued, 101, 'Tony Stanna'], [$unaccented, 102, 'Malvadão'], [$punctuated, 103, 'Imperator']] as [$member, $id, $name]) {
            $now = $members->get($member->id);
            $this->assertSame([$id, $name, 1], [$now->game_player_id, $now->player, (int)$now->active]);
        }
        $this->assertSame(106, $members->get($exact->id)->game_player_id);
        foreach ([$twinA, $twinB, $shared, $other] as $member) {
            $this->assertNull($members->get($member->id)->game_player_id);
            $this->assertSame(0, (int)$members->get($member->id)->active);
        }
        $this->assertSame(20, $this->body()['active_members']);
    }

    public function testTheMemberListAndTheTournamentsAreAppliedInTheOrderOfTheGame(): void
    {
        $members = $this->fetchTable('Members');
        $members->deleteAll([]);

        $this->authorize($this->adminToken);
        $this->post('/api/v1/members', json_encode($this->memberList(range(101, 120))));
        $this->assertResponseOk();

        // A list read before the one already applied is refused whole.
        $this->authorize($this->adminToken);
        $this->post('/api/v1/members', json_encode($this->memberList(range(201, 220), [], ['read_at' => '2026-09-19T10:00:00Z'])));
        $this->assertResponseCode(409);
        $this->assertSame('older', $this->body()['reason']);
        $this->assertSame(0, $members->find()->where(['game_player_id' => 201])->count());

        // A tournament that ended before the list was read does not undo it...
        $upload = $this->tournamentUpload();
        $upload['rows'] = $this->rosterRows(array_merge([999], range(101, 119)));
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($upload));
        $this->assertResponseCode(201);
        $this->assertSame('older', $this->body()['members']['reason']);
        $this->assertSame(1, (int)$members->find()->where(['game_player_id' => 120])->firstOrFail()->active);
        $this->assertSame(0, $members->find()->where(['game_player_id' => 999])->count());
        // ...and its players are still linked to the members the list created.
        $this->assertSame(19, $this->body()['linked']);

        // One that ended after it is the newer truth, and then outranks an older list.
        $later = $this->tournamentUpload(['result_uid' => '11111111-2222-4333-8444-555555555555', 'ended_at' => '2026-09-25T17:00:00Z']);
        $later['rows'] = $this->rosterRows(range(102, 121));
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($later));
        $this->assertTrue($this->body()['members']['applied']);
        $this->assertSame(0, (int)$members->find()->where(['game_player_id' => 101])->firstOrFail()->active);

        $this->authorize($this->adminToken);
        $this->post('/api/v1/members', json_encode($this->memberList(range(101, 120), [], ['read_at' => '2026-09-24T10:00:00Z'])));
        $this->assertResponseCode(409);
        $this->assertSame('older', $this->body()['reason']);
    }

    public function testAMemberListOfAnotherClanOrWithBadLinesChangesNothing(): void
    {
        $members = $this->fetchTable('Members');
        $members->deleteAll([]);

        $this->authorize($this->adminToken);
        $this->post('/api/v1/members', json_encode($this->memberList(range(101, 120))));
        $this->assertResponseOk();

        // A profile of another clan pointed at this site must not empty the clan.
        $this->authorize($this->adminToken);
        $this->post('/api/v1/members', json_encode($this->memberList(range(501, 520), [], [
            'clan' => ['id' => 111, 'tag' => 'XXX', 'name' => 'Someone Else'],
            'read_at' => '2026-09-21T10:00:00Z',
        ])));
        $this->assertResponseCode(409);
        $this->assertSame('other_clan', $this->body()['reason']);

        $bad = $this->memberList(range(101, 120), [], ['read_at' => 'yesterday-ish']);
        $bad['members'][0]['name'] = ' ';
        $bad['members'][1]['player_id'] = 'abc';
        $bad['members'][3]['player_id'] = $bad['members'][2]['player_id'];
        $bad['members'][4]['power'] = -5;
        $this->authorize($this->adminToken);
        $this->post('/api/v1/members', json_encode($bad));
        $this->assertResponseCode(422);
        $this->assertSame(
            ['members.1.name', 'members.2.player_id', 'members.4.player_id', 'members.5.power', 'read_at'],
            array_keys($this->body()['errors'])
        );

        // Too short to be a clan: nobody is deactivated on the word of four players.
        $this->authorize($this->adminToken);
        $this->post('/api/v1/members', json_encode($this->memberList(range(101, 104), [], ['read_at' => '2026-09-22T10:00:00Z'])));
        $this->assertResponseCode(422);

        $this->authorize($this->adminToken);
        $this->post('/api/v1/members', json_encode([]));
        $this->assertResponseCode(422);

        $this->authorize(null);
        $this->post('/api/v1/members', json_encode($this->memberList(range(101, 120))));
        $this->assertResponseCode(401);

        $this->assertSame(20, $members->find()->where(['active' => 1])->count());
        $this->assertSame(20, $members->find()->count());
    }

    public function testTheMapperFillsTheCatalogue(): void
    {
        $catalogue = $this->fetchTable('GameTournaments');
        $manual = $catalogue->touchType(1007);
        $catalogue->offerName($manual, 'Chosen By Admin', 'manual');

        $png = base64_encode((string)file_get_contents(WWW_ROOT . 'favicon.ico'));
        $tiny = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournament-catalog', json_encode(['entries' => [
            ['tournament_key' => '1024:1', 'name' => 'Rise of the Ancients', 'ended_at' => '2026-09-12T17:00:26Z', 'image' => $tiny],
            ['tournament_key' => '1007:14', 'name' => 'Something Else'],
        ]]));

        $this->assertResponseOk();
        [$rise, $kept] = $this->body()['results'];
        $this->assertTrue($rise['created']);
        $this->assertTrue($rise['renamed']);
        $this->assertTrue($rise['image_saved']);
        $this->assertTrue($kept['name_kept']);
        $this->assertSame('Chosen By Admin', $catalogue->get($manual->id)->name);

        $entry = $catalogue->find()->where(['game_type' => 1024])->firstOrFail();
        $this->assertSame('journal', $entry->name_source);
        $this->assertSame('image/png', $entry->image_mime);

        // A name typed in the uploader does not replace what the Journal says.
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($this->tournamentUpload(['name' => 'Typed Name'])));
        $this->assertSame('Rise of the Ancients', $this->body()['event_name']);

        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournament-catalog', json_encode(['entries' => [['tournament_key' => 'x', 'image' => 'bm90IGFuIGltYWdl']]]));
        $this->assertResponseCode(422);
        unset($png);
    }

    public function testANewTournamentWaitsWithItsPictureAndTheUploaderKnowsIt(): void
    {
        $tiny = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournament-catalog', json_encode(['entries' => [
            ['tournament_key' => '1040:1', 'ended_at' => '2026-09-12T17:00:26Z', 'picture' => $tiny],
        ]]));
        $this->assertResponseOk();

        $catalogue = $this->fetchTable('GameTournaments');
        // Selected by name: the table's cached schema may be older than the column.
        $entry = $catalogue->find()->select(['name', 'pending_picture'])->where(['game_type' => 1040])->firstOrFail();
        $this->assertNull($entry->name);
        $picture = $entry->get('pending_picture');
        $this->assertSame(base64_decode($tiny), is_resource($picture) ? stream_get_contents($picture) : $picture);

        $this->authorize($this->adminToken);
        $this->get('/api/v1/tournaments/known');
        $this->assertTrue($this->body()['tournaments'][0]['has_picture']);

        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournament-catalog', json_encode(['entries' => [['tournament_key' => '1041:1', 'picture' => 'not an image']]]));
        $this->assertResponseCode(422);
    }

    public function testEachRankingOfATournamentHasItsOwnNameAndRewards(): void
    {
        $damage = 'clan_members_item_gain_tracking_final_tracker_statistic_entry:omens_damage';
        $essence = 'clan_points_mining_tournament_clan_statistics_entry';

        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournament-catalog', json_encode(['entries' => [
            ['tournament_key' => '1033:1', 'ranking' => $damage, 'name' => 'score of Remnants of Dread in battles with Dark Omens'],
            ['tournament_key' => '1033:1', 'ranking' => $essence, 'name' => 'contributions of Omen Essence in the Dark Omens tournament'],
        ]]));
        $this->assertResponseOk();
        [$first, $second] = $this->body()['results'];
        $this->assertTrue($first['created']);
        $this->assertTrue($second['created'], 'same type, another ranking: another entry');
        $this->assertNotSame($first['id'], $second['id']);

        $send = function (string $uid, string $ranking): array {
            $this->authorize($this->adminToken);
            $this->post('/api/v1/tournaments', json_encode($this->tournamentUpload([
                'result_uid' => $uid, 'tournament_key' => '1033:1', 'ranking' => $ranking, 'name' => '',
            ])));
            $this->assertResponseCode(201);

            return $this->body();
        };
        $damageEvent = $send('dddddddd-0000-4000-8000-000000000001', $damage);
        $this->assertSame('score of Remnants of Dread in battles with Dark Omens', $damageEvent['event_name']);

        // Rewards set on the damage ranking are not copied to the essence ranking.
        $rewards = $this->fetchTable('EventRewards');
        $rewards->saveOrFail($rewards->newEntity([
            'item_name' => 'Dread chests', 'quantity' => 10, 'rule' => EventReward::RULE_PROPORTIONAL,
            'min_points' => 0, 'remainder' => EventReward::REMAINDER_KEEP, 'event_id' => $damageEvent['event_id'],
        ], ['accessibleFields' => ['event_id' => true]]));

        $essenceEvent = $send('dddddddd-0000-4000-8000-000000000002', $essence);
        $this->assertSame('contributions of Omen Essence in the Dark Omens tournament', $essenceEvent['event_name']);
        $this->assertSame(0, $essenceEvent['rewards_copied']);

        $this->authorize($this->adminToken);
        $this->get('/api/v1/tournaments/known');
        $rankings = array_column($this->body()['tournaments'], 'ranking');
        sort($rankings);
        $this->assertSame([$damage, $essence], $rankings);

        // The classic result keeps the empty ranking, whether it is sent or not.
        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($this->tournamentUpload(['ranking' => 'global_tournament_user_result'])));
        $this->assertResponseCode(201);
        $this->assertSame('', $this->fetchTable('GameTournaments')->find()->where(['game_type' => 1024])->firstOrFail()->ranking);

        $this->authorize($this->adminToken);
        $this->post('/api/v1/tournaments', json_encode($this->tournamentUpload([
            'result_uid' => 'dddddddd-0000-4000-8000-000000000003', 'ranking' => 'Not A Ranking!',
        ])));
        $this->assertResponseCode(422);
        $this->assertArrayHasKey('ranking', $this->body()['errors']);
    }

    public function testTheApiIgnoresTheBrowserSessionAndNeedsNoCsrfToken(): void
    {
        $event = $this->tournament();
        // A logged-in administrator's session is not enough: only the token counts.
        $this->session(['Auth' => ['id' => 1, 'email' => 'admin@example.com']]);
        $this->authorize(null);
        $this->post("/api/v1/events/{$event->id}/imports", json_encode($this->ranking()));
        $this->assertResponseCode(401);

        // And with the token, no CSRF token is needed (none was enabled here).
        $this->authorize($this->adminToken);
        $this->post("/api/v1/events/{$event->id}/imports", json_encode($this->ranking()));
        $this->assertResponseCode(201);
    }
}
