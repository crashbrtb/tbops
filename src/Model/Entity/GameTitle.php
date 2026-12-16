<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Cake\I18n\I18n;
use Cake\ORM\Entity;

/**
 * A title of the game.
 *
 * @property int $title_id
 * @property string $code
 * @property string $name Name in English
 * @property array<string, string>|null $names Locale => name
 * @property string|null $icon Name of the image in game_images
 * @property int $duration Seconds it lasts once acquired; 0 until the game takes it away
 * @property bool $in_history
 * @property \Cake\I18n\DateTime|null $modified
 */
class GameTitle extends Entity
{
    /**
     * @var array<string, bool>
     */
    protected array $_accessible = [
        'code' => true,
        'name' => true,
        'names' => true,
        'icon' => true,
        'duration' => true,
        'in_history' => true,
    ];

    /**
     * The name in the site's current language, English when the game has none in it.
     *
     * @param string|null $locale Locale (pt_BR); the current one when null.
     * @return string
     */
    public function localName(?string $locale = null): string
    {
        $locale = $locale ?? I18n::getLocale();
        $names = (array)$this->names;
        foreach ([$locale, substr($locale, 0, 2)] as $wanted) {
            foreach ($names as $code => $name) {
                if (strcasecmp((string)$code, $wanted) === 0 || stripos((string)$code, $wanted . '_') === 0) {
                    if ((string)$name !== '') {
                        return (string)$name;
                    }
                }
            }
        }

        return (string)($this->name ?: ($names['en_US'] ?? __('Title {0}', $this->title_id)));
    }
}
