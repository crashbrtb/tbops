<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Event\AuditLogListener;
use App\Model\Entity\AuditLog;
use App\Service\AuditLogService;
use App\Service\HealthCheckService;
use Cake\Event\EventManager;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use LogicException;

/**
 * @uses \App\Controller\AuditLogsController
 * @uses \App\Service\AuditLogService
 * @uses \App\Event\AuditLogListener
 * @uses \App\Model\Table\AppTable
 */
class AuditLogsControllerTest extends TestCase
{
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    /**
     * @var list<string>
     */
    protected array $fixtures = [
        'app.Config',
        'app.Users',
        'app.Roles',
        // User 1 holds role 1, which is what requireAdmin() looks for.
        'app.RolesUsers',
        'app.AuditLogs',
        'app.JobRuns',
        'app.MonitoredJobs',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableCsrfToken();
        $this->enableRetainFlashMessages();
        AuditLogService::clearContext();
        // The application registers it when it boots; a test that saves outside
        // a request needs it too (TestCase::setUp() empties the global manager).
        AuditLogListener::register(EventManager::instance());
    }

    protected function tearDown(): void
    {
        AuditLogService::clearContext();
        parent::tearDown();
    }

    /**
     * @param int $id User id.
     * @return void
     */
    private function signIn(int $id): void
    {
        $this->session([
            'Auth' => [
                'id' => $id,
                'email' => 'tester@example.com',
                'created' => new DateTime('2026-01-01 00:00:00'),
            ],
        ]);
    }

    /**
     * @return list<\App\Model\Entity\AuditLog>
     */
    private function lines(array $where = []): array
    {
        return $this->fetchTable('AuditLogs')->find()->where($where)->orderBy(['id' => 'ASC'])->all()->toList();
    }

    /**
     * @param string $param Name.
     * @param string $value Value.
     * @return \App\Model\Entity\Config
     */
    private function configRow(string $param, string $value)
    {
        $config = $this->fetchTable('Config');

        return $config->saveOrFail($config->newEntity(['param' => $param, 'value' => $value, 'description' => 'Test']));
    }

    public function testPageIsClosedToNonAdministrators(): void
    {
        $this->signIn(2);

        $this->get('/audit-logs');

        $this->assertResponseCode(403);
    }

    public function testEditingAConfigRecordsWhoChangedWhat(): void
    {
        $row = $this->configRow('minimum_chest_score', '100');
        $this->signIn(1);

        $this->post('/config/edit/' . $row->id, ['param' => 'minimum_chest_score', 'value' => '250', 'description' => 'Test']);

        $this->assertRedirect();
        $lines = $this->lines(['source' => 'Config', 'action' => AuditLog::ACTION_UPDATE]);
        $this->assertCount(1, $lines);
        $line = $lines[0];
        $this->assertSame(1, $line->user_id);
        $this->assertSame('Lorem ipsum dolor sit amet', $line->username);
        $this->assertSame((string)$row->id, $line->entity_id);
        $this->assertSame('minimum_chest_score', $line->entity_label);
        $this->assertSame(['value' => ['old' => '100', 'new' => '250']], $line->fieldChanges());
        $this->assertSame('POST', $line->method);
        $this->assertStringContainsString('/config/edit/', (string)$line->url);
        $this->assertNotEmpty($line->request_id);
    }

    public function testSavingWithoutAChangeRecordsNothing(): void
    {
        $row = $this->configRow('minimum_chest_score', '100');
        $this->signIn(1);

        $this->post('/config/edit/' . $row->id, ['param' => 'minimum_chest_score', 'value' => '100', 'description' => 'Test']);

        $this->assertSame([], $this->lines(['action' => AuditLog::ACTION_UPDATE]));
    }

    public function testDeletingKeepsTheOldValues(): void
    {
        $row = $this->configRow('obsolete_param', 'abc');
        $this->signIn(1);

        $this->post('/config/delete/' . $row->id);

        $lines = $this->lines(['action' => AuditLog::ACTION_DELETE]);
        $this->assertCount(1, $lines);
        $changes = $lines[0]->fieldChanges();
        $this->assertSame('abc', $changes['value']['old']);
        $this->assertNull($changes['value']['new']);
        $this->assertSame('obsolete_param', $lines[0]->entity_label);
    }

