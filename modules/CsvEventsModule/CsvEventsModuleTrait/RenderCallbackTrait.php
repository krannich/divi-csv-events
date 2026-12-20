<?php
/**
 * CsvEventsModule::render_callback()
 *
 * @package DiviCsvEvents\CsvEventsModule
 * @since 1.0.0
 */

namespace DiviCsvEvents\CsvEventsModule\CsvEventsModuleTrait;

if ( ! defined( 'ABSPATH' ) ) {
	die( 'Direct access forbidden.' );
}

use ET\Builder\Packages\Module\Module;
use ET\Builder\Framework\Utility\HTMLUtility;
use ET\Builder\FrontEnd\BlockParser\BlockParserStore;
use ET\Builder\Packages\Module\Options\Element\ElementComponents;
use DiviCsvEvents\CsvEventsModule\CsvEventsModule;
use DiviCsvEvents\Includes\CsvParser;
use DiviCsvEvents\Includes\IcsBuilder;
use DiviCsvEvents\Includes\IcsFeed;
use DiviCsvEvents\Includes\SchemaBuilder;

trait RenderCallbackTrait {

	/**
	 * CSV Events module render callback for the Front-End.
	 *
	 * @since 1.0.0
	 *
	 * @param array    $attrs    Block attributes saved by VB.
	 * @param string   $content  Block content.
	 * @param WP_Block $block    Parsed block object.
	 * @param object   $elements ModuleElements instance.
	 *
	 * @return string HTML output.
	 */
	public static function render_callback( $attrs, $content, $block, $elements ) {
		// Enqueue frontend assets only when this module is on the page.
		\dcsve_enqueue_frontend_assets();

		// Get source-mode + data from attributes.
		$source_mode  = $attrs['csvSourceMode']['innerContent']['desktop']['value']['mode'] ?? 'file';
		$csv_url      = $attrs['csvSource']['innerContent']['desktop']['value']['src'] ?? '';
		$csv_content  = $attrs['csvContent']['innerContent']['desktop']['value']['content'] ?? '';
		$settings   = $attrs['eventSettings']['innerContent']['desktop']['value'] ?? [];

		$period       = $settings['period'] ?? 'year';
		$period_count = (int) ( $settings['periodCount'] ?? 1 );
		$view         = $settings['view'] ?? '';

		$count      = (int) ( $settings['count'] ?? 0 );
		$show_past  = self::is_on( $settings['showPast'] ?? 'off' );
		$next_if_empty = self::is_on( $settings['showNextIfEmpty'] ?? 'off' );
		$show_filter      = self::is_on( $settings['showFilter'] ?? 'on' );
		$show_view_switch = self::is_on( $settings['showViewSwitcher'] ?? 'on' );
		$show_print       = self::is_on( $settings['showPrint'] ?? 'off' );
		$print_view       = in_array( $settings['printView'] ?? 'table', [ 'table', 'list', 'cards' ], true ) ? $settings['printView'] : 'table';
		$print_position   = in_array( $settings['printPosition'] ?? 'top', [ 'top', 'bottom', 'both' ], true ) ? $settings['printPosition'] : 'top';
		$print_top        = $show_print && 'bottom' !== $print_position;
		$print_bottom     = $show_print && 'top' !== $print_position;
		$print_button     = '<button type="button" class="dcsve_csv_events__btn dcsve_csv_events__btn-print">' . esc_html__( 'Drucken', 'divi-csv-events' ) . '</button>';
		$show_subscribe   = self::is_on( $settings['showSubscribe'] ?? 'off' );
		$accent_color_raw = $settings['accentColor'] ?? '#2e7d32';
		$accent_color     = preg_match( '/^#([0-9a-fA-F]{3}){1,2}$/', $accent_color_raw ) ? $accent_color_raw : '#2e7d32';

		$display = [
			'time'          => self::is_on( $settings['showTime'] ?? 'on' ),
			'location'      => self::is_on( $settings['showLocation'] ?? 'on' ),
			'description'   => self::is_on( $settings['showDescription'] ?? 'on' ),
			'link'          => self::is_on( $settings['showLink'] ?? 'on' ),
			'monthHeadings' => self::is_on( $settings['showMonthHeadings'] ?? 'on' ),
			'tableHeader'   => self::is_on( $settings['showTableHeader'] ?? 'on' ),
			'weekday'       => self::is_on( $settings['showWeekday'] ?? 'on' ),
			'stacked'       => 'stacked' === ( $settings['dateLayout'] ?? 'inline' ),
		];
		$table_stack_classes = self::table_layout_classes( $attrs['eventSettings']['innerContent'] ?? [] );
		$link_label = trim( (string) ( $settings['linkLabel'] ?? '' ) );
		if ( '' === $link_label ) {
			$link_label = __( 'Weitere Informationen', 'divi-csv-events' );
		}
		$display['linkLabel'] = $link_label;

		$organizer_name = (string) ( $settings['organizerName'] ?? '' );
		$organizer_url  = (string) ( $settings['organizerUrl']  ?? '' );
		$schema_enabled = self::is_on( $settings['schemaEnabled'] ?? 'on' );

		// Heading.
		$heading = $elements->render(
			[
				'attrName' => 'heading',
			]
		);
		$heading_text = wp_strip_all_tags( (string) ( $attrs['heading']['innerContent']['desktop']['value'] ?? '' ) );

		// Parse CSV based on source mode.
		$events    = [];
		$csv_error = '';

		if ( 'paste' === $source_mode && ! empty( $csv_content ) ) {
			$result = CsvParser::parseString( $csv_content, $period, $count, $show_past, $period_count );
		} elseif ( 'file' === $source_mode && ! empty( $csv_url ) ) {
			$result = CsvParser::parseUrl( $csv_url, $period, $count, $show_past, $period_count );
		} else {
			$result = [];
		}

		if ( isset( $result['error'] ) ) {
			$csv_error = $result['error'];
		} elseif ( is_array( $result ) ) {
			$events = $result;
		}

		// Nothing left in this period: show the following one with a note ("Vorschau auf 2027:").
		$next_note = '';
		if ( $next_if_empty && empty( $events ) && ! $csv_error && 'all' !== $period ) {
			$next = 'paste' === $source_mode
				? ( '' !== $csv_content ? CsvParser::parseString( $csv_content, $period, $count, $show_past, $period_count, 1 ) : [] )
				: ( '' !== $csv_url ? CsvParser::parseUrl( $csv_url, $period, $count, $show_past, $period_count, 1 ) : [] );
			if ( is_array( $next ) && ! isset( $next['error'] ) && ! empty( $next ) ) {
				$events    = $next;
				$messages  = dcsve_no_events_messages();
				$next_note = $messages[ dcsve_no_events_key( $period, $period_count, $show_past ) ] . ' '
					/* translators: %s: the following period, e.g. "2027", "Januar 2027", "Q1 2027" */
					. sprintf( __( 'Vorschau auf %s:', 'divi-csv-events' ), CsvParser::period_label( $period, $period_count, 1, wp_date( 'Y-m-d' ), dcsve_month_names() ) );
			}
		}

		// Calendar subscription buttons (bottom bar), only when a feed URL exists.
		$feed_url       = ( $show_subscribe && ! $csv_error ) ? self::subscribe_feed_url( $source_mode, $csv_url, $csv_content, $heading_text ) : null;
		$subscribe_html = null !== $feed_url ? self::subscribe_buttons( $feed_url ) : '';

		// Build inner HTML.
		$inner_html = '';

		// Controls bar with pre-rendered buttons.
		if ( $show_filter || $show_view_switch || $print_top ) {
			$controls_html = '';

			// Period filter buttons.
			if ( $show_filter ) {
				$periods = [
					'week'    => __( 'Woche', 'divi-csv-events' ),
					'month'   => __( 'Monat', 'divi-csv-events' ),
					'quarter' => __( 'Quartal', 'divi-csv-events' ),
					'year'    => __( 'Jahr', 'divi-csv-events' ),
					'all'     => __( 'Alle', 'divi-csv-events' ),
				];
				$periods_html = '';
				foreach ( $periods as $key => $label ) {
					$active = ( $key === $period ) ? ' dcsve_csv_events__btn--active' : '';
					$periods_html .= '<button class="dcsve_csv_events__btn' . $active . '" data-period="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</button>';
				}
				$controls_html .= '<div class="dcsve_csv_events__periods">' . $periods_html . '</div>';
			}

			// View switcher buttons.
			if ( $show_view_switch ) {
				$view_icons = [
					'list'   => '&#9776;',
					'cards'  => '&#9638;',
					'table'  => '&#9636;',
					'slider' => '&#9654;',
				];
				$view_labels = [
					'list'   => __( 'Liste', 'divi-csv-events' ),
					'cards'  => __( 'Kacheln', 'divi-csv-events' ),
					'table'  => __( 'Tabelle', 'divi-csv-events' ),
					'slider' => __( 'Slider', 'divi-csv-events' ),
				];
				$default_view = $view ?: 'list';
				$views_html   = '';
				foreach ( $view_icons as $vkey => $icon ) {
					$active = ( $default_view === $vkey ) ? ' dcsve_csv_events__btn--active' : '';
					$views_html .= '<button class="dcsve_csv_events__btn dcsve_csv_events__btn-view' . $active . '" data-view="' . esc_attr( $vkey ) . '" title="' . esc_attr( $view_labels[ $vkey ] ) . '">' . $icon . '</button>';
				}
				$controls_html .= '<div class="dcsve_csv_events__views">' . $views_html . '</div>';
			}

			if ( $print_top ) {
				$controls_html .= '<div class="dcsve_csv_events__print">' . $print_button . '</div>';
			}

			$controls_html = HTMLUtility::render(
				[
					'tag'               => 'div',
					'attributes'        => [
						'class' => 'dcsve_csv_events__controls',
					],
					'childrenSanitizer' => 'et_core_esc_previously',
					'children'          => $controls_html,
				]
			);

			$inner_html .= $controls_html;
		}

		// Content area.
		if ( $csv_error ) {
			$content_html = '<div class="dcsve_csv_events__warning"><strong>' . esc_html__( 'CSV structure is invalid.', 'divi-csv-events' ) . '</strong><br>' . esc_html( $csv_error ) . '</div>';
		} elseif ( empty( $events ) ) {
			$source_missing = ( 'paste' === $source_mode ) ? empty( $csv_content ) : empty( $csv_url );
			if ( $source_missing ) {
				$empty_msg = ( 'paste' === $source_mode )
					? __( 'Please paste CSV data.', 'divi-csv-events' )
					: __( 'Please upload a CSV file.', 'divi-csv-events' );
				$content_html = '<div class="dcsve_csv_events__empty">' . esc_html( $empty_msg ) . '</div>';
			} else {
				$messages     = dcsve_no_events_messages();
				$content_html = '<div class="dcsve_csv_events__no-events">' . esc_html( $messages[ dcsve_no_events_key( $period, $period_count, $show_past ) ] ) . '</div>';
			}
		} else {
			$content_html = ( '' !== $next_note ? '<div class="dcsve_csv_events__no-events dcsve_csv_events__next-note">' . esc_html( $next_note ) . '</div>' : '' )
				. self::render_events_html( $events, $view, $show_view_switch, $display );
		}

		$content_container = HTMLUtility::render(
			[
				'tag'               => 'div',
				'attributes'        => [
					'class' => 'dcsve_csv_events__content',
				],
				'childrenSanitizer' => 'et_core_esc_previously',
				'children'          => $content_html,
			]
		);

		$inner_html .= $content_container;

		if ( $print_bottom || '' !== $subscribe_html ) {
			$inner_html .= '<div class="dcsve_csv_events__print dcsve_csv_events__print--bottom">'
				. ( $print_bottom ? $print_button : '' )
				. $subscribe_html
				. '</div>';
		}

		// Paste mode has no public REST route (POST needs edit_posts), so the frontend
		// filters client-side and needs the complete, unfiltered list.
		$client_events = $events;
		if ( 'paste' === $source_mode && ! $csv_error && ! empty( $csv_content ) ) {
			$all = CsvParser::parseString( $csv_content, 'all', 0, true, 1 );
			if ( is_array( $all ) && ! isset( $all['error'] ) ) {
				$client_events = $all;
			}
		}
		$events_json = wp_json_encode( $client_events, JSON_HEX_TAG );
		$config_json = wp_json_encode( [
			'sourceMode'       => $source_mode,
			'csvUrl'           => $csv_url,
			'period'           => $period,
			'periodCount'      => $period_count,
			'count'            => $count,
			'showPast'         => $show_past,
			'nextIfEmpty'      => $next_if_empty,
			'nextNote'         => $next_note,
			'today'            => wp_date( 'Y-m-d' ),
			'fixedView'        => $view,
			'showFilter'       => $show_filter,
			'showViewSwitcher' => $show_view_switch,
			'accentColor'      => $accent_color,
			'display'          => $display,
			'printView'        => $print_view,
			'printDisplay'     => [
				'weekday'       => self::is_on( $settings['printWeekday'] ?? 'on' ),
				'time'          => self::is_on( $settings['printTime'] ?? 'on' ),
				'location'      => self::is_on( $settings['printLocation'] ?? 'on' ),
				'description'   => self::is_on( $settings['printDescription'] ?? 'on' ),
				'monthHeadings' => self::is_on( $settings['printMonthHeadings'] ?? 'on' ),
				'linkUrl'       => self::is_on( $settings['printLinkUrl'] ?? 'off' ),
				'tableHeader'   => self::is_on( $settings['printTableHeader'] ?? 'on' ),
				'logo'          => self::is_on( $settings['printLogo'] ?? 'on' ),
				'siteTitle'     => self::is_on( $settings['printSiteTitle'] ?? 'on' ),
			],
			'siteTitle'        => get_bloginfo( 'name' ),
			'logoUrl'          => self::site_logo_url(),
			'heading'          => $heading_text,
		], JSON_HEX_TAG );

		$script_tag = '<script type="application/json" class="dcsve-data">' . $events_json . '</script>';
		$config_tag = '<script type="application/json" class="dcsve-config">' . $config_json . '</script>';

		$schema_tag = '';
		if ( $schema_enabled && ! empty( $events ) ) {
			$schema_json = SchemaBuilder::build_json_ld(
				$events,
				[ 'name' => $organizer_name, 'url' => $organizer_url ],
				wp_timezone()
			);
			if ( '' !== $schema_json ) {
				$schema_tag = '<script type="application/ld+json" class="dcsve-schema">' . $schema_json . '</script>';
			}
		}

		$inner = HTMLUtility::render(
			[
				'tag'               => 'div',
				'attributes'        => [
					'class' => 'dcsve_csv_events__inner'
						. ( $display['stacked'] ? ' dcsve_csv_events--date-stacked' : '' )
						. $table_stack_classes,
					'style' => '--dcsve-accent: ' . esc_attr( $accent_color ) . ';',
				],
				'childrenSanitizer' => 'et_core_esc_previously',
				'children'          => $heading . $inner_html . $script_tag . $config_tag . $schema_tag,
			]
		);

		$parent       = BlockParserStore::get_parent( $block->parsed_block['id'], $block->parsed_block['storeInstance'] );
		$parent_attrs = $parent->attrs ?? [];

		return Module::render(
			[
				'orderIndex'          => $block->parsed_block['orderIndex'],
				'storeInstance'       => $block->parsed_block['storeInstance'],
				'attrs'               => $attrs,
				'elements'            => $elements,
				'id'                  => $block->parsed_block['id'],
				'name'                => $block->block_type->name,
				'moduleCategory'      => $block->block_type->category,
				'classnamesFunction'  => [ CsvEventsModule::class, 'module_classnames' ],
				'stylesComponent'     => [ CsvEventsModule::class, 'module_styles' ],
				'scriptDataComponent' => [ CsvEventsModule::class, 'module_script_data' ],
				'parentAttrs'         => $parent_attrs,
				'parentId'            => $parent->id ?? '',
				'parentName'          => $parent->blockName ?? '',
				'children'            => [
					ElementComponents::component(
						[
							'attrs'         => $attrs['module']['decoration'] ?? [],
							'id'            => $block->parsed_block['id'],
							'orderIndex'    => $block->parsed_block['orderIndex'],
							'storeInstance' => $block->parsed_block['storeInstance'],
						]
					),
					$inner,
				],
			]
		);
	}


