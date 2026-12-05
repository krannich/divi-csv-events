<?php
/**
 * Single-event links: /termin/<key> serves the next upcoming event of one title
 * from one CSV file of the media library as an iCalendar file ("add to calendar").
 *
 * The key is a short hash of the attachment ID and the event title, so a link keeps
 * working year after year: add next year's date to the CSV and the same link serves it.
 * Renaming the title or replacing the CSV by a new attachment changes the key.
 *
 * @package DiviCsvEvents\Includes
 * @since 1.9.0
 */

namespace DiviCsvEvents\Includes;

if ( ! defined( 'ABSPATH' ) ) {
    die( 'Direct access forbidden.' );
}

class EventLinks {

    public const QUERY_VAR = 'dcsve_event';

    private const KEY_LENGTH        = 8;
    private const CACHE_SECONDS     = 300;
    private const REWRITE_OPTION    = 'dcsve_event_links_rewrite';
    private const MAP_TRANSIENT     = 'dcsve_event_link_map';
    private const MAP_TTL           = 86400;
    private const MAP_REBUILD_AFTER = 300;

    /**
     * Link key for one event title in one CSV attachment.
     */
    public static function key( int $attachment_id, string $title ): string {
        return substr( md5( $attachment_id . '|' . self::normalize_title( $title ) ), 0, self::KEY_LENGTH );
    }

