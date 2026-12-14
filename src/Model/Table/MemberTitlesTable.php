<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

/**
 * MemberTitles Model: every title the site saw a member acquire, with its date.
 */
class MemberTitlesTable extends Table
{
    /**
     * @param array<string, mixed> $config The configuration for the Table.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('member_titles');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp', ['events' => ['Model.beforeSave' => ['created' => 'new']]]);

        $this->belongsTo('Members', ['foreignKey' => 'member_id', 'joinType' => 'INNER']);
        $this->belongsTo('GameTitles', ['foreignKey' => 'title_id', 'bindingKey' => 'title_id']);
    }
}
