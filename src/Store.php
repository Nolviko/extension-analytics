<?php

declare(strict_types=1);

namespace NolvikoExt\Analytics;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Throwable;

/**
 * The statistics tables (2026-11-26). A page view is one INSERT into `views` (append only: no counter row that
 * every view updates). On the first view of a new day the finished days are rolled up into small daily tables and
 * their views deleted, so `views` holds about one day. Reports read the daily tables plus today's views. Extension
 * tables have no indexes, so every list is bounded. SQL is portable (MySQL, MariaDB, PostgreSQL).
 *
 * 1.1.0 (2026-11-27): views carry the second of the day, so each visitor's first page of the day is known (entry
 * pages); visitors per hour are counted on their own (never added up from the day); `hits` of 1.0.0 is still
 * rolled up, so an update loses nothing.
 */
final class Store
{
    private const PAGES_PER_DAY = 500;

    private const REFERRERS_PER_DAY = 200;

    private const ENTRIES_PER_DAY = 200;

    private const HUMAN = 'kind <> 2';

    private const DAILY = ['days', 'hours', 'hour_visitors', 'pages', 'entries', 'referrers', 'bots'];

    /** A thread address: `/threads/{slug}.{id}/`, before core ADR-043 `/threads/{slug}-{id}`. */
    public const THREAD_PATH = '~^/threads/[^/]*[.-]([1-9][0-9]{0,17})/?$~D';

    /** @param array<string, string> $tables Local name => real table name. */
    public function __construct(private readonly Connection $db, private readonly array $tables)
    {
    }

    /** @param array<string, int|string> $row Tracker::row() */
    public function record(array $row): void
    {
        $this->db->insert($this->tables['views'], $row, [
            'day' => ParameterType::INTEGER, 'hour' => ParameterType::INTEGER, 'sec' => ParameterType::INTEGER,
            'kind' => ParameterType::INTEGER, 'device' => ParameterType::INTEGER,
        ]);
    }

    /**
     * Rolls up every finished day (before `$today`) still in `views` (or the 1.0.0 `hits`), then drops daily rows
     * older than the retention. Each day is replaced as a whole inside one transaction, so a repeated roll-up
     * never counts twice.
     */
    /**
     * 1.1.1 (2026-11-27): moves every row 1.0.0 left in `hits` into `views` at once, so the report shows them
     * the same day (1.1.0 read `hits` only when rolling up a finished day, so after an update the views recorded
     * earlier that day looked lost). The rows get no time of day, so they never count as entry pages. Cheap when
     * `hits` is empty; safe to repeat.
     */
    public function absorbLegacy(): void
    {
        $hits = $this->tables['hits'];
        if ($this->db->fetchOne('SELECT 1 FROM ' . $hits . ' LIMIT 1') === false) {
            return;
        }
        $this->db->transactional(function () use ($hits): void {
            $this->db->executeStatement(
                'INSERT INTO ' . $this->tables['views'] . ' (day, hour, sec, path, title, referrer, visitor, kind,'
                    . ' device, bot) SELECT day, hour, 86400, path, title, referrer, visitor, kind, device, bot FROM '
                    . $hits,
            );
            $this->db->executeStatement('DELETE FROM ' . $hits);
        });
    }

    public function rollUp(int $today, int $retentionDays): void
    {
        $this->absorbLegacy();
        foreach (['hits', 'views'] as $source) {
            $days = array_map('intval', $this->db->fetchFirstColumn(
                'SELECT day FROM ' . $this->tables[$source] . ' WHERE day < ? GROUP BY day ORDER BY day',
                [$today],
                [ParameterType::INTEGER],
            ));
            foreach (array_slice($days, 0, 60) as $day) {
                $this->db->transactional(function () use ($day, $source): void {
                    $this->rollDay($day, $source);
                });
            }
        }
        $cutoff = (int) date('Ymd', strtotime('-' . $retentionDays . ' days'));
        foreach (self::DAILY as $local) {
            $this->db->executeStatement('DELETE FROM ' . $this->tables[$local] . ' WHERE day < ?', [$cutoff], [
                ParameterType::INTEGER,
            ]);
        }
    }

