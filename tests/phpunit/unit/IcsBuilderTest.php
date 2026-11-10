<?php
namespace DiviCsvEvents\Tests\Unit;

use DiviCsvEvents\Includes\IcsBuilder;
use PHPUnit\Framework\TestCase;

final class IcsBuilderTest extends TestCase {

    private \DateTimeZone $berlin;

    protected function setUp(): void {
        $this->berlin = new \DateTimeZone( 'Europe/Berlin' );
    }

    private function event( array $overrides = [] ): array {
        return array_merge( [
            'date'        => '2026-12-05',
            'time'        => '',
            'start_time'  => '',
            'end_time'    => '',
            'title'       => 'Königsschießen',
            'location'    => '',
            'description' => '',
            'address'     => '',
            'end_date'    => '',
            'link'        => '',
        ], $overrides );
    }

    private function build( array $events, ?\DateTimeZone $tz = null ): string {
        return IcsBuilder::build(
            $events,
            'Termine',
            'example.org',
            $tz ?? $this->berlin,
            new \DateTimeImmutable( '2026-11-01 08:00:00', new \DateTimeZone( 'UTC' ) )
        );
    }

    /** Unfolded content lines. */
    private function unfold( string $ics ): array {
        return explode( "\r\n", str_replace( "\r\n ", '', $ics ) );
    }

    private function lines( array $events ): array {
        return $this->unfold( $this->build( $events ) );
    }

    private function lineStartingWith( array $lines, string $prefix ): ?string {
        foreach ( $lines as $line ) {
            if ( str_starts_with( $line, $prefix ) ) {
                return $line;
            }
        }
        return null;
    }

    public function test_empty_events_still_valid_calendar(): void {
        $ics = $this->build( [] );
        $this->assertStringStartsWith( "BEGIN:VCALENDAR\r\n", $ics );
        $this->assertStringEndsWith( "END:VCALENDAR\r\n", $ics );
        $lines = $this->unfold( $ics );
        $this->assertContains( 'VERSION:2.0', $lines );
        $this->assertNotNull( $this->lineStartingWith( $lines, 'PRODID:' ) );
        $this->assertContains( 'CALSCALE:GREGORIAN', $lines );
        $this->assertNotContains( 'BEGIN:VEVENT', $lines );
    }

    public function test_header_contains_name_timezone_and_refresh(): void {
        $lines = $this->lines( [] );
        $this->assertContains( 'X-WR-CALNAME:Termine', $lines );
        $this->assertContains( 'X-WR-TIMEZONE:Europe/Berlin', $lines );
        $this->assertContains( 'REFRESH-INTERVAL;VALUE=DURATION:PT6H', $lines );
        $this->assertContains( 'X-PUBLISHED-TTL:PT6H', $lines );
    }

    public function test_offset_timezone_omits_x_wr_timezone(): void {
        $lines = $this->unfold( $this->build( [], new \DateTimeZone( '+01:00' ) ) );
        $this->assertNull( $this->lineStartingWith( $lines, 'X-WR-TIMEZONE' ) );
    }

    public function test_all_day_event_uses_date_values(): void {
        $lines = $this->lines( [ $this->event() ] );
        $this->assertContains( 'DTSTART;VALUE=DATE:20261205', $lines );
        $this->assertContains( 'DTEND;VALUE=DATE:20261206', $lines );
    }

    public function test_multi_day_all_day_end_is_exclusive(): void {
        $lines = $this->lines( [ $this->event( [ 'end_date' => '2026-12-07' ] ) ] );
        $this->assertContains( 'DTEND;VALUE=DATE:20261208', $lines );
    }

    public function test_timed_event_without_end_gets_three_hours_in_utc(): void {
        $lines = $this->lines( [ $this->event( [ 'time' => '17:00', 'start_time' => '17:00' ] ) ] );
        $this->assertContains( 'DTSTART:20261205T160000Z', $lines );
        $this->assertContains( 'DTEND:20261205T190000Z', $lines );
    }