	/**
	 * Render events HTML for all four views (pre-rendered, JS toggles visibility).
	 *
	 * @param array  $events           Events array.
	 * @param string $view             Fixed view or empty for all.
	 * @param bool   $show_view_switch Whether the view switcher is enabled.
	 * @param array  $display          Flags: time, location, description, link, monthHeadings, tableHeader.
	 *
	 * @return string HTML.
	 */
	private static function render_events_html( $events, $view, $show_view_switch, array $display ) {
		$months_de = [
			1  => __( 'Januar', 'divi-csv-events' ),
			2  => __( 'Februar', 'divi-csv-events' ),
			3  => __( 'März', 'divi-csv-events' ),
			4  => __( 'April', 'divi-csv-events' ),
			5  => __( 'Mai', 'divi-csv-events' ),
			6  => __( 'Juni', 'divi-csv-events' ),
			7  => __( 'Juli', 'divi-csv-events' ),
			8  => __( 'August', 'divi-csv-events' ),
			9  => __( 'September', 'divi-csv-events' ),
			10 => __( 'Oktober', 'divi-csv-events' ),
			11 => __( 'November', 'divi-csv-events' ),
			12 => __( 'Dezember', 'divi-csv-events' ),
		];
		$months_short = [
			1  => __( 'Jan', 'divi-csv-events' ),
			2  => __( 'Feb', 'divi-csv-events' ),
			3  => __( 'Mär', 'divi-csv-events' ),
			4  => __( 'Apr', 'divi-csv-events' ),
			5  => __( 'Mai', 'divi-csv-events' ),
			6  => __( 'Jun', 'divi-csv-events' ),
			7  => __( 'Jul', 'divi-csv-events' ),
			8  => __( 'Aug', 'divi-csv-events' ),
			9  => __( 'Sep', 'divi-csv-events' ),
			10 => __( 'Okt', 'divi-csv-events' ),
			11 => __( 'Nov', 'divi-csv-events' ),
			12 => __( 'Dez', 'divi-csv-events' ),
		];
		$wdays = [
			__( 'So', 'divi-csv-events' ),
			__( 'Mo', 'divi-csv-events' ),
			__( 'Di', 'divi-csv-events' ),
			__( 'Mi', 'divi-csv-events' ),
			__( 'Do', 'divi-csv-events' ),
			__( 'Fr', 'divi-csv-events' ),
			__( 'Sa', 'divi-csv-events' ),
		];

		// Group events by month.
		$grouped = [];
		foreach ( $events as $e ) {
			$ts    = strtotime( $e['date'] );
			$month = (int) gmdate( 'n', $ts );
			$year  = gmdate( 'Y', $ts );
			$key   = $months_de[ $month ] . ' ' . $year;
			if ( ! isset( $grouped[ $key ] ) ) {
				$grouped[ $key ] = [];
			}
			$grouped[ $key ][] = $e;
		}

		$ctx = [
			'months_de'    => $months_de,
			'months_short' => $months_short,
			'wdays'        => $wdays,
			'display'      => $display,
		];

		// If view switcher is enabled, render all views (JS toggles visibility).
		// If a fixed view is set WITHOUT switcher, render only that view.
		$views_to_render = $show_view_switch ? [ 'list', 'cards', 'table', 'slider' ] : ( $view ? [ $view ] : [ 'list', 'cards', 'table', 'slider' ] );
		$default_view    = $view ?: 'list';
		$html            = '';

		foreach ( $views_to_render as $v ) {
			$display_attr = ( $v === $default_view ) ? '' : ' style="display:none"';
			$html .= '<div class="dcsve_csv_events__view" data-view="' . esc_attr( $v ) . '"' . $display_attr . '>';

			if ( 'list' === $v ) {
				$html .= self::render_list_view( $grouped, $ctx );
			} elseif ( 'cards' === $v ) {
				$html .= self::render_cards_view( $grouped, $ctx );
			} elseif ( 'table' === $v ) {
				$html .= self::render_table_view( $events, $ctx );
			} elseif ( 'slider' === $v ) {
				$html .= self::render_slider_view( $events, $ctx );
			}

			$html .= '</div>';
		}

		return $html;
	}


