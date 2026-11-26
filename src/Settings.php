<?php

declare(strict_types=1);

namespace NolvikoExt\Analytics;

use RuntimeException;
use Throwable;

/**
 * Analytics settings and the daily visitor salt (2026-11-26), in small JSON files in the extension's private
 * storage directory. The salt changes every day and the old one is thrown away, so a visitor hash can never be
 * linked across days or turned back into an address (the approach of Plausible and Koko Analytics).
 */
final class Settings
{
    public const DEFAULTS = [
        'retention_days' => 400,
        'exclude_admins' => true,
        'count_members' => true,
        'respect_dnt' => true,
        'record_bots' => true,
    ];

    private const FILE = '/settings.json';

    private const STATE = '/state.json';

    /** @var array{retention_days: int, exclude_admins: bool, count_members: bool, respect_dnt: bool,
     *     record_bots: bool} */
    public array $data;

    private function __construct(private readonly string $directory, array $data)
    {
        $this->data = self::clean($data);
    }

    public static function load(string $directory): self
    {
        return new self($directory, self::read($directory . self::FILE));
    }

    public function save(array $data): void
    {
        $this->data = self::clean($data);
        self::write($this->directory . self::FILE, $this->data);
    }

    /** Today's salt, created on the first visit of the day (the previous day's salt is dropped). */
    public function salt(int $day): string
    {
        $state = self::read($this->directory . self::STATE);
        if (($state['salt_day'] ?? null) === $day && is_string($state['salt'] ?? null)) {
            return $state['salt'];
        }
        $state['salt_day'] = $day;
        $state['salt'] = bin2hex(random_bytes(16));
        try {
            self::write($this->directory . self::STATE, $state);
        } catch (Throwable) {
            // Unwritable storage: visitors are still counted, only unique counts suffer.
        }

        return $state['salt'];
    }

    /** The last day whose hits were rolled up (yyyymmdd), 0 when never. */
    public function rolledUpTo(): int
    {
        $value = self::read($this->directory . self::STATE)['rolled'] ?? 0;

        return is_int($value) ? $value : 0;
    }

    public function markRolled(int $day): void
    {
        $state = self::read($this->directory . self::STATE);
        $state['rolled'] = $day;
        self::write($this->directory . self::STATE, $state);
    }

    /** An exclusive lock for the roll-up, so two requests never roll the same day; null when it is busy. */
    public function lock(): mixed
    {
        $handle = @fopen($this->directory . '/rollup.lock', 'c');
        if ($handle === false || !flock($handle, LOCK_EX | LOCK_NB)) {
            return null;
        }

        return $handle;
    }

    private static function read(string $file): array
    {
        try {
            $raw = is_file($file) ? file_get_contents($file) : false;
            $data = is_string($raw) ? json_decode($raw, true, 4) : [];
        } catch (Throwable) {
            $data = [];
        }

        return is_array($data) ? $data : [];
    }

    private static function write(string $file, array $data): void
    {
        $temporary = dirname($file) . '/.' . bin2hex(random_bytes(6)) . '.json';
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($temporary, $json . "\n", LOCK_EX) === false || !rename($temporary, $file)) {
            @unlink($temporary);
            throw new RuntimeException('nolviko_analytics_unwritable');
        }
    }

    private static function clean(array $data): array
    {
        $clean = self::DEFAULTS;
        if (is_int($data['retention_days'] ?? null)) {
            $clean['retention_days'] = max(30, min(3650, $data['retention_days']));
        }
        foreach (['exclude_admins', 'count_members', 'respect_dnt', 'record_bots'] as $key) {
            if (is_bool($data[$key] ?? null)) {
                $clean[$key] = $data[$key];
            }
        }

        return $clean;
    }
}