    public function test_timed_event_summer_time(): void {
        $lines = $this->lines( [ $this->event( [
            'date' => '2026-07-04', 'time' => '10:00-12:00', 'start_time' => '10:00', 'end_time' => '12:00',
        ] ) ] );
        $this->assertContains( 'DTSTART:20260704T080000Z', $lines );
        $this->assertContains( 'DTEND:20260704T100000Z', $lines );
    }

    public function test_timed_event_on_dst_change_day(): void {
        $lines = $this->lines( [ $this->event( [ 'date' => '2026-10-25', 'time' => '10:00', 'start_time' => '10:00' ] ) ] );
        $this->assertContains( 'DTSTART:20261025T090000Z', $lines );
    }

    public function test_overnight_end_rolls_to_next_day(): void {
        $lines = $this->lines( [ $this->event( [ 'time' => '22:00-02:00', 'start_time' => '22:00', 'end_time' => '02:00' ] ) ] );
        $this->assertContains( 'DTSTART:20261205T210000Z', $lines );
        $this->assertContains( 'DTEND:20261206T010000Z', $lines );
    }

    public function test_multi_day_with_times(): void {
        $lines = $this->lines( [ $this->event( [
            'date' => '2026-07-04', 'time' => '10:00-16:00', 'start_time' => '10:00', 'end_time' => '16:00',
            'end_date' => '2026-07-05',
        ] ) ] );
        $this->assertContains( 'DTSTART:20260704T080000Z', $lines );
        $this->assertContains( 'DTEND:20260705T140000Z', $lines );
    }

    public function test_multi_day_with_start_time_only_ends_three_hours_after_start_on_end_date(): void {
        $lines = $this->lines( [ $this->event( [ 'time' => '10:00', 'start_time' => '10:00', 'end_date' => '2026-12-06' ] ) ] );
        $this->assertContains( 'DTEND:20261206T120000Z', $lines );
    }

    public function test_non_hhmm_time_is_all_day_and_kept_in_description(): void {
        $lines = $this->lines( [ $this->event( [ 'time' => 'abends', 'start_time' => 'abends', 'description' => 'Mit Essen' ] ) ] );
        $this->assertContains( 'DTSTART;VALUE=DATE:20261205', $lines );
        $this->assertContains( 'DESCRIPTION:abends\nMit Essen', $lines );
    }

    public function test_location_combines_location_and_address(): void {
        $lines = $this->lines( [ $this->event( [ 'location' => 'Schützenhaus', 'address' => 'Am Wald 1, Schneverdingen' ] ) ] );
        $this->assertContains( 'LOCATION:Schützenhaus\, Am Wald 1\, Schneverdingen', $lines );

        $lines = $this->lines( [ $this->event( [ 'address' => 'Am Wald 1' ] ) ] );
        $this->assertContains( 'LOCATION:Am Wald 1', $lines );
    }

    public function test_link_sets_url_and_is_appended_to_description(): void {
        $lines = $this->lines( [ $this->event( [ 'link' => 'https://example.org/a', 'description' => 'Info' ] ) ] );
        $this->assertContains( 'URL:https://example.org/a', $lines );
        $this->assertContains( 'DESCRIPTION:Info\n\nhttps://example.org/a', $lines );
    }

    public function test_text_escaping(): void {
        $lines = $this->lines( [ $this->event( [ 'title' => 'A, B; C\\D', 'description' => "Zeile1\nZeile2" ] ) ] );
        $this->assertContains( 'SUMMARY:A\, B\; C\\\\D', $lines );
        $this->assertContains( 'DESCRIPTION:Zeile1\nZeile2', $lines );
    }

    public function test_dtstamp_uses_given_value(): void {
        $lines = $this->lines( [ $this->event() ] );
        $this->assertContains( 'DTSTAMP:20261101T080000Z', $lines );
    }