	/**
	 * Render list view.
	 */
	private static function render_list_view( $grouped, array $ctx ) {
		$d    = $ctx['display'];
		$html = '';
		foreach ( $grouped as $month_label => $events ) {
			$html .= '<div class="dcsve_csv_events__group">';
			if ( $d['monthHeadings'] ) {
				$html .= '<div class="dcsve_csv_events__month dcsve_csv_events__el-month">' . esc_html( $month_label ) . '</div>';
			}
			foreach ( $events as $e ) {
				$html .= '<div class="dcsve_csv_events__list-item" data-date="' . esc_attr( $e['date'] ) . '">';
				$html .= '<div class="dcsve_csv_events__list-date dcsve_csv_events__el-date">' . self::render_date( $e, $ctx );
				$time_display = $d['time'] ? self::format_time( $e ) : '';
				if ( '' !== $time_display ) {
					$html .= '<strong>' . esc_html( $time_display ) . '</strong>';
				}
				$html .= '</div>';
				$html .= '<div class="dcsve_csv_events__list-body">';
				$html .= '<div class="dcsve_csv_events__list-title dcsve_csv_events__el-title">' . esc_html( $e['title'] ) . '</div>';
				if ( $d['location'] && '' !== $e['location'] ) {
					$html .= '<div class="dcsve_csv_events__list-meta dcsve_csv_events__el-meta">' . self::render_location( $e ) . '</div>';
				}
				if ( $d['description'] && ! empty( $e['description'] ) ) {
					$html .= '<div class="dcsve_csv_events__list-desc dcsve_csv_events__el-desc">' . esc_html( $e['description'] ) . '</div>';
				}
				if ( $d['link'] ) {
					$html .= self::render_link( $e, $d['linkLabel'] );
				}
				$html .= '</div></div>';
			}
			$html .= '</div>';
		}
		return $html;
	}


