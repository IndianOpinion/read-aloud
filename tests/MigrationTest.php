<?php

declare(strict_types=1);

namespace IndianOpinion\ReadAloud\Tests;

use IndianOpinion\ReadAloud\Plugin;

/**
 * Issue #33: a failed or partial migration must not stamp the schema
 * version, so the next load retries it.
 */
final class MigrationTest extends TestCase
{
    public function testAPartialMigrationIsNotStampedAndIsRetried(): void
    {
        update_option(Plugin::DB_VERSION_OPTION, '0', false);
        $this->ledger->missing = ['wp_read_aloud_days.flags'];
        $this->ledger->ddlFails = true;

        $this->plugin->init();
        $this->assertSame(1, $this->ledger->installs);
        $this->assertSame('0', get_option(Plugin::DB_VERSION_OPTION), 'not stamped while a column is missing');

        $this->ledger->ddlFails = false;
        $this->plugin->init();
        $this->assertSame(2, $this->ledger->installs, 'retried on the next load');
        $this->assertSame([], $this->ledger->missingColumns());
        $this->assertSame('1', get_option(Plugin::DB_VERSION_OPTION), 'stamped once the column is there');

        $this->plugin->init();
        $this->assertSame(2, $this->ledger->installs, 'nothing to do once stamped');
    }

    public function testActivationDoesNotStampAnIncompleteSchema(): void
    {
        delete_option(Plugin::DB_VERSION_OPTION);
        $this->ledger->missing = ['wp_read_aloud_claims.money'];
        $this->ledger->ddlFails = true;

        $this->plugin->activate();
        $this->assertFalse(get_option(Plugin::DB_VERSION_OPTION));
    }
}
