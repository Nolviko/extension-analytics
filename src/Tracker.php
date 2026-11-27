<?php

declare(strict_types=1);

namespace NolvikoExt\Analytics;

use Nolviko\Core\View\SafeHtml;

/**
 * Turns one beacon request into one row (2026-11-26). No cookies and no stored addresses: a visitor is a hash of
 * the day's salt, the address and the browser, cut to 16 characters; with Do Not Track or Global Privacy Control
 * nothing is counted at all (1.1.0; 1.0.0 still counted the view). Known crawlers are recognised by their
 * User-Agent and kept apart from people; the big search engines are verified by DNS (BotCheck).
 */
final class Tracker
{
    public const KIND_GUEST = 0;

    public const KIND_MEMBER = 1;

    public const KIND_BOT = 2;

    public const DEVICE_MOBILE = 1;

    public const DEVICE_TABLET = 2;

    public const DEVICE_DESKTOP = 3;

    /** Crawler name => User-Agent pattern; the first match names the bot. */
    public const BOTS = [
        'Googlebot' => 'googlebot|google-inspectiontool|googleother|storebot-google',
        'Bingbot' => 'bingbot|bingpreview|msnbot',
        'YandexBot' => 'yandex',
        'Baiduspider' => 'baiduspider',
        'DuckDuckBot' => 'duckduckbot|duckassistbot',
        'Applebot' => 'applebot',
        'Social previews' => 'facebookexternalhit|facebot|twitterbot|linkedinbot|slackbot|discordbot|telegrambot'
            . '|whatsapp|pinterest',
        'SEO tools' => 'ahrefsbot|semrushbot|mj12bot|dotbot|rogerbot|screaming frog|serpstatbot|blexbot',
        'AI crawlers' => 'gptbot|chatgpt-user|oai-searchbot|claudebot|claude-user|perplexitybot|ccbot|bytespider'
            . '|amazonbot|google-extended|meta-externalagent',
        'Other bots' => 'bot|crawl|spider|slurp|headless|phantomjs|lighthouse|python-requests|curl|wget',
    ];

    /**
     * @param array<string, mixed> $query The beacon's query: p (path), t (title), r (referrer), w (screen width).
     * @param string $siteHost This site's host: links inside the site are not referrers.
     * @return array{day: int, hour: int, sec: int, path: string, title: string, referrer: string,
     *     visitor: string, kind: int, device: int, bot: string}|null Null when the beacon is invalid or not counted.
     */
    public static function row(
        array $query,
        string $userAgent,
        string $address,
        bool $doNotTrack,
        bool $member,
        string $salt,
        string $siteHost,
        int $time,
        bool $recordBots = true,
    ): ?array {
        $path = is_string($query['p'] ?? null) ? $query['p'] : '';
        if (
            // `//host` and backslashes would make the admin's page links point to another site (1.1.0).
            $doNotTrack || $path === '' || $path[0] !== '/' || strlen($path) > 255
            || str_starts_with($path, '//') || str_contains($path, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $path) === 1
            || preg_match('~(?:^|/)admin(?:/|$)~', $path) === 1
        ) {
            return null;
        }
        $bot = self::bot($userAgent);
        if ($bot !== '' && !$recordBots) {
            return null;
        }
        $title = is_string($query['t'] ?? null) ? $query['t'] : '';
        $title = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $title)), 0, 200);
        $width = is_string($query['w'] ?? null) && ctype_digit($query['w']) ? (int) $query['w'] : 0;

        return [
            'day' => (int) date('Ymd', $time),
            'hour' => (int) date('G', $time),
            'sec' => (int) date('G', $time) * 3600 + (int) date('i', $time) * 60 + (int) date('s', $time),
            'path' => $path,
            'title' => mb_check_encoding($title, 'UTF-8') ? $title : '',
            'referrer' => self::referrer(is_string($query['r'] ?? null) ? $query['r'] : '', $siteHost),
            'visitor' => $bot !== '' ? ''
                : substr(hash('sha256', $salt . '|' . $address . '|' . $userAgent), 0, 16),
            'kind' => $bot !== '' ? self::KIND_BOT : ($member ? self::KIND_MEMBER : self::KIND_GUEST),
            'device' => $width === 0 ? 0 : ($width < 768 ? self::DEVICE_MOBILE
                : ($width < 1100 ? self::DEVICE_TABLET : self::DEVICE_DESKTOP)),
            'bot' => $bot,
        ];
    }

    public static function bot(string $userAgent): string
    {
        if ($userAgent === '') {
            return 'Other bots';
        }
        $agent = strtolower($userAgent);
        foreach (self::BOTS as $name => $pattern) {
            if (preg_match('~' . $pattern . '~', $agent) === 1) {
                return $name;
            }
        }

        return '';
    }

    /** The referring host (without `www.`), or '' for none, the site itself or an unusable value. */
    public static function referrer(string $url, string $siteHost): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $host = str_starts_with($host, 'www.') ? substr($host, 4) : $host;
        $site = strtolower($siteHost);
        $site = str_starts_with($site, 'www.') ? substr($site, 4) : $site;

        return $host === '' || $host === $site || strlen($host) > 190
            || preg_match('/^[a-z0-9.-]+$/D', $host) !== 1 ? '' : $host;
    }

    /**
     * The page script: one GET request per page view after load, without cookies of its own. Skipped for the
     * admin area, prerendering and automated browsers, and (with `$privacy`) when the browser sends Do Not Track
     * or Global Privacy Control. Same for every guest, so pages stay render-cacheable.
     */
    public static function script(string $endpoint, string $nonce, bool $privacy = true): SafeHtml
    {
        $url = json_encode($endpoint, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            | JSON_UNESCAPED_SLASHES);
        $attribute = htmlspecialchars($nonce, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return new SafeHtml('<script nonce="' . $attribute . '">(function(){var d=document,l=location;'
            . 'if(navigator.webdriver||/(^|\/)admin(\/|$)/.test(l.pathname))return;'
            . ($privacy ? 'if(navigator.globalPrivacyControl||navigator.doNotTrack==="1")return;' : '')
            . 'function s(){if(d.visibilityState==="prerender")return;var e=encodeURIComponent;'
            . 'fetch(' . $url . '+"?p="+e(l.pathname)+"&t="+e(d.title.slice(0,200))+"&r="+e(d.referrer)'
            . '+"&w="+(window.innerWidth||0),{credentials:"same-origin",keepalive:true,cache:"no-store"})'
            . '.catch(function(){});}'
            . 'if(d.readyState==="complete")s();else addEventListener("load",s);})();</script>' . "\n");
    }
}