	/**
	 * Render cards view.
	 */
	private static function render_cards_view( $grouped, array $ctx ) {
		$d    = $ctx['display'];
		$html = '';
		foreach ( $grouped as $month_label => $events ) {
			$html .= '<div class="dcsve_csv_events__group">';
			if ( $d['monthHeadings'] ) {
				$html .= '<div class="dcsve_csv_events__month dcsve_csv_events__el-month">' . esc_html( $month_label ) . '</div>';
			}
			$html .= '<div class="dcsve_csv_events__cards-grid">';
			foreach ( $events as $e ) {
				[ $day, $mon ] = self::badge_parts( $e, $ctx['months_short'] );

				$html .= '<div class="dcsve_csv_events__card" data-date="' . esc_attr( $e['date'] ) . '">';
				$html .= '<div class="dcsve_csv_events__card-date dcsve_csv_events__el-date">';
				$html .= '<span class="dcsve_csv_events__card-day dcsve_csv_events__d-day">' . esc_html( $day ) . '</span>';
				$html .= '<span class="dcsve_csv_events__card-mon dcsve_csv_events__d-mon">' . esc_html( $mon ) . '</span>';
				$html .= '</div>';
				$html .= '<div class="dcsve_csv_events__card-body">';
				$html .= '<div class="dcsve_csv_events__card-title dcsve_csv_events__el-title">' . esc_html( $e['title'] ) . '</div>';
				$meta = self::render_meta( $e, $d );
				if ( '' !== $meta ) {
					$html .= '<div class="dcsve_csv_events__card-meta dcsve_csv_events__el-meta">' . $meta . '</div>';
				}
				if ( $d['description'] && ! empty( $e['description'] ) ) {
					$html .= '<div class="dcsve_csv_events__card-desc dcsve_csv_events__el-desc">' . esc_html( $e['description'] ) . '</div>';
				}
				if ( $d['link'] ) {
					$html .= self::render_link( $e, $d['linkLabel'] );
				}
				$html .= '</div></div>';
			}
			$html .= '</div></div>';
		}
		return $html;
	}


