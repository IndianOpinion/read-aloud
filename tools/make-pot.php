<?php

/**
 * Writes languages/read-aloud.pot. Run from the plugin root:
 *     composer make-pot
 * `wp i18n make-pot . languages/read-aloud.pot` gives an equivalent file.
 */

declare(strict_types=1);

require __DIR__ . '/PotBuilder.php';

$root = dirname(__DIR__);
$header = (string) file_get_contents($root . '/read-aloud.php');
$version = preg_match('/^\s*\*\s*Version:\s*(\S+)/m', $header, $m) === 1 ? $m[1] : '0.0.0';
$builder = new IndianOpinion\ReadAloud\Tools\PotBuilder($root);
$target = $root . '/languages/read-aloud.pot';
if (file_put_contents($target, $builder->pot($version)) === false) {
    fwrite(STDERR, "Could not write {$target}\n");
    exit(1);
}
fwrite(STDOUT, sprintf("Wrote %s with %d strings.\n", 'languages/read-aloud.pot', count($builder->strings())));
