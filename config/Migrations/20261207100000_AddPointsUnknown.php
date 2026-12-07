<?php
declare(strict_types=1);

use Migrations\AbstractMigration;

/**
 * A player whose score the game did not give (outside every division or list it
 * sent) is N/D: the uploader sends their points as null. The row keeps 0 in
 * points, so goals, fines and the prize split count them as 0, and
 * points_unknown says the page must show N/D instead of the 0.
 */
class AddPointsUnknown extends AbstractMigration
{
    /**
     * Up Method.
     *
     * @return void
     */
    public function up(): void
    {
        foreach (['event_import_rows', 'event_standings'] as $table) {
            $this->table($table)
                ->addColumn('points_unknown', 'boolean', ['default' => false, 'null' => false, 'after' => 'points'])
                ->update();
        }
    }

    /**
     * Down Method.
     *
     * @return void
     */
    public function down(): void
    {
        foreach (['event_import_rows', 'event_standings'] as $table) {
            $this->table($table)->removeColumn('points_unknown')->update();
        }
    }
}