	/**
	 * Render table view.
	 */
	private static function render_table_view( $events, array $ctx ) {
		$d            = $ctx['display'];
		$show_details = $d['description'] || $d['link'];
		$columns      = 2 + (int) $d['time'] + (int) $d['location'] + (int) $show_details;

		$html  = '<div class="dcsve_csv_events__table-wrap">';
		$html .= '<table class="dcsve_csv_events__table">';
		if ( $d['tableHeader'] ) {
			$html .= '<thead><tr>';
			$html .= '<th>' . esc_html__( 'Datum', 'divi-csv-events' ) . '</th>';
			if ( $d['time'] ) {
				$html .= '<th>' . esc_html__( 'Uhrzeit', 'divi-csv-events' ) . '</th>';
			}
			$html .= '<th>' . esc_html__( 'Veranstaltung', 'divi-csv-events' ) . '</th>';
			if ( $d['location'] ) {
				$html .= '<th>' . esc_html__( 'Ort', 'divi-csv-events' ) . '</th>';
			}
			if ( $show_details ) {
				$html .= '<th>' . esc_html__( 'Details', 'divi-csv-events' ) . '</th>';
			}
			$html .= '</tr></thead>';
		}
		$html .= '<tbody>';

		$last_month = '';
		foreach ( $events as $e ) {
			$ts    = strtotime( $e['date'] );
			$month = (int) gmdate( 'n', $ts );
			$year  = gmdate( 'Y', $ts );
			$m     = $ctx['months_de'][ $month ] . ' ' . $year;

			if ( $d['monthHeadings'] && $m !== $last_month ) {
				$html .= '<tr class="dcsve_csv_events__table-month"><td class="dcsve_csv_events__el-month" colspan="' . $columns . '">' . esc_html( $m ) . '</td></tr>';
				$last_month = $m;
			}

			$html .= '<tr data-date="' . esc_attr( $e['date'] ) . '">';
			$html .= '<td class="dcsve_csv_events__table-nowrap dcsve_csv_events__el-date">' . self::render_date( $e, $ctx ) . '</td>';
			if ( $d['time'] ) {
				// Column is already labeled "Uhrzeit", so no suffix here.
				$html .= '<td class="dcsve_csv_events__table-nowrap dcsve_csv_events__el-date">' . esc_html( self::format_time( $e, false ) ) . '</td>';
			}
			$html .= '<td class="dcsve_csv_events__table-title dcsve_csv_events__el-title">' . esc_html( $e['title'] ) . '</td>';
			if ( $d['location'] ) {
				$html .= '<td class="dcsve_csv_events__el-meta">' . self::render_location( $e ) . '</td>';
			}
			if ( $show_details ) {
				$html .= '<td class="dcsve_csv_events__table-desc dcsve_csv_events__el-desc">';
				if ( $d['description'] ) {
					$html .= esc_html( $e['description'] );
				}
				if ( $d['link'] ) {
					$html .= self::render_link( $e, $d['linkLabel'] );
				}
				$html .= '</td>';
			}
			$html .= '</tr>';
		}

		$html .= '</tbody></table></div>';
		return $html;
	}

