<?php
/**
 * Builds an iCalendar (RFC 5545) feed for events, plus the subscribe links.
 *
 * Pure — no WordPress dependencies, so it is unit-testable without WP.
 *
 * @package DiviCsvEvents\Includes
 * @since 1.8.0
 */

namespace DiviCsvEvents\Includes;

if ( ! defined( 'ABSPATH' ) ) {
    die( 'Direct access forbidden.' );
}

class IcsBuilder {

    private const DEFAULT_DURATION_MINUTES = 180; // 3h fallback when only start_time is given (same as SchemaBuilder)
    private const REFRESH                  = 'PT6H';
    private const PRODID                   = '-//Divi CSV Events//DE';
    private const MAX_LINE_OCTETS          = 75;

    /**
     * Build the complete VCALENDAR text.
     *
     * Timed events are written in UTC, so clients show them correctly in any
     * local timezone and no VTIMEZONE block is needed.
     *
     * @param array               $events        Event arrays as produced by CsvParser::parseCsvText.
     * @param string              $calendar_name X-WR-CALNAME.
     * @param string              $host          Site host, used to scope UIDs.
     * @param \DateTimeZone       $tz            Timezone the CSV dates/times are in.
     * @param \DateTimeImmutable  $dtstamp       Stable DTSTAMP (last change of the source).
     */
    public static function build( array $events, string $calendar_name, string $host, \DateTimeZone $tz, \DateTimeImmutable $dtstamp ): string {
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:' . self::PRODID,
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:' . self::escape( $calendar_name ),
        ];
        // Offsets like "+01:00" are not valid timezone names for clients.
        if ( str_contains( $tz->getName(), '/' ) ) {
            $lines[] = 'X-WR-TIMEZONE:' . $tz->getName();
        }
        $lines[] = 'REFRESH-INTERVAL;VALUE=DURATION:' . self::REFRESH;
        $lines[] = 'X-PUBLISHED-TTL:' . self::REFRESH;

        $stamp    = self::utc( $dtstamp );
        $uid_seen = [];
        foreach ( $events as $event ) {
            $lines = array_merge( $lines, self::build_event( $event, $host, $tz, $stamp, $uid_seen ) );
        }

        $lines[] = 'END:VCALENDAR';

