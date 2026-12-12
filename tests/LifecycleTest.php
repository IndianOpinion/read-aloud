<?php

declare(strict_types=1);

namespace IndianOpinion\ReadAloud\Tests;

use IndianOpinion\ReadAloud\Cli\Command;
use IndianOpinion\ReadAloud\Data\Records;
use IndianOpinion\ReadAloud\Data\Status;
use IndianOpinion\ReadAloud\Maintenance;
use IndianOpinion\ReadAloud\Uninstaller;
use IndianOpinion\ReadAloud\Tests\Support\MemoryLedger;
use IndianOpinion\ReadAloud\Plugin;
use IndianOpinion\ReadAloud\Storage\AudioStore;
use IndianOpinion\ReadAloud\Tests\Support\FakeStore;

/**
 * PRD 12.13, cases 95 to 101 and 5.2.
 */
final class LifecycleTest extends TestCase
{
    private function replace(\WP_Post $post): string
    {
        $old = $this->record($post->ID)->fileKey;
        $this->edit($post, str_replace('council', 'board ' . uniqid(), $post->post_content));
        $this->trigger($post->ID, 'update');
        $this->assertSame('done', $this->run_($post->ID));
        $this->plugin->review()->approve($post->ID, self::EDITOR);

        return $old;
    }

    /** Test 88 (case 95). */
    public function testOldFileDeletedAfterGrace(): void
    {
        $post = $this->approvedPost();
        $old = $this->replace($post);
        $path = $this->uploads . '/read-aloud/' . $old;
        $this->assertFileExists($path);
        $this->clock->advance(47 * 3600);
        $this->plugin->maintenance()->daily();
        $this->assertFileExists($path, 'cached HTML may still point to it');
        $this->clock->advance(2 * 3600);
        $this->plugin->maintenance()->daily();
        $this->assertFileDoesNotExist($path);
        $this->assertFileExists($this->uploads . '/read-aloud/' . $this->record($post->ID)->fileKey);
    }

    /** Test 89 (case 96). */
    public function testTrashHidesRestoreShows(): void
    {
        $post = $this->approvedPost();
        $calls = count($this->provider->requests);
        $post->post_status = 'trash';
        $this->plugin->onStatusHook($post->ID);
        $this->plugin->flushDeferred();
        $this->assertSame('', read_aloud_player($post->ID));
        $this->assertFileExists($this->uploads . '/read-aloud/' . $this->record($post->ID)->fileKey);
        $post->post_status = 'publish';
        $this->plugin->onStatusHook($post->ID);
        $this->assertSame([$post->ID => 'unchanged'], $this->plugin->flushDeferred());
        $this->assertNotSame('', read_aloud_player($post->ID));
        $this->assertSame($calls, count($this->provider->requests));
    }

    /** Test 90 (case 97). */
    public function testPermanentDeletion(): void
    {
        $post = $this->approvedPost();
        $key = $this->record($post->ID)->fileKey;
        $chunkDir = $this->plugin->cache()->directory() . '/' . $post->ID;
        $this->assertDirectoryExists($chunkDir);
        $this->plugin->onDelete($post->ID);
        $this->assertFileDoesNotExist($this->uploads . '/read-aloud/' . $key);
        $this->assertDirectoryDoesNotExist($chunkDir);
        $this->assertNull(read_aloud_get($post->ID));
    }

    /** Test 91 (case 98). */
    public function testRemoveAudio(): void
    {
        $post = $this->approvedPost();
        $key = $this->record($post->ID)->fileKey;
        $this->plugin->review()->remove($post->ID, self::EDITOR);
        $this->assertFileDoesNotExist($this->uploads . '/read-aloud/' . $key);
        $this->assertSame(Records::MODE_OFF, $this->plugin->records()->mode($post->ID));
        $this->assertSame('ineligible', $this->trigger($post->ID, 'update'));
        $this->assertSame([], \WpStub::cronFor('read_aloud_job'));
    }

    /** Test 92 (case 99). */
    public function testMissingFileAndVerifyRequeue(): void
    {
        $post = $this->approvedPost();
        $calls = count($this->provider->requests);
        unlink($this->uploads . '/read-aloud/' . $this->record($post->ID)->fileKey);
        $this->plugin->maintenance()->daily();
        $this->assertSame(Status::MISSING, $this->record($post->ID)->status);
        $this->assertSame('', read_aloud_player($post->ID));
        $this->assertSame('unchanged', $this->trigger($post->ID, 'update'), 'nothing regenerates automatically');
        $this->assertSame($calls, count($this->provider->requests));

        (new Command($this->plugin))->verify([], ['requeue' => true]);
        $this->assertSame(Status::QUEUED, $this->record($post->ID)->status);
        $this->assertCount(1, \WpStub::cronFor('read_aloud_job'));
    }

