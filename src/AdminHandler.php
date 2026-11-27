<?php

declare(strict_types=1);

namespace NolvikoExt\Analytics;

use Closure;
use Nolviko\Core\Http\ErrorResponder;
use Nolviko\Core\Http\InstallerPage;
use Nolviko\Core\Http\RouteHandler;
use Nolviko\Core\Locale\MessageTranslator;
use Nolviko\Core\Routing\CoreRoutes;
use Nolviko\Core\Routing\Router;
use Nolviko\Core\Session\CsrfTokens;
use Nolviko\Core\Session\Session;
use Nolviko\Core\View\SafeHtml;
use Nolviko\Core\View\TemplateRenderer;
use Nolviko\Modules\Admin\Http\AdminNavigation;
use Nolviko\Modules\Admin\Http\AdminSession;
use Nolviko\Modules\Admin\Infrastructure\DbalAdminAudit;
use Nolviko\Modules\Users\Http\RequestSubject;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * `/ext/nolviko/analytics/admin` (2026-11-26): the statistics for administrators — visits and visitors per day,
 * busiest hours and weekdays, most read pages and threads, referrers, devices, crawlers and forum activity — with a
 * CSV export, and the settings. Charts are inline SVG (no chart library, no outside request).
 * 1.1.0 (2026-11-27): yesterday, this month, this year and all time; visitors per hour; entry pages; most read and
 * most replied threads and forums per period; over several days visitors are labelled visitor-days.
 */
final class AdminHandler implements RouteHandler
{
    public const ROUTE = 'nolviko.analytics.admin';

    private const FLASH = '_nolviko_analytics_notice';

    private const PERIODS = ['today', 'yesterday', '7d', '30d', 'month', 'year', 'all'];

    private const OPTIONS = ['exclude_admins', 'count_members', 'respect_dnt', 'record_bots'];

    /**
     * @param Closure(): Settings $settings
     * @param Closure(): Store $store
     */
    public function __construct(
        private readonly MessageTranslator $translator,
        private readonly TemplateRenderer $views,
        private readonly RequestSubject $subjects,
        private readonly AdminSession $admin,
        private readonly CsrfTokens $csrf,
        private readonly Router $router,
        private readonly Session $session,
        private readonly DbalAdminAudit $audit,
        private readonly ErrorResponder $errors,
        private readonly Closure $settings,
        private readonly Closure $store,
    ) {
    }

