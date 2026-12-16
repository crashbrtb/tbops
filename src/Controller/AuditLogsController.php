<?php
declare(strict_types=1);

namespace App\Controller;

use App\Model\Entity\AuditLog;
use App\Service\AuditLogService;
use Cake\I18n\Date;
use Cake\ORM\Query\SelectQuery;
use Throwable;

/**
 * The audit log (Admin > System > Audit Log): who created, changed or deleted
 * what, and when.
 *
 * Read only. There is no action to add, change or delete a line, and the table
 * itself refuses it (AuditLogsTable). Lines leave only through the retention,
 * which the daily maintenance applies.
 *
 * @property \App\Model\Table\AuditLogsTable $AuditLogs
 */
class AuditLogsController extends AppController
{
    /**
     * @var array<string, mixed>
     */
    protected array $paginate = [
        'limit' => 50,
        'maxLimit' => 200,
        'order' => ['AuditLogs.created' => 'DESC', 'AuditLogs.id' => 'DESC'],
        'sortableFields' => [
            'AuditLogs.created', 'AuditLogs.username', 'AuditLogs.action',
            'AuditLogs.source', 'AuditLogs.entity_id', 'AuditLogs.ip',
        ],
    ];

    /**
     * The log, newest first, with its search fields.
     *
     * @return \Cake\Http\Response|null|void Renders view
     */
    public function index()
    {
        $this->requireAdmin();
        $this->request->allowMethod(['get']);

        $filters = $this->filters();
        $query = $this->search($filters);

        $this->set([
            'logs' => $this->paginate($query),
            'filters' => $filters,
            'filtered' => array_filter($filters, fn ($v): bool => $v !== '' && $v !== null) !== [],
            'actionOptions' => self::actionLabels(),
            'userOptions' => $this->userOptions(),
            'sourceOptions' => $this->sourceOptions(),
            'retentionDays' => AuditLogService::retentionDays(),
            'retentionConfigId' => $this->retentionConfigId(),
        ]);
    }

    /**
     * One line, with every field it changed, and the other lines of the same
     * request.
     *
     * @param string|null $id Line id.
     * @return \Cake\Http\Response|null|void Renders view
     */
    public function view(?string $id = null)
    {
        $this->requireAdmin();
        $this->request->allowMethod(['get']);

        $log = $this->AuditLogs->get((int)$id);
        $related = [];
        if ($log->request_id !== null) {
            $related = $this->AuditLogs->find()
                ->where(['request_id' => $log->request_id, 'id !=' => $log->id])
                ->orderBy(['id' => 'ASC'])
                ->limit(100)
                ->all()
                ->toList();
        }

        $this->set([
            'log' => $log,
            'related' => $related,
            'actionLabels' => self::actionLabels(),
        ]);
    }

    /**
     * What each action is called on the page.
     *
     * With a context: "Created" alone is already translated as a date label.
     *
     * @return array<string, string>
     */
    public static function actionLabels(): array
    {
        return [
            AuditLog::ACTION_CREATE => __x('audit action', 'Created'),
            AuditLog::ACTION_UPDATE => __x('audit action', 'Changed'),
            AuditLog::ACTION_DELETE => __x('audit action', 'Deleted'),
            AuditLog::ACTION_BULK_UPDATE => __x('audit action', 'Bulk change'),
            AuditLog::ACTION_BULK_DELETE => __x('audit action', 'Bulk delete'),
            AuditLog::ACTION_LOGIN => __x('audit action', 'Login'),
            AuditLog::ACTION_LOGIN_FAILED => __x('audit action', 'Failed login'),
            AuditLog::ACTION_LOGOUT => __x('audit action', 'Logout'),
            AuditLog::ACTION_PURGE => __x('audit action', 'Retention purge'),
        ];
    }

