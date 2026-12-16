<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Entity\AuditLog;
use App\Model\Table\AuditLogsTable;
use BackedEnum;
use Cake\Chronos\ChronosDate;
use Cake\Chronos\ChronosTime;
use Cake\Database\Expression\QueryExpression;
use Cake\Datasource\EntityInterface;
use Cake\Log\Log;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use Cake\Utility\Text;
use Closure;
use DateTimeInterface;
use JsonSerializable;
use Stringable;
use Throwable;

/**
 * Writes the audit log: who created, changed or deleted what, and when.
 *
 * The site's requests set a context (setContext(), from AppController): the
 * signed-in user, the IP and the page. While a user is in the context, every
 * record the ORM saves or deletes (App\Event\AuditLogListener) and every
 * updateAll() / deleteAll() (App\Model\Table\AppTable) is written down, with the
 * old and new value of each field that changed. The command line (cron jobs,
 * the collector's API) sets no context, so automatic work is not logged.
 *
 * Passwords, tokens and keys are never written: their values show as masked.
 *
 * A failure to write the log is reported to the error log and does not stop the
 * change itself: a missing table (the migration not run yet) must not take the
 * whole administration down.
 */
class AuditLogService
{
    public const RETENTION_PARAM = 'audit_log_retention_days';
    public const DEFAULT_RETENTION_DAYS = 60;

    /**
     * Shortest retention other than 0 (keep forever). Stops anyone from erasing
     * the trace of a change by setting the retention to a day.
     */
    public const MIN_RETENTION_DAYS = 30;

    /**
     * Shown instead of a secret value.
     */
    public const MASK = '••••••';

    /**
     * A bulk change touching more rows than this is logged as one summary line
     * instead of one line per row.
     */
    public const BULK_ROW_LIMIT = 200;

    /**
     * Longest value kept, in characters.
     */
    public const MAX_VALUE_LENGTH = 2000;

    /**
     * Tables whose changes are not logged.
     *
     * @var list<string>
     */
    public const IGNORED_SOURCES = ['AuditLogs', 'JobRuns'];

    /**
     * Columns that change on every save and say nothing about who did what.
     *
     * @var list<string>
     */
    public const IGNORED_FIELDS = ['created', 'modified'];

    /**
     * How lists and objects are written as text.
     */
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR;

    /**
     * Field names whose value is never written.
     */
    private const SECRET_FIELD = '/(password|secret|_hash$|^token$|^api_key$)/i';

    /**
     * Config parameters whose value is never written.
     */
    private const SECRET_PARAM = '/(_key|password|secret|token)$/i';

    /**
     * The request being served, or null outside one.
     *
     * @var array{user_id: int|null, username: string|null, ip: string|null, method: string|null, url: string|null, request_id: string}|null
     */
    private static ?array $context = null;

    /**
     * Whether the listener is writing a line, so a save it causes is not logged.
     */
    private static bool $writing = false;

    /**
     * Start logging for a request.
     *
     * @param int|null $userId The signed-in user, null when nobody is.
     * @param string|null $ip Client IP.
     * @param string|null $method HTTP method.
     * @param string|null $url The page, path and query.
     * @return void
     */
    public static function setContext(?int $userId, ?string $ip, ?string $method, ?string $url): void
    {
        self::$context = [
            'user_id' => $userId,
            'username' => null,
            'ip' => $ip !== null ? mb_substr($ip, 0, 45) : null,
            'method' => $method !== null ? mb_substr($method, 0, 10) : null,
            'url' => $url !== null ? mb_substr($url, 0, 255) : null,
            'request_id' => Text::uuid(),
        ];
    }

    /**
     * Stop logging: the request is over.
     *
     * @return void
     */
    public static function clearContext(): void
    {
        self::$context = null;
    }

    /**
     * Whether changes are being logged: a signed-in user is making a request.
     *
     * @return bool
     */
    public static function active(): bool
    {
        return self::$context !== null && self::$context['user_id'] !== null && !self::$writing;
    }

    /**
     * Whether a table's changes are logged.
     *
     * @param \Cake\ORM\Table $table The table.
     * @return bool
     */
    public static function watches(Table $table): bool
    {
        return self::active() && !in_array($table->getAlias(), self::IGNORED_SOURCES, true)
            && !$table instanceof AuditLogsTable;
    }

