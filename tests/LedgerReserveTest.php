<?php

declare(strict_types=1);

namespace IndianOpinion\ReadAloud\Tests;

use IndianOpinion\ReadAloud\Ledger\Caps;
use IndianOpinion\ReadAloud\Ledger\WpdbLedger;
use PHPUnit\Framework\TestCase as BaseTestCase;

/**
 * Issue 5: the day-row charge and its claim row are one reservation. A
 * failed claim insert must not leave the charge behind, because the stale
 * sweep only releases claims. The statements are checked here against a
 * scripted wpdb; tests/Integration runs the same paths against MySQL.
 */
final class LedgerReserveTest extends BaseTestCase
{
    /**
     * A wpdb that records statements and fails the ones a test names.
     */
    private function db(string $failOn = ''): \wpdb
    {
        return new class ($failOn) extends \wpdb {
            /** @var list<string> */
            public array $log = [];

            public function __construct(private string $failOn)
            {
            }

            /** The claim row get_row() returns, or null for a missing claim. */
            public ?array $claim = ['day' => '2026-11-15', 'chars' => 900, 'generations' => 1, 'money' => 30];

            public function query(string $query): int|bool
            {
                $this->log[] = $query;
                if ($this->failOn !== '' && str_starts_with($query, $this->failOn)) {
                    $this->rows_affected = 0;

                    return false;
                }
                // The conditional charge passes; inserts, updates and deletes touch one row.
                $this->rows_affected = preg_match('/^(INSERT INTO|UPDATE|DELETE)\b/', $query) === 1 ? 1 : 0;

                return $this->rows_affected;
            }

            public function get_row(?string $query = null, string $output = 'OBJECT'): mixed
            {
                $this->log[] = (string) $query;

                return $this->claim;
            }
        };
    }

    /**
     * @param list<string> $log
     * @return list<string>
     */
    private function shape(array $log): array
    {
        return array_map(static function (string $sql): string {
            if (str_contains($sql, 'reserved_chars = reserved_chars +')) {
                return 'charge';
            }
            if (str_contains($sql, 'reserved_chars = reserved_chars -')) {
                return 'uncharge';
            }

            if (str_starts_with($sql, 'SELECT')) {
                return str_ends_with($sql, 'FOR UPDATE') ? 'SELECT claim FOR UPDATE' : 'SELECT claim';
            }
            if (str_starts_with($sql, 'UPDATE `wp_read_aloud_claims`')) {
                return 'UPDATE claim';
            }
            if (str_starts_with($sql, 'UPDATE `wp_read_aloud_days`')) {
                return 'UPDATE day';
            }

            return strtok($sql, ' (') . (str_starts_with($sql, 'INSERT INTO') ? ' claim' : '');
        }, array_values(array_filter($log, static fn (string $sql): bool => !str_starts_with($sql, 'INSERT IGNORE'))));
    }

    public function testAReservationIsChargedAndClaimedInOneTransaction(): void
    {
        $db = $this->db();
        $id = (new WpdbLedger($db))->reserve('2026-11-15', 900, 30, new Caps(10000, 5), false, 1000, 7);

        $this->assertIsString($id);
        $this->assertSame(['START', 'charge', 'INSERT claim', 'COMMIT'], $this->shape($db->log));
    }

    public function testAFailedClaimInsertTakesTheChargeBackAndReturnsNull(): void
    {
        $db = $this->db('INSERT INTO `wp_read_aloud_claims`');
        $id = (new WpdbLedger($db))->reserve('2026-11-15', 900, 30, new Caps(10000, 5), false, 1000, 7);

        $this->assertNull($id, 'no reservation id that points at a claim which does not exist');
        $this->assertSame(['START', 'charge', 'INSERT claim', 'uncharge', 'COMMIT'], $this->shape($db->log));
        $uncharge = $db->log[array_key_last($db->log) - 1];
        $this->assertStringContainsString('reserved_chars = reserved_chars - 900', $uncharge);
        $this->assertStringContainsString('reserved_generations = reserved_generations - 1', $uncharge);
        $this->assertStringContainsString('reserved_money = reserved_money - 30', $uncharge);
        $this->assertStringContainsString("WHERE day = '2026-11-15'", $uncharge);
    }

    public function testACapRefusalWritesNoClaim(): void
    {
        $db = $this->db('UPDATE `wp_read_aloud_days` SET reserved_chars = reserved_chars +');
        $this->assertNull((new WpdbLedger($db))->reserve('2026-11-15', 900, 0, new Caps(10, 5), false, 1000, 7));
        $this->assertSame(['START', 'charge', 'COMMIT'], $this->shape($db->log));
    }

    /**
     * Review of 5 December 2026: complete(), release() and settle() are two
     * writes each (the claim and the day row), with the same window as
     * reserve() had. Each now reads the claim, locked, and makes both
     * writes in one transaction.
     */
    public function testCompleteRemovesTheClaimAndMovesTheChargeInOneTransaction(): void
    {
        $db = $this->db();
        (new WpdbLedger($db))->complete('abc');

        $this->assertSame(['START', 'SELECT claim FOR UPDATE', 'DELETE', 'uncharge', 'COMMIT'], $this->shape($db->log));
        $this->assertStringContainsString('generations = generations + 1', $db->log[3]);
    }

    public function testReleaseRemovesTheClaimAndTheChargeInOneTransaction(): void
    {
        $db = $this->db();
        (new WpdbLedger($db))->release('abc');

        $this->assertSame(['START', 'SELECT claim FOR UPDATE', 'DELETE', 'uncharge', 'COMMIT'], $this->shape($db->log));
        $this->assertStringNotContainsString('generations = generations +', $db->log[3]);
    }

    public function testSettleReducesTheClaimAndUpdatesTheDayInOneTransaction(): void
    {
        $db = $this->db();
        (new WpdbLedger($db))->settle('abc', 900, 880, 30, 29, 2000);

        $this->assertSame(['START', 'SELECT claim FOR UPDATE', 'UPDATE claim', 'uncharge', 'COMMIT'], $this->shape($db->log));
        $this->assertStringContainsString('chars = chars + 880', $db->log[3]);
    }

    public function testAMissingClaimWritesNothing(): void
    {
        foreach (['complete', 'release', 'settle'] as $method) {
            $db = $this->db();
            $db->claim = null;
            $ledger = new WpdbLedger($db);
            $method === 'settle' ? $ledger->settle('gone', 1, 1, 0, 0) : $ledger->{$method}('gone');
            $this->assertSame(['START', 'SELECT claim FOR UPDATE', 'COMMIT'], $this->shape($db->log), $method);
        }
    }

    public function testAClaimAlreadyRemovedLeavesTheDayAlone(): void
    {
        foreach (['complete', 'release'] as $method) {
            $db = $this->db('DELETE FROM');
            (new WpdbLedger($db))->{$method}('abc');
            $this->assertSame(['START', 'SELECT claim FOR UPDATE', 'DELETE', 'COMMIT'], $this->shape($db->log), $method);
        }
    }
}
