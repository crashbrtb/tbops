<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Entity\GameTitle;
use App\Model\Entity\Member;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Throwable;

/**
 * The players' titles (Senator, Flame Keeper, Secutor...).
 *
 * The collector's members module sends them with the clan's Members list
 * (POST /api/v1/members), as each member's profile in the game has them:
 *
 * - `titles`: what each title is, `[{id, key, name, names: {locale: name}, icon,
 *   duration, in_history}]` - the icon is the name of an image the collector sent
 *   to /game-images first;
 * - each member's `titles`, `[{id, acquired_at}]`, the titles held now, and
 *   `title_history`, `[{id, count}]`, how many times the game says the member
 *   obtained each title.
 *
 * record() keeps the latest reading on each member and adds every title acquired
 * that the site had not seen to member_titles: the dated history the site builds
 * from then on. A list from a collector that does not read titles (no
 * `with_titles`) leaves them as they were.
 *
 * The pages show the titles next to the player's name through the PlayerTitles
 * helper, which asks display() once a request.
 */
class PlayerTitleService
{
    use LocatorAwareTrait;

    /** More titles than this on one player is not a profile. */
    private const MAX_TITLES = 100;

    /**
     * @var array{byId: array<int, list<array<string, mixed>>>, byName: array<string, list<array<string, mixed>>>, byGameId: array<int, list<array<string, mixed>>>}|null
     */
    private static ?array $display = null;

    /**
     * Keep the titles of a Members list.
     *
     * @param array<string, mixed> $data The list as the collector sent it.
     * @param \Cake\I18n\DateTime $readAt When the list was read from the game.
     * @return array{members_with_titles: int, acquired: int, catalogue: int}|null Null when the list carries no titles.
     */
    public function record(array $data, DateTime $readAt): ?array
    {
        if (empty($data['with_titles'])) {
            return null;
        }
        $summary = ['members_with_titles' => 0, 'acquired' => 0, 'catalogue' => 0];
        $catalogue = $this->recordCatalogue(is_array($data['titles'] ?? null) ? $data['titles'] : []);
        $summary['catalogue'] = count($catalogue);
        $durations = $this->fetchTable('GameTitles')->find()->select(['title_id', 'duration'])
            ->disableHydration()->all()->combine('title_id', 'duration')->toArray();

        $members = $this->fetchTable('Members');
        $log = $this->fetchTable('MemberTitles');
        $rows = is_array($data['members'] ?? null) ? $data['members'] : [];
        $byGameId = [];
        foreach ($rows as $row) {
            $id = is_array($row) ? $this->whole($row['player_id'] ?? null) : null;
            if ($id !== null) {
                $byGameId[$id] = $row;
            }
        }
        if ($byGameId === []) {
            return $summary;
        }

        $members->getConnection()->transactional(function () use ($members, $log, $byGameId, $readAt, $durations, &$summary): void {
            $found = $members->find()->where(['game_player_id IN' => array_keys($byGameId)])->all();
            foreach ($found as $member) {
                /** @var \App\Model\Entity\Member $member */
                if ($member->titles_read_at !== null && $member->titles_read_at->greaterThan($readAt)) {
                    continue;
                }
                $row = $byGameId[(int)$member->game_player_id];
                $held = $this->held(is_array($row['titles'] ?? null) ? $row['titles'] : [], $durations);
                $history = $this->history(is_array($row['title_history'] ?? null) ? $row['title_history'] : []);

                $member->set('titles', $held, ['guard' => false]);
                $member->set('title_history', $history, ['guard' => false]);
                $member->set('titles_read_at', $readAt, ['guard' => false]);
                $members->saveOrFail($member);
                if ($held !== []) {
                    $summary['members_with_titles']++;
                }

                foreach ($held as $title) {
                    if ($title['acquired_at'] === null) {
                        continue;
                    }
                    $acquired = new DateTime($title['acquired_at']);
                    $seen = $log->exists([
                        'member_id' => $member->id, 'title_id' => $title['id'], 'acquired_at' => $acquired,
                    ]);
                    if (!$seen) {
                        $log->saveOrFail($log->newEntity([
                            'member_id' => $member->id,
                            'title_id' => $title['id'],
                            'acquired_at' => $acquired,
                            'expires_at' => $title['expires_at'] !== null ? new DateTime($title['expires_at']) : null,
                        ]));
                        $summary['acquired']++;
                    }
                }
            }
        });
        self::$display = null;

        return $summary;
    }