    public function handle(Request $request, array $parameters): Response
    {
        $subject = $this->subjects->of($request);
        if ($subject->userId === null || !$subject->allows('admin.access')) {
            return $subject->userId === null
                ? InstallerPage::redirect($this->router->generate(CoreRoutes::LOGIN)) : $this->errors->denied();
        }

        try {
            ($this->store)()->absorbLegacy();
        } catch (Throwable) {
            // The report still opens; the rows are moved at the next roll-up.
        }
        $period = (string) $request->query->get('period', '30d');
        $period = in_array($period, self::PERIODS, true) ? $period : '30d';
        $today = (int) date('Ymd');
        [$from, $to] = $this->range($period, $today);
        if ($request->query->get('export') === 'csv') {
            return $this->csv($from, $to, $today);
        }

        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->admin->isFresh()) {
                $error = $this->text('reauth');
            } else {
                try {
                    $input = $request->request->all();
                    $data = ['retention_days' => (int) ($input['retention_days'] ?? 400)];
                    foreach (self::OPTIONS as $option) {
                        $data[$option] = ($input[$option] ?? '') === '1';
                    }
                    ($this->settings)()->save($data);
                    $this->audit->record((int) $subject->userId, 'nolviko.analytics.saved');
                    $this->session->set(self::FLASH, $this->text('saved'));

                    return InstallerPage::redirect($this->router->generate(self::ROUTE) . '?tab=settings');
                } catch (Throwable) {
                    $error = $this->text('error_failed');
                }
            }
        }

        $notice = $this->session->get(self::FLASH);
        $this->session->remove(self::FLASH);
        $tab = $request->query->get('tab') === 'settings' ? 'settings' : 'report';
        $body = $this->tabs($tab, $period)
            . (is_string($notice) ? '<p role="status">' . $this->e($notice) . '</p>' : '')
            . ($error === null ? '' : '<p role="alert">' . $this->e($error) . '</p>')
            . ($tab === 'settings' ? $this->settingsTab() : $this->report($period, $from, $to, $today));
        $html = $this->views->render('extensions/admin_page.twig', [
            'title' => $this->text('title'),
            'nav' => AdminNavigation::items($this->router, $this->translator, CoreRoutes::ADMIN_EXTENSIONS),
            'body' => new SafeHtml($body),
        ]);

        return new Response($html, $error === null ? 200 : 422, [
            'Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store, private',
        ]);
    }

    /** @return array{0: int, 1: int} First and last day (yyyymmdd) of a period. */
    private function range(string $period, int $today): array
    {
        $yesterday = (int) date('Ymd', strtotime('-1 day'));

        return match ($period) {
            'today' => [$today, $today],
            'yesterday' => [$yesterday, $yesterday],
            '7d' => [(int) date('Ymd', strtotime('-6 days')), $today],
            'month' => [(int) date('Ym01'), $today],
            'year' => [(int) date('Y0101'), $today],
            'all' => [($this->store)()->firstDay($today), $today],
            default => [(int) date('Ymd', strtotime('-29 days')), $today],
        };
    }

    private function report(string $period, int $from, int $to, int $today): string
    {
        $store = ($this->store)();
        $series = $store->series($from, $to, $today);
        $sum = static fn(string $key): int => array_sum(array_column($series, $key));
        $views = $sum('views');
        $visitors = $sum('visitors');
        // Over several days the daily visitors are added up: a person seen on two days counts twice.
        $oneDay = $from === $to;
        $html = '<section class="panel panel-pad stack"><dl class="admin-stats">'
            . $this->stat('views', $views) . $this->stat($oneDay ? 'visitors' : 'visitor_days', $visitors)
            . $this->stat($oneDay ? 'per_visitor' : 'per_visitor_day', $visitors > 0 ? round($views / $visitors, 1) : 0)
            . $this->stat('members', $views > 0 ? round(100 * $sum('member_views') / $views) . ' %' : '0 %')
            . $this->stat('bots', $sum('bot_views')) . '</dl><p class="meta">'
            . $this->e($this->text($oneDay ? 'visitors_note_day' : 'visitors_note')) . '</p></section>';
        if (!$oneDay) {
            $days = $this->days($from, $to);
            $daily = [];
            $monthly = count($days) > 62;
            foreach ($days as $day) {
                $label = $monthly ? substr((string) $day, 4, 2) . '.' . substr((string) $day, 0, 4)
                    : substr((string) $day, 6, 2) . '.' . substr((string) $day, 4, 2);
                $daily[$label] = ($daily[$label] ?? 0) + ($series[$day]['views'] ?? 0);
            }
            $html .= $this->section($monthly ? 'monthly' : 'daily', $this->chart($daily));
            $weekdays = array_fill(1, 7, 0);
            foreach ($series as $day => $totals) {
                $weekdays[(int) date('N', (int) strtotime((string) $day))] += $totals['views'];
            }
            $labels = [];
            foreach ($weekdays as $number => $count) {
                $labels[$this->text('weekday_' . $number)] = $count;
            }
            $html .= $this->section('weekdays', $this->chart($labels));
        }
        $html .= $this->section('hours', $this->chart($this->hourLabels($store->hours($from, $to, $today))));
        $html .= $this->section(
            $oneDay ? 'hour_visitors' : 'hour_visitors_multi',
            $this->chart($this->hourLabels($store->hourVisitors($from, $to, $today))),
        );
        $pages = array_map(fn(array $page): array => [$page['title'] !== '' ? $page['title'] : $page['path'],
            $page['path'], $page['views']], $store->pages($from, $to, $today));
        $html .= $this->section('pages', $this->table($pages));
        $entries = [];
        foreach ($store->entries($from, $to, $today) as $path => $count) {
            $entries[] = [$path, $path, $count];
        }
        $html .= $this->section('entries', $this->table($entries) . '<p class="meta">'
            . $this->e($this->text('entries_note')) . '</p>');
        $html .= $this->section('devices', $this->table([
            [$this->text('device_mobile'), null, $sum('mobile_views')],
            [$this->text('device_tablet'), null, $sum('tablet_views')],
            [$this->text('device_desktop'), null, $sum('desktop_views')],
        ]));
        $referrers = [];
        foreach ($store->ranking('referrers', $from, $to, $today) as $host => $count) {
            $referrers[] = [$host, null, $count];
        }
        $html .= $this->section('referrers', $this->table($referrers));
        $bots = [];
        foreach ($store->ranking('bots', $from, $to, $today) as $name => $count) {
            $bots[] = [$name, null, $count];
        }
        $html .= $this->section('bots_title', $this->table($bots) . '<p class="meta">'
            . $this->e($this->text('bots_note')) . '</p>');
        $all = $period === 'all';
        $since = $all ? '1970-01-01 00:00:00' : date('Y-m-d 00:00:00', (int) strtotime((string) $from));
        $html .= $this->section('most_read', $this->table($this->threadLinks($all ? $store->mostViewedThreads()
            : $store->mostReadThreads($from, $to, $today))));
        $html .= $this->section('busiest', $this->table($this->threadLinks($store->busiestThreads($since))));
        $html .= $this->section('forums_read', $this->table($this->forumLinks($store->mostReadForums(
            $all ? null : $from,
            $to,
            $today,
        ))));
        $html .= $this->section('forums_busiest', $this->table($this->forumLinks($store->busiestForums($since))));
        $activity = $store->activity($since);
        $rows = [];
        foreach (['members', 'threads', 'posts'] as $metric) {
            $rows[] = [$this->text('activity_' . $metric), null, array_sum($activity[$metric])];
        }

        return $html . $this->section('activity', $this->table($rows))
            . '<p><a class="btn btn-s btn-sm" href="' . $this->e($this->router->generate(self::ROUTE)
                . '?period=' . $period . '&export=csv') . '">' . $this->e($this->text('export')) . '</a></p>';
    }

    /** @param array<int, int> $hours @return array<string, int> */
    private function hourLabels(array $hours): array
    {
        $labels = [];
        foreach ($hours as $hour => $count) {
            $labels[str_pad((string) $hour, 2, '0', STR_PAD_LEFT)] = $count;
        }

        return $labels;
    }

    /** @return list<array{0: string, 1: string, 2: int}> */
    private function forumLinks(array $forums): array
    {
        return array_map(fn(array $forum): array => [$forum['title'], $this->router->generate(
            CoreRoutes::FORUM_SHOW,
            ['forum' => (string) $forum['id']],
        ), $forum['count']], $forums);
    }

    /** @return list<array{0: string, 1: string, 2: int}> */
    private function threadLinks(array $threads): array
    {
        return array_map(fn(array $thread): array => [$thread['title'], $this->router->generate(
            CoreRoutes::THREAD_SHOW,
            ['slug' => $thread['slug'] !== '' ? $thread['slug'] : 'thread', 'thread' => (string) $thread['id']],
        ), $thread['count']], $threads);
    }

    private function csv(int $from, int $to, int $today): Response
    {
        $lines = ["date,views,visitors,member_views,bot_views,mobile_views,tablet_views,desktop_views"];
        foreach (($this->store)()->series($from, $to, $today) as $day => $totals) {
            $lines[] = date('Y-m-d', (int) strtotime((string) $day)) . ',' . implode(',', [
                $totals['views'], $totals['visitors'], $totals['member_views'], $totals['bot_views'],
                $totals['mobile_views'], $totals['tablet_views'], $totals['desktop_views'],
            ]);
        }

        return new Response(implode("\n", $lines) . "\n", 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="statistics-' . $from . '-' . $to . '.csv"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function settingsTab(): string
    {
        $data = ($this->settings)()->data;
        $fresh = $this->admin->isFresh();
        $html = ($fresh ? '' : '<p>' . $this->e($this->text('reauth_hint')) . ' <a href="'
                . $this->e($this->router->generate(CoreRoutes::ADMIN_REAUTH)) . '">'
                . $this->e($this->translator->translate('admin.reauth.title')) . '</a></p>')
            . '<section class="panel panel-pad stack"><p>' . $this->e($this->text('privacy')) . '</p><p>'
            . $this->e($this->text('privacy_scope')) . '</p></section>'
            . '<form method="post" action="' . $this->e($this->router->generate(self::ROUTE))
            . '" class="panel panel-pad stack"><input type="hidden" name="' . $this->e(CsrfTokens::FIELD)
            . '" value="' . $this->e($this->csrf->token()) . '"><p><label for="an-retention">'
            . $this->e($this->text('retention')) . '</label><input id="an-retention" name="retention_days"'
            . ' type="number" min="30" max="3650" value="' . $data['retention_days']
            . '" aria-describedby="an-retention-note"></p>'
            . '<p id="an-retention-note" class="hint">' . $this->e($this->text('retention_note')) . '</p>';
        foreach (self::OPTIONS as $option) {
            $html .= '<p><label><input type="checkbox" name="' . $option . '" value="1"'
                . ($data[$option] ? ' checked' : '') . '> ' . $this->e($this->text('option_' . $option))
                . '</label></p>';
        }

        return $html . '<p><button type="submit"' . ($fresh ? '' : ' disabled') . '>' . $this->e($this->text('save'))
            . '</button></p></form>';
    }

    private function tabs(string $tab, string $period): string
    {
        $base = $this->router->generate(self::ROUTE);
        $html = '<nav class="tabs" aria-label="' . $this->e($this->text('title')) . '">';
        foreach (self::PERIODS as $key) {
            $current = $tab === 'report' && $period === $key;
            $html .= '<a href="' . $this->e($base . '?period=' . $key) . '"' . ($current ? ' aria-current="page"' : '')
                . '>' . $this->e($this->text('period_' . $key)) . '</a> ';
        }

        return $html . '<a href="' . $this->e($base . '?tab=settings') . '"'
            . ($tab === 'settings' ? ' aria-current="page"' : '') . '>' . $this->e($this->text('settings')) . '</a>'
            . '</nav>';
    }

    private function stat(string $key, int|float|string $value): string
    {
        $shown = is_string($value) ? $value : number_format((float) $value, is_float($value) ? 1 : 0, ',', '.');

        return '<dt>' . $this->e($this->text('stat_' . $key)) . '</dt><dd>' . $this->e($shown) . '</dd>';
    }

    private function section(string $key, string $content): string
    {
        return '<section class="panel panel-pad stack"><h2>' . $this->e($this->text($key)) . '</h2>' . $content
            . '</section>';
    }

    /**
     * An SVG bar chart (presentation attributes only, so the page CSP needs no inline styles) with each value in
     * a tooltip and a data table for screen readers.
     *
     * @param array<string, int> $values Label => value, in order.
     */
    private function chart(array $values): string
    {
        if ($values === [] || max($values) === 0) {
            return '<p class="meta">' . $this->e($this->text('empty')) . '</p>';
        }
        $count = count($values);
        $width = 720;
        $height = 150;
        $gap = $count > 60 ? 1 : 3;
        $bar = max(1.0, ($width - $gap * ($count - 1)) / $count);
        $max = max($values);
        $svg = '<svg class="an-chart" viewBox="0 0 ' . $width . ' ' . ($height + 18) . '" width="100%" role="img"'
            . ' aria-label="' . $this->e($this->text('chart_label')) . '"><g fill="currentColor" fill-opacity="0.72">';
        $step = (int) max(1, ceil($count / 12));
        $index = 0;
        foreach ($values as $label => $value) {
            $h = $value === 0 ? 0 : max(1.0, round($height * $value / $max, 1));
            $x = round($index * ($bar + $gap), 1);
            $svg .= '<rect x="' . $x . '" y="' . round($height - $h, 1) . '" width="' . round($bar, 1)
                . '" height="' . $h . '" rx="2"><title>' . $this->e($label . ': ' . $value) . '</title></rect>';
            if ($index % $step === 0) {
                $svg .= '<text x="' . $x . '" y="' . ($height + 14) . '" font-size="11" fill-opacity="0.8">'
                    . $this->e((string) $label) . '</text>';
            }
            ++$index;
        }
        $rows = '';
        foreach ($values as $label => $value) {
            $rows .= '<tr><th scope="row">' . $this->e((string) $label) . '</th><td>' . $value . '</td></tr>';
        }

        return $svg . '</g></svg><details><summary>' . $this->e($this->text('as_table')) . '</summary>'
            . '<table class="tbl"><tbody>' . $rows . '</tbody></table></details>';
    }

    /** @param list<array{0: string, 1: ?string, 2: int}> $rows Label, link (or null), count. */
    private function table(array $rows): string
    {
        if ($rows === []) {
            return '<p class="meta">' . $this->e($this->text('empty')) . '</p>';
        }
        $html = '<table class="tbl"><tbody>';
        foreach ($rows as [$label, $url, $count]) {
            $name = $url === null ? '<bdi>' . $this->e($label) . '</bdi>'
                : '<a href="' . $this->e($url) . '"><bdi>' . $this->e($label) . '</bdi></a>';
            $html .= '<tr><td>' . $name . '</td><td class="num">' . number_format($count, 0, ',', '.') . '</td></tr>';
        }

        return $html . '</tbody></table>';
    }

    /** @return list<int> Every day (yyyymmdd) from `$from` to `$to`. */
    private function days(int $from, int $to): array
    {
        $days = [];
        $time = (int) strtotime((string) $from);
        while (($day = (int) date('Ymd', $time)) <= $to && count($days) < 400) {
            $days[] = $day;
            $time = (int) strtotime('+1 day', $time);
        }

        return $days;
    }

    private function text(string $key): string
    {
        return $this->translator->translate('nolviko.analytics.' . $key);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
