<?php
declare(strict_types=1);

use Migrations\AbstractMigration;

/**
 * The audit log: who changed what on the site, and when.
 *
 * - audit_logs: one row per record created, changed or deleted by a signed-in
 *   user through the site (and per login / logout). Written by
 *   App\Event\AuditLogListener; never updated nor deleted, except by the daily
 *   maintenance once a row is older than the retention.
 * - config.audit_log_retention_days: how many days the rows are kept (60).
 *
 * The user name is copied into the row so the record survives the user being
 * deleted: there is no foreign key on user_id on purpose.
 *
 * Indexed varchars stay at 191 characters and the table is utf8mb4 (see
 * ConvertTablesToUtf8mb4). Column comments carry no commas or semicolons.
 */
class CreateAuditLogs extends AbstractMigration
{
    /**
     * Up Method.
     *
     * @return void
     */
    public function up(): void
    {
        if (!$this->hasTable('audit_logs')) {
            $this->table('audit_logs', ['encoding' => 'utf8mb4', 'collation' => 'utf8mb4_general_ci'])
                ->addColumn('created', 'datetime', ['null' => false, 'comment' => 'When it happened (UTC)'])
                ->addColumn('user_id', 'integer', ['null' => true, 'default' => null, 'comment' => 'Who did it - null for the system'])
                ->addColumn('username', 'string', ['limit' => 191, 'null' => true, 'default' => null, 'comment' => 'Name of the user at the time'])
                ->addColumn('action', 'string', ['limit' => 20, 'null' => false, 'comment' => 'create - update - delete - login...'])
                ->addColumn('source', 'string', ['limit' => 100, 'null' => false, 'default' => '', 'comment' => 'Table or area that changed'])
                ->addColumn('entity_id', 'string', ['limit' => 64, 'null' => true, 'default' => null, 'comment' => 'Primary key of the record'])
                ->addColumn('entity_label', 'string', ['limit' => 191, 'null' => true, 'default' => null, 'comment' => 'Name of the record at the time'])
                ->addColumn('changes', 'text', ['limit' => 16777215, 'null' => true, 'default' => null, 'comment' => 'JSON: field to old and new value'])
                ->addColumn('ip', 'string', ['limit' => 45, 'null' => true, 'default' => null])
                ->addColumn('method', 'string', ['limit' => 10, 'null' => true, 'default' => null])
                ->addColumn('url', 'string', ['limit' => 255, 'null' => true, 'default' => null, 'comment' => 'Page that made the change'])
                ->addColumn('request_id', 'string', ['limit' => 36, 'null' => true, 'default' => null, 'comment' => 'Groups the rows of one request'])
                ->addIndex(['created'])
                ->addIndex(['user_id', 'created'])
                ->addIndex(['source', 'entity_id'])
                ->addIndex(['action'])
                ->addIndex(['request_id'])
                ->create();
        }

        $row = $this->fetchRow("SELECT id FROM config WHERE param = 'audit_log_retention_days'");
        if (!$row) {
            $this->execute(
                "INSERT INTO config (param, value, description) VALUES ('audit_log_retention_days', '60', "
                . "'Days the audit log (Admin > System > Audit Log) is kept. 0 keeps it forever - otherwise at least 30 days.')"
            );
        }
    }

    /**
     * Down Method.
     *
     * @return void
     */
    public function down(): void
    {
        $this->execute("DELETE FROM config WHERE param = 'audit_log_retention_days'");
        if ($this->hasTable('audit_logs')) {
            $this->table('audit_logs')->drop()->save();
        }
    }
}
