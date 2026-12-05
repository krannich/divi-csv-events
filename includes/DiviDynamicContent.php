<?php
/**
 * Divi 5 dynamic content: "Termin: Kalender-Link" (URL fields, e.g. button links) and
 * "Termin: Datum" (text fields, e.g. button text). In the dynamic content dialog the
 * editor picks a CSV file and then one of its events; the settings stored are the
 * attachment ID (`csv`) and the event link key (`event_<ID>`, see EventLinks).
 *
 * @package DiviCsvEvents\Includes
 * @since 1.9.0
 */

namespace DiviCsvEvents\Includes;

if ( ! defined( 'ABSPATH' ) ) {
    die( 'Direct access forbidden.' );
}

class DiviDynamicContent {

    public const LINK = 'dcsve_event_link';
    public const DATE = 'dcsve_event_date';

    /** @var array|null File and event selects, built once per request. */
    private static $fields = null;

    public static function register(): void {
        add_filter( 'divi_module_dynamic_content_options', [ self::class, 'options' ], 10, 3 );
        add_filter( 'divi_module_dynamic_content_resolved_value', [ self::class, 'resolve' ], 10, 2 );
    }

    public static function options( $options, $post_id = 0, $context = '' ): array {
        $options = (array) $options;
        $group   = __( 'Termine (CSV)', 'divi-csv-events' );
        // The selects need every CSV parsed; only the builder shows them.
        $events  = self::in_builder() ? self::event_fields() : [];

        $options[ self::LINK ] = [
            'id'     => self::LINK,
            'label'  => esc_html__( 'Termin: Kalender-Link', 'divi-csv-events' ),
            'type'   => 'url',
            'custom' => false,
            'group'  => $group,
            'fields' => $events,
        ];
        $options[ self::DATE ] = [
            'id'     => self::DATE,
            'label'  => esc_html__( 'Termin: Datum', 'divi-csv-events' ),
            'type'   => 'text',
            'custom' => false,
            'group'  => $group,
            'fields' => array_merge(
                [
                    'before' => [ 'label' => esc_html__( 'Davor', 'divi-csv-events' ), 'type' => 'text', 'default' => '' ],
                    'after'  => [ 'label' => esc_html__( 'Danach', 'divi-csv-events' ), 'type' => 'text', 'default' => '' ],
                ],
                $events,
                [
                    'two_digit_day' => [
                        'label'   => esc_html__( 'Tag zweistellig (04. statt 4.)', 'divi-csv-events' ),
                        'type'    => 'yes_no_button',
                        'options' => [ 'on' => esc_html__( 'Ja', 'divi-csv-events' ), 'off' => esc_html__( 'Nein', 'divi-csv-events' ) ],
                        'default' => 'on',
                    ],
                ]
            ),
        ];
        return $options;
    }

    private static function in_builder(): bool {
        return is_admin()
            || wp_doing_ajax()
            || ( defined( 'REST_REQUEST' ) && REST_REQUEST )
            || ( function_exists( 'et_core_is_fb_enabled' ) && et_core_is_fb_enabled() );
    }

    /**
     * One "CSV file" select, then one event select per file (shown for the chosen file).
     */
    private static function event_fields(): array {
        if ( null !== self::$fields ) {
            return self::$fields;
        }
        $today  = wp_date( 'Y-m-d' );
        $files  = [];
        $fields = [];
        foreach ( EventLinks::csv_attachment_ids() as $id ) {
            $files[ (string) $id ] = wp_basename( (string) get_attached_file( $id ) );
            $choices = [];
            foreach ( EventLinks::titles( EventLinks::events_of( $id ), $id, $today ) as $key => $t ) {
                $choices[ $key ] = null !== $t['next']
                    ? sprintf( '%s (%s)', $t['title'], wp_date( 'd.m.Y', strtotime( $t['next'] . ' 12:00:00' ) ) )
                    /* translators: %s: event title */
                    : sprintf( __( '%s (kein kommender Termin)', 'divi-csv-events' ), $t['title'] );
            }
            if ( ! $choices ) {
                $choices[''] = __( 'Keine Termine in dieser Datei', 'divi-csv-events' );
            }
            $fields[ 'event_' . $id ] = [
                'label'   => esc_html__( 'Termin', 'divi-csv-events' ),
                'type'    => 'select',
                'options' => $choices,
                'default' => (string) array_key_first( $choices ),
                'show_if' => [ 'csv' => (string) $id ],
            ];
        }
        if ( ! $files ) {
            $files[''] = __( 'Keine CSV-Datei in der Mediathek', 'divi-csv-events' );
        }
        self::$fields = [
            'csv' => [
                'label'   => esc_html__( 'CSV-Datei', 'divi-csv-events' ),
                'type'    => 'select',
                'options' => $files,
                'default' => (string) array_key_first( $files ),
            ],
        ] + $fields;
        return self::$fields;
    }

    /**
     * Attachment ID and event key from the stored settings. Divi may store only
     * changed fields; then the defaults the dialog showed apply.
     *
     * @return array{0: int, 1: string}
     */
    private static function selection( array $settings ): array {
        $csv = isset( $settings['csv'] ) ? (string) $settings['csv'] : null;
        if ( null !== $csv && isset( $settings[ 'event_' . $csv ] ) ) {
            return [ (int) $csv, (string) $settings[ 'event_' . $csv ] ];
        }
        $fields = self::event_fields();
        $csv    = $csv ?? (string) $fields['csv']['default'];
        return [ (int) $csv, (string) ( $fields[ 'event_' . $csv ]['default'] ?? '' ) ];
    }

    public static function resolve( $value, $data_args = [] ) {
        $name = $data_args['name'] ?? '';
        if ( self::LINK !== $name && self::DATE !== $name ) {
            return $value;
        }
        $settings      = (array) ( $data_args['settings'] ?? [] );
        [ $att, $key ] = self::selection( $settings );
        if ( ! $att || ! preg_match( '/^[a-f0-9]{8}$/', $key ) ) {
            return '';
        }

        if ( self::LINK === $name ) {
            return esc_url( EventLinks::url( $key ) );
        }

        $event = EventLinks::lookup( $att, $key )['next'];
        if ( ! $event ) {
            return '';
        }
        $months = [
            1 => __( 'Januar', 'divi-csv-events' ), __( 'Februar', 'divi-csv-events' ), __( 'März', 'divi-csv-events' ),
            __( 'April', 'divi-csv-events' ), __( 'Mai', 'divi-csv-events' ), __( 'Juni', 'divi-csv-events' ),
            __( 'Juli', 'divi-csv-events' ), __( 'August', 'divi-csv-events' ), __( 'September', 'divi-csv-events' ),
            __( 'Oktober', 'divi-csv-events' ), __( 'November', 'divi-csv-events' ), __( 'Dezember', 'divi-csv-events' ),
        ];
        $text = EventLinks::format_date( (string) $event['date'], (string) ( $event['end_date'] ?? '' ), $months, 'off' !== ( $settings['two_digit_day'] ?? 'on' ) );

        return wp_kses_post( (string) ( $settings['before'] ?? '' ) ) . esc_html( $text ) . wp_kses_post( (string) ( $settings['after'] ?? '' ) );
    }
}