    public function test_uid_is_stable_and_scoped_to_host(): void {
        $first  = $this->lineStartingWith( $this->lines( [ $this->event() ] ), 'UID:' );
        $second = $this->lineStartingWith( $this->lines( [ $this->event() ] ), 'UID:' );
        $this->assertNotNull( $first );
        $this->assertSame( $first, $second );
        $this->assertStringEndsWith( '@example.org', $first );
    }

    public function test_duplicate_events_get_suffixed_uid(): void {
        $uids = array_values( array_filter(
            $this->lines( [ $this->event(), $this->event() ] ),
            static fn( $l ) => str_starts_with( $l, 'UID:' )
        ) );
        $this->assertCount( 2, $uids );
        $this->assertSame( str_replace( '@', '-2@', $uids[0] ), $uids[1] );
    }

    public function test_lines_end_with_crlf_and_are_folded_at_75_octets(): void {
        $ics = $this->build( [ $this->event( [ 'description' => str_repeat( 'x', 300 ) ] ) ] );
        $this->assertDoesNotMatchRegularExpression( "/(?<!\r)\n/", $ics );
        $physical = explode( "\r\n", rtrim( $ics, "\r\n" ) );
        $continued = 0;
        foreach ( $physical as $line ) {
            $this->assertLessThanOrEqual( 75, strlen( $line ), $line );
            if ( str_starts_with( $line, ' ' ) ) {
                $continued++;
            }
        }
        $this->assertGreaterThan( 0, $continued );
        $this->assertContains( 'DESCRIPTION:' . str_repeat( 'x', 300 ), $this->unfold( $ics ) );
    }

    public function test_folding_never_splits_multibyte_characters(): void {
        $ics = $this->build( [ $this->event( [ 'description' => str_repeat( 'ü', 200 ) ] ) ] );
        foreach ( explode( "\r\n", $ics ) as $line ) {
            $this->assertTrue( mb_check_encoding( $line, 'UTF-8' ), bin2hex( $line ) );
            $this->assertLessThanOrEqual( 75, strlen( $line ) );
        }
        $this->assertContains( 'DESCRIPTION:' . str_repeat( 'ü', 200 ), $this->unfold( $ics ) );
    }

    public function test_filter_from_month_keeps_current_month_onwards(): void {
        $events = [
            $this->event( [ 'date' => '2026-10-01', 'end_date' => '2026-10-31', 'title' => 'a' ] ),
            $this->event( [ 'date' => '2026-10-30', 'end_date' => '2026-11-02', 'title' => 'b' ] ),
            $this->event( [ 'date' => '2026-10-31', 'title' => 'c' ] ),
            $this->event( [ 'date' => '2026-11-01', 'title' => 'd' ] ),
            $this->event( [ 'date' => '2026-12-01', 'title' => 'e' ] ),
        ];
        $result = IcsBuilder::filter_from_month( $events, '2026-11-10' );
        $this->assertSame( [ 0, 1, 2 ], array_keys( $result ) );
        $this->assertSame( [ 'b', 'd', 'e' ], array_column( $result, 'title' ) );
    }

    public function test_webcal_url_replaces_scheme(): void {
        $this->assertSame( 'webcal://x.de/?rest_route=/a&b=1', IcsBuilder::webcal_url( 'https://x.de/?rest_route=/a&b=1' ) );
        $this->assertSame( 'webcal://x.de/f', IcsBuilder::webcal_url( 'http://x.de/f' ) );
    }

    public function test_google_url_encodes_query_string(): void {
        $this->assertSame(
            'https://calendar.google.com/calendar/render?cid=webcal%3A%2F%2Fx.de%2F%3Frest_route%3D%2Fdivi-csv-events%2Fv1%2Fics%26post_id%3D5%26n%3D0',
            IcsBuilder::google_url( 'https://x.de/?rest_route=/divi-csv-events/v1/ics&post_id=5&n=0' )
        );
    }
}
