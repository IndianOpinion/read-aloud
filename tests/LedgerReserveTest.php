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

            public function query(string $query): int|bool
            {
                $this->log[] = $query;
                if ($this->failOn !== '' && str_starts_with($query, $this->failOn)) {
                    $this->rows_affected = 0;

                    return false;
                }
                // The conditional charge passes; inserts and updates touch one row.
                $this->rows_affected = preg_match('/^(INSERT INTO|UPDATE)\b/', $query) === 1 ? 1 : 0;

                return $this->rows_affected;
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
}
