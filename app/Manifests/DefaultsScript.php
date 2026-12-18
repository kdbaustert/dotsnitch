<?php

declare(strict_types=1);

namespace App\Manifests;

use App\Support\Home;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The `defaults write` lines of a setup script: reading them, and writing a value or a new line
 * back in the same shape.
 */
final class DefaultsScript
{
    /** The value types that read back as one line. Arrays and dicts don't, so those lines are skipped. */
    private const TYPES = ['-bool', '-boolean', '-int', '-integer', '-float', '-string'];

    /** One shell word: double-quoted, single-quoted or bare. */
    private const WORD = '/"((?:[^"\\\\]|\\\\.)*)"|\'([^\']*)\'|([^\s"\']+)/';

    /**
     * @param  string  $home  what $HOME and a leading ~ stand for in a line
     */
    public function __construct(private readonly string $home) {}

    /**
     * The lines it can compare: `defaults write domain key value`, with or without a type from
     * TYPES. A later line for the same domain and key wins, as it would when the script runs.
     * `sudo defaults write` lines are passed over, and so is -currentHost or -app. So is an
     * untyped value that starts like a plist, which defaults would store as an array or a dict.
     *
     * @param  string  $defaults  the defaults binary a line's command runs
     * @param  callable(string): void  $log
     * @return array<string, array{domain: string, key: string, type: ?string, value: string, command: list<string>, script: string, path: string, line: int, text: string}>
     */
    public function writesIn(string $manifest, string $defaults, callable $log): array
    {
        $writes = [];
        $skipped = 0;

        foreach (file($manifest, FILE_IGNORE_NEW_LINES) as $index => $line) {
            if (! preg_match('/^\s*defaults\s+write\s+(.+)$/', $line, $match)) {
                continue;
            }

            $words = $this->writeWords($match[1]);
            $typed = count($words) === 4 && in_array($words[2], self::TYPES, true);
            $plain = count($words) === 3 && $this->isPlain($words[2]);

            if (! $typed && ! $plain || str_starts_with($words[0], '-')) {
                $skipped++;

                continue;
            }

            [$domain, $key] = $words;
            $writes["{$domain}:{$key}"] = [
                'domain' => $domain,
                'key' => $key,
                'type' => $typed ? $words[2] : null,
                'value' => end($words),
                'command' => [$defaults, 'write', ...$words],
                'script' => basename($manifest),
                'path' => $manifest,
                'line' => $index,
                'text' => $line,
            ];
        }

        if ($skipped > 0) {
            $log("{$skipped} defaults write ".Str::plural('line', $skipped).' in '.basename($manifest)." can't be compared");
        }

        return $writes;
    }

    /**
     * words(), with -g and -globalDomain spelled NSGlobalDomain the way `defaults read` prints it.
     *
     * @return list<string>
     */
    private function writeWords(string $rest): array
    {
        $words = $this->words($rest);

        if (in_array($words[0] ?? '', ['-g', '-globalDomain'], true)) {
            $words[0] = 'NSGlobalDomain';
        }

        return $words;
    }