    public function testSecretsAreMasked(): void
    {
        $this->signIn(1);

        $this->post('/monitoring', ['section' => 'key']);

        $key = (new HealthCheckService())->key();
        $lines = $this->lines(['source' => 'Config']);
        $this->assertNotEmpty($lines);
        foreach ($lines as $line) {
            $this->assertStringNotContainsString((string)$key, (string)json_encode($line->changes));
        }
        $this->assertSame(AuditLogService::MASK, $lines[0]->fieldChanges()['value']['new']);
    }

    public function testNothingIsRecordedWithoutASignedInUser(): void
    {
        // The command line and the API set no context.
        $this->configRow('from_cron', '1');

        AuditLogService::setContext(null, '127.0.0.1', 'POST', '/');
        $this->configRow('from_visitor', '1');

        $this->assertSame([], $this->lines());
    }

    public function testBulkChangesAreRecordedRowByRow(): void
    {
        $a = $this->configRow('bulk_a', '1');
        $b = $this->configRow('bulk_b', '1');
        AuditLogService::setContext(1, '10.0.0.1', 'POST', '/test');

        $count = $this->fetchTable('Config')->updateAll(['value' => '2'], ['param IN' => ['bulk_a', 'bulk_b']]);
        $this->fetchTable('Config')->deleteAll(['id' => $a->id]);

        $this->assertSame(2, $count);
        $updates = $this->lines(['action' => AuditLog::ACTION_UPDATE]);
        $this->assertCount(2, $updates);
        $this->assertSame(['value' => ['old' => '1', 'new' => '2']], $updates[0]->fieldChanges());
        $this->assertSame((string)$b->id, $updates[1]->entity_id);
        $deletes = $this->lines(['action' => AuditLog::ACTION_DELETE]);
        $this->assertCount(1, $deletes);
        $this->assertSame('bulk_a', $deletes[0]->entity_label);
        $this->assertSame('10.0.0.1', $deletes[0]->ip);
    }

    public function testEntriesCannotBeChangedOrDeleted(): void
    {
        AuditLogService::setContext(1, '10.0.0.1', 'POST', '/test');
        $this->configRow('anything', '1');
        $logs = $this->fetchTable('AuditLogs');
        $line = $logs->find()->firstOrFail();

        $line->set('username', 'someone else', ['guard' => false]);
        $this->assertFalse($logs->save($line));
        $this->assertFalse($logs->delete($line));
        $this->assertSame('Lorem ipsum dolor sit amet', $logs->get($line->id)->username);

        try {
            $logs->updateAll(['username' => 'x'], []);
            $this->fail('updateAll() must be refused');
        } catch (LogicException $e) {
            $this->assertStringContainsString('cannot be changed', $e->getMessage());
        }
        try {
            $logs->deleteAll([]);
            $this->fail('deleteAll() must be refused');
        } catch (LogicException $e) {
            $this->assertStringContainsString('cannot be deleted', $e->getMessage());
        }
        $this->assertSame(1, $logs->find()->count());
    }

    public function testThePageHasNoWayToChangeOrDelete(): void
    {
        AuditLogService::setContext(1, '10.0.0.1', 'POST', '/test');
        $this->configRow('anything', '1');
        AuditLogService::clearContext();
        $id = $this->lines()[0]->id;
        $this->signIn(1);

        foreach (['edit', 'delete', 'add'] as $action) {
            $this->post('/audit-logs/' . $action . '/' . $id);
            $this->assertResponseCode(404, $action);
        }
        $this->post('/audit-logs/view/' . $id);
        $this->assertResponseCode(405);

        $this->assertSame(1, $this->fetchTable('AuditLogs')->find()->count());
    }