    /**
     * Case and whitespace do not change the key, so fixing "Königsball " keeps the link.
     */
    public static function normalize_title( string $title ): string {
        return mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $title ) ) );
    }

    /**
     * The next event (still running or upcoming) whose title matches $key, and the
     * latest past one, from the parsed events of one attachment.
     *
     * @param array  $events Parsed events (CsvParser format).
     * @return array{next: ?array, last: ?array}
     */
    public static function find( array $events, int $attachment_id, string $key, string $today ): array {
        $next = null;
        $last = null;
        foreach ( $events as $e ) {
            if ( self::key( $attachment_id, (string) ( $e['title'] ?? '' ) ) !== $key ) {
                continue;
            }
            if ( self::last_day( $e ) >= $today ) {
                if ( null === $next || self::sort_key( $e ) < self::sort_key( $next ) ) {
                    $next = $e;
                }
            } elseif ( null === $last || self::sort_key( $e ) > self::sort_key( $last ) ) {
                $last = $e;
            }
        }
        return [ 'next' => $next, 'last' => $last ];
    }

    /**
     * One entry per distinct title with its key and next date, for the selection in the builder.
     *
     * @return array<string, array{title: string, next: ?string}> keyed by link key, ordered by next date
     */
    public static function titles( array $events, int $attachment_id, string $today ): array {
        $out = [];
        foreach ( $events as $e ) {
            $title = trim( (string) ( $e['title'] ?? '' ) );
            if ( '' === $title ) {
                continue;
            }
            $key = self::key( $attachment_id, $title );
            if ( ! isset( $out[ $key ] ) ) {
                $out[ $key ] = [ 'title' => $title, 'next' => null ];
            }
            if ( self::last_day( $e ) >= $today && ( null === $out[ $key ]['next'] || $e['date'] < $out[ $key ]['next'] ) ) {
                $out[ $key ]['next'] = $e['date'];
            }
        }
        uasort( $out, static function ( $a, $b ) {
            // Titles with an upcoming date first, by date; the rest alphabetically.
            if ( ( null === $a['next'] ) !== ( null === $b['next'] ) ) {
                return null === $a['next'] ? 1 : -1;
            }
            return null === $a['next'] ? strcmp( $a['title'], $b['title'] ) : strcmp( $a['next'], $b['next'] );
        } );
        return $out;
    }

    /**
     * German date text: "04. bis 06. Juni 2027", "20. Juli bis 1. August 2027",
     * "28. Dezember 2027 bis 2. Januar 2028" or "06. November 2027".
     *
     * @param string[] $months Month names, index 1-12.
     */
    public static function format_date( string $date, string $end_date, array $months, bool $two_digit_day ): string {
        $day = static fn( string $ymd ) => $two_digit_day ? substr( $ymd, 8, 2 ) : (string) (int) substr( $ymd, 8, 2 );
        $mon = static fn( string $ymd ) => $months[ (int) substr( $ymd, 5, 2 ) ] ?? '';
        $yr  = static fn( string $ymd ) => substr( $ymd, 0, 4 );

        if ( '' === $end_date || $end_date <= $date ) {
            return $day( $date ) . '. ' . $mon( $date ) . ' ' . $yr( $date );
        }
        /* translators: date range, e.g. "04. bis 06. Juni 2027"; %1$s start, %2$s end */
        $range = __( '%1$s bis %2$s', 'divi-csv-events' );
        if ( $yr( $date ) !== $yr( $end_date ) ) {
            return sprintf( $range, $day( $date ) . '. ' . $mon( $date ) . ' ' . $yr( $date ), $day( $end_date ) . '. ' . $mon( $end_date ) . ' ' . $yr( $end_date ) );
        }
        if ( substr( $date, 5, 2 ) !== substr( $end_date, 5, 2 ) ) {
            return sprintf( $range, $day( $date ) . '. ' . $mon( $date ), $day( $end_date ) . '. ' . $mon( $end_date ) . ' ' . $yr( $end_date ) );
        }
        return sprintf( $range, $day( $date ) . '.', $day( $end_date ) . '. ' . $mon( $end_date ) . ' ' . $yr( $end_date ) );
    }

    // ─── WordPress side ───

    public static function register(): void {
        add_action( 'init', [ self::class, 'add_rewrite_rule' ] );
        // After every plugin's init rules exist, so the flush does not drop them.
        add_action( 'wp_loaded', [ self::class, 'maybe_flush_rewrite_rules' ] );
        add_filter( 'query_vars', static function ( $vars ) {
            $vars[] = self::QUERY_VAR;
            return $vars;
        } );
        add_action( 'template_redirect', [ self::class, 'maybe_serve' ] );
        foreach ( [ 'add_attachment', 'edit_attachment', 'delete_attachment' ] as $hook ) {
            add_action( $hook, [ self::class, 'forget_key_map' ] );
        }
    }

    public static function base(): string {
        /**
         * Path segment of single-event links, default "termin" (…/termin/<key>/).
         */
        return trim( (string) apply_filters( 'dcsve_event_link_base', 'termin' ), '/' );
    }

    public static function add_rewrite_rule(): void {
        $base = self::base();
        add_rewrite_rule( '^' . preg_quote( $base, '#' ) . '/([a-f0-9]{' . self::KEY_LENGTH . '})/?$', 'index.php?' . self::QUERY_VAR . '=$matches[1]', 'top' );
    }

    /**
     * Plugin updates do not run the activation hook: flush once per version and base.
     */
    public static function maybe_flush_rewrite_rules(): void {
        $stamp = DCSVE_VERSION . '|' . self::base();
        if ( get_option( self::REWRITE_OPTION ) !== $stamp ) {
            update_option( self::REWRITE_OPTION, $stamp, true );
            flush_rewrite_rules( false );
        }
    }

    public static function url( string $key ): string {
        if ( get_option( 'permalink_structure' ) ) {
            return home_url( '/' . self::base() . '/' . $key . '/' );
        }
        return add_query_arg( self::QUERY_VAR, $key, home_url( '/' ) );
    }

    /**
     * IDs of all CSV files in the media library, newest first. No limit: a printed
     * link must not stop working because newer files pushed its CSV out of a list.
     *
     * @return int[]
     */
    public static function csv_attachment_ids(): array {
        return array_map( 'intval', get_posts( [
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'post_mime_type' => [ 'text/csv', 'application/csv', 'text/comma-separated-values' ],
            'posts_per_page' => -1,
            'orderby'        => 'date',
            'order'          => 'DESC',
            'fields'         => 'ids',
            'no_found_rows'  => true,
        ] ) );
    }

    /**
     * All events of one CSV attachment (cached by CsvParser), or [] on error.
     */
    public static function events_of( int $attachment_id ): array {
        $url = wp_get_attachment_url( $attachment_id );
        if ( ! $url ) {
            return [];
        }
        $events = CsvParser::parseUrl( $url, 'all', 0, true, 1 );
        return isset( $events['error'] ) ? [] : $events;
    }

    /**
     * Key -> attachment ID for every title in every CSV file, cached. Unknown keys
     * (typos, bots) cost one transient read; the map is rebuilt at most every few
     * minutes for them, and right away when a media library file changes.
     *
     * @return array{built: int, keys: array<string, int>}
     */
    public static function key_map( bool $rebuild = false ): array {
        $map = get_transient( self::MAP_TRANSIENT );
        if ( $rebuild || ! is_array( $map ) || ! isset( $map['keys'], $map['built'] ) ) {
            $keys = [];
            foreach ( self::csv_attachment_ids() as $id ) {
                foreach ( self::events_of( $id ) as $e ) {
                    $title = trim( (string) ( $e['title'] ?? '' ) );
                    if ( '' !== $title ) {
                        $keys[ self::key( $id, $title ) ] = $id;
                    }
                }
            }
            $map = [ 'built' => time(), 'keys' => $keys ];
            set_transient( self::MAP_TRANSIENT, $map, self::MAP_TTL );
        }
        return $map;
    }

    public static function forget_key_map(): void {
        delete_transient( self::MAP_TRANSIENT );
    }

    public static function attachment_for( string $key ): int {
        $map = self::key_map();
        if ( ! isset( $map['keys'][ $key ] ) && time() - (int) $map['built'] > self::MAP_REBUILD_AFTER ) {
            // A title may have been added by replacing the file in place.
            $map = self::key_map( true );
        }
        return (int) ( $map['keys'][ $key ] ?? 0 );
    }

    /**
     * Next and last event of a key in one known attachment.
     *
     * @return array{next: ?array, last: ?array}
     */
    public static function lookup( int $attachment_id, string $key ): array {
        return self::find( self::events_of( $attachment_id ), $attachment_id, $key, wp_date( 'Y-m-d' ) );
    }

    /**
     * @return array{attachment: int, next: ?array, last: ?array}|null
     */
    public static function resolve( string $key ): ?array {
        $att = self::attachment_for( $key );
        if ( ! $att ) {
            return null;
        }
        $found = self::lookup( $att, $key );
        return ( $found['next'] || $found['last'] ) ? [ 'attachment' => $att ] + $found : null;
    }

    public static function maybe_serve(): void {
        $key = (string) get_query_var( self::QUERY_VAR );
        if ( '' === $key ) {
            return;
        }
        $found = preg_match( '/^[a-f0-9]{' . self::KEY_LENGTH . '}$/', $key ) ? self::resolve( $key ) : null;

        if ( null === $found ) {
            global $wp_query;
            $wp_query->set_404();
            status_header( 404 );
            nocache_headers();
            return;
        }
        if ( null === $found['next'] ) {
            // The event is over and no new date is in the CSV yet: go to its page, or home.
            // The link comes from the CSV (CsvParser keeps absolute http(s) URLs only) and is
            // shown on the site anyway, so an external page is fine; wp_safe_redirect would
            // send visitors to wp-admin instead.
            $link = esc_url_raw( (string) ( $found['last']['link'] ?? '' ), [ 'http', 'https' ] );
            wp_redirect( '' !== $link ? $link : home_url( '/' ), 302, 'Divi CSV Events' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
            exit;
        }

        $event    = $found['next'];
        $modified = (string) get_post_field( 'post_modified_gmt', $found['attachment'] );
        $ics      = IcsBuilder::build(
            [ $event ],
            (string) get_bloginfo( 'name' ),
            (string) wp_parse_url( home_url(), PHP_URL_HOST ),
            wp_timezone(),
            new \DateTimeImmutable( '' !== $modified && '0000-00-00 00:00:00' !== $modified ? $modified : '2000-01-01 00:00:00', new \DateTimeZone( 'UTC' ) )
        );
        $file = sanitize_title( (string) $event['title'] );

        status_header( 200 );
        header( 'Content-Type: text/calendar; charset=utf-8' );
        header( 'Content-Disposition: inline; filename="' . ( '' !== $file ? $file : 'termin' ) . '.ics"' );
        header( 'Cache-Control: public, max-age=' . self::CACHE_SECONDS );
        header( 'X-Robots-Tag: noindex' );
        echo $ics; // phpcs:ignore WordPress.Security.EscapeOutput -- text/calendar body.
        exit;
    }

    private static function last_day( array $e ): string {
        return '' !== (string) ( $e['end_date'] ?? '' ) ? (string) $e['end_date'] : (string) ( $e['date'] ?? '' );
    }

    private static function sort_key( array $e ): string {
        return (string) ( $e['date'] ?? '' ) . ' ' . (string) ( $e['start_time'] ?? '' );
    }
}
