<?php
/**
 * Calendar subscription feed: REST callback, feed URLs and paste-mode block lookup.
 *
 * GET /divi-csv-events/v1/ics?csv_url=...          (file mode)
 * GET /divi-csv-events/v1/ics?post_id=...&n=...    (paste mode: n-th paste block in the post)
 * Optional: &name=... (calendar name, defaults to the site title)
 *
 * The URL is a public contract once members have subscribed — do not rename
 * the route or its parameters.
 *
 * @package DiviCsvEvents\Includes
 * @since 1.8.0
 */

namespace DiviCsvEvents\Includes;

if ( ! defined( 'ABSPATH' ) ) {
    die( 'Direct access forbidden.' );
}

class IcsFeed {

    public const ROUTE = '/ics';

    private const NAMESPACE      = 'divi-csv-events/v1';
    private const CACHE_SECONDS  = 300;
    private const MAX_NAME_CHARS = 100;

    /** @var array<int, array> parse_blocks() results per post ID, for this request. */
    private static $blocks_cache = [];

    /**
     * Attrs of all paste-mode CSV Events blocks with content, in document order.
     *
     * Pure, so the index used by the renderer and by the feed is testable.
     *
     * @param array $blocks Output of parse_blocks().
     * @return array<int, array>
     */
    public static function find_paste_blocks( array $blocks ): array {
        $found = [];
        foreach ( $blocks as $block ) {
            $attrs = $block['attrs'] ?? [];
            if ( 'dcsve/csv-events' === ( $block['blockName'] ?? '' )
                && 'paste' === ( $attrs['csvSourceMode']['innerContent']['desktop']['value']['mode'] ?? 'file' )
                && '' !== (string) ( $attrs['csvContent']['innerContent']['desktop']['value']['content'] ?? '' )
            ) {
                $found[] = $attrs;
            }
            if ( ! empty( $block['innerBlocks'] ) ) {
                $found = array_merge( $found, self::find_paste_blocks( $block['innerBlocks'] ) );
            }
        }
        return $found;
    }

    /**
     * Position of this module's paste block in the post, or null when the post
     * is not public or the block is not part of its content (e.g. Theme Builder).
     */
    public static function paste_index( int $post_id, string $csv_content ): ?int {
        $post = get_post( $post_id );
        if ( ! self::is_public( $post ) ) {
            return null;
        }

        foreach ( self::paste_blocks_of( $post ) as $i => $attrs ) {
            if ( $csv_content === $attrs['csvContent']['innerContent']['desktop']['value']['content'] ) {
                return $i;
            }
        }
        return null;
    }

    /** Feed URL for a Media Library CSV, or null when the URL is not an attachment. */
    public static function file_feed_url( string $csv_url, string $name ): ?string {
        if ( ! attachment_url_to_postid( $csv_url ) ) {
            return null;
        }
        return self::feed_url( [ 'csv_url' => $csv_url, 'name' => $name ] );
    }

    public static function paste_feed_url( int $post_id, int $n, string $name ): string {
        return self::feed_url( [ 'post_id' => $post_id, 'n' => $n, 'name' => $name ] );
    }

    public static function rest_get_ics( \WP_REST_Request $request ): \WP_REST_Response {
        $csv_url = (string) $request->get_param( 'csv_url' );
        $post_id = (int) $request->get_param( 'post_id' );
        $n       = (int) $request->get_param( 'n' );
        $name    = mb_substr( (string) $request->get_param( 'name' ), 0, self::MAX_NAME_CHARS );

        if ( '' !== $csv_url ) {
            $source  = get_post( attachment_url_to_postid( $csv_url ) );
            $csv     = null;
        } elseif ( $post_id > 0 && null !== $request->get_param( 'n' ) ) {
            $source = get_post( $post_id );
            if ( ! self::is_public( $source ) ) {
                return self::text( __( 'Calendar not found.', 'divi-csv-events' ), 404 );
            }
            $blocks = self::paste_blocks_of( $source );
            if ( ! isset( $blocks[ $n ] ) ) {
                return self::text( __( 'Calendar not found.', 'divi-csv-events' ), 404 );
            }
            $csv = (string) $blocks[ $n ]['csvContent']['innerContent']['desktop']['value']['content'];
        } else {
            return self::text( __( 'Either csv_url or post_id and n are required.', 'divi-csv-events' ), 400 );
        }

        $modified = $source instanceof \WP_Post ? $source->post_modified_gmt : '';
        $dtstamp  = new \DateTimeImmutable( $modified && '0000-00-00 00:00:00' !== $modified ? $modified : '2000-01-01 00:00:00', new \DateTimeZone( 'UTC' ) );

        $cache_key = 'dcsve_ics_' . md5( (string) wp_json_encode( [ $csv_url, $post_id, $n, $name, wp_date( 'Y-m' ), $modified ] ) );
        $ics       = get_transient( $cache_key );

        if ( ! is_string( $ics ) ) {
            $events = null === $csv
                ? CsvParser::parseUrl( $csv_url, 'all', 0, true, 1 )
                : CsvParser::parseString( $csv, 'all', 0, true, 1 );
            if ( isset( $events['error'] ) ) {
                return self::text( (string) $events['error'], 400 );
            }

            $ics = IcsBuilder::build(
                IcsBuilder::filter_from_month( $events, wp_date( 'Y-m-d' ) ),
                '' !== $name ? $name : (string) get_bloginfo( 'name' ),
                (string) wp_parse_url( home_url(), PHP_URL_HOST ),
                wp_timezone(),
                $dtstamp
            );
            set_transient( $cache_key, $ics, self::CACHE_SECONDS );
        }

        return new \WP_REST_Response( $ics, 200, [
            'Content-Type'        => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'inline; filename="termine.ics"',
            'Cache-Control'       => 'public, max-age=' . self::CACHE_SECONDS,
        ] );
    }

    /**
     * rest_pre_serve_request: send the feed (and its errors) as raw text instead
     * of JSON. WP_REST_Server has already sent the response headers at this point.
     */
    public static function serve_raw( $served, $result, $request ) {
        if ( $served || '/' . self::NAMESPACE . self::ROUTE !== $request->get_route() ) {
            return $served;
        }
        if ( ! $result instanceof \WP_REST_Response || ! is_string( $result->get_data() ) ) {
            return $served;
        }
        echo $result->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput -- text/calendar or text/plain body.
        return true;
    }

    private static function feed_url( array $args ): string {
        $args = array_filter( $args, static fn( $v ) => '' !== $v );
        return add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $args ) ), rest_url( self::NAMESPACE . self::ROUTE ) );
    }

    private static function is_public( $post ): bool {
        return $post instanceof \WP_Post
            && 'publish' === $post->post_status
            && '' === $post->post_password
            && is_post_type_viewable( $post->post_type );
    }

    private static function paste_blocks_of( \WP_Post $post ): array {
        if ( ! isset( self::$blocks_cache[ $post->ID ] ) ) {
            self::$blocks_cache[ $post->ID ] = self::find_paste_blocks( parse_blocks( $post->post_content ) );
        }
        return self::$blocks_cache[ $post->ID ];
    }

    private static function text( string $message, int $status ): \WP_REST_Response {
        return new \WP_REST_Response( $message, $status, [ 'Content-Type' => 'text/plain; charset=utf-8' ] );
    }
}
