<?php
namespace DiviCsvEvents\Tests\Unit;

use DiviCsvEvents\Includes\CsvParser;
use PHPUnit\Framework\TestCase;

final class PeriodWindowTest extends TestCase {

    private const MONTHS = [ 1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember' ];

    /**
     * @dataProvider windows
     */
    public function test_period_window( string $period, int $count, int $offset, string $today, array $expected ): void {
        $this->assertSame( $expected, CsvParser::period_window( $period, $count, $offset, $today ) );
    }

    public static function windows(): array {
        return [
            'current year'                 => [ 'year', 1, 0, '2026-12-20', [ '2026-01-01', '2026-12-31' ] ],
            'next year'                    => [ 'year', 1, 1, '2026-12-20', [ '2027-01-01', '2027-12-31' ] ],
            'two years, next block'        => [ 'year', 2, 1, '2026-12-20', [ '2028-01-01', '2029-12-31' ] ],
            'current month'                => [ 'month', 1, 0, '2026-12-20', [ '2026-12-01', '2026-12-31' ] ],
            'next month across the year'   => [ 'month', 1, 1, '2026-12-20', [ '2027-01-01', '2027-01-31' ] ],
            'next month from 31 January'   => [ 'month', 1, 1, '2027-01-31', [ '2027-02-01', '2027-02-28' ] ],
            'three months, next block'     => [ 'month', 3, 1, '2026-11-15', [ '2027-02-01', '2027-04-30' ] ],
            'current quarter'              => [ 'quarter', 1, 0, '2026-12-20', [ '2026-10-01', '2026-12-31' ] ],
            'next quarter across the year' => [ 'quarter', 1, 1, '2026-12-20', [ '2027-01-01', '2027-03-31' ] ],
            'current week (Sunday)'        => [ 'week', 1, 0, '2026-12-20', [ '2026-12-14', '2026-12-20' ] ],
            'next week across the year'    => [ 'week', 1, 1, '2026-12-30', [ '2027-01-04', '2027-01-10' ] ],
            'two weeks, next block'        => [ 'week', 2, 1, '2026-12-16', [ '2026-12-28', '2027-01-10' ] ],
        ];
    }

    /**
     * @dataProvider labels
     */
    public function test_period_label( string $period, int $count, string $today, string $expected ): void {
        $this->assertSame( $expected, CsvParser::period_label( $period, $count, 1, $today, self::MONTHS ) );
    }

    public static function labels(): array {
        return [
            'year'                => [ 'year', 1, '2026-12-20', '2027' ],
            'two years'           => [ 'year', 2, '2026-12-20', '2028 bis 2029' ],
            'month'               => [ 'month', 1, '2026-12-20', 'Januar 2027' ],
            'quarter'             => [ 'quarter', 1, '2026-12-20', 'Q1 2027' ],
            'week in one month'   => [ 'week', 1, '2027-01-01', '4. bis 10. Januar 2027' ],
            'week across months'  => [ 'week', 1, '2027-03-25', '29. März bis 4. April 2027' ],
            'week across years'   => [ 'week', 1, '2026-12-23', '28. Dezember 2026 bis 3. Januar 2027' ],
        ];
    }
}
