<?php

declare(strict_types=1);

namespace NolvikoExt\Analytics\Tests;

use NolvikoExt\Analytics\BotCheck;
use NolvikoExt\Analytics\Settings;
use NolvikoExt\Analytics\Tracker;
use PHPUnit\Framework\TestCase;

/**
 * Run from the workspace root (not part of the ZIP):
 *   php dev/vendor/bin/phpunit --bootstrap dev/vendor/autoload.php extensions-src/nolviko/analytics/tests
 * The SQL (roll-up, reports) is checked on a real install; see README.
 */
final class AnalyticsTest extends TestCase
{
    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36';

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__) . '/src/Settings.php';
        require_once dirname(__DIR__) . '/src/Tracker.php';
        require_once dirname(__DIR__) . '/src/BotCheck.php';
    }

    public function testAVisitIsOneRowWithADailyHashAndNoAddress(): void
    {
        $time = (int) strtotime('2026-11-26 14:05:00');
        $row = Tracker::row(['p' => '/threads/hello-1', 't' => " Hello\n world ", 'r' => 'https://www.Google.com/x',
            'w' => '390'], self::CHROME, '203.0.113.9', false, false, 'salt', 'forum.test', $time);

        self::assertNotNull($row);
        self::assertSame(20261126, $row['day']);
        self::assertSame(14, $row['hour']);
        self::assertSame(14 * 3600 + 5 * 60, $row['sec']);
        self::assertSame('Hello world', $row['title']);
        self::assertSame('google.com', $row['referrer']);
        self::assertSame(Tracker::DEVICE_MOBILE, $row['device']);
        self::assertSame(Tracker::KIND_GUEST, $row['kind']);
        self::assertSame(16, strlen($row['visitor']));
        self::assertStringNotContainsString('203.0.113.9', implode('|', $row));
        $other = Tracker::row(['p' => '/'], self::CHROME, '203.0.113.9', false, false, 'salt2', 'forum.test', $time);
        self::assertNotSame($row['visitor'], $other['visitor'] ?? null);
    }

    public function testPrivacyBotsAndInvalidPaths(): void
    {
        $time = time();
        // 1.1.0: Do Not Track / Global Privacy Control means nothing is counted.
        self::assertNull(Tracker::row(['p' => '/'], self::CHROME, '1.2.3.4', true, true, 's', 'forum.test', $time));

        $agent = 'Mozilla/5.0 (compatible; Googlebot/2.1)';
        $bot = Tracker::row(['p' => '/'], $agent, '1.2.3.4', false, false, 's', 'forum.test', $time);
        self::assertSame(Tracker::KIND_BOT, $bot['kind'] ?? null);
        self::assertSame('Googlebot', $bot['bot'] ?? null);
        self::assertSame('', $bot['visitor'] ?? null);
        self::assertNull(Tracker::row(['p' => '/'], 'GPTBot/1.1', '1', false, false, 's', 'f', $time, false));
        self::assertSame('AI crawlers', Tracker::bot('Mozilla/5.0 (compatible; ClaudeBot/1.0)'));

        $paths = ['', 'threads', '/admin/settings', '/ext/nolviko/seo/admin', "/a\nb", '/' . str_repeat('a', 300),
            '//evil.example/x', '/\\evil.example'];
        foreach ($paths as $path) {
            self::assertNull(Tracker::row(['p' => $path], self::CHROME, '1', false, false, 's', 'f', $time), $path);
        }
        self::assertSame('', Tracker::referrer('https://forum.test/threads/x', 'www.forum.test'));
        self::assertSame('', Tracker::referrer('javascript:alert(1)', 'forum.test'));
    }

    public function testScriptCarriesNonceAndNoCookies(): void
    {
        $html = Tracker::script('/ext/nolviko/analytics/hit', 'abc')->html;

        self::assertStringStartsWith('<script nonce="abc">', $html);
        self::assertStringContainsString('"/ext/nolviko/analytics/hit"', $html);
        self::assertStringNotContainsString('cookie', $html);
        self::assertStringContainsString('globalPrivacyControl', $html);
        self::assertStringNotContainsString('globalPrivacyControl', Tracker::script('/x', 'abc', false)->html);
    }

    public function testBigCrawlersAreVerifiedByReverseAndForwardDns(): void
    {
        $directory = sys_get_temp_dir() . '/nolviko-bot-' . bin2hex(random_bytes(4));
        mkdir($directory);
        $lookups = 0;
        $reverse = static function (string $ip) use (&$lookups): string {
            ++$lookups;

            return $ip === '66.249.66.1' ? 'crawl-66-249-66-1.googlebot.com.' : 'evil.example.net';
        };
        $forward = static fn(string $host): array => $host === 'crawl-66-249-66-1.googlebot.com' ? ['66.249.66.1'] : [];
        $check = new BotCheck($directory, 'key', $reverse, $forward);

        self::assertSame('Googlebot', $check->label('Googlebot', '66.249.66.1'));
        self::assertSame('Googlebot', $check->label('Googlebot', '66.249.66.1'), 'cached');
        self::assertSame(1, $lookups);
        self::assertSame('Googlebot (unverified)', $check->label('Googlebot', '203.0.113.5'));
        self::assertSame('AI crawlers', $check->label('AI crawlers', '203.0.113.5'), 'no documented check');
        $spoofed = new BotCheck(
            $directory,
            'key',
            static fn(): string => 'x.googlebot.com',
            static fn(): array => ['198.51.100.1'],
        );
        self::assertFalse($spoofed->verify('Googlebot', '66.249.66.9'), 'the forward lookup must match');
        $cache = (string) file_get_contents($directory . '/bot-checks.json');
        array_map('unlink', glob($directory . '/*') ?: []);
        rmdir($directory);
        self::assertStringNotContainsString('66.249.66.1', $cache, 'no address stored');
    }

    public function testSettingsAndDailySalt(): void
    {
        $directory = sys_get_temp_dir() . '/nolviko-an-' . bin2hex(random_bytes(4));
        mkdir($directory);
        $settings = Settings::load($directory);
        $settings->save(['retention_days' => 5, 'respect_dnt' => false, 'record_bots' => 'yes']);
        $salt = $settings->salt(20261126);
        $loaded = Settings::load($directory);
        $same = $loaded->salt(20261126);
        $next = $loaded->salt(20261127);
        array_map('unlink', glob($directory . '/*') ?: []);
        rmdir($directory);

        self::assertSame(30, $loaded->data['retention_days']);
        self::assertFalse($loaded->data['respect_dnt']);
        self::assertTrue($loaded->data['record_bots']);
        self::assertSame($salt, $same);
        self::assertNotSame($salt, $next);
    }
}
