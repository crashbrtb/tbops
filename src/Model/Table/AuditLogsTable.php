<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Model\Entity\AuditLog;
use Cake\Database\Expression\QueryExpression;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use Cake\I18n\DateTime;
use Cake\ORM\Table;
use Closure;
use LogicException;

/**
 * The audit log. Append only.
 *
 * A row can be added and read, nothing else: saving a row that is already
 * stored, deleting one, updateAll() and deleteAll() are all refused. The only
 * way rows leave the table is purgeOlderThan(), which the daily maintenance
 * runs with the configured retention.
 *
 * Extends the plain Table, not AppTable: writing a log line must not itself be
 * logged.
 *
 * @method \App\Model\Entity\AuditLog newEmptyEntity()
 * @method \App\Model\Entity\AuditLog get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @property \App\Model\Table\UsersTable&\Cake\ORM\Association\BelongsTo $Users
 */
class AuditLogsTable extends Table
{
    /**
     * Initialize method
     *
     * @param array<string, mixed> $config The configuration for the Table.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('audit_logs');
        $this->setDisplayField('source');
        $this->setPrimaryKey('id');
        $this->setEntityClass(AuditLog::class);
        $this->getSchema()->setColumnType('changes', 'json');

        // The user may have been deleted since: the row keeps the name it had.
        $this->belongsTo('Users', [
            'foreignKey' => 'user_id',
            'joinType' => 'LEFT',
        ]);
    }

    /**
     * A stored row is never saved again.
     *
     * @param \Cake\Event\EventInterface<\Cake\ORM\Table> $event The event.
     * @param \Cake\Datasource\EntityInterface $entity The row.
     * @return bool|null
     */
    public function beforeSave(EventInterface $event, EntityInterface $entity): ?bool
    {
        if (!$entity->isNew()) {
            $event->stopPropagation();
            $event->setResult(false);

            return false;
        }
        if ($entity->get('created') === null) {
            $entity->set('created', DateTime::now());
        }

        return null;
    }

    /**
     * A row is never deleted one by one.
     *
     * @param \Cake\Event\EventInterface<\Cake\ORM\Table> $event The event.
     * @return bool
     */
    public function beforeDelete(EventInterface $event): bool
    {
        $event->stopPropagation();
        $event->setResult(false);

        return false;
    }

    /**
     * Refused: the log cannot be changed.
     *
     * @param \Cake\Database\Expression\QueryExpression|\Closure|array|string $fields Ignored.
     * @param \Cake\Database\Expression\QueryExpression|\Closure|array|string|null $conditions Ignored.
     * @return int
     * @throws \LogicException Always.
     */
    public function updateAll(
        QueryExpression|Closure|array|string $fields,
        QueryExpression|Closure|array|string|null $conditions,
    ): int {
        throw new LogicException('Audit log entries cannot be changed.');
    }

    /**
     * Refused: the log is only emptied by the retention, see purgeOlderThan().
     *
     * @param \Cake\Database\Expression\QueryExpression|\Closure|array|string|null $conditions Ignored.
     * @return int
     * @throws \LogicException Always.
     */
    public function deleteAll(QueryExpression|Closure|array|string|null $conditions): int
    {
        throw new LogicException('Audit log entries cannot be deleted.');
    }

    /**
     * Delete the rows older than the retention.
     *
     * @param int $days Days to keep; 0 or less keeps everything.
     * @return int Rows deleted.
     */
    public function purgeOlderThan(int $days): int
    {
        if ($days <= 0) {
            return 0;
        }

        return $this->deleteQuery()
            ->where(['created <' => DateTime::now()->subDays($days)])
            ->execute()
            ->rowCount();
    }
}