	/**
	 * Check if a toggle value is "on".
	 * Handles both 'on'/'off' strings and true/false booleans from Divi toggle.
	 */
	private static function is_on( $value ) {
		if ( is_bool( $value ) ) {
			return $value;
		}
		return 'on' === $value || 'true' === $value || true === $value;
	}

	/**
	 * Date as weekday/day/month spans so each part can be styled separately.
	 *
	 * Inline:  "Mi, 16. Sep." or "Mi, 16. Sep. – Do, 17. Sep."
	 * Stacked: a block per date with weekday / day / month lines; ranges are two blocks with a dash between.
	 */
	private static function render_date( array $e, array $ctx ): string {
		$d       = $ctx['display'];
		$wdays   = $ctx['wdays'];
		$months  = $ctx['months_short'];
		$span    = static fn( string $part, string $text ): string => '<span class="dcsve_csv_events__d-' . $part . '">' . esc_html( $text ) . '</span>';
		$explode = static function ( string $date ) use ( $wdays, $months ): array {
			$ts = strtotime( $date );
			return [ $wdays[ (int) gmdate( 'w', $ts ) ], gmdate( 'j', $ts ), $months[ (int) gmdate( 'n', $ts ) ] ];
		};

		[ $wd1, $day1, $mon1 ] = $explode( $e['date'] );
		$has_end = ! empty( $e['end_date'] );

		if ( ! $d['stacked'] ) {
			$one = static function ( string $wd, string $day, string $mon ) use ( $span, $d ): string {
				return ( $d['weekday'] ? $span( 'wday', $wd . ',' ) . ' ' : '' ) . $span( 'day', $day . '.' ) . ' ' . $span( 'mon', $mon . '.' );
			};
			$html = $one( $wd1, $day1, $mon1 );
			if ( $has_end ) {
				[ $wd2, $day2, $mon2 ] = $explode( $e['end_date'] );
				$html .= " \u{2013} " . $one( $wd2, $day2, $mon2 );
			}
			return $html;
		}

		// Stacked: one block per date, weekday / day / month on separate lines.
		$block = static function ( string $wd, string $day, string $mon ) use ( $span, $d ): string {
			return '<span class="dcsve_csv_events__d-block">' . ( $d['weekday'] ? $span( 'wday', $wd ) : '' ) . $span( 'day', $day ) . $span( 'mon', $mon ) . '</span>';
		};
		$html = $block( $wd1, $day1, $mon1 );
		if ( $has_end ) {
			[ $wd2, $day2, $mon2 ] = $explode( $e['end_date'] );
			$html .= '<span class="dcsve_csv_events__d-sep" aria-hidden="true">' . "\u{2013}" . '</span>' . $block( $wd2, $day2, $mon2 );
		}
		// Wrapper keeps the flex layout off the <td> so table borders stay intact.
		return '<span class="dcsve_csv_events__d-stack">' . $html . '</span>';
	}

