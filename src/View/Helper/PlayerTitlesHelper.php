<?php
declare(strict_types=1);

namespace App\View\Helper;

use App\Service\PlayerTitleService;
use Cake\View\Helper;

/**
 * The small icons of the titles a player holds (Senator, Flame Keeper...), to go
 * next to their name in the lists; the title's name shows on hover.
 *
 * A player is found by member id, by game player id or by name, as each list has
 * it. A player without titles, or a site whose collector does not read them yet,
 * gets an empty string.
 *
 * @property \App\View\Helper\GameImageHelper $GameImage
 */
class PlayerTitlesHelper extends Helper
{
    /**
     * @var array<string>
     */
    protected array $helpers = ['GameImage'];

    private bool $styled = false;

    /**
     * @param string|null $player Player name as the list shows it.
     * @return string
     */
    public function forName(?string $player): string
    {
        if ($player === null || trim($player) === '') {
            return '';
        }

        return $this->render((new PlayerTitleService())->display()['byName'][mb_strtolower(trim($player))] ?? []);
    }

    /**
     * @param int|null $memberId Member id.
     * @return string
     */
    public function forMember(?int $memberId): string
    {
        return $memberId === null ? '' : $this->render((new PlayerTitleService())->display()['byId'][$memberId] ?? []);
    }

    /**
     * @param int|string|null $gamePlayerId The player's id in the game.
     * @return string
     */
    public function forGameId(int|string|null $gamePlayerId): string
    {
        if ($gamePlayerId === null || $gamePlayerId === '') {
            return '';
        }

        return $this->render((new PlayerTitleService())->display()['byGameId'][(int)$gamePlayerId] ?? []);
    }

    /**
     * The icons of some titles.
     *
     * @param list<array<string, mixed>> $titles `[{name, icon}]`.
     * @param string $class Extra class of the group.
     * @return string
     */
    public function render(array $titles, string $class = ''): string
    {
        if ($titles === []) {
            return '';
        }
        $html = '';
        foreach ($titles as $title) {
            $name = h((string)$title['name']);
            $url = $this->GameImage->url($title['icon'] ?? null);
            $html .= $url !== null
                ? '<img class="player-title" src="' . h($url) . '" alt="' . $name . '" title="' . $name . '" loading="lazy">'
                : '<i class="fas fa-crown player-title player-title-none" title="' . $name . '" aria-label="' . $name . '"></i>';
        }

        return $this->style() . '<span class="player-titles' . ($class !== '' ? ' ' . h($class) : '') . '">' . $html . '</span>';
    }

    /**
     * The rules of the icons, once a page.
     *
     * @return string
     */
    private function style(): string
    {
        if ($this->styled) {
            return '';
        }
        $this->styled = true;

        return '<style>'
            . '.player-titles{display:inline-flex;align-items:center;gap:2px;margin-left:.3rem;vertical-align:middle;white-space:nowrap}'
            . '.player-title{width:18px;height:18px;object-fit:contain;cursor:help;flex:0 0 auto}'
            . 'i.player-title-none{width:auto;height:auto;font-size:.8rem;color:#b8860b}'
            . '.player-titles.player-titles-lg .player-title{width:28px;height:28px}'
            . '</style>';
    }
}
