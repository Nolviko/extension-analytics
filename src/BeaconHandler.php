<?php

declare(strict_types=1);

namespace NolvikoExt\Analytics;

use Closure;
use Nolviko\Core\Http\RouteHandler;
use Nolviko\Modules\Users\Http\RequestSubject;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * `GET /ext/nolviko/analytics/hit` (2026-11-26): the page script's beacon. Guests have no session (their pages
 * are render-cacheable) and so no CSRF token, so the beacon is a GET that only ever adds one statistics row;
 * requests a browser marks as coming from another site are ignored. Always answers 204, never cached. The first
 * view of a new day rolls up the finished days (no cron). A visit claiming to be a big search engine is checked
 * by DNS here (1.1.0), after the page itself has loaded.
 */
final class BeaconHandler implements RouteHandler
{
    /**
     * @param Closure(): Store $store
     * @param Closure(): RequestSubject $subjects
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly Closure $store,
        private readonly Closure $subjects,
        private readonly string $directory = '',
    ) {
    }

    public function handle(Request $request, array $parameters): Response
    {
        $response = new Response('', Response::HTTP_NO_CONTENT, ['Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex']);
        $site = $request->headers->get('Sec-Fetch-Site');
        if ($site !== null && $site !== 'same-origin') {
            return $response;
        }

        try {
            $options = $this->settings->data;
            $subject = ($this->subjects)()->of($request);
            $member = $subject->userId !== null;
            if (
                ($member && !$options['count_members'])
                || ($member && $options['exclude_admins'] && $subject->allows('admin.access'))
            ) {
                return $response;
            }
            $time = time();
            $today = (int) date('Ymd', $time);
            $row = Tracker::row(
                $request->query->all(),
                (string) $request->headers->get('User-Agent', ''),
                (string) $request->getClientIp(),
                $options['respect_dnt'] && ($request->headers->get('DNT') === '1'
                    || $request->headers->get('Sec-GPC') === '1'),
                $member,
                $this->settings->salt($today),
                $request->getHost(),
                $time,
                $options['record_bots'],
            );
            if ($row !== null && $row['kind'] === Tracker::KIND_BOT) {
                $row['bot'] = (new BotCheck($this->directory, $this->settings->salt(19700101)))
                    ->label($row['bot'], (string) $request->getClientIp());
            }
            if ($row !== null) {
                ($this->store)()->record($row);
            }
            $this->rollUp($today);
        } catch (Throwable) {
            // A statistic: never an error page for the visitor.
        }

        return $response;
    }

    private function rollUp(int $today): void
    {
        if ($this->settings->rolledUpTo() >= $today) {
            return;
        }
        $lock = $this->settings->lock();
        if ($lock === null) {
            return;
        }
        try {
            ($this->store)()->rollUp($today, $this->settings->data['retention_days']);
            $this->settings->markRolled($today);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