	/**
	 * Badge lines for cards/slider: ['13', 'Jun'], ['13–15', 'Jun'], ['20.–1.', 'Jul–Aug'] or, across years, ['28. Dez –', '2. Jan'].
	 *
	 * @return array{0:string,1:string}
	 */
	private static function badge_parts( array $e, array $months_short ): array {
		$ts  = strtotime( $e['date'] );
		$day = gmdate( 'j', $ts );
		$mon = $months_short[ (int) gmdate( 'n', $ts ) ];
		if ( empty( $e['end_date'] ) ) {
			return [ $day, $mon ];
		}
		$ets  = strtotime( $e['end_date'] );
		$eday = gmdate( 'j', $ets );
		$emon = $months_short[ (int) gmdate( 'n', $ets ) ];
		if ( $mon === $emon && gmdate( 'Y', $ts ) === gmdate( 'Y', $ets ) ) {
			return [ $day . "\u{2013}" . $eday, $mon ];
		}
		if ( gmdate( 'Y', $ts ) !== gmdate( 'Y', $ets ) ) {
			return [ $day . '. ' . $mon . " \u{2013}", $eday . '. ' . $emon ];
		}
		return [ $day . ".\u{2013}" . $eday . '.', $mon . "\u{2013}" . $emon ];
	}

	/**
	 * Responsive "Table Layout": one modifier class per Divi breakpoint band in which
	 * the table stacks. Values inherit downwards (tablet from desktop, phone from tablet).
	 */
	private static function table_layout_classes( array $inner_content ): string {
		$desktop = $inner_content['desktop']['value']['tableMobile'] ?? 'scroll';
		$tablet  = $inner_content['tablet']['value']['tableMobile'] ?? $desktop;
		$phone   = $inner_content['phone']['value']['tableMobile'] ?? $tablet;

		$classes = '';
		foreach ( [ 'desktop' => $desktop, 'tablet' => $tablet, 'phone' => $phone ] as $band => $layout ) {
			if ( 'stack' === $layout || 'split' === $layout ) {
				$classes .= ' dcsve_csv_events--table-' . $layout . '-' . $band;
			}
		}
		return $classes;
	}

	/**
	 * Feed URL for the calendar subscription, or null when this instance has none
	 * (no source, CSV outside the Media Library, paste block not in a public post's
	 * content, e.g. in a Theme Builder layout).
	 */
	private static function subscribe_feed_url( string $source_mode, string $csv_url, string $csv_content, string $name ): ?string {
		if ( 'paste' === $source_mode ) {
			if ( '' === $csv_content ) {
				return null;
			}
			$post_id = (int) get_the_ID();
			$n       = $post_id ? IcsFeed::paste_index( $post_id, $csv_content ) : null;
			return null !== $n ? IcsFeed::paste_feed_url( $post_id, $n, $name ) : null;
		}

		return '' !== $csv_url ? IcsFeed::file_feed_url( $csv_url, $name ) : null;
	}

	private static function subscribe_buttons( string $feed_url ): string {
		return '<a class="dcsve_csv_events__btn dcsve_csv_events__btn-subscribe" href="' . esc_url( IcsBuilder::webcal_url( $feed_url ), [ 'webcal' ] ) . '">'
			. esc_html__( 'Kalender abonnieren', 'divi-csv-events' ) . '</a>'
			. '<a class="dcsve_csv_events__btn dcsve_csv_events__btn-google" href="' . esc_url( IcsBuilder::google_url( $feed_url ), [ 'https' ] ) . '" target="_blank" rel="noopener noreferrer">'
			. esc_html__( 'Google Kalender', 'divi-csv-events' ) . '</a>';
	}

	/**
	 * Customizer logo first, Divi theme logo as fallback.
	 */
	private static function site_logo_url(): string {
		$logo_id = (int) get_theme_mod( 'custom_logo' );
		if ( $logo_id ) {
			$url = wp_get_attachment_image_url( $logo_id, 'full' );
			if ( $url ) {
				return $url;
			}
		}
		if ( function_exists( 'et_get_option' ) ) {
			$divi_logo = (string) et_get_option( 'divi_logo', '' );
			if ( '' !== $divi_logo ) {
				return $divi_logo;
			}
		}
		return '';
	}