    /** Test 93 (case 100). */
    public function testChunkPruningAndCacheOff(): void
    {
        $post = $this->approvedPost();
        $dir = $this->plugin->cache()->directory() . '/' . $post->ID;
        $live = array_diff(glob($dir . '/*') ?: [], [$dir . '/index.html']);
        $this->assertNotEmpty($live);
        $this->replace($post);
        $all = array_diff(glob($dir . '/*') ?: [], [$dir . '/index.html']);
        $this->assertGreaterThan(count($live), count($all));
        $this->clock->advance(8 * 86400);
        $this->plugin->maintenance()->daily();
        $kept = array_diff(glob($dir . '/*') ?: [], [$dir . '/index.html']);
        $this->assertSame(count($this->record($post->ID)->toArray()['chunks']), count($kept));

        $this->settings(['chunk_cache' => false]);
        $plugin = new Plugin($this->clock, $this->ledger);
        Plugin::setInstance($plugin);
        $this->plugin = $plugin;
        $this->assertFalse($plugin->cache()->enabled());
        $other = $this->post(['post_title' => 'No cache']);
        $this->trigger($other->ID, 'generate');
        $this->assertSame('done', $this->run_($other->ID));
        $this->assertDirectoryDoesNotExist(dirname($dir) . '/' . $other->ID);
    }

    /** Test 94 (case 101). */
    public function testPruneOrphans(): void
    {
        $post = $this->approvedPost();
        $orphan = $this->uploads . '/read-aloud/2026/01/999-0123456789ab.mp3';
        mkdir(dirname($orphan), 0775, true);
        file_put_contents($orphan, 'x');
        $command = new Command($this->plugin);
        $command->prune([], ['dry-run' => true]);
        $this->assertContains('2026/01/999-0123456789ab.mp3', \WP_CLI::$lines);
        $this->assertFileExists($orphan);
        $command->prune([], []);
        $this->assertFileDoesNotExist($orphan);
        $this->assertFileExists($this->uploads . '/read-aloud/' . $this->record($post->ID)->fileKey);
    }

    /** Test 95 (section 5.2). */
    public function testCustomStoreFromFilter(): void
    {
        $store = new FakeStore();
        add_filter('read_aloud_store', fn (?AudioStore $s): AudioStore => $store);
        $plugin = new Plugin($this->clock, $this->ledger);
        Plugin::setInstance($plugin);
        $this->plugin = $plugin;
        $post = $this->approvedPost();
        $this->assertCount(1, array_filter($store->calls, fn (string $c): bool => str_starts_with($c, 'put:')));
        $this->assertStringContainsString('https://cdn.example.test/audio/', read_aloud_player($post->ID));
    }

    /** Schedule every plugin event on the current blog, the outdated one with an offset. */
    private static function scheduleAll(): void
    {
        Plugin::scheduleRecurring();
        wp_schedule_single_event(time() + 60, Maintenance::OUTDATED_HOOK, [50]);
        wp_schedule_single_event(time() + 60, 'read_aloud_job', [7]);
    }

    /** @return list<string> Plugin hooks still scheduled on the current blog. */
    private static function pluginEvents(): array
    {
        return array_values(array_filter(array_map(
            static fn (array $e): string => $e[1],
            array_filter(\WpStub::$cron, static fn (array $e): bool => $e[3] === \WpStub::$blog)
        ), static fn (string $hook): bool => in_array($hook, Plugin::CRON_HOOKS, true)));
    }

    /** Issue 20: deactivation clears the outdated-marking event, which carries an offset. */
    public function testDeactivationClearsEventsWithArguments(): void
    {
        $this->plugin->register(READ_ALOUD_FILE);
        self::scheduleAll();
        $this->assertContains(Maintenance::OUTDATED_HOOK, self::pluginEvents());
        (\WpStub::$lifecycle['deactivate'])(false);
        $this->assertSame([], self::pluginEvents());

        self::scheduleAll();
        Uninstaller::run(fn () => new MemoryLedger());
        $this->assertSame([], self::pluginEvents(), 'uninstall too');
    }

    /** Issue 21: network deactivation clears events on every site; a per-site deactivation only its own. */
    public function testNetworkDeactivationClearsEverySite(): void
    {
        \WpStub::$multisite = true;
        \WpStub::$sites = [1, 2, 3];
        foreach ([1, 2, 3] as $blog) {
            switch_to_blog($blog);
            self::scheduleAll();
        }
        switch_to_blog(2);
        Plugin::deactivate(false);
        $this->assertSame([], self::pluginEvents());
        switch_to_blog(3);
        $this->assertNotSame([], self::pluginEvents(), 'another site keeps its events');

        restore_current_blog();
        $this->plugin->register(READ_ALOUD_FILE);
        (\WpStub::$lifecycle['deactivate'])(true);
        foreach ([1, 2, 3] as $blog) {
            switch_to_blog($blog);
            $this->assertSame([], self::pluginEvents(), 'site ' . $blog);
        }
        restore_current_blog();
    }
}