    public function testListAndSearch(): void
    {
        $row = $this->configRow('minimum_chest_score', '100');
        $this->signIn(1);
        $this->post('/config/edit/' . $row->id, ['param' => 'minimum_chest_score', 'value' => '250', 'description' => 'Test']);
        AuditLogService::setContext(1, '10.0.0.9', 'POST', '/test');
        $this->configRow('other_param', 'zzz');
        AuditLogService::clearContext();

        $this->get('/audit-logs');
        $this->assertResponseOk();
        $this->assertResponseContains('minimum_chest_score');
        $this->assertResponseContains('other_param');

        $this->get('/audit-logs?action=update');
        $this->assertResponseContains('minimum_chest_score');
        $this->assertResponseNotContains('other_param');

        $this->get('/audit-logs?q=zzz');
        $this->assertResponseContains('other_param');
        $this->assertResponseNotContains('minimum_chest_score');

        $this->get('/audit-logs?ip=10.0.0.9');
        $this->assertResponseContains('other_param');
        $this->assertResponseNotContains('minimum_chest_score');

        $this->get('/audit-logs?user=none');
        $this->assertResponseContains('No entries found.');

        $this->get('/audit-logs?from=2000-01-01&to=2000-01-02');
        $this->assertResponseContains('No entries found.');

        $id = $this->lines(['action' => AuditLog::ACTION_UPDATE])[0]->id;
        $this->get('/audit-logs/view/' . $id);
        $this->assertResponseOk();
        $this->assertResponseContains('250');
    }

    public function testFailedLoginIsRecordedWithoutThePassword(): void
    {
        $this->post('/users/login', ['email' => 'intruder@example.com', 'password' => 'guess-123']);

        $lines = $this->lines(['action' => AuditLog::ACTION_LOGIN_FAILED]);
        $this->assertCount(1, $lines);
        $this->assertNull($lines[0]->user_id);
        $this->assertSame('intruder@example.com', $lines[0]->username);
        $this->assertStringNotContainsString('guess-123', (string)json_encode($lines[0]->toArray()));
    }

    public function testRetentionMustBeZeroOrAtLeastThirtyDays(): void
    {
        $config = $this->fetchTable('Config');
        foreach (['10' => false, '29' => false, 'abc' => false, '0' => true, '30' => true, '60' => true] as $value => $valid) {
            $row = $config->newEntity([
                'param' => AuditLogService::RETENTION_PARAM,
                'value' => (string)$value,
                'description' => 'Test',
            ]);
            $this->assertSame($valid, !$row->hasErrors(), 'value ' . $value);
        }
    }

    public function testPurgeDeletesOnlyEntriesPastTheRetention(): void
    {
        $this->configRow(AuditLogService::RETENTION_PARAM, '60');
        $logs = $this->fetchTable('AuditLogs');
        foreach ([90, 61, 59, 1] as $age) {
            $line = $logs->newEmptyEntity();
            $line->set([
                'action' => AuditLog::ACTION_UPDATE,
                'source' => 'Config',
                'created' => DateTime::now()->subDays($age),
            ], ['guard' => false]);
            $logs->saveOrFail($line);
        }

        $this->assertSame(2, AuditLogService::purge());

        $this->assertSame(2, $logs->find()->where(['action' => AuditLog::ACTION_UPDATE])->count());
        $purge = $logs->find()->where(['action' => AuditLog::ACTION_PURGE])->firstOrFail();
        $this->assertSame(2, $purge->bulk()['rows']);
    }

    public function testDefaultRetentionIsSixtyDaysAndNeverBelowTheMinimum(): void
    {
        $this->assertSame(60, AuditLogService::retentionDays());

        // A value written straight to the table still cannot shorten it.
        $config = $this->fetchTable('Config');
        $row = $config->newEmptyEntity();
        $row->set(['param' => AuditLogService::RETENTION_PARAM, 'value' => '2', 'description' => 'Test']);
        $config->saveOrFail($row, ['validate' => false]);
        $this->assertSame(AuditLogService::MIN_RETENTION_DAYS, AuditLogService::retentionDays());
    }
}
