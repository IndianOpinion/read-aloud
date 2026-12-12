<?php

declare(strict_types=1);

namespace IndianOpinion\ReadAloud\Tests;

use IndianOpinion\ReadAloud\Tools\PotBuilder;

/**
 * Issue 17: the plugin ships a translation template that matches its
 * strings, and loads translations for PHP and the editor script.
 */
final class TranslationTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        require_once dirname(__DIR__) . '/tools/PotBuilder.php';
    }

    private static function root(): string
    {
        return dirname(__DIR__);
    }

    public function testShippedTemplateIsCurrent(): void
    {
        $pot = (string) file_get_contents(self::root() . '/languages/read-aloud.pot');
        $shipped = PotBuilder::msgids($pot);
        $current = array_keys((new PotBuilder(self::root()))->strings());
        sort($shipped);
        sort($current);
        $this->assertSame($current, $shipped, 'languages/read-aloud.pot is out of date: run composer make-pot');
    }

    /** An independent sweep, so a gap in the builder cannot hide a string. */
    public function testEveryCallIsInTheTemplate(): void
    {
        $ids = PotBuilder::msgids((string) file_get_contents(self::root() . '/languages/read-aloud.pot'));
        $files = array_merge(
            [self::root() . '/read-aloud.php'],
            glob(self::root() . '/src/*.php') ?: [],
            glob(self::root() . '/src/*/*.php') ?: [],
            glob(self::root() . '/assets/*.js') ?: []
        );
        $seen = 0;
        foreach ($files as $file) {
            preg_match_all("/\\b(?:__|_e|esc_html__|esc_html_e|esc_attr__|esc_attr_e)\\(\\s*'((?:[^'\\\\]|\\\\.)*)'\\s*,\\s*'read-aloud'/", (string) file_get_contents($file), $m);
            foreach ($m[1] as $text) {
                $seen++;
                $this->assertContains(str_replace("\\'", "'", $text), $ids, basename($file));
            }
        }
        $this->assertGreaterThan(100, $seen);
    }

    public function testTranslationsAreLoaded(): void
    {
        $this->plugin->init();
        $this->assertSame(['read-aloud', dirname(READ_ALOUD_FILE) . '/languages'], \WpStub::$scriptTranslations['read-aloud-editor'] ?? null);
        $this->assertDirectoryExists(dirname(READ_ALOUD_FILE) . '/languages');
        $this->assertStringContainsString('Domain Path:       /languages', (string) file_get_contents(READ_ALOUD_FILE));
    }
}