    /**
     * Log a record that was just saved (created or changed).
     *
     * @param \Cake\ORM\Table $table Its table.
     * @param \Cake\Datasource\EntityInterface $entity The record, still dirty.
     * @return void
     */
    public static function entitySaved(Table $table, EntityInterface $entity): void
    {
        if (!self::watches($table)) {
            return;
        }

        $isNew = $entity->isNew();
        $changes = [];
        foreach (self::columns($table) as $field) {
            if (in_array($field, self::IGNORED_FIELDS, true)) {
                continue;
            }
            if ($isNew) {
                if (!$entity->has($field)) {
                    continue;
                }
                $new = self::value($table, $entity, $field, $entity->get($field));
                if ($new === null) {
                    continue;
                }
                $changes[$field] = ['old' => null, 'new' => $new];
                continue;
            }
            if (!$entity->isDirty($field)) {
                continue;
            }
            $old = self::value($table, $entity, $field, $entity->getOriginal($field));
            $new = self::value($table, $entity, $field, $entity->get($field));
            if (self::same($old, $new)) {
                continue;
            }
            $changes[$field] = ['old' => $old, 'new' => $new];
        }

        // Saving a record without changing anything is not a change.
        if (!$isNew && $changes === []) {
            return;
        }

        self::write(
            $isNew ? AuditLog::ACTION_CREATE : AuditLog::ACTION_UPDATE,
            $table->getAlias(),
            self::primaryKey($table, $entity),
            self::label($table, $entity),
            $changes
        );
    }

    /**
     * Log a record that was just deleted, with every value it had.
     *
     * @param \Cake\ORM\Table $table Its table.
     * @param \Cake\Datasource\EntityInterface $entity The record.
     * @return void
     */
    public static function entityDeleted(Table $table, EntityInterface $entity): void
    {
        if (!self::watches($table)) {
            return;
        }

        $changes = [];
        foreach (self::columns($table) as $field) {
            if (!$entity->has($field)) {
                continue;
            }
            $changes[$field] = ['old' => self::value($table, $entity, $field, $entity->get($field)), 'new' => null];
        }

        self::write(
            AuditLog::ACTION_DELETE,
            $table->getAlias(),
            self::primaryKey($table, $entity),
            self::label($table, $entity),
            $changes
        );
    }

    /**
     * Read the rows an updateAll() / deleteAll() is about to touch, so their old
     * values can be logged.
     *
     * @param \Cake\ORM\Table $table The table.
     * @param \Cake\Database\Expression\QueryExpression|\Closure|array|string|null $conditions The conditions.
     * @param list<string>|null $fields Columns to read; null for all.
     * @return list<array<string, mixed>>|null The rows, or null when there are
     *   too many or they cannot be read (the change is then summarised).
     */
    public static function rowsBefore(
        Table $table,
        QueryExpression|Closure|array|string|null $conditions,
        ?array $fields = null
    ): ?array {
        if (!self::watches($table)) {
            return null;
        }

        try {
            $columns = self::columns($table);
            // The key and the name of each row, and `param` for a config value
            $extra = array_filter(
                [$table->getDisplayField(), 'param'],
                fn ($c): bool => is_string($c) && in_array($c, $columns, true)
            );
            $select = $fields === null
                ? $columns
                : array_values(array_unique(array_merge((array)$table->getPrimaryKey(), $extra, $fields)));
            if (array_diff($select, $columns) !== []) {
                return null;
            }
            $query = $table->find()->select($select)->disableHydration()->limit(self::BULK_ROW_LIMIT + 1);
            if ($conditions !== null) {
                $query->where($conditions);
            }
            $rows = $query->all()->toList();
        } catch (Throwable $e) {
            return null;
        }

        return count($rows) > self::BULK_ROW_LIMIT ? null : $rows;
    }

