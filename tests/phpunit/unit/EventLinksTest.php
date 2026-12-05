<?php
namespace DiviCsvEvents\Tests\Unit;

use DiviCsvEvents\Includes\EventLinks;
use PHPUnit\Framework\TestCase;

final class EventLinksTest extends TestCase {

    private const MONTHS = [ 1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember' ];

    private function event( string $date, string $title, string $end = '', string $time = '', string $link = '' ): array {
        return [ 'date' => $date, 'end_date' => $end, 'start_time' => $time, 'title' => $title, 'link' => $link ];
    }

    public function test_key_is_short_hex_and_stable(): void {
        $key = EventLinks::key( 230347, 'Schützenfest Schneverdingen' );
        $this->assertMatchesRegularExpression( '/^[a-f0-9]{8}$/', $key );
        $this->assertSame( $key, EventLinks::key( 230347, 'Schützenfest Schneverdingen' ) );
    }

    public function test_key_ignores_case_and_whitespace_but_not_file_or_title(): void {
        $key = EventLinks::key( 1, 'Königsball' );
        $this->assertSame( $key, EventLinks::key( 1, '  KÖNIGSBALL ' ) );
        $this->assertSame( EventLinks::key( 1, 'Tag der  offenen Tür' ), EventLinks::key( 1, 'Tag der offenen Tür' ) );
        $this->assertNotSame( $key, EventLinks::key( 2, 'Königsball' ) );
        $this->assertNotSame( $key, EventLinks::key( 1, 'Königsball 2027' ) );
    }

    public function test_find_returns_next_upcoming_occurrence_of_the_title(): void {
        $events = [
            $this->event( '2026-11-07', 'Königsball', '', '', 'https://example.org/koenigsball/' ),
            $this->event( '2028-11-04', 'Königsball' ),
            $this->event( '2027-11-06', 'Königsball' ),
            $this->event( '2027-06-04', 'Schützenfest', '2027-06-06' ),
        ];
        $found = EventLinks::find( $events, 5, EventLinks::key( 5, 'Königsball' ), '2026-12-05' );
        $this->assertSame( '2027-11-06', $found['next']['date'] );
        $this->assertSame( '2026-11-07', $found['last']['date'] );
    }

    public function test_find_counts_a_running_multi_day_event_as_next(): void {
        $events = [ $this->event( '2027-07-20', 'Schießsportwochen', '2027-08-01' ) ];
        $found  = EventLinks::find( $events, 5, EventLinks::key( 5, 'Schießsportwochen' ), '2027-07-25' );
        $this->assertSame( '2027-07-20', $found['next']['date'] );
    }

    public function test_find_without_upcoming_keeps_the_latest_past_one(): void {
        $events = [
            $this->event( '2025-06-07', 'Schützenfest' ),
            $this->event( '2026-06-13', 'Schützenfest' ),
        ];
        $found = EventLinks::find( $events, 5, EventLinks::key( 5, 'Schützenfest' ), '2026-12-05' );
        $this->assertNull( $found['next'] );
        $this->assertSame( '2026-06-13', $found['last']['date'] );
    }

    public function test_find_same_day_uses_earliest_start_time(): void {
        $events = [
            $this->event( '2027-03-01', 'Training', '', '19:00' ),
            $this->event( '2027-03-01', 'Training', '', '17:00' ),
        ];
        $found = EventLinks::find( $events, 5, EventLinks::key( 5, 'Training' ), '2027-01-01' );
        $this->assertSame( '17:00', $found['next']['start_time'] );
    }

    public function test_find_ignores_other_titles_and_files(): void {
        $events = [ $this->event( '2027-11-06', 'Königsball' ) ];
        $this->assertSame( [ 'next' => null, 'last' => null ], EventLinks::find( $events, 5, EventLinks::key( 6, 'Königsball' ), '2026-12-05' ) );
    }

    public function test_titles_lists_each_title_once_with_next_date_upcoming_first(): void {
        $events = [
            $this->event( '2026-01-10', 'Jahreshauptversammlung' ),
            $this->event( '2027-11-06', 'Königsball' ),
            $this->event( '2026-11-07', 'Königsball' ),
            $this->event( '2027-06-04', 'Schützenfest', '2027-06-06' ),
            $this->event( '2027-01-01', '' ),
        ];
        $titles = EventLinks::titles( $events, 9, '2026-12-05' );
        $this->assertSame(
            [ 'Schützenfest', 'Königsball', 'Jahreshauptversammlung' ],
            array_column( array_values( $titles ), 'title' )
        );
        $this->assertSame( '2027-11-06', $titles[ EventLinks::key( 9, 'Königsball' ) ]['next'] );
        $this->assertNull( $titles[ EventLinks::key( 9, 'Jahreshauptversammlung' ) ]['next'] );
    }

    /**
     * @dataProvider dates
     */
    public function test_format_date( string $date, string $end, bool $two_digit, string $expected ): void {
        $this->assertSame( $expected, EventLinks::format_date( $date, $end, self::MONTHS, $two_digit ) );
    }

    public static function dates(): array {
        return [
            'single day, two digits'   => [ '2027-11-06', '', true, '06. November 2027' ],
            'single day, one digit'    => [ '2027-11-06', '', false, '6. November 2027' ],
            'same month'               => [ '2027-06-04', '2027-06-06', true, '04. bis 06. Juni 2027' ],
            'across months'            => [ '2027-07-20', '2027-08-01', false, '20. Juli bis 1. August 2027' ],
            'across years'             => [ '2027-12-28', '2028-01-02', false, '28. Dezember 2027 bis 2. Januar 2028' ],
            'end before start ignored' => [ '2027-06-04', '2027-06-01', true, '04. Juni 2027' ],
        ];
    }
}