	private static function pin_svg(): string {
		return '<svg class="dcsve_csv_events__pin" viewBox="0 0 24 24" width="1em" height="1em" aria-hidden="true" focusable="false"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M12 21s-6-5.5-6-11a6 6 0 0 1 12 0c0 5.5-6 11-6 11z"/><circle cx="12" cy="10" r="2.2" fill="none" stroke="currentColor" stroke-width="2"/></svg>';
	}

	private static function render_location( array $e ): string {
		if ( '' === $e['location'] ) {
			return '';
		}
		return self::pin_svg() . '<span class="dcsve_csv_events__location">' . esc_html( $e['location'] ) . '</span>';
	}

	/**
	 * Time and location as separate lines for cards and slider, respecting the display flags.
	 */
	private static function render_meta( array $e, array $d ): string {
		$html = '';
		$time = $d['time'] ? self::format_time( $e ) : '';
		if ( '' !== $time ) {
			$html .= '<span class="dcsve_csv_events__meta-time">' . esc_html( $time ) . '</span>';
		}
		if ( $d['location'] && '' !== $e['location'] ) {
			$html .= '<span class="dcsve_csv_events__meta-loc">' . self::render_location( $e ) . '</span>';
		}
		return $html;
	}

	private static function render_link( array $e, string $label ): string {
		if ( empty( $e['link'] ) ) {
			return '';
		}
		return '<a class="dcsve_csv_events__link" href="' . esc_url( $e['link'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $label ) . '</a>';
	}

	/**
	 * Format event time for display.
	 *
	 * "17:00" + "03:00" → "17:00–03:00 Uhr" (en-dash)
	 * "17:00" alone    → "17:00 Uhr"
	 * ""               → ""
	 */
	private static function format_time( array $event, bool $with_suffix = true ): string {
		$start = (string) ( $event['start_time'] ?? '' );
		$end   = (string) ( $event['end_time']   ?? '' );
		if ( '' !== $start && '' !== $end ) {
			$time = $start . "\u{2013}" . $end;
		} elseif ( '' !== $start ) {
			$time = $start;
		} else {
			$time = (string) ( $event['time'] ?? '' );
		}
		if ( '' === $time ) {
			return '';
		}
		/* translators: %s is a time or time range, e.g. "17:00" or "17:00–20:00" */
		return $with_suffix ? sprintf( __( '%s Uhr', 'divi-csv-events' ), $time ) : $time;
	}


	/**
	 * Render slider view.
	 */
	private static function render_slider_view( $events, array $ctx ) {
		$d         = $ctx['display'];
		$slider_id = 'dcsve-slider-' . wp_unique_id();

		$html  = '<div class="dcsve_csv_events__slider-wrap">';
		$html .= '<div class="dcsve_csv_events__slider-track" id="' . esc_attr( $slider_id ) . '">';

		foreach ( $events as $e ) {
			[ $day, $mon ] = self::badge_parts( $e, $ctx['months_short'] );

			$html .= '<div class="dcsve_csv_events__slider-card" data-date="' . esc_attr( $e['date'] ) . '">';
			$html .= '<div class="dcsve_csv_events__slider-badge dcsve_csv_events__el-date">';
			$html .= '<div class="dcsve_csv_events__slider-badge-day dcsve_csv_events__d-day">' . esc_html( $day ) . '</div>';
			$html .= '<div class="dcsve_csv_events__slider-badge-mon dcsve_csv_events__d-mon">' . esc_html( $mon ) . '</div>';
			$html .= '</div>';
			$html .= '<div class="dcsve_csv_events__slider-body">';
			$html .= '<div class="dcsve_csv_events__slider-title dcsve_csv_events__el-title">' . esc_html( $e['title'] ) . '</div>';
			$meta = self::render_meta( $e, $d );
			if ( '' !== $meta ) {
				$html .= '<div class="dcsve_csv_events__slider-detail dcsve_csv_events__el-meta">' . $meta . '</div>';
			}
			if ( $d['description'] && ! empty( $e['description'] ) ) {
				$html .= '<div class="dcsve_csv_events__slider-desc dcsve_csv_events__el-desc">' . esc_html( $e['description'] ) . '</div>';
			}
			if ( $d['link'] ) {
				$html .= self::render_link( $e, $d['linkLabel'] );
			}
			$html .= '</div></div>';
		}

		$html .= '</div>';
		$html .= '<button class="dcsve_csv_events__slider-nav dcsve_csv_events__slider-prev" data-slider="' . esc_attr( $slider_id ) . '" aria-label="' . esc_attr__( 'Previous', 'divi-csv-events' ) . '">&lsaquo;</button>';
		$html .= '<button class="dcsve_csv_events__slider-nav dcsve_csv_events__slider-next" data-slider="' . esc_attr( $slider_id ) . '" aria-label="' . esc_attr__( 'Next', 'divi-csv-events' ) . '">&rsaquo;</button>';
		$html .= '</div>';

		return $html;
	}
}
