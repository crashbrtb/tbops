<?php
declare(strict_types=1);

use Migrations\AbstractMigration;

/**
 * Some tournaments come only with the game's world top (a list cut at 1000
 * players), not with every clan member: the uploader sends `top_only` with the
 * size of that list, and the event keeps it so its pages can say that whoever
 * is not in it counts with 0 points.
 */
class AddRankingTop extends AbstractMigration
{
    /**
     * Up Method.
     *
     * @return void
     */
    public function up(): void
    {
        $this->table('events')
            ->addColumn('ranking_top', 'integer', ['default' => null, 'null' => true, 'signed' => false])
            ->update();
    }

    /**
     * Down Method.
     *
     * @return void
     */
    public function down(): void
    {
        $this->table('events')->removeColumn('ranking_top')->update();
    }
}
