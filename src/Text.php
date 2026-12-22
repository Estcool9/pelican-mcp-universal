<?php

namespace Estcool9\McpBridge;

/** What leaves the Panel towards an agent: secrets masked, paths confined, diffs short. */
class Text
{
    public const HIDDEN = '[redacted]';

    private const SECRET = 'pass(?:word|wd)?|secret|token|api[-_.]?key|private[-_.]?key|webhook|credential';

    public static function secretName(string $name): bool
    {
        return (bool) preg_match('/' . self::SECRET . '/i', $name);
    }

    /** @param  string[]  $known  secret values to mask wherever they appear */
    public static function redact(string $text, array $known = []): string
    {
        foreach ($known as $value) {
            if (strlen($value) >= 4) {
                $text = str_replace($value, self::HIDDEN, $text);
            }
        }

        return preg_replace(
            [
                // key=value, key: value, "key": "value": everything after the name of a secret.
                '/(?<!\{\{db_)((?:' . self::SECRET . ')[\w.\-]*["\']?[ \t]*[=:][ \t]*)(?![ \t]*(?:\[redacted\]|(?:\'\'|"")[ \t]*\r?$|["\']?\{\{(?:shared_secret|db_password:[\w\-]+)\}\}["\']?[ \t]*\r?$))[^\r\n]*[^\s\r\n][^\r\n]*/im',
                '/(Bearer[ \t]+)[A-Za-z0-9._~+\/=\-]{12,}/i',
                '#(://[^/\s:@]+:)[^@\s/]+(?=@)#',
            ],
            '$1' . self::HIDDEN,
            $text
        ) ?? self::HIDDEN;
    }

    /** A path inside the server folder, without a leading slash. "" is the root. */
    public static function path(string $path): string
    {
        if (str_contains($path, "\0") || str_contains($path, '\\')) {
            throw new Refused('Invalid path.');
        }
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '..') {
                throw new Refused('".." is not allowed in a path.');
            }
            if ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }

        return implode('/', $parts);
    }

    /** Line diff with two lines of context. */
    /** A preview for the agent and the log: the approval page shows the whole diff. */
    public static function short(array $preview): array
    {
        if (isset($preview['diff']) && mb_strlen($preview['diff']) > 4000) {
            $preview['diff'] = mb_substr($preview['diff'], 0, 4000) . "\n… cut here; the approval page shows everything";
        }

        return $preview;
    }

    public static function diff(string $old, string $new): string
    {
        $a = $old === '' ? [] : explode("\n", $old);
        $b = $new === '' ? [] : explode("\n", $new);
        $start = 0;
        while ($start < count($a) && $start < count($b) && $a[$start] === $b[$start]) {
            $start++;
        }
        $end = 0;
        while ($end < count($a) - $start && $end < count($b) - $start && $a[count($a) - 1 - $end] === $b[count($b) - 1 - $end]) {
            $end++;
        }
        $x = array_slice($a, $start, count($a) - $start - $end);
        $y = array_slice($b, $start, count($b) - $start - $end);
        $n = count($x);
        $m = count($y);

        $ops = array_map(fn ($line) => [' ', $line], array_slice($a, 0, $start));
        if ($n * $m > 1_000_000) {
            array_push($ops, ...array_map(fn ($line) => ['-', $line], $x), ...array_map(fn ($line) => ['+', $line], $y));
        } else {
            // Longest common subsequence of what differs.
            $length = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
            for ($i = $n - 1; $i >= 0; $i--) {
                for ($j = $m - 1; $j >= 0; $j--) {
                    $length[$i][$j] = $x[$i] === $y[$j] ? $length[$i + 1][$j + 1] + 1 : max($length[$i + 1][$j], $length[$i][$j + 1]);
                }
            }
            for ($i = 0, $j = 0; $i < $n || $j < $m;) {
                if ($i < $n && $j < $m && $x[$i] === $y[$j]) {
                    $ops[] = [' ', $x[$i++]];
                    $j++;
                } elseif ($i < $n && ($j >= $m || $length[$i + 1][$j] >= $length[$i][$j + 1])) {
                    $ops[] = ['-', $x[$i++]];
                } else {
                    $ops[] = ['+', $y[$j++]];
                }
            }
        }
        array_push($ops, ...array_map(fn ($line) => [' ', $line], $end ? array_slice($a, -$end) : []));

        $show = [];
        foreach ($ops as $i => [$op]) {
            if ($op !== ' ') {
                for ($k = max(0, $i - 2); $k <= min(count($ops) - 1, $i + 2); $k++) {
                    $show[$k] = true;
                }
            }
        }
        ksort($show);

        $out = [];
        $last = -2;
        $line = 1;
        $numbers = [];
        foreach ($ops as $i => [$op]) {
            $numbers[$i] = $line;
            $line += $op === '+' ? 0 : 1;
        }
        foreach (array_keys($show) as $i) {
            if ($i !== $last + 1) {
                $out[] = "@@ line {$numbers[$i]} @@";
            }
            $out[] = $ops[$i][0] . $ops[$i][1];
            $last = $i;
        }

        return implode("\n", $out);
    }
}