    private function rollDay(int $day, string $source): void
    {
        // A day found in both tables (the update day) is summed from both: the 1.0.0 rows are added to the
        // `views` table first, without a time of day (they never start a visit).
        if ($source === 'hits') {
            $this->db->executeStatement(
                'INSERT INTO ' . $this->tables['views'] . ' (day, hour, sec, path, title, referrer, visitor, kind,'
                    . ' device, bot) SELECT day, hour, 86400, path, title, referrer, visitor, kind, device, bot FROM '
                    . $this->tables['hits'] . ' WHERE day = ?',
                [$day],
                [ParameterType::INTEGER],
            );
            $this->db->executeStatement('DELETE FROM ' . $this->tables['hits'] . ' WHERE day = ?', [$day], [
                ParameterType::INTEGER,
            ]);
        }
        $views = $this->tables['views'];
        foreach (self::DAILY as $local) {
            $this->db->executeStatement('DELETE FROM ' . $this->tables[$local] . ' WHERE day = ?', [$day], [
                ParameterType::INTEGER,
            ]);
        }
        $this->db->insert($this->tables['days'], ['day' => $day] + $this->totals($day));
        foreach ($this->grouped('hour', $day, 24) as $row) {
            $this->db->insert($this->tables['hours'], ['day' => $day, 'hour' => (int) $row['k'],
                'views' => (int) $row['v']]);
        }
        foreach ($this->hourVisitorRows($day) as $hour => $visitors) {
            $this->db->insert($this->tables['hour_visitors'], ['day' => $day, 'hour' => $hour,
                'visitors' => $visitors]);
        }
        $pages = $this->db->fetchAllAssociative(
            'SELECT path, MAX(title) AS title, COUNT(*) AS v, COUNT(DISTINCT CASE WHEN visitor <> \'\' THEN visitor'
                . ' END) AS u FROM ' . $views . ' WHERE day = ? AND ' . self::HUMAN
                . ' GROUP BY path ORDER BY v DESC, path LIMIT ' . self::PAGES_PER_DAY,
            [$day],
            [ParameterType::INTEGER],
        );
        foreach ($pages as $row) {
            $this->db->insert($this->tables['pages'], ['day' => $day, 'path' => (string) $row['path'],
                'title' => (string) $row['title'], 'views' => (int) $row['v'], 'visitors' => (int) $row['u']]);
        }
        foreach ($this->entryRows($day, self::ENTRIES_PER_DAY) as $path => $visitors) {
            $this->db->insert($this->tables['entries'], ['day' => $day, 'path' => $path, 'visitors' => $visitors]);
        }
        foreach ($this->grouped('referrer', $day, self::REFERRERS_PER_DAY, " AND referrer <> ''") as $row) {
            $this->db->insert($this->tables['referrers'], ['day' => $day, 'host' => (string) $row['k'],
                'views' => (int) $row['v']]);
        }
        foreach ($this->grouped('bot', $day, 50, '', 'kind = 2') as $row) {
            $this->db->insert($this->tables['bots'], ['day' => $day, 'name' => (string) $row['k'],
                'views' => (int) $row['v']]);
        }
        $this->db->executeStatement('DELETE FROM ' . $views . ' WHERE day = ?', [$day], [ParameterType::INTEGER]);
    }

    /** @return array{views: int, visitors: int, member_views: int, bot_views: int, mobile_views: int,
     *     tablet_views: int, desktop_views: int} One day's totals straight from `views`. */
    public function totals(int $day): array
    {
        $row = $this->db->fetchAssociative(
            'SELECT SUM(CASE WHEN kind <> 2 THEN 1 ELSE 0 END) AS views,'
                . ' COUNT(DISTINCT CASE WHEN kind <> 2 AND visitor <> \'\' THEN visitor END) AS visitors,'
                . ' SUM(CASE WHEN kind = 1 THEN 1 ELSE 0 END) AS member_views,'
                . ' SUM(CASE WHEN kind = 2 THEN 1 ELSE 0 END) AS bot_views,'
                . ' SUM(CASE WHEN kind <> 2 AND device = 1 THEN 1 ELSE 0 END) AS mobile_views,'
                . ' SUM(CASE WHEN kind <> 2 AND device = 2 THEN 1 ELSE 0 END) AS tablet_views,'
                . ' SUM(CASE WHEN kind <> 2 AND device = 3 THEN 1 ELSE 0 END) AS desktop_views'
                . ' FROM ' . $this->tables['views'] . ' WHERE day = ?',
            [$day],
            [ParameterType::INTEGER],
        ) ?: [];

        return array_map('intval', array_merge(array_fill_keys(['views', 'visitors', 'member_views', 'bot_views',
            'mobile_views', 'tablet_views', 'desktop_views'], 0), array_filter($row, 'is_scalar')));
    }