    /**
     * Splits the rest of the line the way the shell would, as far as that goes without running
     * it: quotes come off, $HOME and an unquoted leading ~ are filled in, and a trailing comment
     * is dropped.
     *
     * @return list<string> empty for a line with any other $, a backtick, ~name for another
     *                      user's home, or a second command on it
     */
    private function words(string $rest): array
    {
        $home = $this->home;
        $words = [];

        preg_match_all(self::WORD, $rest, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

        foreach ($matches as [, $double, $single, $bare]) {
            if ($single !== null) {
                $words[] = $single;

                continue;
            }

            if ($bare !== null && str_starts_with($bare, '#')) {
                break;
            }

            $bare = $bare === null ? null : Home::expand($bare, $home);

            $word = str_replace(['${HOME}', '$HOME'], $home, $double ?? $bare);

            if (strpbrk($word, '$`') !== false || ($bare !== null && (strpbrk($bare, ';&|') !== false || str_starts_with($bare, '~')))) {
                return [];
            }

            // Inside double quotes only \\ and \" are left to undo, since a line with $ or a backtick
            // was turned away above. Any other backslash stays, as it does in the shell.
            $words[] = $double === null ? $word : strtr($word, ['\\\\' => '\\', '\\"' => '"']);
        }

        return $words;
    }

    /**
     * The line with the last word before any comment, which is the value, swapped for $word.
     */
    public function withValue(string $line, string $word): string
    {
        preg_match('/^\s*defaults\s+write\s+/', $line, $prefix);
        preg_match_all(self::WORD, $line, $matches, PREG_OFFSET_CAPTURE, strlen($prefix[0]));
        $value = $matches[0][0];

        foreach ($matches[0] as $match) {
            if (str_starts_with($match[0], '#')) {
                break;
            }

            $value = $match;
        }

        return substr_replace($line, $word, $value[1], strlen($value[0]));
    }

    /**
     * Puts the line after the script's last `defaults write` for the same domain, or else after
     * its last one for any domain, indented like that line. With neither it goes at the end, and
     * an empty script gets a shebang first.
     */
    public function withLine(string $contents, string $domain, string $line): string
    {
        if (trim($contents) === '') {
            return "#!/usr/bin/env bash\n\n{$line}\n";
        }

        $lines = explode("\n", $contents);
        $last = null;
        $lastInDomain = null;

        foreach ($lines as $index => $existing) {
            // One that goes on to the next line can't have a line put straight after it.
            if (! preg_match('/^\s*defaults\s+write\s+(.+)$/', $existing, $match) || str_ends_with(rtrim($existing), '\\')) {
                continue;
            }

            $last = $index;

            if (($this->writeWords($match[1])[0] ?? null) === $domain) {
                $lastInDomain = $index;
            }
        }

        $anchor = $lastInDomain ?? $last;

        if ($anchor === null) {
            return $contents.(str_ends_with($contents, "\n") ? '' : "\n")."{$line}\n";
        }

        preg_match('/^\s*/', $lines[$anchor], $indent);
        array_splice($lines, $anchor + 1, 0, [$indent[0].$line]);

        return implode("\n", $lines);
    }

    /**
     * $value as one shell word that words() reads back the same: bare when nothing in it needs
     * quoting, else in single quotes, or in double quotes when it has a single quote.
     *
     * @throws RuntimeException for a line break, or a single quote with a $ or a backtick
     */
    public function shellWord(string $value): string
    {
        if (preg_match('/^[\w.\/:@=+,-]+$/', $value)) {
            return $value;
        }

        if (str_contains($value, "\n")) {
            throw new RuntimeException("{$value} has a line break, which one line can't write");
        }

        if (! str_contains($value, "'")) {
            return "'{$value}'";
        }

        if (strpbrk($value, '$`') !== false) {
            throw new RuntimeException("{$value} has a single quote and a \$ or backtick, so the script can't quote it");
        }

        return '"'.addcslashes($value, '\\"').'"';
    }

    /**
     * What a line writes for a value `defaults read` printed. A boolean prints as 1 or 0 and is
     * written as true or false.
     *
     * @param  ?string  $type  the line's type flag, null for none
     *
     * @throws RuntimeException when a line with no type would take the value for a flag or a plist
     */
    public function valueFor(?string $type, string $current): string
    {
        if (in_array($type, ['-bool', '-boolean'], true)) {
            return $current === '1' ? 'true' : 'false';
        }

        if ($type === null && ! $this->isPlain($current)) {
            throw new RuntimeException("{$current} needs a type flag in the line to be written as it is");
        }

        return $current;
    }

    /**
     * Whether `defaults write` with no type stores $value as the string it is, rather than
     * reading it as a flag or as an array or dict.
     */
    private function isPlain(string $value): bool
    {
        return (is_numeric($value) || ! str_starts_with($value, '-')) && ! preg_match('/^\s*[({<]/', $value);
    }

    /**
     * @param  array{type: ?string, value: string}  $write
     * @param  string  $current  what `defaults read` printed, which is 1 or 0 for a boolean
     */
    public function matches(array $write, string $current): bool
    {
        return match ($write['type']) {
            '-bool', '-boolean' => $current === (in_array(strtolower($write['value']), ['true', 'yes', '1'], true) ? '1' : '0'),
            '-float' => is_numeric($current) && (float) $current === (float) $write['value'],
            default => $current === $write['value'],
        };
    }
}