    /**
     * The search fields, from the query string.
     *
     * @return array{from: string, to: string, user: string, action: string, source: string, entity_id: string, ip: string, q: string, request: string}
     */
    protected function filters(): array
    {
        $text = function (string $key, int $max = 191): string {
            return mb_substr(trim((string)$this->request->getQuery($key, '')), 0, $max);
        };
        $date = function (string $key): string {
            $value = trim((string)$this->request->getQuery($key, ''));

            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : '';
        };
        $action = (string)$this->request->getQuery('action', '');

        return [
            'from' => $date('from'),
            'to' => $date('to'),
            'user' => $text('user', 20),
            'action' => array_key_exists($action, self::actionLabels()) ? $action : '',
            'source' => $text('source', 100),
            'entity_id' => $text('entity_id', 64),
            'ip' => $text('ip', 45),
            'q' => $text('q'),
            'request' => $text('request', 36),
        ];
    }

    /**
     * The lines that match the search fields.
     *
     * @param array<string, string> $filters The search fields.
     * @return \Cake\ORM\Query\SelectQuery
     */
    protected function search(array $filters): SelectQuery
    {
        $query = $this->AuditLogs->find();

        if ($filters['from'] !== '') {
            $query->where(['AuditLogs.created >=' => Date::parse($filters['from'])->format('Y-m-d') . ' 00:00:00']);
        }
        if ($filters['to'] !== '') {
            $query->where(['AuditLogs.created <=' => Date::parse($filters['to'])->format('Y-m-d') . ' 23:59:59']);
        }
        if ($filters['user'] === 'none') {
            $query->where(['AuditLogs.user_id IS' => null]);
        } elseif (ctype_digit($filters['user'])) {
            $query->where(['AuditLogs.user_id' => (int)$filters['user']]);
        }
        if ($filters['action'] !== '') {
            $query->where(['AuditLogs.action' => $filters['action']]);
        }
        if ($filters['source'] !== '') {
            $query->where(['AuditLogs.source' => $filters['source']]);
        }
        if ($filters['entity_id'] !== '') {
            $query->where(['AuditLogs.entity_id' => $filters['entity_id']]);
        }
        if ($filters['ip'] !== '') {
            $query->where(['AuditLogs.ip LIKE' => $this->like($filters['ip']) . '%']);
        }
        if ($filters['request'] !== '') {
            $query->where(['AuditLogs.request_id' => $filters['request']]);
        }
        if ($filters['q'] !== '') {
            $like = '%' . $this->like($filters['q']) . '%';
            $query->where(['OR' => [
                'AuditLogs.entity_label LIKE' => $like,
                'AuditLogs.username LIKE' => $like,
                'AuditLogs.changes LIKE' => $like,
                'AuditLogs.url LIKE' => $like,
            // `changes` is a JSON column: the pattern must be bound as text,
            // not encoded as JSON.
            ]], ['AuditLogs.changes' => 'string']);
        }

        return $query;
    }

    /**
     * Text for a LIKE, its wildcards taken literally.
     *
     * @param string $value The text.
     * @return string
     */
    protected function like(string $value): string
    {
        return addcslashes($value, '%_\\');
    }

    /**
     * The users that appear in the log, by name.
     *
     * @return array<string, string>
     */
    protected function userOptions(): array
    {
        $options = [];
        $rows = $this->AuditLogs->find()
            ->select(['user_id', 'username' => $this->AuditLogs->find()->func()->max('username')])
            ->where(['user_id IS NOT' => null])
            ->groupBy(['user_id'])
            ->disableHydration()
            ->all();
        foreach ($rows as $row) {
            $options[(string)$row['user_id']] = (string)($row['username'] ?: '#' . $row['user_id']);
        }
        natcasesort($options);

        return ['none' => __('(no user: system or failed login)')] + $options;
    }

    /**
     * The tables and areas that appear in the log.
     *
     * @return array<string, string>
     */
    protected function sourceOptions(): array
    {
        $sources = $this->AuditLogs->find()
            ->select(['source'])
            ->distinct(['source'])
            ->orderBy(['source' => 'ASC'])
            ->all()
            ->extract('source')
            ->toList();

        return array_combine($sources, $sources) ?: [];
    }

    /**
     * Id of the retention's config row, to link to its edit page.
     *
     * @return int|null
     */
    protected function retentionConfigId(): ?int
    {
        try {
            $row = $this->fetchTable('Config')->find()
                ->select(['id'])
                ->where(['param' => AuditLogService::RETENTION_PARAM])
                ->first();
        } catch (Throwable $e) {
            return null;
        }

        return $row !== null ? (int)$row->id : null;
    }
}