    /** The first day with statistics (yyyymmdd), or `$today` when there is none. */
    public function firstDay(int $today): int
    {
        $first = $this->db->fetchOne('SELECT MIN(day) FROM ' . $this->tables['days']);

        return is_numeric($first) && (int) $first < $today ? (int) $first : $today;
    }

    /**
     * Daily totals from `$from` to `$to` (yyyymmdd); today comes live from `views`.
     *
     * @return array<int, array<string, int>> Day => totals.
     */
    public function series(int $from, int $to, int $today): array
    {
        $series = [];
        $rows = $this->db->fetchAllAssociative(
            'SELECT * FROM ' . $this->tables['days'] . ' WHERE day >= ? AND day <= ? ORDER BY day',
            [$from, $to],
            [ParameterType::INTEGER, ParameterType::INTEGER],
        );
        foreach ($rows as $row) {
            $day = (int) $row['day'];
            unset($row['day']);
            $series[$day] = array_map('intval', $row);
        }
        if ($today >= $from && $today <= $to) {
            $series[$today] = $this->totals($today);
        }
        ksort($series);

        return $series;
    }

    /** @return array<int, int> Hour (0-23) => views in the period. */
    public function hours(int $from, int $to, int $today): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT hour AS k, SUM(views) AS v FROM ' . $this->tables['hours']
                . ' WHERE day >= ? AND day <= ? GROUP BY hour',
            [$from, $to],
            [ParameterType::INTEGER, ParameterType::INTEGER],
        );
        if ($today >= $from && $today <= $to) {
            $rows = array_merge($rows, $this->grouped('hour', $today, 24));
        }

        return self::byHour($rows);
    }

    /**
     * Visitors per hour, each hour counted on its own. One day: that day's visitors in each hour; several days:
     * the hourly counts added up (visitor-hours).
     *
     * @return array<int, int> Hour (0-23) => visitors.
     */
    public function hourVisitors(int $from, int $to, int $today): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT hour AS k, SUM(visitors) AS v FROM ' . $this->tables['hour_visitors']
                . ' WHERE day >= ? AND day <= ? GROUP BY hour',
            [$from, $to],
            [ParameterType::INTEGER, ParameterType::INTEGER],
        );
        if ($today >= $from && $today <= $to) {
            foreach ($this->hourVisitorRows($today) as $hour => $visitors) {
                $rows[] = ['k' => $hour, 'v' => $visitors];
            }
        }

        return self::byHour($rows);
    }

    /** @return list<array{path: string, title: string, views: int}> The most viewed pages in the period. */
    public function pages(int $from, int $to, int $today, int $limit = 20): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT path, MAX(title) AS title, SUM(views) AS views FROM ' . $this->tables['pages']
                . ' WHERE day >= ? AND day <= ? GROUP BY path ORDER BY views DESC, path LIMIT ' . (4 * $limit),
            [$from, $to],
            [ParameterType::INTEGER, ParameterType::INTEGER],
        );
        if ($today >= $from && $today <= $to) {
            $rows = array_merge($rows, $this->db->fetchAllAssociative(
                'SELECT path, MAX(title) AS title, COUNT(*) AS views FROM ' . $this->tables['views']
                    . ' WHERE day = ? AND ' . self::HUMAN . ' GROUP BY path ORDER BY views DESC, path LIMIT '
                    . (4 * $limit),
                [$today],
                [ParameterType::INTEGER],
            ));
        }
        $merged = [];
        foreach ($rows as $row) {
            $path = (string) $row['path'];
            $merged[$path] = ['path' => $path, 'title' => (string) $row['title'] !== '' ? (string) $row['title']
                : ($merged[$path]['title'] ?? ''), 'views' => ($merged[$path]['views'] ?? 0) + (int) $row['views']];
        }
        usort($merged, static fn(array $a, array $b): int => $b['views'] <=> $a['views']);

        return array_slice($merged, 0, $limit);
    }

    /**
     * Entry pages: for each visitor, the first page seen that day; visitors whose first page it was.
     *
     * @return array<string, int> Path => visitors, most first.
     */
    public function entries(int $from, int $to, int $today, int $limit = 15): array
    {
        $counts = [];
        $rows = $this->db->fetchAllAssociative(
            'SELECT path AS k, SUM(visitors) AS v FROM ' . $this->tables['entries']
                . ' WHERE day >= ? AND day <= ? GROUP BY path ORDER BY v DESC LIMIT ' . (4 * $limit),
            [$from, $to],
            [ParameterType::INTEGER, ParameterType::INTEGER],
        );
        foreach ($rows as $row) {
            $counts[(string) $row['k']] = (int) $row['v'];
        }
        if ($today >= $from && $today <= $to) {
            foreach ($this->entryRows($today, 4 * $limit) as $path => $visitors) {
                $counts[$path] = ($counts[$path] ?? 0) + $visitors;
            }
        }
        arsort($counts);

        return array_slice($counts, 0, $limit, true);
    }

    /** @return array<string, int> Referring host (or bot name) => views, most first. */
    public function ranking(string $local, int $from, int $to, int $today, int $limit = 15): array
    {
        $column = $local === 'bots' ? 'name' : 'host';
        $counts = [];
        $rows = $this->db->fetchAllAssociative(
            'SELECT ' . $column . ' AS k, SUM(views) AS v FROM ' . $this->tables[$local]
                . ' WHERE day >= ? AND day <= ? GROUP BY ' . $column,
            [$from, $to],
            [ParameterType::INTEGER, ParameterType::INTEGER],
        );
        if ($today >= $from && $today <= $to) {
            $rows = array_merge($rows, $local === 'bots' ? $this->grouped('bot', $today, 50, '', 'kind = 2')
                : $this->grouped('referrer', $today, 200, " AND referrer <> ''"));
        }
        foreach ($rows as $row) {
            $counts[(string) $row['k']] = ($counts[(string) $row['k']] ?? 0) + (int) $row['v'];
        }
        arsort($counts);

        return array_slice($counts, 0, $limit, true);
    }

    /**
     * Forum activity per day from the core tables: new members, threads and replies.
     *
     * @return array<string, array<string, int>> Metric => (Y-m-d => count).
     */
    public function activity(string $since): array
    {
        $activity = [];
        $queries = [
            'members' => 'SELECT CAST(created_at AS DATE) AS d, COUNT(*) AS c FROM users WHERE created_at >= ?'
                . ' GROUP BY CAST(created_at AS DATE)',
            'threads' => 'SELECT CAST(created_at AS DATE) AS d, COUNT(*) AS c FROM threads WHERE created_at >= ?'
                . ' AND status = \'visible\' GROUP BY CAST(created_at AS DATE)',
            'posts' => 'SELECT CAST(created_at AS DATE) AS d, COUNT(*) AS c FROM posts WHERE created_at >= ?'
                . ' AND status = \'visible\' GROUP BY CAST(created_at AS DATE)',
        ];
        foreach ($queries as $metric => $sql) {
            $activity[$metric] = [];
            try {
                foreach ($this->db->fetchAllAssociative($sql, [$since]) as $row) {
                    $activity[$metric][substr((string) $row['d'], 0, 10)] = (int) $row['c'];
                }
            } catch (Throwable) {
                // A core table that differs (older schema): that metric stays empty.
            }
        }

        return $activity;
    }

    /** @return list<array{id: int, title: string, slug: string, count: int}> Threads with most replies since. */
    public function busiestThreads(string $since, int $limit = 10): array
    {
        try {
            $rows = $this->db->fetchAllAssociative(
                'SELECT p.thread_id AS id, COUNT(*) AS c FROM posts p WHERE p.created_at >= ? AND p.status ='
                    . ' \'visible\' GROUP BY p.thread_id ORDER BY c DESC LIMIT ' . $limit,
                [$since],
            );

            return $this->threadRows($rows);
        } catch (Throwable) {
            return [];
        }
    }

    /** @return list<array{id: int, title: string, slug: string, count: int}> All-time most viewed threads. */
    public function mostViewedThreads(int $limit = 10): array
    {
        try {
            $rows = $this->db->fetchAllAssociative(
                'SELECT id, view_count AS c FROM threads WHERE status = \'visible\' ORDER BY view_count DESC LIMIT '
                    . $limit,
            );

            return $this->threadRows($rows);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Most read threads in the period, from the statistics' page views of thread addresses.
     *
     * @return list<array{id: int, title: string, slug: string, count: int}>
     */
    public function mostReadThreads(int $from, int $to, int $today, int $limit = 10): array
    {
        $rows = [];
        foreach ($this->threadViews($from, $to, $today) as $id => $views) {
            $rows[] = ['id' => $id, 'c' => $views];
            if (count($rows) >= $limit) {
                break;
            }
        }
        try {
            return $this->threadRows($rows);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Forums by page views of their threads in the period (`$from` null: the threads' all-time view counts).
     *
     * @return list<array{id: int, title: string, count: int}>
     */
    public function mostReadForums(?int $from, int $to, int $today, int $limit = 10): array
    {
        try {
            if ($from === null) {
                $rows = $this->db->fetchAllAssociative(
                    'SELECT forum_id AS id, SUM(view_count) AS c FROM threads WHERE status = \'visible\''
                        . ' GROUP BY forum_id ORDER BY c DESC LIMIT ' . $limit,
                );

                return $this->forumRows($rows);
            }
            $views = $this->threadViews($from, $to, $today);
            if ($views === []) {
                return [];
            }
            $ids = array_keys($views);
            $forums = [];
            foreach (
                $this->db->fetchAllAssociative(
                    'SELECT id, forum_id FROM threads WHERE id IN (' . implode(',', array_fill(0, count($ids), '?'))
                        . ')',
                    $ids,
                ) as $row
            ) {
                $forum = (int) $row['forum_id'];
                $forums[$forum] = ($forums[$forum] ?? 0) + $views[(int) $row['id']];
            }
            arsort($forums);
            $rows = [];
            foreach (array_slice($forums, 0, $limit, true) as $id => $count) {
                $rows[] = ['id' => $id, 'c' => $count];
            }

            return $this->forumRows($rows);
        } catch (Throwable) {
            return [];
        }
    }

    /** @return list<array{id: int, title: string, count: int}> Forums with most new posts since. */
    public function busiestForums(string $since, int $limit = 10): array
    {
        try {
            return $this->forumRows($this->db->fetchAllAssociative(
                'SELECT t.forum_id AS id, COUNT(*) AS c FROM posts p INNER JOIN threads t ON t.id = p.thread_id'
                    . ' WHERE p.created_at >= ? AND p.status = \'visible\' GROUP BY t.forum_id ORDER BY c DESC LIMIT '
                    . $limit,
                [$since],
            ));
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array<int, int> Thread id => page views in the period (the daily top pages), most first. */
    private function threadViews(int $from, int $to, int $today): array
    {
        $views = [];
        foreach ($this->pages($from, $to, $today, self::PAGES_PER_DAY) as $page) {
            if (preg_match(self::THREAD_PATH, $page['path'], $match) === 1) {
                $views[(int) $match[1]] = ($views[(int) $match[1]] ?? 0) + $page['views'];
            }
        }
        arsort($views);

        return array_slice($views, 0, 200, true);
    }

    /** @return list<array{id: int, title: string, slug: string, count: int}> */
    private function threadRows(array $rows): array
    {
        $ids = array_map(static fn(array $row): int => (int) $row['id'], $rows);
        if ($ids === []) {
            return [];
        }
        $titles = [];
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        foreach (
            $this->db->fetchAllAssociative(
                'SELECT id, title, slug FROM threads WHERE id IN (' . $placeholders . ') AND status = \'visible\'',
                $ids,
            ) as $row
        ) {
            $titles[(int) $row['id']] = ['title' => (string) $row['title'], 'slug' => (string) $row['slug']];
        }
        $result = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if (isset($titles[$id])) {
                $result[] = ['id' => $id] + $titles[$id] + ['count' => (int) $row['c']];
            }
        }

        return $result;
    }

    /** @return list<array{id: int, title: string, count: int}> */
    private function forumRows(array $rows): array
    {
        $ids = array_map(static fn(array $row): int => (int) $row['id'], $rows);
        if ($ids === []) {
            return [];
        }
        $titles = [];
        foreach (
            $this->db->fetchAllAssociative(
                'SELECT id, title FROM forums WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
                $ids,
            ) as $row
        ) {
            $titles[(int) $row['id']] = (string) $row['title'];
        }
        $result = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if (isset($titles[$id])) {
                $result[] = ['id' => $id, 'title' => $titles[$id], 'count' => (int) $row['c']];
            }
        }

        return $result;
    }

    /** @return array<int, int> Hour => distinct visitors in that hour of one day, straight from `views`. */
    private function hourVisitorRows(int $day): array
    {
        $hours = [];
        foreach (
            $this->db->fetchAllAssociative(
                'SELECT hour AS k, COUNT(DISTINCT visitor) AS v FROM ' . $this->tables['views'] . ' WHERE day = ? AND '
                    . self::HUMAN . ' AND visitor <> \'\' GROUP BY hour',
                [$day],
                [ParameterType::INTEGER],
            ) as $row
        ) {
            $hours[(int) $row['k']] = (int) $row['v'];
        }

        return $hours;
    }

    /**
     * Each visitor's first page of one day (the earliest second; a tie counts for each page seen in it).
     *
     * @return array<string, int> Path => visitors, most first.
     */
    private function entryRows(int $day, int $limit): array
    {
        $views = $this->tables['views'];
        $entries = [];
        foreach (
            $this->db->fetchAllAssociative(
                'SELECT v.path AS k, COUNT(DISTINCT v.visitor) AS c FROM ' . $views . ' v INNER JOIN (SELECT visitor,'
                    . ' MIN(sec) AS first_sec FROM ' . $views . ' WHERE day = ? AND ' . self::HUMAN
                    . ' AND visitor <> \'\' AND sec < 86400 GROUP BY visitor) f ON f.visitor = v.visitor'
                    . ' AND f.first_sec = v.sec WHERE v.day = ? AND v.kind <> 2 GROUP BY v.path ORDER BY c DESC LIMIT '
                    . $limit,
                [$day, $day],
                [ParameterType::INTEGER, ParameterType::INTEGER],
            ) as $row
        ) {
            $entries[(string) $row['k']] = (int) $row['c'];
        }

        return $entries;
    }

    /** @param list<array{k: int|string, v: int|string}> $rows @return array<int, int> */
    private static function byHour(array $rows): array
    {
        $hours = array_fill(0, 24, 0);
        foreach ($rows as $row) {
            $hour = (int) $row['k'];
            if ($hour >= 0 && $hour < 24) {
                $hours[$hour] += (int) $row['v'];
            }
        }

        return $hours;
    }

    /** @return list<array{k: int|string, v: int}> One `views` column grouped for one day. */
    private function grouped(
        string $column,
        int $day,
        int $limit,
        string $extra = '',
        string $kind = self::HUMAN,
    ): array {
        return $this->db->fetchAllAssociative(
            'SELECT ' . $column . ' AS k, COUNT(*) AS v FROM ' . $this->tables['views'] . ' WHERE day = ? AND '
                . $kind . $extra . ' GROUP BY ' . $column . ' ORDER BY v DESC LIMIT ' . $limit,
            [$day],
            [ParameterType::INTEGER],
        );
    }
}
