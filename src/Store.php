<?php

declare(strict_types=1);

namespace NolvikoExt\Analytics;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Throwable;

/**
 * The statistics tables (2026-11-26). A page view is one INSERT into `hits` (append only: no counter row that
 * every view updates). On the first view of a new day the finished days are rolled up into small daily tables and
 * their hits deleted, so `hits` holds about one day. Reports read the daily tables plus today's hits. Extension
 * tables have no indexes, so every list is bounded. SQL is portable (MySQL, MariaDB, PostgreSQL).
 */
final class Store
{
    private const PAGES_PER_DAY = 500;

    private const REFERRERS_PER_DAY = 200;

    private const HUMAN = 'kind <> 2';

    /** @param array<string, string> $tables Local name => real table name. */
    public function __construct(private readonly Connection $db, private readonly array $tables)
    {
    }

    /** @param array<string, int|string> $row Tracker::row() */
    public function record(array $row): void
    {
        $this->db->insert($this->tables['hits'], $row, [
            'day' => ParameterType::INTEGER, 'hour' => ParameterType::INTEGER, 'kind' => ParameterType::INTEGER,
            'device' => ParameterType::INTEGER,
        ]);
    }

    /**
     * Rolls up every finished day (before `$today`) still in `hits`, then drops daily rows older than the
     * retention. Each day is replaced as a whole inside one transaction, so a repeated roll-up never counts twice.
     */
    public function rollUp(int $today, int $retentionDays): void
    {
        $hits = $this->tables['hits'];
        $days = array_map('intval', $this->db->fetchFirstColumn(
            'SELECT day FROM ' . $hits . ' WHERE day < ? GROUP BY day ORDER BY day',
            [$today],
            [ParameterType::INTEGER],
        ));
        foreach (array_slice($days, 0, 60) as $day) {
            $this->db->transactional(function () use ($day): void {
                $this->rollDay($day);
            });
        }
        $cutoff = (int) date('Ymd', strtotime('-' . $retentionDays . ' days'));
        foreach (['days', 'hours', 'pages', 'referrers', 'bots'] as $local) {
            $this->db->executeStatement('DELETE FROM ' . $this->tables[$local] . ' WHERE day < ?', [$cutoff], [
                ParameterType::INTEGER,
            ]);
        }
    }

    private function rollDay(int $day): void
    {
        $hits = $this->tables['hits'];
        foreach (['days', 'hours', 'pages', 'referrers', 'bots'] as $local) {
            $this->db->executeStatement('DELETE FROM ' . $this->tables[$local] . ' WHERE day = ?', [$day], [
                ParameterType::INTEGER,
            ]);
        }
        $totals = $this->totals($day);
        $this->db->insert($this->tables['days'], ['day' => $day] + $totals);
        foreach ($this->grouped('hour', $day, 24) as $row) {
            $this->db->insert($this->tables['hours'], ['day' => $day, 'hour' => (int) $row['k'],
                'views' => (int) $row['v']]);
        }
        $pages = $this->db->fetchAllAssociative(
            'SELECT path, MAX(title) AS title, COUNT(*) AS v, COUNT(DISTINCT CASE WHEN visitor <> \'\' THEN visitor'
                . ' END) AS u FROM ' . $hits . ' WHERE day = ? AND ' . self::HUMAN
                . ' GROUP BY path ORDER BY v DESC, path LIMIT ' . self::PAGES_PER_DAY,
            [$day],
            [ParameterType::INTEGER],
        );
        foreach ($pages as $row) {
            $this->db->insert($this->tables['pages'], ['day' => $day, 'path' => (string) $row['path'],
                'title' => (string) $row['title'], 'views' => (int) $row['v'], 'visitors' => (int) $row['u']]);
        }
        foreach ($this->grouped('referrer', $day, self::REFERRERS_PER_DAY, " AND referrer <> ''") as $row) {
            $this->db->insert($this->tables['referrers'], ['day' => $day, 'host' => (string) $row['k'],
                'views' => (int) $row['v']]);
        }
        foreach ($this->grouped('bot', $day, 50, '', 'kind = 2') as $row) {
            $this->db->insert($this->tables['bots'], ['day' => $day, 'name' => (string) $row['k'],
                'views' => (int) $row['v']]);
        }
        $this->db->executeStatement('DELETE FROM ' . $hits . ' WHERE day = ?', [$day], [ParameterType::INTEGER]);
    }

    /** @return array{views: int, visitors: int, member_views: int, bot_views: int, mobile_views: int,
     *     tablet_views: int, desktop_views: int} One day's totals straight from `hits`. */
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
                . ' FROM ' . $this->tables['hits'] . ' WHERE day = ?',
            [$day],
            [ParameterType::INTEGER],
        ) ?: [];

        return array_map('intval', array_merge(array_fill_keys(['views', 'visitors', 'member_views', 'bot_views',
            'mobile_views', 'tablet_views', 'desktop_views'], 0), array_filter($row, 'is_scalar')));
    }

    /**
     * Daily totals from `$from` to `$to` (yyyymmdd); today comes live from `hits`.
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
        $hours = array_fill(0, 24, 0);
        $rows = $this->db->fetchAllAssociative(
            'SELECT hour AS k, SUM(views) AS v FROM ' . $this->tables['hours']
                . ' WHERE day >= ? AND day <= ? GROUP BY hour',
            [$from, $to],
            [ParameterType::INTEGER, ParameterType::INTEGER],
        );
        if ($today >= $from && $today <= $to) {
            $rows = array_merge($rows, $this->grouped('hour', $today, 24));
        }
        foreach ($rows as $row) {
            $hour = (int) $row['k'];
            if ($hour >= 0 && $hour < 24) {
                $hours[$hour] += (int) $row['v'];
            }
        }

        return $hours;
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
                'SELECT path, MAX(title) AS title, COUNT(*) AS views FROM ' . $this->tables['hits']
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
                'SELECT id, title, slug FROM threads WHERE id IN (' . $placeholders . ')',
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

    /** @return list<array{k: int|string, v: int}> One `hits` column grouped for one day. */
    private function grouped(
        string $column,
        int $day,
        int $limit,
        string $extra = '',
        string $kind = self::HUMAN,
    ): array {
        return $this->db->fetchAllAssociative(
            'SELECT ' . $column . ' AS k, COUNT(*) AS v FROM ' . $this->tables['hits'] . ' WHERE day = ? AND '
                . $kind . $extra . ' GROUP BY ' . $column . ' ORDER BY v DESC LIMIT ' . $limit,
            [$day],
            [ParameterType::INTEGER],
        );
    }
}