    /**
     * Keep what each title is.
     *
     * @param array<mixed> $titles `[{id, key, name, names, icon, duration, in_history}]`.
     * @return list<int> The ids kept.
     */
    private function recordCatalogue(array $titles): array
    {
        $table = $this->fetchTable('GameTitles');
        $kept = [];
        foreach (array_slice($titles, 0, 1000) as $title) {
            $id = is_array($title) ? $this->whole($title['id'] ?? null) : null;
            if ($id === null || $id < 1) {
                continue;
            }
            $names = [];
            foreach ((array)($title['names'] ?? []) as $locale => $name) {
                if (is_string($locale) && preg_match('/^[A-Za-z]{2}(_[A-Za-z]{2})?$/', $locale) && is_string($name) && trim($name) !== '') {
                    $names[$locale] = mb_substr(trim($name), 0, 120);
                }
            }
            $text = fn ($v, int $max): string => is_string($v) ? mb_substr(trim($v), 0, $max) : '';
            $icon = $text($title['icon'] ?? null, 120);
            $entity = $table->find()->where(['title_id' => $id])->first() ?? $table->newEmptyEntity();
            $entity->set('title_id', $id, ['guard' => false]);
            $table->patchEntity($entity, [
                'code' => $text($title['key'] ?? null, 120),
                'name' => $text($title['name'] ?? null, 120) ?: ($names['en_US'] ?? ''),
                'names' => $names,
                // An icon the collector could not send keeps the one the site had.
                'icon' => preg_match('/^[A-Za-z0-9_.-]{1,120}$/', $icon) ? $icon : $entity->get('icon'),
                'duration' => max(0, (int)$this->whole($title['duration'] ?? 0)),
                'in_history' => !array_key_exists('in_history', $title) || (bool)$title['in_history'],
            ]);
            $table->saveOrFail($entity);
            $kept[] = $id;
        }

        return $kept;
    }

    /**
     * The titles a member holds, each with when it ends (when the game says how long it lasts).
     *
     * @param array<mixed> $titles `[{id, acquired_at}]`.
     * @param array<int, int> $durations Title id => seconds.
     * @return list<array{id: int, acquired_at: string|null, expires_at: string|null}>
     */
    private function held(array $titles, array $durations): array
    {
        $out = [];
        foreach (array_slice($titles, 0, self::MAX_TITLES) as $title) {
            $id = is_array($title) ? $this->whole($title['id'] ?? null) : null;
            if ($id === null || $id < 1) {
                continue;
            }
            $acquired = null;
            try {
                if (is_string($title['acquired_at'] ?? null) && $title['acquired_at'] !== '') {
                    $acquired = new DateTime($title['acquired_at']);
                }
            } catch (Throwable) {
                $acquired = null;
            }
            $duration = (int)($durations[$id] ?? 0);
            $out[] = [
                'id' => $id,
                'acquired_at' => $acquired?->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z'),
                'expires_at' => $acquired !== null && $duration > 0
                    ? $acquired->addSeconds($duration)->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z')
                    : null,
            ];
        }

        return $out;
    }

    /**
     * @param array<mixed> $history `[{id, count}]`.
     * @return list<array{id: int, count: int}>
     */
    private function history(array $history): array
    {
        $out = [];
        foreach (array_slice($history, 0, 1000) as $entry) {
            $id = is_array($entry) ? $this->whole($entry['id'] ?? null) : null;
            $count = is_array($entry) ? $this->whole($entry['count'] ?? null) : null;
            if ($id !== null && $id > 0 && $count !== null && $count > 0) {
                $out[] = ['id' => $id, 'count' => $count];
            }
        }

        return $out;
    }

    /**
     * @param mixed $value Value.
     * @return int|null
     */
    private function whole(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d{1,19}$/', $value)) {
            return (int)$value;
        }
        if (is_float($value) && floor($value) === $value) {
            return (int)$value;
        }

