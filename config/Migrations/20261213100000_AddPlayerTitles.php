<?php
declare(strict_types=1);

use Migrations\AbstractMigration;

/**
 * The players' titles (Senator, Flame Keeper, Secutor...), as the collector reads
 * them from each member's profile in the game.
 *
 * - game_titles: what each title of the game is - its name in every language of
 *   the site, its icon (a game_images name), how long it lasts.
 * - members.titles: the titles the member held at the last reading (JSON list of
 *   id, acquired_at, expires_at); members.title_history: how many times the member
 *   obtained each title, as the game counts it (JSON list of id, count);
 *   members.titles_read_at: when that reading was made.
 * - member_titles: every title the site saw a member acquire, with its date: the
 *   history the site keeps from the first reading on.
 *
 * Column comments carry no commas or semicolons (see CreateEventImports).
 */
class AddPlayerTitles extends AbstractMigration
{
    /**
     * Up Method.
     *
     * @return void
     */
    public function up(): void
    {
        if (!$this->hasTable('game_titles')) {
            $this->table('game_titles', ['id' => false, 'primary_key' => ['title_id']])
                ->addColumn('title_id', 'integer', ['null' => false, 'signed' => false, 'comment' => 'Id of the title in the game'])
                ->addColumn('code', 'string', ['limit' => 120, 'null' => false, 'default' => '', 'comment' => 'Code name in the game'])
                ->addColumn('name', 'string', ['limit' => 120, 'null' => false, 'default' => '', 'comment' => 'Name in English'])
                ->addColumn('names', 'text', ['null' => true, 'default' => null, 'comment' => 'JSON: locale to name'])
                ->addColumn('icon', 'string', ['limit' => 120, 'null' => true, 'default' => null, 'comment' => 'Name of the image in game_images'])
                ->addColumn('duration', 'integer', ['null' => false, 'default' => 0, 'signed' => false, 'comment' => 'Seconds it lasts once acquired - 0 until taken away'])
                ->addColumn('in_history', 'boolean', ['null' => false, 'default' => true, 'comment' => 'Whether the game shows it in the history of titles'])
                ->addColumn('modified', 'datetime', ['null' => true, 'default' => null])
                ->create();
        }

        $members = $this->table('members');
        if (!$members->hasColumn('titles')) {
            $members
                ->addColumn('titles', 'text', ['null' => true, 'default' => null, 'comment' => 'JSON: titles held at the last reading'])
                ->addColumn('title_history', 'text', ['null' => true, 'default' => null, 'comment' => 'JSON: times each title was obtained'])
                ->addColumn('titles_read_at', 'datetime', ['null' => true, 'default' => null])
                ->update();
        }

        if (!$this->hasTable('member_titles')) {
            $this->table('member_titles')
                ->addColumn('member_id', 'integer', ['null' => false])
                ->addColumn('title_id', 'integer', ['null' => false, 'signed' => false])
                ->addColumn('acquired_at', 'datetime', ['null' => false])
                ->addColumn('expires_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('created', 'datetime', ['null' => true, 'default' => null, 'comment' => 'When the site first saw it'])
                ->addIndex(['member_id', 'title_id', 'acquired_at'], ['unique' => true, 'name' => 'member_title_acquired'])
                ->addIndex(['title_id'])
                ->addForeignKey('member_id', 'members', 'id', ['delete' => 'CASCADE', 'update' => 'CASCADE', 'constraint' => 'fk_member_titles_members'])
                ->create();
        }
    }

    /**
     * Down Method.
     *
     * @return void
     */
    public function down(): void
    {
        if ($this->hasTable('member_titles')) {
            $this->table('member_titles')->drop()->save();
        }
        $members = $this->table('members');
        if ($members->hasColumn('titles')) {
            $members->removeColumn('titles')->removeColumn('title_history')->removeColumn('titles_read_at')->update();
        }
        if ($this->hasTable('game_titles')) {
            $this->table('game_titles')->drop()->save();
        }
    }
}
