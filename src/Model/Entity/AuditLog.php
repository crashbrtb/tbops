<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Cake\ORM\Entity;

/**
 * One line of the audit log: who created, changed or deleted what, and when.
 *
 * Written once by App\Service\AuditLogService and never changed: no field can be
 * mass-assigned, and AuditLogsTable refuses to update or delete a stored row.
 *
 * @property int $id
 * @property \Cake\I18n\DateTime $created
 * @property int|null $user_id
 * @property string|null $username
 * @property string $action
 * @property string $source
 * @property string|null $entity_id
 * @property string|null $entity_label
 * @property array<string, mixed>|null $changes
 * @property string|null $ip
 * @property string|null $method
 * @property string|null $url
 * @property string|null $request_id
 * @property \App\Model\Entity\User|null $user
 */
class AuditLog extends Entity
{
    public const ACTION_CREATE = 'create';
    public const ACTION_UPDATE = 'update';
    public const ACTION_DELETE = 'delete';
    public const ACTION_BULK_UPDATE = 'bulk_update';
    public const ACTION_BULK_DELETE = 'bulk_delete';
    public const ACTION_LOGIN = 'login';
    public const ACTION_LOGIN_FAILED = 'login_failed';
    public const ACTION_LOGOUT = 'logout';
    public const ACTION_PURGE = 'purge';

    /**
     * Key of `changes` that holds what a bulk change did instead of one field.
     */
    public const BULK_KEY = '_bulk';

    /**
     * Nothing is mass-assignable: the log is written field by field.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [
        '*' => false,
    ];

    /**
     * The field changes, without the bulk summary.
     *
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public function fieldChanges(): array
    {
        $changes = (array)($this->changes ?? []);
        unset($changes[self::BULK_KEY]);

        return array_filter($changes, 'is_array');
    }

    /**
     * What a bulk change did (rows, fields, conditions), when it was one.
     *
     * @return array<string, mixed>|null
     */
    public function bulk(): ?array
    {
        $bulk = $this->changes[self::BULK_KEY] ?? null;

        return is_array($bulk) ? $bulk : null;
    }
}