    /**
     * Log an updateAll().
     *
     * @param \Cake\ORM\Table $table The table.
     * @param \Cake\Database\Expression\QueryExpression|\Closure|array|string $fields What was set.
     * @param \Cake\Database\Expression\QueryExpression|\Closure|array|string|null $conditions Which rows.
     * @param list<array<string, mixed>>|null $before The rows before, from rowsBefore().
     * @param int $count Rows the database changed.
     * @return void
     */
    public static function bulkUpdated(
        Table $table,
        QueryExpression|Closure|array|string $fields,
        QueryExpression|Closure|array|string|null $conditions,
        ?array $before,
        int $count
    ): void {
        if (!self::watches($table) || $count === 0) {
            return;
        }

        if ($before !== null && is_array($fields)) {
            foreach ($before as $row) {
                $changes = [];
                foreach ($fields as $field => $value) {
                    if (!is_string($field) || in_array($field, self::IGNORED_FIELDS, true)) {
                        continue;
                    }
                    $old = self::rowValue($table, $row, $field, $row[$field] ?? null);
                    $new = self::rowValue($table, $row, $field, $value);
                    if (!self::same($old, $new)) {
                        $changes[$field] = ['old' => $old, 'new' => $new];
                    }
                }
                if ($changes !== []) {
                    self::write(
                        AuditLog::ACTION_UPDATE,
                        $table->getAlias(),
                        self::rowKey($table, $row),
                        self::rowLabel($table, $row),
                        $changes
                    );
                }
            }

            return;
        }

        $set = [];
        if (is_array($fields)) {
            foreach ($fields as $field => $value) {
                $set[(string)$field] = self::rowValue($table, [], (string)$field, $value);
            }
        }
        self::write(AuditLog::ACTION_BULK_UPDATE, $table->getAlias(), null, null, [
            AuditLog::BULK_KEY => [
                'rows' => $count,
                'fields' => $set ?: self::describe($fields),
                'conditions' => self::describe($conditions),
            ],
        ]);
    }

    /**
     * Log a deleteAll().
     *
     * @param \Cake\ORM\Table $table The table.
     * @param \Cake\Database\Expression\QueryExpression|\Closure|array|string|null $conditions Which rows.
     * @param list<array<string, mixed>>|null $before The rows before, from rowsBefore().
     * @param int $count Rows the database deleted.
     * @return void
     */
    public static function bulkDeleted(
        Table $table,
        QueryExpression|Closure|array|string|null $conditions,
        ?array $before,
        int $count
    ): void {
        if (!self::watches($table) || $count === 0) {
            return;
        }

        if ($before !== null) {
            foreach ($before as $row) {
                $changes = [];
                foreach ($row as $field => $value) {
                    $old = self::rowValue($table, $row, (string)$field, $value);
                    $changes[(string)$field] = ['old' => $old, 'new' => null];
                }
                self::write(
                    AuditLog::ACTION_DELETE,
                    $table->getAlias(),
                    self::rowKey($table, $row),
                    self::rowLabel($table, $row),
                    $changes
                );
            }

            return;
        }

        self::write(AuditLog::ACTION_BULK_DELETE, $table->getAlias(), null, null, [
            AuditLog::BULK_KEY => [
                'rows' => $count,
                'conditions' => self::describe($conditions),
            ],
        ]);
    }

    /**
     * Log something that is not a record of a table: a login, a logout, the
     * retention purge.
     *
     * Works without a signed-in user (a failed login, the command line).
     *
     * @param string $action One of the AuditLog::ACTION_* constants.
     * @param string $source The area.
     * @param array<string, mixed> $changes What to keep about it.
     * @param array{user_id?: int|null, username?: string|null} $who Overrides the
     *   context's user (the account a login was tried with).
     * @return void
     */
    public static function record(string $action, string $source, array $changes = [], array $who = []): void
    {
        self::write($action, $source, null, null, $changes, $who);
    }

    /**
     * How many days the log is kept: 0 keeps it forever, otherwise at least
     * MIN_RETENTION_DAYS.
     *
     * @return int
     */
    public static function retentionDays(): int
    {
        $days = self::DEFAULT_RETENTION_DAYS;
        try {
            $row = TableRegistry::getTableLocator()->get('Config')->find()
                ->select(['value'])
                ->where(['param' => self::RETENTION_PARAM])
                ->first();
            if ($row !== null && is_numeric(trim((string)$row->value))) {
                $days = (int)$row->value;
            }
        } catch (Throwable $e) {
            // The default is safer than no retention at all.
        }

        if ($days <= 0) {
            return 0;
        }

        return max($days, self::MIN_RETENTION_DAYS);
    }

    /**
     * Delete the lines older than the retention, and log that it was done.
     *
     * @return int Lines deleted.
     */
    public static function purge(): int
    {
        $days = self::retentionDays();
        /** @var \App\Model\Table\AuditLogsTable $logs */
        $logs = TableRegistry::getTableLocator()->get('AuditLogs');
        $count = $logs->purgeOlderThan($days);

        if ($count > 0) {
            self::record(AuditLog::ACTION_PURGE, 'AuditLogs', [
                AuditLog::BULK_KEY => ['rows' => $count, 'retention_days' => $days],
            ], ['user_id' => null, 'username' => null]);
        }

        return $count;
    }

