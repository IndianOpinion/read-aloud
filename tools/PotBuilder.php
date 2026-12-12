<?php

declare(strict_types=1);

namespace IndianOpinion\ReadAloud\Tools;

/**
 * Builds the translation template (languages/read-aloud.pot) from the
 * plugin's source without WP-CLI: the plugin header, every translation call
 * with the `read-aloud` domain in PHP, and every `__()` call in the editor
 * scripts. Only single-string calls exist in this plugin, so only those
 * forms are read; a test keeps the committed template in step with them.
 */
final class PotBuilder
{
    public const DOMAIN = 'read-aloud';

    /** Translation functions whose first argument is the text and second the domain. */
    private const PHP_FUNCTIONS = ['__', '_e', 'esc_html__', 'esc_html_e', 'esc_attr__', 'esc_attr_e'];

    /** Plugin header fields that WordPress translates. */
    private const HEADERS = ['Plugin Name', 'Plugin URI', 'Description', 'Author', 'Author URI'];

    public function __construct(private readonly string $root)
    {
    }

    /**
     * Every msgid with the places it is used, in order of first use.
     *
     * @return array<string, list<string>>
     */
    public function strings(): array
    {
        $out = [];
        $main = $this->root . '/read-aloud.php';
        $header = (string) file_get_contents($main);
        foreach (self::HEADERS as $field) {
            if (preg_match('/^[ \t\/*#@]*' . preg_quote($field, '/') . ':(.*)$/mi', $header, $m) === 1 && trim($m[1]) !== '') {
                $out[trim($m[1])][] = 'read-aloud.php';
            }
        }
        foreach ($this->files() as $file) {
            $relative = substr($file, strlen($this->root) + 1);
            $source = (string) file_get_contents($file);
            $found = str_ends_with($file, '.js') ? self::fromJs($source) : self::fromPhp($source);
            foreach ($found as [$text, $line]) {
                $out[$text][] = $relative . ':' . $line;
            }
        }

        return $out;
    }

    /** The template text. */
    public function pot(string $version): string
    {
        $pot = "# Copyright (C) Indian Opinion\n"
            . "# This file is distributed under the same license as the Read Aloud plugin.\n"
            . "msgid \"\"\n"
            . "msgstr \"\"\n"
            . '"Project-Id-Version: Read Aloud ' . $version . "\\n\"\n"
            . "\"Report-Msgid-Bugs-To: https://github.com/IndianOpinion/read-aloud/issues\\n\"\n"
            . "\"MIME-Version: 1.0\\n\"\n"
            . "\"Content-Type: text/plain; charset=UTF-8\\n\"\n"
            . "\"Content-Transfer-Encoding: 8bit\\n\"\n"
            . "\"X-Domain: " . self::DOMAIN . "\\n\"\n";
        foreach ($this->strings() as $text => $places) {
            $pot .= "\n#: " . implode(' ', $places) . "\n";
            if (preg_match('/%(\d+\$)?[sdfu]/', $text) === 1) {
                $pot .= "#, php-format\n";
            }
            $pot .= 'msgid "' . self::escape($text) . "\"\nmsgstr \"\"\n";
        }

        return $pot;
    }

    /**
     * Msgids in a template file.
     *
     * @return list<string>
     */
    public static function msgids(string $pot): array
    {
        preg_match_all('/^msgid "((?:[^"\\\\]|\\\\.)*)"$/m', $pot, $m);
        $ids = array_map(static fn (string $s): string => stripcslashes($s), $m[1]);

        return array_values(array_filter($ids, static fn (string $s): bool => $s !== ''));
    }

    /** @return list<string> */
    private function files(): array
    {
        $files = [$this->root . '/read-aloud.php', $this->root . '/uninstall.php'];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root . '/src', \FilesystemIterator::SKIP_DOTS));
        $php = [];
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $php[] = $file->getPathname();
            }
        }
        sort($php);
        $js = glob($this->root . '/assets/*.js');
        $js = $js === false ? [] : $js;
        sort($js);

        return array_merge($files, $php, $js);
    }

    /** @return list<array{0: string, 1: int}> */
    private static function fromPhp(string $source): array
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $out = [];
        $count = count($tokens);
        for ($i = 0; $i + 5 < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) || !in_array(ltrim($token[1], '\\'), self::PHP_FUNCTIONS, true)) {
                continue;
            }
            if ($tokens[$i + 1] !== '(' || !is_array($tokens[$i + 2]) || $tokens[$i + 2][0] !== T_CONSTANT_ENCAPSED_STRING || $tokens[$i + 3] !== ',') {
                continue;
            }
            $domain = $tokens[$i + 4];
            if (!is_array($domain) || $domain[0] !== T_CONSTANT_ENCAPSED_STRING || self::phpString($domain[1]) !== self::DOMAIN) {
                continue;
            }
            $out[] = [self::phpString($tokens[$i + 2][1]), $token[2]];
        }

        return $out;
    }

    /** @return list<array{0: string, 1: int}> */
    private static function fromJs(string $source): array
    {
        $out = [];
        preg_match_all("/\\b__\\(\\s*'((?:[^'\\\\]|\\\\.)*)'\\s*,\\s*'" . self::DOMAIN . "'\\s*\\)/", $source, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[1] as [$text, $offset]) {
            $out[] = [stripcslashes($text), substr_count(substr($source, 0, $offset), "\n") + 1];
        }

        return $out;
    }

    private static function phpString(string $literal): string
    {
        $quote = $literal[0];
        $body = substr($literal, 1, -1);
        if ($quote === "'") {
            return str_replace(["\\\\", "\\'"], ["\\", "'"], $body);
        }

        return stripcslashes($body);
    }

    private static function escape(string $text): string
    {
        return str_replace(["\\", '"', "\n", "\t"], ["\\\\", '\\"', '\\n', '\\t'], $text);
    }
}
