<?php

declare(strict_types=1);

namespace NolvikoExt\Analytics;

use Closure;

/**
 * Verifies that a visit claiming to be a big search engine comes from it (1.1.0, 2026-11-27), the way the engines
 * document it: the address's reverse DNS name must end in the engine's domain, and that name must resolve back to
 * the same address. Only the beacon (sent after the page has loaded) waits for DNS, never a page; results are kept
 * for a day in the extension's storage under a keyed hash of the address, never the address itself.
 */
final class BotCheck
{
    /** Crawler name (Tracker::BOTS) => accepted reverse DNS domains. */
    public const DOMAINS = [
        'Googlebot' => ['googlebot.com', 'google.com', 'googleusercontent.com'],
        'Bingbot' => ['search.msn.com'],
        'YandexBot' => ['yandex.ru', 'yandex.net', 'yandex.com'],
        'Baiduspider' => ['baidu.com', 'baidu.jp'],
        'Applebot' => ['applebot.apple.com'],
    ];

    public const UNVERIFIED = ' (unverified)';

    private const TTL = 86400;

    private const MAX_ENTRIES = 2000;

    private const LOOKUPS_PER_HOUR = 60;

    /**
     * @param Closure(string): (string|false)|null $reverse Test seam: address => host name.
     * @param Closure(string): list<string>|null $forward Test seam: host name => addresses.
     */
    public function __construct(
        private readonly string $directory,
        private readonly string $key,
        private readonly ?Closure $reverse = null,
        private readonly ?Closure $forward = null,
    ) {
    }

    /** The name to record: the crawler's name when verified (or not checkable), else with " (unverified)". */
    public function label(string $bot, string $address): string
    {
        if (!isset(self::DOMAINS[$bot]) || filter_var($address, FILTER_VALIDATE_IP) === false) {
            return $bot;
        }
        $hash = substr(hash_hmac('sha256', $address, $this->key), 0, 24);
        $file = $this->directory . '/bot-checks.json';
        $cache = is_file($file) ? json_decode((string) @file_get_contents($file), true, 3) : [];
        $cache = is_array($cache) ? $cache : [];
        $now = time();
        $entry = $cache[$hash] ?? null;
        if (!is_array($entry) || !is_bool($entry[0] ?? null) || !is_int($entry[1] ?? null) || $entry[1] < $now) {
            // At most LOOKUPS_PER_HOUR new DNS checks: a flood of fake crawler visits from many addresses is
            // listed as unverified instead of keeping PHP workers waiting for DNS.
            $recent = count(array_filter($cache, static fn(mixed $row): bool => is_array($row)
                && is_int($row[1] ?? null) && $row[1] - self::TTL > $now - 3600));
            if ($recent >= self::LOOKUPS_PER_HOUR) {
                return $bot . self::UNVERIFIED;
            }
            $entry = [$this->verify($bot, $address), $now + self::TTL];
            $cache = array_filter($cache, static fn(mixed $row): bool => is_array($row) && ($row[1] ?? 0) >= $now);
            $cache[$hash] = $entry;
            if (count($cache) > self::MAX_ENTRIES) {
                $cache = array_slice($cache, -self::MAX_ENTRIES, null, true);
            }
            @file_put_contents($file, json_encode($cache), LOCK_EX);
        }

        return $entry[0] ? $bot : $bot . self::UNVERIFIED;
    }

    public function verify(string $bot, string $address): bool
    {
        $host = strtolower(rtrim((string) ($this->reverse ?? static fn(string $ip): string|false
            => @gethostbyaddr($ip))($address), '.'));
        if ($host === '' || $host === $address) {
            return false;
        }
        $matches = false;
        foreach (self::DOMAINS[$bot] ?? [] as $domain) {
            $matches = $matches || str_ends_with($host, '.' . $domain) || $host === $domain;
        }
        if (!$matches) {
            return false;
        }
        $addresses = ($this->forward ?? self::forward(...))($host);

        $packed = array_map(static fn(string $ip): string|false => @inet_pton($ip), $addresses);

        return in_array(inet_pton($address), $packed, true);
    }

    /** @return list<string> The A and AAAA addresses of a host name. */
    private static function forward(string $host): array
    {
        $addresses = [];
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($ip)) {
                $addresses[] = $ip;
            }
        }

        return $addresses;
    }
}