    /**
     * Write one line.
     *
     * @param string $action The action.
     * @param string $source The table or area.
     * @param string|null $entityId Primary key of the record.
     * @param string|null $label Name of the record.
     * @param array<string, mixed> $changes What changed.
     * @param array{user_id?: int|null, username?: string|null} $who Overrides the context's user.
     * @return void
     */
    private static function write(
        string $action,
        string $source,
        ?string $entityId,
        ?string $label,
        array $changes,
        array $who = []
    ): void {
        if (self::$writing) {
            return;
        }

        self::$writing = true;
        try {
            $context = self::$context ?? [
                'user_id' => null, 'username' => null, 'ip' => null,
                'method' => null, 'url' => null, 'request_id' => null,
            ];
            $userId = array_key_exists('user_id', $who) ? $who['user_id'] : $context['user_id'];
            $username = array_key_exists('username', $who) ? $who['username'] : self::username($userId);

            /** @var \App\Model\Table\AuditLogsTable $logs */
            $logs = TableRegistry::getTableLocator()->get('AuditLogs');
            $line = $logs->newEmptyEntity();
            $line->set([
                'user_id' => $userId,
                'username' => $username !== null ? mb_substr($username, 0, 191) : null,
                'action' => $action,
                'source' => mb_substr($source, 0, 100),
                'entity_id' => $entityId !== null ? mb_substr($entityId, 0, 64) : null,
                'entity_label' => $label !== null && $label !== '' ? mb_substr($label, 0, 191) : null,
                'changes' => $changes ?: null,
                'ip' => $context['ip'],
                'method' => $context['method'],
                'url' => $context['url'],
                'request_id' => $context['request_id'],
            ], ['guard' => false]);
            $logs->saveOrFail($line, ['atomic' => false, 'checkRules' => false]);
        } catch (Throwable $e) {
            Log::error(sprintf(
                'Audit log: could not record %s on %s #%s: %s',
                $action,
                $source,
                (string)$entityId,
                $e->getMessage()
            ));
        } finally {
            self::$writing = false;
        }
    }

    /**
     * The name of a user, read once per request.
     *
     * @param int|null $userId The user.
     * @return string|null
     */
    private static function username(?int $userId): ?string
    {
        if ($userId === null) {
            return null;
        }
        if (self::$context !== null && self::$context['user_id'] === $userId && self::$context['username'] !== null) {
            return self::$context['username'];
        }

        $name = null;
        try {
            $user = TableRegistry::getTableLocator()->get('Users')->find()
                ->select(['name', 'email'])
                ->where(['id' => $userId])
                ->disableHydration()
                ->first();
            if ($user !== null) {
                $name = trim((string)($user['name'] ?? '')) ?: (string)($user['email'] ?? '');
            }
        } catch (Throwable $e) {
            $name = null;
        }
        $name ??= '#' . $userId;

        if (self::$context !== null && self::$context['user_id'] === $userId) {
            self::$context['username'] = $name;
        }

        return $name;
    }

    /**
     * Column names of a table.
     *
     * @param \Cake\ORM\Table $table The table.
     * @return list<string>
     */
    private static function columns(Table $table): array
    {
        return $table->getSchema()->columns();
    }

    /**
     * A value as it is written to the log, masked when secret.
     *
     * @param \Cake\ORM\Table $table The table.
     * @param \Cake\Datasource\EntityInterface $entity The record.
     * @param string $field The field.
     * @param mixed $value The value.
     * @return mixed
     */
    private static function value(Table $table, EntityInterface $entity, string $field, mixed $value): mixed
    {
        if (in_array($field, $entity->getHidden(), true)) {
            return $value === null || $value === '' ? $value : self::MASK;
        }

        return self::rowValue($table, ['param' => $entity->get('param')], $field, $value);
    }

    /**
     * A value of a plain row as it is written to the log, masked when secret.
     *
     * @param \Cake\ORM\Table $table The table.
     * @param array<string, mixed> $row The row (to know a config parameter's name).
     * @param string $field The field.
     * @param mixed $value The value.
     * @return mixed
     */
    private static function rowValue(Table $table, array $row, string $field, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        $secret = preg_match(self::SECRET_FIELD, $field) === 1
            || ($table->getAlias() === 'Config' && $field === 'value'
                && preg_match(self::SECRET_PARAM, (string)($row['param'] ?? '')) === 1);
        if ($secret) {
            return $value === '' ? '' : self::MASK;
        }

        $type = $table->getSchema()->getColumnType($field);
        if (in_array($type, ['binary', 'binaryuuid', 'blob'], true) || is_resource($value)) {
            return '[binary]';
        }

        return self::normalise($value);
    }

