<?php

namespace App\Engine\Plugins;

/**
 * The subset of npm's version ranges a plugin install accepts: an exact
 * version, ^1.2.3, ~1.2.3, 1.x or 1.2.x, >=1.2.3, or nothing for the
 * registry's "latest" tag. Pre-releases match only an exact version.
 */
final class NpmRange
{
    /**
     * The newest of $versions the range allows, or null.
     *
     * @param  list<string>  $versions
     */
    public static function best(string $range, array $versions): ?string
    {
        $range = trim($range);
        $matching = array_values(array_filter($versions, fn (string $version) => self::satisfies($range, $version)));

        usort($matching, fn (string $a, string $b) => version_compare($b, $a));

        return $matching[0] ?? null;
    }

    public static function satisfies(string $range, string $version): bool
    {
        if (! preg_match('/^(\d+)\.(\d+)\.(\d+)(-[0-9A-Za-z.-]+)?$/', $version, $parts)) {
            return false;
        }

        if ($range === $version) {
            return true;
        }

        if (isset($parts[4])) {
            return false;
        }

        [$major, $minor, $patch] = [(int) $parts[1], (int) $parts[2], (int) $parts[3]];

        if (preg_match('/^\^(\d+)(?:\.(\d+))?(?:\.(\d+))?$/', $range, $r)) {
            $floor = sprintf('%d.%d.%d', $r[1], $r[2] ?? 0, $r[3] ?? 0);

            if (version_compare($version, $floor, '<')) {
                return false;
            }

            return match (true) {
                (int) $r[1] > 0 => $major === (int) $r[1],
                (int) ($r[2] ?? 0) > 0 => $major === 0 && $minor === (int) ($r[2] ?? 0),
                default => $major === 0 && $minor === 0 && $patch === (int) ($r[3] ?? 0),
            };
        }

        if (preg_match('/^~(\d+)(?:\.(\d+))?(?:\.(\d+))?$/', $range, $r)) {
            $floor = sprintf('%d.%d.%d', $r[1], $r[2] ?? 0, $r[3] ?? 0);

            return version_compare($version, $floor, '>=') && $major === (int) $r[1] && (! isset($r[2]) || $minor === (int) $r[2]);
        }

        if (preg_match('/^(\d+)(?:\.(\d+|x|\*))?(?:\.(x|\*))?$/', $range, $r)) {
            return $major === (int) $r[1] && (! isset($r[2]) || in_array($r[2], ['x', '*'], true) || $minor === (int) $r[2]);
        }

        if (preg_match('/^>=\s*(\d+\.\d+\.\d+)$/', $range, $r)) {
            return version_compare($version, $r[1], '>=');
        }

        return false;
    }
}
