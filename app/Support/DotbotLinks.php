<?php

declare(strict_types=1);

namespace App\Support;

use App\Data\Link;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads the symlinks a Dotbot config asks for.
 */
final class DotbotLinks
{
    /**
     * @param  callable(string, string): string  $expand  turns a path and its base folder into an absolute path
     */
    public function __construct(private readonly mixed $expand) {}

    /**
     * Reads the link directives, with any defaults.link options merged in. Entries with an
     * "if:" are left out, since that runs a shell command.
     *
     * @param  callable(string): void  $log
     * @return list<Link>
     */
    public function links(string $config, callable $log): array
    {
        try {
            $directives = Yaml::parseFile($config);
        } catch (ParseException $e) {
            $log(basename($config)." isn't valid YAML: {$e->getMessage()}");

            return [];
        }

        $base = dirname($config);
        $defaults = [];
        $links = [];

        foreach (is_array($directives) ? $directives : [] as $directive) {
            if (! is_array($directive)) {
                continue;
            }

            $defaults = array_merge($defaults, (array) ($directive['defaults']['link'] ?? []));

            foreach ((array) ($directive['link'] ?? []) as $target => $entry) {
                $options = array_merge($defaults, is_array($entry) ? $entry : ['path' => $entry]);

                if (isset($options['if'])) {
                    $log("Skipped {$target} in ".basename($config).', it has an if: condition');

                    continue;
                }

                $target = ($this->expand)((string) $target, $base);
                array_push($links, ...$this->linksFor($options, $target, $base));
            }
        }

        return $links;
    }

    /**
     * One link, or one per match when glob is on. With no path, Dotbot uses the target's name
     * without its leading dot.
     *
     * @param  array<string, mixed>  $options  path, glob and prefix
     * @param  string  $target  absolute
     * @param  string  $base  the folder the config is in, which relative paths start from
     * @return list<Link>
     */
    private function linksFor(array $options, string $target, string $base): array
    {
        $path = $options['path'] ?? null;
        $path = is_string($path) ? $path : ltrim(basename($target), '.');

        if (! ($options['glob'] ?? false)) {
            return [new Link(($this->expand)($path, $base), $target)];
        }

        $prefix = (string) ($options['prefix'] ?? '');

        return array_map(
            fn (string $match) => new Link($match, "{$target}/{$prefix}".basename($match)),
            glob(($this->expand)($path, $base)) ?: [],
        );
    }
}