    /**
     * A value made plain: scalars stay, dates become text, lists become JSON.
     *
     * @param mixed $value The value.
     * @return mixed
     */
    private static function normalise(mixed $value): mixed
    {
        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if ($value instanceof BackedEnum) {
            return $value->value;
        }
        if ($value instanceof QueryExpression || $value instanceof Closure) {
            return '[expression]';
        }
        // Cake\I18n\Date and Time are not DateTimeInterface
        if ($value instanceof ChronosDate) {
            return $value->format('Y-m-d');
        }
        if ($value instanceof ChronosTime) {
            return $value->format('H:i:s');
        }
        if (is_string($value) || $value instanceof Stringable) {
            $value = (string)$value;
        } elseif (is_array($value) || $value instanceof JsonSerializable) {
            $value = (string)json_encode($value, self::JSON_FLAGS);
        } else {
            return '[' . get_debug_type($value) . ']';
        }

        if (!mb_check_encoding($value, 'UTF-8')) {
            return '[binary]';
        }

        return mb_strlen($value) > self::MAX_VALUE_LENGTH
            ? mb_substr($value, 0, self::MAX_VALUE_LENGTH) . '…'
            : $value;
    }

    /**
     * Whether two logged values are the same (`5` and `'5'` are).
     *
     * @param mixed $a One value.
     * @param mixed $b The other.
     * @return bool
     */
    private static function same(mixed $a, mixed $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }
        if (is_bool($a) || is_bool($b)) {
            return (int)$a === (int)$b;
        }
        if (is_numeric($a) && is_numeric($b)) {
            return (float)$a === (float)$b;
        }

        return (string)$a === (string)$b;
    }

    /**
     * Conditions or fields of a bulk change as text.
     *
     * @param mixed $value Conditions or fields.
     * @return string
     */
    private static function describe(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_array($value)) {
            $plain = [];
            foreach ($value as $key => $item) {
                $plain[$key] = is_array($item) ? array_map(self::normalise(...), $item) : self::normalise($item);
            }

            return (string)json_encode($plain, self::JSON_FLAGS);
        }
        if (is_string($value)) {
            return mb_substr($value, 0, self::MAX_VALUE_LENGTH);
        }

        return '[expression]';
    }

    /**
     * Primary key of a record as text.
     *
     * @param \Cake\ORM\Table $table The table.
     * @param \Cake\Datasource\EntityInterface $entity The record.
     * @return string|null
     */
    private static function primaryKey(Table $table, EntityInterface $entity): ?string
    {
        return self::rowKey($table, $entity->extract((array)$table->getPrimaryKey()));
    }

    /**
     * Primary key of a row as text.
     *
     * @param \Cake\ORM\Table $table The table.
     * @param array<string, mixed> $row The row.
     * @return string|null
     */
    private static function rowKey(Table $table, array $row): ?string
    {
        $parts = [];
        foreach ((array)$table->getPrimaryKey() as $key) {
            if (!isset($row[$key])) {
                return null;
            }
            $parts[] = (string)self::normalise($row[$key]);
        }

        return $parts === [] ? null : implode(',', $parts);
    }

    /**
     * The name of a record, from its table's display field.
     *
     * @param \Cake\ORM\Table $table The table.
     * @param \Cake\Datasource\EntityInterface $entity The record.
     * @return string|null
     */
    private static function label(Table $table, EntityInterface $entity): ?string
    {
        $field = $table->getDisplayField();
        if (!is_string($field) || !$entity->has($field)) {
            return null;
        }

        return self::rowLabel($table, [$field => $entity->get($field)]);
    }

    /**
     * The name of a row, from its table's display field.
     *
     * @param \Cake\ORM\Table $table The table.
     * @param array<string, mixed> $row The row.
     * @return string|null
     */
    private static function rowLabel(Table $table, array $row): ?string
    {
        $field = $table->getDisplayField();
        if (!is_string($field) || in_array($field, (array)$table->getPrimaryKey(), true)) {
            return null;
        }
        $value = $row[$field] ?? null;
        if ($value === null || preg_match(self::SECRET_FIELD, $field) === 1) {
            return null;
        }
        $value = self::normalise($value);

        return is_scalar($value) ? (string)$value : null;
    }
}
