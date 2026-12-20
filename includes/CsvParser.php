<?php
/**
 * CSV Parser - reads, parses and filters events.
 *
 * Shared between REST API endpoint and PHP frontend rendering.
 *
 * @package DiviCsvEvents\Includes
 * @since 1.0.0
 */

namespace DiviCsvEvents\Includes;

if ( ! defined( 'ABSPATH' ) ) {
    die( 'Direct access forbidden.' );
}

class CsvParser {

    private static $accepted_headers = [
        [ 'date', 'datum' ],
        [ 'time', 'uhrzeit' ],
        [ 'title', 'titel' ],
        [ 'location', 'ort' ],
        [ 'description', 'beschreibung' ],
        [ 'address', 'adresse' ],   // optional 6th column (v1.2.0+)
        [ 'end date', 'enddate', 'end_date', 'enddatum' ], // optional 7th column (v1.3.0+)
        [ 'link', 'url' ],          // optional 8th column (v1.3.0+)
    ];

    /**
     * Parse from a CSV file URL (reads file, caches, filters).
     *
     * @return array Events or ['error' => message].
     */
    public static function parseUrl( $csv_url, $period = 'year', $count = 0, $show_past = false, $period_count = 1, $period_offset = 0 ) {
        $result = self::load_csv_cached( $csv_url );

        if ( isset( $result['error'] ) ) {
            return $result;
        }

        return self::apply_filters( $result, $period, $count, $show_past, $period_count, $period_offset );
    }

    /**
     * Parse from a CSV text string (no file I/O, content-hash caching).
     *
     * @return array Events or ['error' => message].
     */
    public static function parseString( $csv_text, $period = 'year', $count = 0, $show_past = false, $period_count = 1, $period_offset = 0 ) {
        // Cache stores pre-filter events — filter params (period/count/show_past) apply on each call, so variations don't bust the hit rate.
        if ( '' === trim( (string) $csv_text ) ) {
            return [];
        }

        $cache_key = 'dcsve_csv_str_' . md5( $csv_text );
        $cached    = function_exists( 'get_transient' ) ? get_transient( $cache_key ) : false;

        if ( false === $cached ) {
            $cached = self::parseCsvText( $csv_text );
            if ( function_exists( 'set_transient' ) && ! isset( $cached['error'] ) ) {
                set_transient( $cache_key, $cached, 5 * MINUTE_IN_SECONDS );
            }
        }

        if ( isset( $cached['error'] ) ) {
            return $cached;
        }

        return self::apply_filters( $cached, $period, $count, $show_past, $period_count, $period_offset );
    }

    /**
     * Pure text → events. No caching, no filtering. Returns raw events or ['error' => ...].
     *
     * Used directly from unit tests and as the shared backend of parseUrl / parseString.
     */
    public static function parseCsvText( $csv_text ) {
        $csv_text = (string) $csv_text;

        if ( str_starts_with( $csv_text, "\xEF\xBB\xBF" ) ) {
            $csv_text = substr( $csv_text, 3 );
        }

        $csv_text = str_replace( [ "\r\n", "\r" ], "\n", $csv_text );
        $lines    = explode( "\n", $csv_text );
        $lines    = array_values( array_filter( $lines, static fn( $l ) => '' !== trim( $l ) ) );

        if ( empty( $lines ) ) {
            return [];
        }

        $header = str_getcsv( array_shift( $lines ), ';', '"', '\\' );
        $header_error = self::validate_header( $header );
        if ( '' !== $header_error ) {
            return [ 'error' => $header_error ];
        }

        $events = [];
        foreach ( $lines as $line ) {
            $row = str_getcsv( $line, ';', '"', '\\' );
            if ( count( $row ) < 3 ) {
                continue;
            }

            $date        = trim( $row[0] ?? '' );
            $time        = trim( $row[1] ?? '' );
            $title       = trim( $row[2] ?? '' );
            $location    = trim( $row[3] ?? '' );
            $description = trim( $row[4] ?? '' );
            $address     = trim( $row[5] ?? '' );
            $end_date    = self::sanitize_end_date( trim( $row[6] ?? '' ), $date );
            $link        = self::sanitize_link( trim( $row[7] ?? '' ) );

            if ( '' === $date || '' === $title ) {
                continue;
            }
            if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
                continue;
            }

            [ $start_time, $end_time ] = self::parse_time_field( $time );

            $events[] = compact(
                'date', 'time', 'start_time', 'end_time',
                'title', 'location', 'description', 'address',
                'end_date', 'link'
            );
        }

        usort( $events, static fn( $a, $b ) =>
            strcmp( $a['date'] . ' ' . $a['time'], $b['date'] . ' ' . $b['time'] )
        );

