<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Cake\ORM\Entity;

/**
 * A title a member acquired, as the site saw it.
 *
 * @property int $id
 * @property int $member_id
 * @property int $title_id
 * @property \Cake\I18n\DateTime $acquired_at
 * @property \Cake\I18n\DateTime|null $expires_at
 * @property \Cake\I18n\DateTime|null $created When the site first saw it
 *
 * @property \App\Model\Entity\Member $member
 * @property \App\Model\Entity\GameTitle|null $game_title
 */
class MemberTitle extends Entity
{
    /**
     * @var array<string, bool>
     */
    protected array $_accessible = [
        'member_id' => true,
        'title_id' => true,
        'acquired_at' => true,
        'expires_at' => true,
    ];
}
