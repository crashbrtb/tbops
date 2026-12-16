<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Service\AuditLogService;
use Cake\Database\Expression\QueryExpression;
use Cake\ORM\Table;
use Closure;

/**
 * Base of the site's tables.
 *
 * updateAll() and deleteAll() go straight to the database and fire no ORM event,
 * so AuditLogListener never hears of them. Here they are logged too: row by row
 * with the old values when there are few rows, as one summary otherwise.
 */
class AppTable extends Table
{
    /**
     * @inheritDoc
     */
    public function updateAll(
        QueryExpression|Closure|array|string $fields,
        QueryExpression|Closure|array|string|null $conditions,
    ): int {
        if (!AuditLogService::watches($this)) {
            return parent::updateAll($fields, $conditions);
        }

        $before = AuditLogService::rowsBefore(
            $this,
            $conditions,
            is_array($fields) ? array_values(array_filter(array_keys($fields), 'is_string')) : []
        );
        $count = parent::updateAll($fields, $conditions);
        AuditLogService::bulkUpdated($this, $fields, $conditions, is_array($fields) ? $before : null, $count);

        return $count;
    }

    /**
     * @inheritDoc
     */
    public function deleteAll(QueryExpression|Closure|array|string|null $conditions): int
    {
        if (!AuditLogService::watches($this)) {
            return parent::deleteAll($conditions);
        }

        $before = AuditLogService::rowsBefore($this, $conditions);
        $count = parent::deleteAll($conditions);
        AuditLogService::bulkDeleted($this, $conditions, $before, $count);

        return $count;
    }
}