        return $events;
    }

    /**
     * Split the raw time string into start_time and end_time.
     *
     * Accepts:
     *   "HH:MM"          → start only, end empty
     *   "HH:MM-HH:MM"    → both set; overnight detected later by caller via string compare
     *   ""               → both empty
     *   anything else    → kept as start_time, end empty (emission layer handles)
     */
    private static function parse_time_field( string $time ): array {
        $time = trim( $time );
        if ( '' === $time ) {
            return [ '', '' ];
        }

        if ( preg_match( '/^(\d{1,2}:\d{2})\s*-\s*(\d{1,2}:\d{2})$/', $time, $m ) ) {
            return [ self::pad_hhmm( $m[1] ), self::pad_hhmm( $m[2] ) ];
        }

        return [ $time, '' ];
    }

    /**
     * Keep an end date only when it is well-formed and strictly after the start date.
     */
    private static function sanitize_end_date( string $end_date, string $date ): string {
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $end_date ) ) {
            return '';
        }
        return $end_date > $date ? $end_date : '';
    }

    /**
     * Only absolute http(s) URLs are accepted; anything else is dropped.
     */
    private static function sanitize_link( string $link ): string {
        if ( ! preg_match( '#^https?://#i', $link ) ) {
            return '';
        }
        return false !== filter_var( $link, FILTER_VALIDATE_URL ) ? $link : '';
    }

    /**
     * Left-pad single-digit hour: "9:00" → "09:00". Leaves "09:00" unchanged.
     */
    private static function pad_hhmm( string $v ): string {
        if ( preg_match( '/^(\d):(\d{2})$/', $v, $m ) ) {
            return '0' . $m[1] . ':' . $m[2];
        }
        return $v;
    }

    private static function validate_header( $header ) {
        if ( ! $header || count( $header ) < 3 ) {
            return 'Invalid CSV header: header row must have at least 3 columns.';
        }

        $normalized = array_map( static fn( $c ) => strtolower( trim( (string) $c ) ), $header );
        $missing    = [];

        for ( $i = 0; $i < 3; $i++ ) {
            if ( ! isset( $normalized[ $i ] ) || ! in_array( $normalized[ $i ], self::$accepted_headers[ $i ], true ) ) {
                $missing[] = implode( '/', array_map( 'ucfirst', self::$accepted_headers[ $i ] ) );
            }
        }

        if ( ! empty( $missing ) ) {
            $found = implode( ';', array_map( static fn( $c ) => trim( (string) $c ), $header ) );
            return sprintf(
                'Invalid CSV header. Expected: Date/Datum;Time/Uhrzeit;Title/Titel;Location/Ort;Description/Beschreibung — Found: %s',
                $found
            );
        }

        return '';
    }

    private static function apply_filters( array $events, $period, $count, $show_past, $period_count, $period_offset = 0 ) {
        if ( empty( $events ) ) {
            return [];
        }

        $events = self::filter_events( $events, $period, $show_past, $period_count, $period_offset );

        if ( $count > 0 ) {
            $events = array_slice( $events, 0, $count );
        }

        return $events;
    }

    // --- URL-based helpers ---

    private static function load_csv_cached( $csv_url ) {
        if ( empty( $csv_url ) ) {
            return [];
        }

        $csv_path = self::resolve_local_path( $csv_url );
        if ( ! $csv_path || ! file_exists( $csv_path ) ) {
            return [];
        }

        $cache_key = 'dcsve_csv_' . md5( $csv_url . filemtime( $csv_path ) );
        $cached    = get_transient( $cache_key );

        if ( false !== $cached ) {
            return $cached;
        }

        $raw    = file_get_contents( $csv_path );
        $result = false === $raw ? [] : self::parseCsvText( $raw );

        if ( ! isset( $result['error'] ) ) {
            set_transient( $cache_key, $result, 5 * MINUTE_IN_SECONDS );
        }

        return $result;
    }

    private static function resolve_local_path( $url ) {
        $attachment_id = attachment_url_to_postid( $url );
        if ( $attachment_id ) {
            $path = get_attached_file( $attachment_id );
            if ( $path && file_exists( $path ) ) {
                return $path;
            }
        }

        $upload_dir  = wp_upload_dir();
        $upload_url  = $upload_dir['baseurl'];
        $upload_path = $upload_dir['basedir'];

        if ( str_starts_with( $url, $upload_url ) ) {
            $relative = substr( $url, strlen( $upload_url ) );
            $path     = $upload_path . $relative;
            if ( file_exists( $path ) ) {
                return $path;
            }
        }

        return false;
    }

    private static function filter_events( $events, $period, $show_past, $period_count = 1, $period_offset = 0 ) {
        $today = wp_date( 'Y-m-d' );

        // Multi-day events stay visible until their end date has passed.
        if ( ! $show_past ) {
            $events = array_filter( $events, static fn( $e ) => self::last_day( $e ) >= $today );
            $events = array_values( $events );
        }

        if ( 'all' === $period ) {
            return $events;
        }

        [ $start_date, $end_date ] = self::period_window( (string) $period, (int) $period_count, (int) $period_offset, $today );
        $effective_start           = $show_past ? $start_date : max( $start_date, $today );

        return array_values( array_filter(
            $events,
            static fn( $e ) => self::last_day( $e ) >= $effective_start && $e['date'] <= $end_date
        ) );
    }

    /**
     * First and last day of a period around $today: the current one (offset 0) or one of the
     * following ones (offset 1 = next week/month/quarter/year, each $period_count units long).
     * Mirrored in frontend.js (periodWindow).
     *
     * @return array{0: string, 1: string} Y-m-d dates.
     */
    public static function period_window( string $period, int $period_count, int $offset, string $today ): array {
        $n     = max( 1, $period_count );
        $shift = max( 0, $offset ) * $n;
        $day   = new \DateTimeImmutable( $today );
        $year  = (int) $day->format( 'Y' );
        $month = (int) $day->format( 'n' );

        switch ( $period ) {
            case 'week':
                $monday = $day->modify( '-' . ( (int) $day->format( 'N' ) - 1 ) . ' days' )->modify( '+' . ( $shift * 7 ) . ' days' );
                return [ $monday->format( 'Y-m-d' ), $monday->modify( '+' . ( $n * 7 - 1 ) . ' days' )->format( 'Y-m-d' ) ];
            case 'month':
                $first = $day->setDate( $year, $month, 1 )->modify( '+' . $shift . ' months' );
                return [ $first->format( 'Y-m-d' ), $first->modify( '+' . ( $n - 1 ) . ' months' )->format( 'Y-m-t' ) ];
            case 'quarter':
                $q_start = ( (int) floor( ( $month - 1 ) / 3 ) ) * 3 + 1;
                $first   = $day->setDate( $year, $q_start, 1 )->modify( '+' . ( $shift * 3 ) . ' months' );
                return [ $first->format( 'Y-m-d' ), $first->modify( '+' . ( $n * 3 - 1 ) . ' months' )->format( 'Y-m-t' ) ];
            case 'year':
            default:
                $y = $year + $shift;
                return [ sprintf( '%04d-01-01', $y ), sprintf( '%04d-12-31', $y + $n - 1 ) ];
        }
    }

    /**
     * What a following period is called in the "Vorschau auf …" line: "2027", "Januar 2027",
     * "Q1 2027" or "4. bis 10. Januar 2027". Mirrored in frontend.js and edit.tsx.
     *
     * @param string[] $months Month names, index 1-12.
     */
    public static function period_label( string $period, int $period_count, int $offset, string $today, array $months ): string {
        [ $start, $end ] = self::period_window( $period, $period_count, $offset, $today );
        $n     = max( 1, $period_count );
        /* translators: range of two periods, e.g. "2027 bis 2028"; %1$s start, %2$s end */
        $range = __( '%1$s bis %2$s', 'divi-csv-events' );
        $mon   = static fn( string $d ) => ( $months[ (int) substr( $d, 5, 2 ) ] ?? '' ) . ' ' . substr( $d, 0, 4 );
        $qtr   = static fn( string $d ) => 'Q' . ( (int) floor( ( (int) substr( $d, 5, 2 ) - 1 ) / 3 ) + 1 ) . ' ' . substr( $d, 0, 4 );

        switch ( $period ) {
            case 'week':
                return self::day_range( $start, $end, $months );
            case 'month':
                return 1 === $n ? $mon( $start ) : sprintf( $range, $mon( $start ), $mon( $end ) );
            case 'quarter':
                return 1 === $n ? $qtr( $start ) : sprintf( $range, $qtr( $start ), $qtr( $end ) );
            case 'year':
            default:
                return 1 === $n ? substr( $start, 0, 4 ) : sprintf( $range, substr( $start, 0, 4 ), substr( $end, 0, 4 ) );
        }
    }

    /**
     * "4. bis 10. Januar 2027", "29. März bis 4. April 2027", "28. Dezember 2026 bis 3. Januar 2027".
     */
    private static function day_range( string $start, string $end, array $months ): string {
        /* translators: date range, e.g. "4. bis 10. Januar 2027"; %1$s start, %2$s end */
        $range = __( '%1$s bis %2$s', 'divi-csv-events' );
        $d     = static fn( string $x ) => (int) substr( $x, 8, 2 ) . '.';
        $m     = static fn( string $x ) => $months[ (int) substr( $x, 5, 2 ) ] ?? '';
        $y     = static fn( string $x ) => substr( $x, 0, 4 );
        if ( $y( $start ) !== $y( $end ) ) {
            return sprintf( $range, $d( $start ) . ' ' . $m( $start ) . ' ' . $y( $start ), $d( $end ) . ' ' . $m( $end ) . ' ' . $y( $end ) );
        }
        if ( substr( $start, 5, 2 ) !== substr( $end, 5, 2 ) ) {
            return sprintf( $range, $d( $start ) . ' ' . $m( $start ), $d( $end ) . ' ' . $m( $end ) . ' ' . $y( $end ) );
        }
        return sprintf( $range, $d( $start ), $d( $end ) . ' ' . $m( $end ) . ' ' . $y( $end ) );
    }

    private static function last_day( array $event ): string {
        return '' !== ( $event['end_date'] ?? '' ) ? $event['end_date'] : $event['date'];
    }
}