        return implode( "\r\n", array_map( [ self::class, 'fold' ], $lines ) ) . "\r\n";
    }

    /**
     * Keep events whose last day is in or after the month of $today.
     *
     * @param array  $events Event arrays.
     * @param string $today  Y-m-d in the site timezone.
     */
    public static function filter_from_month( array $events, string $today ): array {
        $month_start = substr( $today, 0, 7 ) . '-01';

        return array_values( array_filter(
            $events,
            static fn( $e ) => ( '' !== ( $e['end_date'] ?? '' ) ? $e['end_date'] : $e['date'] ) >= $month_start
        ) );
    }

    public static function webcal_url( string $url ): string {
        return (string) preg_replace( '#^https?://#i', 'webcal://', $url );
    }

    public static function google_url( string $feed_url ): string {
        return 'https://calendar.google.com/calendar/render?cid=' . rawurlencode( self::webcal_url( $feed_url ) );
    }

    private static function build_event( array $event, string $host, \DateTimeZone $tz, string $stamp, array &$uid_seen ): array {
        $date       = (string) ( $event['date'] ?? '' );
        $start_time = (string) ( $event['start_time'] ?? '' );
        $end_time   = (string) ( $event['end_time'] ?? '' );
        $end_date   = (string) ( $event['end_date'] ?? '' );
        $title      = (string) ( $event['title'] ?? '' );
        $raw_time   = trim( (string) ( $event['time'] ?? '' ) );
        $link       = (string) ( $event['link'] ?? '' );

        $base = md5( $date . '|' . $start_time . '|' . $title );
        $uid_seen[ $base ] = ( $uid_seen[ $base ] ?? 0 ) + 1;
        $uid  = $base . ( $uid_seen[ $base ] > 1 ? '-' . $uid_seen[ $base ] : '' ) . '@' . $host;

        $has_end_date = '' !== $end_date && $end_date > $date;
        $timed        = self::is_hhmm( $start_time );

        $out = [
            'BEGIN:VEVENT',
            'UID:' . $uid,
            'DTSTAMP:' . $stamp,
        ];

        if ( $timed ) {
            $start = self::local( $date, $start_time, $tz );
            if ( $has_end_date ) {
                $end = self::is_hhmm( $end_time )
                    ? self::local( $end_date, $end_time, $tz )
                    : self::local( $end_date, $start_time, $tz )->modify( '+' . self::DEFAULT_DURATION_MINUTES . ' minutes' );
            } elseif ( self::is_hhmm( $end_time ) ) {
                $end = self::local( $date, $end_time, $tz );
                if ( $end_time < $start_time ) {
                    $end = $end->modify( '+1 day' ); // Overnight.
                }
            } else {
                $end = $start->modify( '+' . self::DEFAULT_DURATION_MINUTES . ' minutes' );
            }
            $out[] = 'DTSTART:' . self::utc( $start );
            $out[] = 'DTEND:' . self::utc( $end );
        } else {
            $last  = new \DateTimeImmutable( $has_end_date ? $end_date : $date );
            $out[] = 'DTSTART;VALUE=DATE:' . str_replace( '-', '', $date );
            $out[] = 'DTEND;VALUE=DATE:' . $last->modify( '+1 day' )->format( 'Ymd' ); // Exclusive.
        }

        $out[] = 'SUMMARY:' . self::escape( $title );

        $location = implode( ', ', array_filter( [
            trim( (string) ( $event['location'] ?? '' ) ),
            trim( (string) ( $event['address'] ?? '' ) ),
        ], 'strlen' ) );
        if ( '' !== $location ) {
            $out[] = 'LOCATION:' . self::escape( $location );
        }

        // A time text that is not HH:MM ("abends") would otherwise be lost.
        $description = implode( "\n", array_filter( [
            $timed ? '' : $raw_time,
            trim( (string) ( $event['description'] ?? '' ) ),
        ], 'strlen' ) );
        if ( '' !== $link ) {
            $description = '' === $description ? $link : $description . "\n\n" . $link;
        }
        if ( '' !== $description ) {
            $out[] = 'DESCRIPTION:' . self::escape( $description );
        }
        if ( '' !== $link ) {
            $out[] = 'URL:' . $link;
        }

        $out[] = 'END:VEVENT';

        return $out;
    }

    private static function is_hhmm( string $time ): bool {
        return 1 === preg_match( '/^\d{2}:\d{2}$/', $time );
    }

    private static function local( string $date, string $time, \DateTimeZone $tz ): \DateTimeImmutable {
        return new \DateTimeImmutable( "{$date} {$time}:00", $tz );
    }

    private static function utc( \DateTimeImmutable $dt ): string {
        return $dt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Ymd\THis\Z' );
    }

    /** RFC 5545 TEXT escaping. Backslash first, or the later escapes would be doubled. */
    private static function escape( string $text ): string {
        $text = str_replace( '\\', '\\\\', $text );
        $text = str_replace( [ ';', ',' ], [ '\\;', '\\,' ], $text );
        return str_replace( [ "\r\n", "\r", "\n" ], '\\n', $text );
    }

    /** Fold to 75 octets per physical line without splitting a UTF-8 character. */
    private static function fold( string $line ): string {
        if ( strlen( $line ) <= self::MAX_LINE_OCTETS ) {
            return $line;
        }

        $parts  = [];
        $offset = 0;
        $limit  = self::MAX_LINE_OCTETS;
        while ( $offset < strlen( $line ) ) {
            $chunk   = mb_strcut( $line, $offset, $limit, 'UTF-8' );
            $parts[] = $chunk;
            $offset += strlen( $chunk );
            $limit   = self::MAX_LINE_OCTETS - 1; // Continuation lines start with a space.
        }

        return implode( "\r\n ", $parts );
    }
}
