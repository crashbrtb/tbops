<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

/**
 * GameTitles Model: what each title of the game is (name in every language of the
 * site, icon, duration), as the collector read it from the game's static data.
 */
class GameTitlesTable extends Table
{
    /**
     * @param array<string, mixed> $config The configuration for the Table.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('game_titles');
        $this->setDisplayField('name');
        $this->setPrimaryKey('title_id');
        $this->getSchema()->setColumnType('names', 'json');
        $this->addBehavior('Timestamp');
    }
}