        return null;
    }

    /**
     * Every title of the game the site knows, by id.
     *
     * @return array<int, \App\Model\Entity\GameTitle>
     */
    public function catalogue(): array
    {
        $out = [];
        foreach ($this->fetchTable('GameTitles')->find()->all() as $title) {
            /** @var \App\Model\Entity\GameTitle $title */
            $out[(int)$title->title_id] = $title;
        }

        return $out;
    }

    /**
     * The titles a member holds now: those of the last reading that have not ended.
     *
     * @param \App\Model\Entity\Member $member Member.
     * @param array<int, \App\Model\Entity\GameTitle> $catalogue From catalogue().
     * @param \Cake\I18n\DateTime|null $now Now.
     * @return list<array{id: int, name: string, icon: string|null, acquired_at: \Cake\I18n\DateTime|null, expires_at: \Cake\I18n\DateTime|null}>
     */
    public function current(Member $member, array $catalogue, ?DateTime $now = null): array
    {
        $now = $now ?? DateTime::now();
        $out = [];
        foreach ((array)$member->titles as $title) {
            $expires = !empty($title['expires_at']) ? new DateTime($title['expires_at']) : null;
            if ($expires !== null && $expires->lessThan($now)) {
                continue;
            }
            $out[] = $this->describe((int)$title['id'], $catalogue) + [
                'acquired_at' => !empty($title['acquired_at']) ? new DateTime($title['acquired_at']) : null,
                'expires_at' => $expires,
            ];
        }

        return $out;
    }

    /**
     * The game's history of a member's titles, most obtained first; the titles the
     * game leaves out of its history are left out here too.
     *
     * @param \App\Model\Entity\Member $member Member.
     * @param array<int, \App\Model\Entity\GameTitle> $catalogue From catalogue().
     * @return list<array{id: int, name: string, icon: string|null, count: int}>
     */
    public function gameHistory(Member $member, array $catalogue): array
    {
        $out = [];
        foreach ((array)$member->title_history as $entry) {
            $id = (int)$entry['id'];
            if (isset($catalogue[$id]) && !$catalogue[$id]->in_history) {
                continue;
            }
            $out[] = $this->describe($id, $catalogue) + ['count' => (int)$entry['count']];
        }
        usort($out, fn (array $a, array $b): int => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);

        return $out;
    }

    /**
     * @param int $id Title id.
     * @param array<int, \App\Model\Entity\GameTitle> $catalogue From catalogue().
     * @return array{id: int, name: string, icon: string|null}
     */
    public function describe(int $id, array $catalogue): array
    {
        $title = $catalogue[$id] ?? null;

        return [
            'id' => $id,
            'name' => $title instanceof GameTitle ? $title->localName() : __('Title {0}', $id),
            'icon' => $title?->icon,
        ];
    }

    /**
     * The current titles of every member, by member id and by player name (lower
     * case), computed once a request: the lists show them next to each name.
     *
     * @return array{byId: array<int, list<array<string, mixed>>>, byName: array<string, list<array<string, mixed>>>, byGameId: array<int, list<array<string, mixed>>>}
     */
    public function display(): array
    {
        if (self::$display !== null) {
            return self::$display;
        }
        $byId = [];
        $byName = [];
        $byGameId = [];
        try {
            $catalogue = $this->catalogue();
            $members = $this->fetchTable('Members')->find()
                ->select(['id', 'player', 'game_player_id', 'active', 'titles', 'titles_read_at'])
                ->where(['titles IS NOT' => null])
                ->all();
            foreach ($members as $member) {
                /** @var \App\Model\Entity\Member $member */
                $titles = $this->current($member, $catalogue);
                if ($titles === []) {
                    continue;
                }
                $byId[(int)$member->id] = $titles;
                if ($member->game_player_id !== null) {
                    $byGameId[(int)$member->game_player_id] = $titles;
                }
                $key = mb_strtolower(trim((string)$member->player));
                // Two members with one name (one inactive): the active one's titles.
                if (!isset($byName[$key]) || (int)$member->active === 1) {
                    $byName[$key] = $titles;
                }
            }
        } catch (Throwable) {
            // A site whose database is not migrated yet shows the names alone.
        }

        return self::$display = ['byId' => $byId, 'byName' => $byName, 'byGameId' => $byGameId];
    }

    /**
     * Forget what display() computed (tests, a second list in the same request).
     *
     * @return void
     */
    public static function reset(): void
    {
        self::$display = null;
    }
}
