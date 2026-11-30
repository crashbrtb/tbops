<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Entity\Event;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;

/**
 * Who was a member of the clan while an event ran, so a clan event lists every
 * one of them and not only those who scored.
 *
 * The clan's membership over time comes from member_power_snapshots: each time
 * the game's list of the clan is applied (the collector's Members list or a
 * tournament ranking), every member in it gets a reading for that day. So:
 *
 * - a member read on any day of the event was in the clan during it, which
 *   takes in those who joined or left halfway through;
 * - when no list was read during the event, the last one read up to
 *   MAX_LIST_AGE_DAYS before it stands for the clan;
 * - while the event runs, whoever is an active member now is in it too (they
 *   may have joined after the last list);
 * - with no list at all (the roster is not kept from the game), the active
 *   members who were already registered when the event ended.
 *
 * `joined`: not in the last whole list read before the event (at most
 * MAX_LIST_AGE_DAYS before it). `left`: not in the last whole list read up to
 * its end (while it runs: no longer an active member). A whole list is a day
 * with most of the clan in it: an old tournament may hold only a handful.
 */
class EventRosterService
{
    use LocatorAwareTrait;

    /**
     * How many days before the event the list it is compared with may have been
     * read, to tell who joined during it.
     */
    public const MAX_LIST_AGE_DAYS = 3;

    /**
     * The members of the clan during the event.
     *
     * @param \App\Model\Entity\Event $event Event.
     * @return array<int, array{id: int, player: string, joined: bool, left: bool}> Member id => member.
     */
    public function membersDuring(Event $event): array
    {
        if ($event->starts_at === null || $event->ends_at === null || $event->starts_at->greaterThan(DateTime::now())) {
            return [];
        }
        $tz = (string)date_default_timezone_get();
        $firstDay = $event->starts_at->setTimezone($tz)->format('Y-m-d');
        $lastDay = $event->ends_at->setTimezone($tz)->format('Y-m-d');
        $running = $event->is_running;

        $members = [];
        foreach ($this->fetchTable('Members')->find()
            ->select(['id', 'player', 'active', 'created_at'])
            ->disableHydration()->all() as $row) {
            $members[(int)$row['id']] = $row;
        }

        $snapshots = $this->fetchTable('MemberPowerSnapshots');
        // Who joined or left is judged against whole lists of the clan only: a
        // day read from an old tournament may hold a handful of players.
        $whole = $this->wholeClanDays();
        $beforeDay = null;
        foreach ($whole as $day) {
            if ($day < $firstDay) {
                $beforeDay = $day;
            }
        }
        // A list read long before the event says little about who joined during it.
        $oldest = $event->starts_at->setTimezone($tz)->subDays(self::MAX_LIST_AGE_DAYS)->format('Y-m-d');
        $beforeDay = $beforeDay !== null && $beforeDay >= $oldest ? $beforeDay : null;
        $inside = $snapshots->find()
            ->select(['member_id', 'snapshot_date'])
            ->where(['snapshot_date >=' => $firstDay, 'snapshot_date <=' => $lastDay])
            ->disableHydration()->all()->toList();

        if ($beforeDay === null && $inside === []) {
            return $this->fallback($event, $members);
        }

        $daysOf = [];
        $lastRead = null;
        foreach ($inside as $row) {
            $day = self::day($row['snapshot_date']);
            $daysOf[(int)$row['member_id']][$day] = true;
            if (isset($whole[$day]) && ($lastRead === null || $day > $lastRead)) {
                $lastRead = $day;
            }
        }

        $atStart = [];
        if ($beforeDay !== null) {
            foreach ($snapshots->find()->select(['member_id'])->where(['snapshot_date' => $beforeDay])
                ->disableHydration()->all() as $row) {
                $atStart[(int)$row['member_id']] = true;
            }
        }
        $atEnd = [];
        if ($lastRead !== null) {
            foreach ($daysOf as $id => $days) {
                if (isset($days[$lastRead])) {
                    $atEnd[$id] = true;
                }
            }
        }

        // Read during the event, or - with nothing read during it - the clan as last read before it.
        $ids = $inside !== [] ? array_keys($daysOf) : array_keys($atStart);
        if ($running) {
            foreach ($members as $id => $row) {
                if ((int)$row['active'] === 1) {
                    $ids[] = $id;
                }
            }
        }

        $out = [];
        foreach (array_unique($ids) as $id) {
            if (!isset($members[$id])) {
                continue;
            }
            $left = $running
                ? (int)$members[$id]['active'] !== 1
                : $lastRead !== null && !isset($atEnd[$id]);
            $out[$id] = [
                'id' => $id,
                'player' => (string)$members[$id]['player'],
                'joined' => $beforeDay !== null && !isset($atStart[$id]),
                'left' => $left,
            ];
        }

        return $out;
    }

    /**
     * Without any list of the clan: the active members already registered when
     * the event ended.
     *
     * @param \App\Model\Entity\Event $event Event.
     * @param array<int, array<string, mixed>> $members All members.
     * @return array<int, array{id: int, player: string, joined: bool, left: bool}>
     */
    private function fallback(Event $event, array $members): array
    {
        $out = [];
        foreach ($members as $id => $row) {
            $created = $row['created_at'] ?? null;
            if ((int)$row['active'] !== 1 || ($created instanceof \DateTimeInterface && $created > $event->ends_at)) {
                continue;
            }
            $out[$id] = [
                'id' => $id,
                'player' => (string)$row['player'],
                'joined' => $created instanceof \DateTimeInterface && $created > $event->starts_at,
                'left' => false,
            ];
        }

        return $out;
    }

    /**
     * The days a whole list of the clan was read: those with at least
     * MemberPowerHistoryService::WHOLE_CLAN_SHARE of the most members any day has.
     *
     * @return array<string, string> Y-m-d => Y-m-d, oldest first.
     */
    private function wholeClanDays(): array
    {
        $counts = [];
        foreach ($this->fetchTable('MemberPowerSnapshots')->find()
            ->select(['day' => 'snapshot_date', 'players' => 'COUNT(*)'])
            ->groupBy(['snapshot_date'])
            ->orderBy(['snapshot_date' => 'ASC'])
            ->disableHydration()->all() as $row) {
            $day = self::day($row['day']);
            $counts[$day] = (int)$row['players'];
        }
        $most = $counts !== [] ? max($counts) : 0;
        $days = [];
        foreach ($counts as $day => $players) {
            if ($players >= $most * MemberPowerHistoryService::WHOLE_CLAN_SHARE) {
                $days[$day] = $day;
            }
        }

        return $days;
    }

    /**
     * A snapshot day as Y-m-d, whatever the driver hands back (a Date is not a
     * DateTimeInterface).
     *
     * @param mixed $value Date, DateTime or string.
     * @return string
     */
    private static function day(mixed $value): string
    {
        if ($value instanceof \Cake\Chronos\ChronosDate || $value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return substr((string)$value, 0, 10);
    }
}
