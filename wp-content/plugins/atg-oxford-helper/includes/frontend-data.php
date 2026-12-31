<?php

/**
 * Form IDs differ per site: wpcomstaging has booking 31190 / customise 31192, REAL
 * STAGING has 35362 / 35363. Both are supported so one codebase works everywhere.
 * Keep in sync with window.ATG_*_FORM_IDS in jetform-enhancement.js and the
 * [data-form-id] selectors in jetform-enhancement.css / tour-data-reader.js.
 */
if ( ! function_exists( 'atg_booking_form_ids' ) ) {
    function atg_booking_form_ids() {
        return array( 31190, 35362 );
    }
    function atg_customise_form_ids() {
        return array( 31192, 35363 );
    }
    function atg_is_customise_form_id( $id ) {
        return in_array( (int) $id, atg_customise_form_ids(), true );
    }
    // The booking form that actually exists on this site (falls back to the first ID).
    function atg_booking_form_id() {
        foreach ( atg_booking_form_ids() as $id ) {
            if ( get_post_type( $id ) === 'jet-form-builder' ) {
                return $id;
            }
        }
        return atg_booking_form_ids()[0];
    }
}
/**
 * Frontend Data for Tour Pages
 * Adds hidden JSON data to tour post type pages
 * 
 * @package ATG Oxford Helper
 * @since 1.0.1
 */

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * ATG Tour Frontend Data Class
 * Handles adding JSON data to tour pages via wp_localize_script
 */
class ATG_Tour_Frontend_Data {

    /**
     * Constructor - Initialize hooks
     */
    public function __construct() {
        add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_tour_scripts' ), 20 );
    }

    /**
     * Check if current page is a tour post type
     * 
     * @return bool True if tour page, false otherwise
     */
    private function is_tour_page() {
        return is_singular( 'tour' );
    }

    /**
     * Get tour page data (post ID, title, and custom fields)
     *
     * @return array Tour data or empty array
     */
    private function get_tour_data() {
        if ( ! $this->is_tour_page() ) {
            return array();
        }

        global $post;
        
        if ( ! $post ) {
            return array();
        }

        // Base tour data
        $tour_data = array(
            'post_id'   => $post->ID,
            'page_name' => get_the_title( $post->ID )
        );

        // Get is_escorted from tour_type custom field
        $is_escorted = $this->get_is_escorted( $post->ID );
        $tour_data['is_escorted'] = $is_escorted;

        // This site's address, so links saved with another environment's
        // domain can be pointed at the current one (atgLocalizeUrl() in jetform-enhancement.js).
        $tour_data['home_url'] = home_url( '/' );

        // Tour duration in days (meta "_duration-time"). The review page uses
        // this for "Trip Length" / "Travel Dates" on Escorted tours instead of
        // reading the page's Duration widget, which needs a custom CSS class
        // (.trip_duration) that isn't on every site's single-tour template.
        $tour_data['duration_days'] = intval( get_post_meta( $post->ID, '_duration-time', true ) );

        // Open-season months (from the existing "Route Open" field, meta key
        // "month"). STILL LOCALIZED but no longer applied by the calendar
        // (2026-09-29 client request - retired in favour of the "Route Open
        // Dates" whitelist below) - left here and in wp-admin unused/harmless
        // in case something else ever needs it, rather than deleting.
        $tour_data['open_months'] = $this->get_open_months( $post->ID );

        // "Route Open Dates" (meta key "_departure", labelled "Route Closure
        // Dates" in wp-admin until 2026-09-29) for the Footloose/Independent
        // calendar. As of 2026-09-29 (client request) these ranges are read
        // by the JS as a WHITELIST of bookable dates instead of a blacklist
        // of closed ones - see openDateRanges/isDateWithinOpenRanges() in
        // jetform-enhancement.js. Read directly here rather than relying on
        // the "blocked_dates" hidden field's JetFormBuilder dynamic-value
        // preset in the booking form, which was found (2026-09) to resolve
        // empty for this field - the preset appears to mis-handle this
        // repeater's JetEngine conditional logic (gated on the tour_type
        // checkbox field) when formatting the value, so these dates silently
        // stopped being enforced on the calendar despite being filled in
        // correctly in wp-admin. (Property name "server_blocked_dates" kept
        // for now to avoid touching every JS reference to it.)
        $tour_data['server_blocked_dates'] = $this->get_blocked_dates( $post->ID );

        // Add pricing fields only if tour is escorted
        if ( $is_escorted ) {
            $tour_data['pricing_double'] = $this->get_pricing_field( $post->ID, '_pricing' );
            $tour_data['pricing_single_occupancy'] = $this->get_pricing_field( $post->ID, '_pricing_single_occupancy' );
            $tour_data['pricing_twin'] = $this->get_pricing_field( $post->ID, '_pricing_twin' );
        }

        // Itinerary/room-price options (JetEngine repeater, meta key "trip_options").
        // The Footloose booking form normally gets these from an Update Fields rule
        // (current post > post meta "trip_options"), but that rule comes back EMPTY
        // for logged-out visitors (found 2026-12-09: it only ever worked while
        // logged in), which made jetform-enhancement.js fall back to the hidden
        // _pricing fields and show £11,738. Sending the same data from here works
        // for everyone; the JS only uses it when the rule yields nothing.
        $tour_data['trip_options'] = self::get_trip_options_for_js( $post->ID );

        // Footloose Option 1 (budget) / Option 2 pricing section: shown automatically
        // when this trip is not escorted and at least one itinerary has a budget price.
        $tour_data['budget_layout'] = ( ! $is_escorted ) && self::budget_layout_enabled( $post->ID, $tour_data['trip_options'] );

        // Escorted fixed departure ranges (repeater meta "_departure_escorted").
        // Same story: the form's "departure_escorted" hidden-field preset comes back
        // empty for logged-out visitors, so the escorted date drop-down never
        // appeared and the Footloose calendar showed instead (Barolo, 2026-12-08).
        $tour_data['escorted_departures'] = atg_get_route_open_date_ranges( $post->ID, '_departure_escorted' );

        // Deposit amounts + promo code behaviour - editable under Settings > ATG Booking
        // Settings instead of being hardcoded, applies to every tour regardless of type.
        if ( function_exists( 'atg_get_booking_settings' ) ) {
            $tour_data = array_merge( $tour_data, atg_get_booking_settings() );
        }

        return $tour_data;
    }

    /**
     * Parse tour_type custom field to determine if tour is escorted
     *
     * @param int $post_id Post ID
     * @return bool True if escorted, false otherwise
     */
    private function get_is_escorted( $post_id ) {
        $tour_type = get_post_meta( $post_id, 'tour_type', true );
        
        if ( empty( $tour_type ) ) {
            return false;
        }

        // Unserialize the data
        $tour_type_data = maybe_unserialize( $tour_type );
        
        if ( ! is_array( $tour_type_data ) ) {
            return false;
        }

        // Check if Escorted is set to true
        return isset( $tour_type_data['Escorted'] ) && $tour_type_data['Escorted'] === 'true';
    }

    /**
     * Parse the "Route Open" custom field (meta key "month") into a list of
     * open month numbers (1-12). Stored the same way as tour_type above - a
     * serialized associative array keyed by month name with string "true"/
     * "false" values. Note the "January " key has a trailing space in the
     * saved data (a quirk of how the field was originally set up), so keys
     * are trimmed before matching.
     *
     * @param int $post_id Post ID
     * @return array Month numbers (1-12) the tour is open in. Empty array if
     *                the field isn't set, which callers should treat as "no
     *                restriction" (don't filter) rather than "always closed".
     */
    private function get_open_months( $post_id ) {
        $month_names = array(
            'January' => 1, 'February' => 2, 'March' => 3, 'April' => 4,
            'May' => 5, 'June' => 6, 'July' => 7, 'August' => 8,
            'September' => 9, 'October' => 10, 'November' => 11, 'December' => 12,
        );

        $month_field = get_post_meta( $post_id, 'month', true );

        if ( empty( $month_field ) ) {
            return array();
        }

        $month_data = maybe_unserialize( $month_field );

        if ( ! is_array( $month_data ) ) {
            return array();
        }

        $open_months = array();
        foreach ( $month_data as $name => $value ) {
            $name = trim( $name );
            if ( isset( $month_names[ $name ] ) && $value === 'true' ) {
                $open_months[] = $month_names[ $name ];
            }
        }

        return $open_months;
    }

    /**
     * Read the tour's closure date ranges directly from the "Route Closure
     * Dates" repeater (meta key "_departure", used for Footloose/Independent
     * tours) instead of relying on the "blocked_dates" hidden field's
     * JetFormBuilder dynamic-value preset in the booking form. Each row's
     * sub-fields are saved as "start_date_independent"/"end_date_independent"
     * (JetEngine repeater field names); normalized here to generic
     * start_date/end_date keys so the existing JS closure-date logic
     * (originally written for the escorted date-range repeater, whose
     * sub-fields happen to be named plain start_date/end_date) can consume
     * it unchanged.
     *
     * @param int $post_id Post ID
     * @return array List of ['start_date' => ..., 'end_date' => ...] rows.
     */
    private function get_blocked_dates( $post_id ) {
        return atg_get_route_open_date_ranges( $post_id );
    }

    /**
     * Read the "trip_options" repeater as a plain list of string-valued rows
     * (same shape the Update Fields rule produces: trip_duration_label, overview,
     * itinerary, double_room, twin_room, single_occupancy and the *_upgrade prices).
     *
     * @param int $post_id Post ID
     * @return array
     */
    public static function budget_layout_enabled( $post_id, $trip_options ) {
        $has_budget = false;
        foreach ( (array) $trip_options as $row ) {
            foreach ( array( 'double_room', 'twin_room', 'single_occupancy', 'double_upgrade', 'twin_room_upgrade', 'single_occupancy_upgrade' ) as $key ) {
                if ( isset( $row[ 'budget_' . $key ] ) && (float) $row[ 'budget_' . $key ] > 0 ) {
                    $has_budget = true;
                    break 2;
                }
            }
        }
        if ( ! $has_budget ) {
            return false;
        }
        return true;
    }

    public static function get_trip_options_for_js( $post_id ) {
        $raw = maybe_unserialize( get_post_meta( $post_id, 'trip_options', true ) );
        if ( ! is_array( $raw ) ) {
            return array();
        }

        $rows = array();
        foreach ( array_values( $raw ) as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            $clean = array();
            foreach ( $row as $key => $value ) {
                if ( is_scalar( $value ) ) {
                    $clean[ $key ] = (string) $value;
                }
            }
            if ( ! empty( $clean ) ) {
                $rows[] = $clean;
            }
        }

        return $rows;
    }

    /**
     * Get pricing field value as integer
     *
     * @param int $post_id Post ID
     * @param string $field_name Custom field name
     * @return int Pricing value or 0
     */
    private function get_pricing_field( $post_id, $field_name ) {
        $pricing = preg_replace('/\D/', '', get_post_meta( $post_id, $field_name, true ));
        return intval( $pricing );
    }

    /**
     * Enqueue tour scripts and data
     * Only runs on tour post type pages
     */
    public function enqueue_tour_scripts() {
        // Only proceed if this is a tour page
        if ( ! $this->is_tour_page() ) {
            return;
        }

        // Get tour data
        $tour_data = $this->get_tour_data();
        
        // Only proceed if we have data
        if ( empty( $tour_data ) ) {
            return;
        }

        // Enqueue tour data reader JavaScript (cache-busting via filemtime, same
        // as jetform-enhancement.js/css in the main plugin file - using the static
        // ATG_OXFORD_HELPER_VERSION here meant browsers/CDNs kept serving a stale
        // cached copy after every edit until that constant was manually bumped).
        $tour_data_reader_path = plugin_dir_path( dirname( __FILE__ ) ) . 'assets/js/tour-data-reader.js';
        wp_enqueue_script(
            'tour-data-reader',
            plugin_dir_url( dirname( __FILE__ ) ) . 'assets/js/tour-data-reader.js',
            array( 'jquery' ),
            file_exists( $tour_data_reader_path ) ? filemtime( $tour_data_reader_path ) : ATG_OXFORD_HELPER_VERSION,
            true
        );

        // Add the data to existing jetform-enhancement script
        wp_localize_script(
            'jetform-enhancement',
            'atg_tour_data',
            $tour_data
        );
    }
}

// Initialize the class
new ATG_Tour_Frontend_Data();

/**
 * Read a tour's "Route Open Dates" repeater (meta key "_departure", labelled
 * "Route Closure Dates" in wp-admin until 2026-09-29) into a plain array of
 * ['start_date' => ..., 'end_date' => ...] rows. Shared by
 * ATG_Tour_Frontend_Data::get_blocked_dates() (localized to the booking
 * calendar's JS) and atg_format_upcoming_route_open_dates() below (used by
 * the "Route Open Dates (Upcoming)" Elementor dynamic tag).
 *
 * @param int $post_id Post ID
 * @return array List of ['start_date' => ..., 'end_date' => ...] rows.
 */
function atg_get_route_open_date_ranges( $post_id, $meta_key = '_departure' ) {
    $raw = get_post_meta( $post_id, $meta_key, true );

    if ( empty( $raw ) ) {
        return array();
    }

    $rows = maybe_unserialize( $raw );

    if ( ! is_array( $rows ) ) {
        return array();
    }

    $ranges = array();

    foreach ( $rows as $row ) {
        if ( ! is_array( $row ) ) {
            continue;
        }

        $start = isset( $row['start_date_independent'] ) ? $row['start_date_independent'] : ( isset( $row['start_date'] ) ? $row['start_date'] : '' );
        $end   = isset( $row['end_date_independent'] ) ? $row['end_date_independent'] : ( isset( $row['end_date'] ) ? $row['end_date'] : '' );

        if ( empty( $start ) || empty( $end ) ) {
            continue;
        }

        $ranges[] = array(
            'start_date' => $start,
            'end_date'   => $end,
        );
    }

    return $ranges;
}

/**
 * Format a tour's upcoming "Route Open Dates" ranges as "dd-mm-yyyy to
 * dd-mm-yyyy", one per line (2026-09-29 client request - replaces the old
 * "Route Open" months display, e.g. "May, June, July..."). Ranges that have
 * already fully ended are left out entirely ("only show upcoming range"),
 * and the remaining ones are sorted chronologically by start date.
 *
 * @param int $post_id Post ID
 * @return string HTML (uses <br> between lines) - empty string if the tour
 *                 has no upcoming open-date ranges configured.
 */
function atg_format_upcoming_route_open_dates( $post_id, $meta_key = '_departure', $date_format = 'd-m-Y' ) {
    $ranges = atg_get_route_open_date_ranges( $post_id, $meta_key );

    if ( empty( $ranges ) ) {
        return '';
    }

    $today_ts = strtotime( current_time( 'Y-m-d' ) );
    $upcoming = array();

    foreach ( $ranges as $range ) {
        // Strip any time portion ("2026-10-25T00:00" -> "2026-10-25"),
        // same as the JS side (isDateWithinOpenRanges() in
        // jetform-enhancement.js).
        $start_raw = strtok( (string) $range['start_date'], 'T' );
        $end_raw   = strtok( (string) $range['end_date'], 'T' );

        $start_ts = strtotime( $start_raw );
        $end_ts   = strtotime( $end_raw );

        if ( ! $start_ts || ! $end_ts ) {
            continue;
        }

        // Fix reversed ranges (end before start), same defensive handling
        // as the JS side.
        if ( $end_ts < $start_ts ) {
            list( $start_ts, $end_ts ) = array( $end_ts, $start_ts );
        }

        // Only upcoming ranges - skip any that have already fully ended.
        if ( $end_ts < $today_ts ) {
            continue;
        }

        $upcoming[] = array( 'start_ts' => $start_ts, 'end_ts' => $end_ts );
    }

    if ( empty( $upcoming ) ) {
        return '';
    }

    usort( $upcoming, function( $a, $b ) {
        return $a['start_ts'] <=> $b['start_ts'];
    } );

    $lines = array_map( function( $range ) use ( $date_format ) {
        return date( $date_format, $range['start_ts'] ) . ' to ' . date( $date_format, $range['end_ts'] );
    }, $upcoming );

    return implode( '<br>', $lines );
}

/**
 * Elementor dynamic tag: "Route Open Dates (Upcoming)". Registered so the
 * "Route Open" jet-headline widgets on the tour single page template and
 * the archive/listing template can switch from the old "Custom Field"
 * (month checkboxes) tag to this one, which renders
 * atg_format_upcoming_route_open_dates() for the current post. A plain
 * "Custom Field" tag can't do this itself since the underlying data is a
 * repeater (JetEngine excludes repeater fields from that tag's Field
 * dropdown), not a simple text field.
 */
add_action( 'elementor/dynamic_tags/register', function( $dynamic_tags_manager ) {
    if ( ! class_exists( '\Elementor\Core\DynamicTags\Tag' ) ) {
        return;
    }

    if ( ! class_exists( 'ATG_Route_Open_Dates_Tag' ) ) {
        class ATG_Route_Open_Dates_Tag extends \Elementor\Core\DynamicTags\Tag {

            public function get_name() {
                return 'atg-route-open-dates';
            }

            public function get_title() {
                return 'Route Open Dates (Upcoming)';
            }

            public function get_group() {
                return 'atg-tour-data';
            }

            public function get_categories() {
                return array( \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY );
            }

            public function render() {
                $post_id = get_the_ID();

                if ( ! $post_id ) {
                    return;
                }

                // phpcs:ignore WordPress.Security.EscapeOutput -- output is
                // our own generated dd-mm-yyyy/<br> markup, nothing user-supplied.
                // Footloose/Independent dates read "30 Mar 27 to 6 Apr 27" (client request, 2026-12).
                echo atg_format_upcoming_route_open_dates( $post_id, '_departure', 'j M y' );
            }
        }
    }

    // "Escorted Departure Dates (Upcoming)": same upcoming-only, sorted,
    // dd-mm-yyyy to dd-mm-yyyy list, but read from the Escorted tours'
    // "_departure_escorted" repeater, so the "Trip dates:" line on Escorted
    // cards fills in automatically instead of relying on the hand-typed
    // "infobox_escorted_departure" text field (client request, 2026-10).
    if ( ! class_exists( 'ATG_Escorted_Departure_Dates_Tag' ) ) {
        class ATG_Escorted_Departure_Dates_Tag extends \Elementor\Core\DynamicTags\Tag {

            public function get_name() {
                return 'atg-escorted-departure-dates';
            }

            public function get_title() {
                return 'Escorted Departure Dates (Upcoming)';
            }

            public function get_group() {
                return 'atg-tour-data';
            }

            public function get_categories() {
                return array( \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY );
            }

            public function render() {
                $post_id = get_the_ID();

                if ( ! $post_id ) {
                    return;
                }

                // phpcs:ignore WordPress.Security.EscapeOutput -- our own generated markup.
                // Escorted dates read "30 Mar 27 to 6 Apr 27" (client request, 2026-12).
                echo atg_format_upcoming_route_open_dates( $post_id, '_departure_escorted', 'j M y' );
            }
        }
    }

    $dynamic_tags_manager->register_group( 'atg-tour-data', array( 'title' => 'ATG Tour Data' ) );
    $dynamic_tags_manager->register( new ATG_Route_Open_Dates_Tag() );
    $dynamic_tags_manager->register( new ATG_Escorted_Departure_Dates_Tag() );
} );

// Hide the whole "Trip dates:" line on Escorted tour cards (Search Page Cards
// listing template, container 6fd480c) when the tour has no upcoming
// departure dates, instead of leaving the label sitting there with nothing
// after it (client request, 2026-10). The container's own JetEngine
// visibility condition (tour_type = Escorted) can't check a repeater, so this
// runs alongside it via Elementor's should_render filter.
add_filter( 'elementor/frontend/container/should_render', function( $should_render, $element = null ) {
    // 6fd480c = Search Page Cards listing template, d7f7257 = Single Tour template.
    if ( ! $should_render || ! is_object( $element ) || ! in_array( $element->get_id(), array( '6fd480c', 'd7f7257' ), true ) ) {
        return $should_render;
    }

    $post_id = get_the_ID();
    if ( $post_id && atg_format_upcoming_route_open_dates( $post_id, '_departure_escorted' ) === '' ) {
        return false;
    }

    return $should_render;
}, 10, 2 );

add_action('wp_footer', function() {
    if (is_singular('tour')) {
        $post_id = get_the_ID();
        $days_data = get_post_meta($post_id, '_days', true);
        
        echo '<div class="hotel_list_json" style="display:none">';
        if (!empty($days_data)) {
            // echo '<pre>';
            $unsldays_data = maybe_unserialize($days_data);
            $hotel_ids = array();

            if (is_array($unsldays_data)) {
                foreach ($unsldays_data as $day) {
                    if (isset($day['hotel']) && is_array($day['hotel'])) {
                        $hotel_ids = array_merge($hotel_ids, $day['hotel']);
                    }
                }
            }
            $hotel_details = array();
            $hotel_details[] = "Select hotel";
            // Hotel records spell the same town differently (e.g. "Sarlat-la-Caneda"
            // vs "Sarlat-la-Canéda"), which made the Customise form's route map and
            // Location dropdown list that town twice (Classic Dordogne, client report
            // 2026-10). Group by an accent/case/whitespace-folded key and reuse the
            // first spelling seen, so every spelling counts as the same place.
            $canonical_locations = array();
            foreach ($hotel_ids as $hotel_id) {
                $hotel_name = get_post_meta($hotel_id, 'hotel_name', true);
                $hotel_address = get_post_meta($hotel_id, 'hotel_address', true);
                if ($hotel_name && $hotel_address) {
                    $hotel_address = trim($hotel_address);
                    $location_key = strtolower(preg_replace('/\s+/', ' ', remove_accents($hotel_address)));
                    if (!isset($canonical_locations[$location_key])) {
                        $canonical_locations[$location_key] = $hotel_address;
                    }
                    $clean_name = trim($hotel_name);
                    // Primary signal for "upgrade hotel": the Upgrade checkbox on the
                    // hotel post (meta "standar_upgrade"). It's passed to the form
                    // as the same ": upgrade" name suffix the old naming convention
                    // used, which tour-data-reader.js turns into "(upgrade option)",
                    // so hotels still named "X: upgrade" keep working as a fallback.
                    $upgrade_meta = maybe_unserialize(get_post_meta($hotel_id, 'standar_upgrade', true));
                    $is_upgrade_tagged = is_array($upgrade_meta)
                        ? (isset($upgrade_meta['Upgrade']) && $upgrade_meta['Upgrade'] === 'true')
                        : (is_string($upgrade_meta) && strtolower(trim($upgrade_meta)) === 'upgrade');
                    if ($is_upgrade_tagged && !preg_match('/:\s*upgrade\s*$/i', $clean_name)) {
                        $clean_name .= ': upgrade';
                    }
                    $hotel_details[] = $clean_name . ' | ' . $canonical_locations[$location_key];
                }
            }
            echo json_encode($hotel_details);
        }
        echo '</div>';
    }
});

/**
 * Safety net for the "Customise my Itinerary" accordion (Independent/Footloose
 * tours). Its content is Elementor template 27999 (intro text + "Click here to
 * customise" button), and every so often that template renders as an empty
 * shell - only the outer container, none of the text or button inside it -
 * until the template is re-saved or Elementor's cache is cleared (reported
 * 2026-10, several times). Rather than rely on that, this prints the same
 * text/button (read from the template's own saved data, so edits to the
 * template still carry through) into a hidden <template> in the footer, and a
 * small script puts it into the accordion only if the real content turns out
 * to be missing. The markup reuses the template's own element ids/classes so
 * its saved CSS (post-27999.css) styles it identically; the button uses the
 * standard Elementor "open popup" link for popup 31105.
 */
// Normally popup 31105 (the customise form) only gets registered on the page
// by the real "Click here to customise" button's popup link - which doesn't
// exist when the accordion template renders empty, so the fallback button
// below would have nothing to open. Register the popup for Independent tours
// ourselves, the same way Elementor Pro's own popup link does.
add_action( 'wp', function() {
    if ( ! is_singular( 'tour' ) || ! class_exists( '\ElementorPro\Modules\Popup\Module' ) ) {
        return;
    }
    $tour_type = maybe_unserialize( get_post_meta( get_the_ID(), 'tour_type', true ) );
    if ( is_array( $tour_type ) && isset( $tour_type['Independent'] ) && $tour_type['Independent'] === 'true' ) {
        \ElementorPro\Modules\Popup\Module::add_popup_to_location( 31105 );
    }
} );

add_action( 'wp_footer', function() {
    if ( ! is_singular( 'tour' ) ) {
        return;
    }

    $raw = get_post_meta( 27999, '_elementor_data', true );
    $data = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
    if ( empty( $data ) || ! is_array( $data ) ) {
        return;
    }

    // Walk the template's saved element tree for the text-editor and button widgets.
    $text_widget = null;
    $button_widget = null;
    $walk = function( $elements ) use ( &$walk, &$text_widget, &$button_widget ) {
        foreach ( (array) $elements as $el ) {
            if ( ! is_array( $el ) ) {
                continue;
            }
            if ( ( $el['widgetType'] ?? '' ) === 'text-editor' && ! $text_widget ) {
                $text_widget = $el;
            }
            if ( ( $el['widgetType'] ?? '' ) === 'button' && ! $button_widget ) {
                $button_widget = $el;
            }
            if ( ! empty( $el['elements'] ) ) {
                $walk( $el['elements'] );
            }
        }
    };
    $walk( $data );

    if ( ! $text_widget || ! $button_widget ) {
        return;
    }

    $text_html   = wp_kses_post( $text_widget['settings']['editor'] ?? '' );
    $button_text = esc_html( $button_widget['settings']['text'] ?? 'Click here to customise' );
    $popup_href  = '#elementor-action%3Aaction%3Dpopup%3Aopen%26settings%3D' . rawurlencode( base64_encode( wp_json_encode( array( 'id' => '31105', 'toggle' => false ) ) ) );
    $text_id     = esc_attr( $text_widget['id'] );
    $button_id   = esc_attr( $button_widget['id'] );
    $root_id     = esc_attr( $data[0]['id'] ?? '' );

    // Elementor's own markup for the two child containers + widgets.
    echo '<template id="atg-customise-accordion-fallback">'
        . '<div class="elementor-element elementor-element-' . $root_id . ' e-con-full e-flex e-con e-child atg-customise-fallback" style="width:100%;align-items:center;gap:30px">'
        . '<div class="elementor-element e-con-full e-flex e-con e-child" style="flex:1 1 0;min-width:0;width:auto">'
        . '<div class="elementor-element elementor-element-' . $text_id . ' elementor-widget elementor-widget-text-editor"><div class="elementor-widget-container">' . $text_html . '</div></div>'
        . '</div>'
        . '<div class="elementor-element e-con-full e-flex e-con e-child" style="flex:0 0 auto;width:auto">'
        . '<div class="elementor-element elementor-element-' . $button_id . ' elementor-widget elementor-widget-button"><div class="elementor-widget-container"><div class="elementor-button-wrapper">'
        . '<a class="elementor-button elementor-button-link elementor-size-sm" href="' . esc_attr( $popup_href ) . '"><span class="elementor-button-content-wrapper"><span class="elementor-button-text">' . $button_text . '</span></span></a>'
        . '</div></div></div>'
        . '</div>'
        . '</div></template>';

    ?>
    <script>
    (function() {
        function atgFixCustomiseAccordion() {
            var tpl = document.querySelector('.elementor-27999');
            var fallback = document.getElementById('atg-customise-accordion-fallback');
            if (!tpl || !fallback) return;
            // Real content present? (the template's own button/text widget)
            if (tpl.querySelector('.elementor-widget-button, .elementor-widget-text-editor')) return;
            var inner = tpl.querySelector('.e-con-inner') || tpl;
            inner.appendChild(fallback.content.cloneNode(true));
        }
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', atgFixCustomiseAccordion);
        } else {
            atgFixCustomiseAccordion();
        }
        window.addEventListener('load', function() { setTimeout(atgFixCustomiseAccordion, 300); });
    })();
    </script>
    <?php
} );

// moving code from child theme to here

/**
 * Find the most recent JetFormBuilder submission for a given email + form,
 * regardless of whether it has already triggered a notification email.
 *
 * The URL query string on the "reload" redirect only carries a handful of
 * whitelisted fields, so it's missing things like the lead's title, full
 * address, additional requests, and the per-room passenger breakdown for
 * additional rooms. The DB record has every submitted field by name, so we
 * use it as the source of truth for the thank-you page (and the email).
 *
 * @param int    $form_id JetFormBuilder form ID.
 * @param string $email   Email address to match against the submission.
 * @return array Associative array of field_name => field_value, or empty array if not found.
 */
function atg_get_latest_jetformbuilder_submission_by_email($form_id, $email) {
    global $wpdb;

    if (empty($email)) {
        return array();
    }

    $records_table = $wpdb->prefix . 'jet_fb_records';
    $fields_table = $wpdb->prefix . 'jet_fb_records_fields';

    $records_query = $wpdb->prepare(
        "SELECT * FROM $records_table WHERE form_id = %d ORDER BY id DESC",
        $form_id
    );
    $records = $wpdb->get_results($records_query, ARRAY_A);

    if (empty($records)) {
        return array();
    }

    foreach ($records as $record) {
        $submission_data = array();

        $fields_query = $wpdb->prepare(
            "SELECT field_name, field_value FROM $fields_table WHERE record_id = %d",
            $record['id']
        );
        $fields = $wpdb->get_results($fields_query, ARRAY_A);

        if (!empty($fields)) {
            foreach ($fields as $field) {
                $submission_data[$field['field_name']] = $field['field_value'];
            }
        } elseif (!empty($record['meta_data'])) {
            $meta_data = maybe_unserialize($record['meta_data']);
            if (!empty($meta_data['_form_data'])) {
                $submission_data = $meta_data['_form_data'];
            }
        }

        if (
            isset($submission_data['email']) &&
            strtolower(trim($submission_data['email'])) === strtolower(trim($email))
        ) {
            return $submission_data;
        }
    }

    return array();
}

/**
 * Format any date-ish string as dd/mm/yyyy for display. Mirrors the JS helper
 * window.atgFormatDDMMYYYY() in jetform-enhancement.js, so the review page,
 * thank-you page, and emails all show dates the same way regardless of what
 * format the value happens to be stored in ("2025-09-18", "18/09/2025", etc).
 *
 * @param string $date_str Raw date value from a submitted field.
 * @return string Date formatted as dd/mm/yyyy, or the original string if it
 *                can't be parsed as a date.
 */
/**
 * Format a number as GBP with thousands separators, e.g. 2140 -> "£2,140.00".
 * Mirrors the JS helper window.atgFormatCurrency() in jetform-enhancement.js.
 * Display only - never used on the raw field values that feed calculations.
 *
 * @param string|float $amount Raw amount, with or without a £ sign / commas already.
 * @return string Formatted as £X,XXX.XX.
 */
function atg_format_currency($amount) {
    $numeric = preg_replace('/[^0-9.\-]/', '', (string) $amount);
    if ($numeric === '' || $numeric === '-' || !is_numeric($numeric)) {
        return '£0.00';
    }
    return '£' . number_format((float) $numeric, 2);
}

function atg_format_ddmmyyyy($date_str) {
    $date_str = trim((string) $date_str);
    if ($date_str === '') {
        return $date_str;
    }

    // Already dd/mm/yyyy - leave as-is
    if (preg_match('/^\d{1,2}\/\d{1,2}\/\d{4}$/', $date_str)) {
        return $date_str;
    }

    // Strip time portion if present (e.g. "2025-09-18T00:00")
    $date_part = strpos($date_str, 'T') !== false ? strtok($date_str, 'T') : $date_str;

    foreach (array('Y-m-d', 'Y-n-j') as $format) {
        $dt = DateTime::createFromFormat($format, $date_part);
        if ($dt !== false) {
            return $dt->format('d/m/Y');
        }
    }

    // Fallback: let PHP try to parse it generically
    $timestamp = strtotime($date_str);
    if ($timestamp !== false) {
        return date('d/m/Y', $timestamp);
    }

    return $date_str;
}

/**
 * Parse any date-ish field value ("2025-09-18", "2025-09-18T00:00",
 * "18/09/2025") into a DateTime, or null if it can't be parsed. Shared by
 * atg_format_short_date()/atg_compute_travel_dates() below.
 *
 * @param string $date_str
 * @return DateTime|null
 */
function atg_parse_flexible_date($date_str) {
    $date_str = trim((string) $date_str);
    if ($date_str === '') {
        return null;
    }

    $date_part = strpos($date_str, 'T') !== false ? strtok($date_str, 'T') : $date_str;

    if (preg_match('/^\d{1,2}\/\d{1,2}\/\d{4}$/', $date_part)) {
        $dt = DateTime::createFromFormat('d/m/Y', $date_part);
        if ($dt !== false) {
            return $dt;
        }
    }

    // dd-mm-yyyy (dashes) - what the Departure Date flatpickr fields now
    // produce as of the JS dateFormat: "d-m-Y" hardcoding (2026-08-26).
    // Checked explicitly (not left to strtotime() below) since a dash-
    // separated date is genuinely ambiguous without a fixed field order -
    // strtotime() can't be trusted to always read it as day-first.
    if (preg_match('/^\d{1,2}-\d{1,2}-\d{4}$/', $date_part)) {
        $dt = DateTime::createFromFormat('d-m-Y', $date_part);
        if ($dt !== false) {
            return $dt;
        }
    }

    foreach (array('Y-m-d', 'Y-n-j') as $format) {
        $dt = DateTime::createFromFormat($format, $date_part);
        if ($dt !== false) {
            return $dt;
        }
    }

    $timestamp = strtotime($date_str);
    if ($timestamp !== false) {
        $dt = new DateTime();
        $dt->setTimestamp($timestamp);
        return $dt;
    }

    return null;
}

/**
 * Format any date-ish string as "29 Jul 26" - unambiguous regardless of
 * whether the reader expects UK (dd/mm) or US (mm/dd) ordering. This is what
 * the review page, thank-you page, and confirmation emails show;
 * atg_format_ddmmyyyy() above is kept only for anywhere still using dd/mm/yyyy.
 *
 * @param string $date_str Raw date value from a submitted field.
 * @return string Date formatted as "j M y", or the original string if it can't be parsed.
 */
function atg_format_short_date($date_str) {
    $dt = atg_parse_flexible_date($date_str);
    return $dt ? $dt->format('j M y') : (string) $date_str;
}

/**
 * Builds the "Travel Dates" range shown in place of a single "Departure
 * Date": start date is the submitted departure date; end date is start plus
 * the trip's number of nights. Nights come from whichever of these is
 * available - $itinerary_total_nights (customise form's summed Itinerary
 * rows) takes priority since it's an exact count, falling back to parsing
 * the leading number out of a "9 Day Itinerary"-style trip length label
 * (fixed-itinerary forms - "9 Day" means 9 days = 8 nights).
 *
 * @param string $departure_raw       Raw departure date field value.
 * @param string $trip_length_label   Trip length text (e.g. "9 Day Itinerary"), used as a fallback.
 * @param int    $itinerary_total_nights Summed nights from the customise form's Itinerary rows, or 0.
 * @return array {range: string, start: string, end: string} - end/range fall back to just the start date if nights can't be determined.
 */
function atg_compute_travel_dates($departure_raw, $trip_length_label = '', $itinerary_total_nights = 0) {
    $start_dt = atg_parse_flexible_date($departure_raw);
    if (!$start_dt) {
        return array('range' => '', 'start' => '', 'end' => '');
    }

    $start = $start_dt->format('j M y');

    $nights = null;
    if ($itinerary_total_nights > 0) {
        $nights = intval($itinerary_total_nights);
    } elseif (!empty($trip_length_label) && preg_match('/(\d+)\s*Day/i', $trip_length_label, $m)) {
        $nights = intval($m[1]) - 1;
    }

    if ($nights === null || $nights < 0) {
        return array('range' => $start, 'start' => $start, 'end' => '');
    }

    $end_dt = clone $start_dt;
    $end_dt->modify('+' . $nights . ' days');
    $end = $end_dt->format('j M y');

    return array('range' => $start . ' - ' . $end, 'start' => $start, 'end' => $end);
}

/**
 * Render the "Holiday Details / Lead Passenger Details / Room Details / Additional
 * Requests" boxes, using the exact same summary-wrapper / summary-container /
 * summary-title / summary-room-details-container classes as the booking review
 * page's summary (generateCompleteSummary() in jetform-enhancement.js). Sharing
 * markup means both pages are styled from the same CSS rules instead of twice.
 *
 * @param array $fields Associative array of submitted field_name => field_value.
 * @return string HTML for the summary sections (without the closing note box).
 */
/**
 * Read the "Itinerary" repeater (customise-itinerary form only - 31190 and
 * other fixed-trip forms don't have this field at all) out of a submitted
 * fields array, regardless of which of the two shapes it comes in as:
 *  - flat bracket-notation keys, e.g. $fields['Itinerary[0][hotel_location]']
 *    (how the DB records table / URL-style form data represents it)
 *  - a nested array under $fields['Itinerary'][0]['hotel_location']
 *    (how JetFormBuilder's own repeater parser resolves it via context)
 *
 * @param array $fields Associative array of submitted field_name => field_value.
 * @return array List of ['location' => ..., 'hotel' => ..., 'nights' => int] rows, in submitted order.
 */
function atg_extract_itinerary_rows($fields) {
    $rows = array();

    // Nested shape.
    if (!empty($fields['Itinerary']) && is_array($fields['Itinerary'])) {
        foreach ($fields['Itinerary'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rows[] = array(
                'location' => isset($row['hotel_location']) ? $row['hotel_location'] : '',
                'hotel'    => isset($row['hotel_name']) ? $row['hotel_name'] : '',
                'nights'   => isset($row['nights_at_this_hotel']) ? intval($row['nights_at_this_hotel']) : 0,
            );
        }
        if (!empty($rows)) {
            return $rows;
        }
    }

    // Flat bracket-notation shape.
    $i = 0;
    while (array_key_exists('Itinerary[' . $i . '][hotel_location]', $fields)) {
        $rows[] = array(
            'location' => $fields['Itinerary[' . $i . '][hotel_location]'],
            'hotel'    => isset($fields['Itinerary[' . $i . '][hotel_name]']) ? $fields['Itinerary[' . $i . '][hotel_name]'] : '',
            'nights'   => isset($fields['Itinerary[' . $i . '][nights_at_this_hotel]']) ? intval($fields['Itinerary[' . $i . '][nights_at_this_hotel]']) : 0,
        );
        $i++;
    }

    return $rows;
}

function atg_render_booking_detail_boxes($fields) {
    // ---- Holiday Details ----
    $post_id = 0;
    if (!empty($fields['post_id'])) {
        $post_id = intval($fields['post_id']);
    } elseif (!empty($fields['__queried_post_id'])) {
        $post_id = intval($fields['__queried_post_id']);
    }

    // Itinerary rows (customise form only) - listed under Holiday Details, and
    // summed into Trip Length instead of the fixed trip_duration_label those
    // forms don't have, mirroring generateCompleteSummary() in jetform-enhancement.js.
    $itinerary_rows = atg_extract_itinerary_rows($fields);
    $itinerary_html = '';
    $itinerary_total_nights = 0;
    foreach ($itinerary_rows as $row) {
        $itinerary_total_nights += $row['nights'];
        $itinerary_html .= '<div class="summary-itinerary-stop"><strong>' . esc_html($row['location'] ?: 'N/A') . '</strong>'
            . ($row['hotel'] !== '' ? ' &ndash; ' . esc_html($row['hotel']) : '')
            . ($row['nights'] ? ' &ndash; ' . esc_html($row['nights']) . ' night' . ($row['nights'] === 1 ? '' : 's') : '')
            . '</div>';
    }
    if ($itinerary_html !== '') {
        $itinerary_html = '<div class="summary-itinerary-list"><strong>Customised Itinerary:</strong>' . $itinerary_html . '</div>';
    }

    $trip_length = !empty($itinerary_rows)
        ? ($itinerary_total_nights . ' night' . ($itinerary_total_nights === 1 ? '' : 's'))
        : (isset($fields['triptitle']) ? $fields['triptitle'] : '');

    // Escorted tours have no per-option trip title (triptitle is just
    // "Default Trip"), so use the tour's own duration ("8 days", from the
    // "_duration-time" meta) as Trip Length - same as the review page
    // (generateCompleteSummary() in jetform-enhancement.js) - which also lets
    // atg_compute_travel_dates() below work out the end date (client
    // request, 2026-10).
    $is_escorted_tour = false;
    if (empty($itinerary_rows) && $post_id) {
        $tour_type_data = maybe_unserialize(get_post_meta($post_id, 'tour_type', true));
        if (is_array($tour_type_data) && isset($tour_type_data['Escorted']) && $tour_type_data['Escorted'] === 'true') {
            $is_escorted_tour = true;
            $duration_days = intval(get_post_meta($post_id, '_duration-time', true));
            if ($duration_days > 0) {
                $trip_length = $duration_days . ' day' . ($duration_days === 1 ? '' : 's');
            }
        }
    }
    // "Trip Option" instead of "Trip Length" for Footloose/Independent
    // bookings only (that row includes the trip description as well as the
    // duration) - Escorted and Customise keep "Trip Length", same as the
    // review page (client request, 2026-10).
    $trip_length_label = (empty($itinerary_rows) && !$is_escorted_tour) ? 'Trip Option' : 'Trip Length';
    $trip_selected = $post_id ? get_the_title($post_id) : '';
    if (empty($trip_selected)) {
        $trip_selected = isset($fields['triptitle']) ? $fields['triptitle'] : (!empty($itinerary_rows) ? 'Custom Itinerary Request' : '');
    }
    // Footloose Option 1 / Option 2: the form adds the option to triptitle.
    $option_label = atg_booking_option_label($fields);
    if ($option_label !== '' && atg_booking_option_label(array('triptitle' => $trip_selected)) === '') {
        $trip_selected .= ' ' . $option_label;
    }
    $travel_dates = atg_compute_travel_dates(
        isset($fields['_departure']) ? $fields['_departure'] : '',
        $trip_length,
        $itinerary_total_nights
    );
    $departure = esc_html($travel_dates['range']);

    // ---- Lead Passenger Details ----
    $lead_title = isset($fields['title_field']) ? $fields['title_field'] : '';
    $first_name = isset($fields['first_name']) ? $fields['first_name'] : '';
    $last_name = isset($fields['last_name']) ? $fields['last_name'] : '';
    $lead_name = esc_html(trim(preg_replace('/\s+/', ' ', $lead_title . ' ' . $first_name . ' ' . $last_name)));
    $email_display = isset($fields['email']) ? esc_html($fields['email']) : '';
    $phone = isset($fields['phone']) ? esc_html($fields['phone']) : '';
    $address = isset($fields['full_address']) && $fields['full_address'] !== '' ? nl2br(esc_html($fields['full_address'])) : 'N/A';

    // ---- Additional Requests ----
    $additional_requests = isset($fields['additional_requests']) ? trim($fields['additional_requests']) : '';

    // ---- Room Details: walk main room + each additional room, same as the review page ----
    $rooms_html = '';
    $total_passengers = 0;
    $booking_total = 0;
    $i = 0;
    while (true) {
        $suffix = $i > 0 ? '_' . $i : '';
        $room_key = 'select_room' . $suffix;

        if (empty($fields[$room_key])) {
            break;
        }

        $room_type = rawRoomTypeToDisplayRoomType($fields[$room_key]);
        $passenger_count = isset($fields['number_of_passenger' . $suffix]) ? intval($fields['number_of_passenger' . $suffix]) : 0;
        $total_passengers += $passenger_count;
        $subtotal_raw = isset($fields['sub_total' . $suffix]) ? $fields['sub_total' . $suffix] : '';
        $subtotal = $subtotal_raw !== '' ? atg_format_currency($subtotal_raw) : '';
        $booking_total += (float) preg_replace('/[^0-9.]/', '', (string) $subtotal_raw);

        // DOB (like Title/First/Last Name above) is only present in $fields via
        // the generic $_POST backfill hook, since it's not a real JetFormBuilder
        // field block - see the comment on jet-form-builder/form-record/save-record-action
        // further down. Client asked for it to show on the thank-you page and
        // review page too (2026-08-26), matching the email.
        $names = array();
        for ($j = 1; $j <= $passenger_count; $j++) {
            $t = isset($fields['passenger_title' . $suffix . '_' . $j]) ? $fields['passenger_title' . $suffix . '_' . $j] : '';
            $fn = isset($fields['passenger_first_name' . $suffix . '_' . $j]) ? $fields['passenger_first_name' . $suffix . '_' . $j] : '';
            $ln = isset($fields['passenger_last_name' . $suffix . '_' . $j]) ? $fields['passenger_last_name' . $suffix . '_' . $j] : '';
            $dob = isset($fields['passenger_dob' . $suffix . '_' . $j]) ? $fields['passenger_dob' . $suffix . '_' . $j] : '';
            $full = trim(preg_replace('/\s+/', ' ', $t . ' ' . $fn . ' ' . $ln));
            if ($dob !== '') {
                $full .= ' (DOB: ' . $dob . ')';
            }
            if ($full !== '') {
                $names[] = $full;
            }
        }

        // Passenger Details is listed before Room Type/Passengers/Subtotal,
        // matching the review page's generateCompleteSummary() ordering.
        $rooms_html .= '
            <div class="summary-room-details-container">
                <div class="summary-rd-passenger-names"><strong>Passenger Details:</strong> ' . esc_html(implode(', ', $names)) . '</div>
                <div class="summary-rd-room-type"><strong>Room Type:</strong> ' . esc_html($room_type) . '</div>
                <div class="summary-rd-passengers"><strong>Passengers:</strong> ' . esc_html($passenger_count) . '</div>
                <div class="summary-rd-subtotal"><strong>Subtotal:</strong> ' . $subtotal . '</div>
            </div>
        ';

        $i++;
    }

    if (empty($rooms_html)) {
        $rooms_html = '<div>No room data available</div>';
    }

    $additional_requests_html = '';
    if (!empty($additional_requests)) {
        $additional_requests_html = '
            <div class="summary-additional-requests">
                <div class="summary-container">
                    <div class="summary-title">Additional Requests</div>
                    <div>' . nl2br(esc_html($additional_requests)) . '</div>
                </div>
            </div>';
    }

    // "Total Holiday Cost" - Booking total (sum of all room subtotals) + the
    // deposit, mirroring the review page's Total Holiday Cost section
    // (generateCompleteSummary() in jetform-enhancement.js). This is the
    // thank-you page, shown after the deposit has actually gone through, so
    // it reads "Deposit Paid" here rather than "Deposit due" (see
    // atg_render_booking_detail_boxes_email() / booking_summary_shortcode()
    // for the review-page/email wording). The per-passenger bracket is only
    // shown for more than one passenger.
    $total_holiday_cost_html = '';
    if (isset($fields['deposit']) && $fields['deposit'] !== '') {
        $deposit_total = (float) preg_replace('/[^0-9.]/', '', (string) $fields['deposit']);
        $per_passenger = $total_passengers > 0 ? $deposit_total / $total_passengers : $deposit_total;
        $total_holiday_cost_html = '
            <div class="summary-total-holiday-cost">
                <div class="summary-container">
                    <div class="summary-title">Total Holiday Cost</div>
                    <div class="summary-booking-total"><strong>Booking total:</strong> ' . atg_format_currency($booking_total) . '</div>
                    <div class="summary-deposit-due"><strong>Deposit Paid:</strong> ' . atg_format_currency($deposit_total)
                        . ($total_passengers > 1 ? ' (' . atg_format_currency($per_passenger) . ' per passenger)' : '') . '</div>
                    <div class="summary-deposit-note">Your deposit is FULLY REFUNDABLE if we cannot arrange your holiday exactly as you wish.</div>
                </div>
            </div>
        ';
    }

    $html = '
        <div class="summary-wrapper">
            <div class="summary-holiday-details summary-inner-wrapper">
                <div class="summary-container">
                    <div class="summary-title">Holiday Details</div>
                    <div class="summary-trip-selected"><strong>Trip Selected:</strong> ' . esc_html($trip_selected) . '</div>
                    <div class="summary-trip-length"><strong>' . $trip_length_label . ':</strong> ' . esc_html($trip_length) . '</div>
                    <div class="summary-departure-date"><strong>Travel Dates:</strong> ' . $departure . '</div>
                    ' . $itinerary_html . '
                </div>
            </div>

            <div class="summary-lead-passenger summary-inner-wrapper">
                <div class="summary-container">
                    <div class="summary-title">Lead Passenger Details</div>
                    <div class="summary-lp-name"><strong>Name:</strong> ' . $lead_name . '</div>
                    <div class="summary-lp-email"><strong>Email:</strong> ' . $email_display . '</div>
                    <div class="summary-lp-phone"><strong>Phone:</strong> ' . $phone . '</div>
                    <div class="summary-lp-address"><strong>Address:</strong> ' . $address . '</div>
                </div>
            </div>
        </div>

        <div class="summary-room-details">
            <div class="summary-container">
                <div class="summary-title">Passenger and Room Details</div>
                ' . $rooms_html . '
            </div>
        </div>
        ' . $additional_requests_html . '
        ' . $total_holiday_cost_html;

    // Note message, closing line, team name, phone, and email are all editable
    // under Settings > ATG Booking Settings instead of being hardcoded here.
    $settings = function_exists( 'atg_get_booking_settings' ) ? atg_get_booking_settings() : array();
    $note_message = isset($settings['atg_booking_note_message']) ? str_replace('if you have and questions', 'if you have any questions', $settings['atg_booking_note_message']) : '';
    $note_closing_line = isset($settings['atg_booking_note_closing_line']) ? $settings['atg_booking_note_closing_line'] : '';
    $team_name = isset($settings['atg_footer_team_name']) ? $settings['atg_footer_team_name'] : 'ATG Reservations';
    $footer_phone = isset($settings['atg_footer_phone']) ? $settings['atg_footer_phone'] : '';
    $footer_email = isset($settings['atg_footer_email']) ? $settings['atg_footer_email'] : '';

    $html .= '
        <div class="summary-closing-note">
            <div class="summary-container">
                <p>' . nl2br(esc_html($note_message)) . '</p>
                <p>' . esc_html($note_closing_line) . '</p>
                <p><strong>' . esc_html($team_name) . '</strong></p>
                <p><strong>Tel: ' . esc_html($footer_phone) . '</strong></p>
                <p><strong>Email: ' . esc_html($footer_email) . '</strong></p>
            </div>
        </div>';

    return $html;
}

/**
 * Renders a "staff only" box with everything a customer-facing summary leaves out
 * (promo code, consent checkboxes, marketing opt-in, how they heard about us) so the
 * internal booking notification email gives Reservations the full picture to process it.
 *
 * @param array      $fields Associative array of submitted field_name => field_value.
 * @param int|string $ref    Booking reference (DB record ID) to display, if known.
 * @return string HTML for a ".booking-box full-width" section.
 */
function atg_render_staff_only_booking_info($fields, $ref = '') {
    $section_header_style = 'margin-bottom: 12px; font-size: 16px; font-weight: bold; color: #2c3e50; border-bottom: 2px solid #3498db; padding-bottom: 5px;';
    $row_style = 'margin-bottom: 8px;';

    $how_heard_map = array(
        'travelled_previously' => 'Travelled with ATG previously',
        'word_of_mouth'        => 'Word of mouth',
        'referral_friend'      => 'Referral - friend',
        'referral_family'      => 'Referral - family',
        'internet'             => 'Internet search',
        'travel_agent'         => 'Travel Agent',
        'magazine'             => 'Magazine',
        'newspaper'            => 'Newspaper',
    );

    $promo_code = isset($fields['promo_code']) ? trim($fields['promo_code']) : '';
    $how_heard_raw = isset($fields['how_did_you_hear_about_us']) ? trim($fields['how_did_you_hear_about_us']) : '';
    $how_heard = $how_heard_raw !== ''
        ? (isset($how_heard_map[$how_heard_raw]) ? $how_heard_map[$how_heard_raw] : $how_heard_raw)
        : 'Not specified';

    $marketing_opt_in = !empty($fields['promotions_and_marketing_material']) ? 'Yes' : 'No';
    $booking_conditions = !empty($fields['accept_atg_booking_conditions']) ? 'Yes' : 'No';
    $privacy_policy = !empty($fields['accept_atg_privacy_policy']) ? 'Yes' : 'No';
    $travel_insurance = !empty($fields['travel_insurance']) ? 'Yes' : 'No';

    $html = '
        <div class="booking-box full-width" style="border: 2px solid #e67e22; background: #fff8f0;">
            <div style="' . $section_header_style . '">Additional Booking Information (Staff Only)</div>';

    if ($ref !== '') {
        $html .= '<div style="' . $row_style . '"><strong style="color: #333;">Reference:</strong> #' . esc_html($ref) . '</div>';
    }

    $html .= '
            <div style="' . $row_style . '"><strong style="color: #333;">Promo Code Used:</strong> ' . ($promo_code !== '' ? esc_html($promo_code) : 'None') . '</div>
            <div style="' . $row_style . '"><strong style="color: #333;">How Did You Hear About Us:</strong> ' . esc_html($how_heard) . '</div>
            <div style="' . $row_style . '"><strong style="color: #333;">Opted Into Marketing:</strong> ' . $marketing_opt_in . '</div>
            <div style="' . $row_style . '"><strong style="color: #333;">Accepted Booking Conditions:</strong> ' . $booking_conditions . '</div>
            <div style="' . $row_style . '"><strong style="color: #333;">Accepted Privacy Policy:</strong> ' . $privacy_policy . '</div>
            <div><strong style="color: #333;">Confirmed Travel Insurance:</strong> ' . $travel_insurance . '</div>
        </div>';

    return $html;
}

/**
 * ============================================================
 * Confirmation email HTML (beautified, email-client-safe).
 * ============================================================
 * wp_mail() bodies never load jetform-enhancement.css, so the on-page
 * summary markup (atg_render_booking_detail_boxes(), which relies entirely
 * on that stylesheet's .summary-* classes) was rendering as plain unstyled
 * text in an inbox - no card borders, no logo styling, no colour. These
 * functions rebuild the same information as a self-contained, table-based,
 * fully inline-styled email instead, since most inboxes strip <style>
 * blocks and many (Outlook especially) ignore external/embedded CSS
 * entirely. The on-page thank-you page output is untouched and still uses
 * atg_render_booking_detail_boxes() + the real stylesheet.
 */

define( 'ATG_EMAIL_ACCENT', '#FF6D00' );
define( 'ATG_EMAIL_DARK', '#1a2e27' );
define( 'ATG_EMAIL_TEXT', '#2c3e50' );
define( 'ATG_EMAIL_MUTED', '#5a6672' );
define( 'ATG_EMAIL_BORDER', '#e2e8f0' );
define( 'ATG_EMAIL_CARD_BG', '#f9fafb' );

/**
 * One "Label: value" line inside an email section card.
 *
 * @param string $label
 * @param string $value HTML-safe value (caller is responsible for escaping).
 * @param bool   $last  True to omit the bottom margin (last row in a card).
 * @return string
 */
function atg_email_row( $label, $value, $last = false ) {
    if ( $value === '' || $value === null ) {
        return '';
    }
    $margin = $last ? '0' : '0 0 8px';
    return '<div style="margin:' . $margin . ';font-size:14px;color:#333333;line-height:1.5;">'
        . '<strong style="color:' . ATG_EMAIL_DARK . ';">' . esc_html( $label ) . ':</strong> ' . $value
        . '</div>';
}

/**
 * A titled card (Holiday Details, Lead Passenger Details, etc.) - table-based
 * so it renders consistently in Outlook's Word-based HTML engine, not just
 * WebKit/Blink mail clients.
 */
function atg_email_section( $title, $inner_html ) {
    if ( trim( (string) $inner_html ) === '' ) {
        return '';
    }
    return '
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 20px;border:1px solid ' . ATG_EMAIL_BORDER . ';border-radius:6px;background-color:' . ATG_EMAIL_CARD_BG . ';">
            <tr>
                <td style="padding:16px 18px;">
                    <div style="font-size:14px;font-weight:700;color:' . ATG_EMAIL_DARK . ';border-bottom:2px solid ' . ATG_EMAIL_ACCENT . ';padding-bottom:8px;margin-bottom:12px;">' . esc_html( $title ) . '</div>
                    ' . $inner_html . '
                </td>
            </tr>
        </table>';
}

/**
 * Email version of atg_render_booking_detail_boxes() - same four sections,
 * same fields, but built with inline styles instead of .summary-* classes.
 *
 * @param array $fields       Associative array of submitted field_name => field_value.
 * @param bool  $show_pricing False omits the Subtotal row from each Room Details
 *                            card - used for the customise-itinerary form (31192),
 *                            which doesn't take payment and has no prices to show.
 * @return string Inline-styled HTML for the confirmation email body.
 */
function atg_render_booking_detail_boxes_email( $fields, $show_pricing = true ) {
    // ---- Holiday Details ----
    $post_id = 0;
    if ( ! empty( $fields['post_id'] ) ) {
        $post_id = intval( $fields['post_id'] );
    } elseif ( ! empty( $fields['__queried_post_id'] ) ) {
        $post_id = intval( $fields['__queried_post_id'] );
    }

    $itinerary_rows = atg_extract_itinerary_rows( $fields );
    $itinerary_total_nights = 0;
    $itinerary_inner = '';
    foreach ( $itinerary_rows as $row ) {
        $itinerary_total_nights += $row['nights'];
        $itinerary_inner .= '<div style="font-size:14px;color:#333333;margin:0 0 4px;">&bull; <strong style="color:' . ATG_EMAIL_DARK . ';">' . esc_html( $row['location'] ?: 'N/A' ) . '</strong>'
            . ( $row['hotel'] !== '' ? ' &ndash; ' . esc_html( $row['hotel'] ) : '' )
            . ( $row['nights'] ? ' &ndash; ' . esc_html( $row['nights'] ) . ' night' . ( $row['nights'] === 1 ? '' : 's' ) : '' )
            . '</div>';
    }
    if ( $itinerary_inner !== '' ) {
        $itinerary_inner = '<div style="margin-top:10px;padding-top:10px;border-top:1px solid ' . ATG_EMAIL_BORDER . ';">'
            . '<div style="font-size:13px;font-weight:700;color:' . ATG_EMAIL_DARK . ';margin-bottom:6px;">Customised Itinerary</div>'
            . $itinerary_inner . '</div>';
    }

    $trip_length = ! empty( $itinerary_rows )
        ? ( $itinerary_total_nights . ' night' . ( $itinerary_total_nights === 1 ? '' : 's' ) )
        : ( isset( $fields['triptitle'] ) ? $fields['triptitle'] : '' );

    // Escorted tours: use the tour's duration ("8 days") as Trip Length, same
    // as the review page / thank-you page (see atg_render_booking_detail_boxes()).
    $is_escorted_tour = false;
    if ( empty( $itinerary_rows ) && $post_id ) {
        $tour_type_data = maybe_unserialize( get_post_meta( $post_id, 'tour_type', true ) );
        if ( is_array( $tour_type_data ) && isset( $tour_type_data['Escorted'] ) && $tour_type_data['Escorted'] === 'true' ) {
            $is_escorted_tour = true;
            $duration_days = intval( get_post_meta( $post_id, '_duration-time', true ) );
            if ( $duration_days > 0 ) {
                $trip_length = $duration_days . ' day' . ( $duration_days === 1 ? '' : 's' );
            }
        }
    }
    $trip_selected = $post_id ? get_the_title( $post_id ) : '';
    if ( empty( $trip_selected ) ) {
        $trip_selected = isset( $fields['triptitle'] ) ? $fields['triptitle'] : ( ! empty( $itinerary_rows ) ? 'Custom Itinerary Request' : '' );
    }
    // Footloose Option 1 / Option 2: the form adds the option to triptitle.
    $option_label = atg_booking_option_label( $fields );
    if ( $option_label !== '' && atg_booking_option_label( array( 'triptitle' => $trip_selected ) ) === '' ) {
        $trip_selected .= ' ' . $option_label;
    }
    $travel_dates = atg_compute_travel_dates(
        isset( $fields['_departure'] ) ? $fields['_departure'] : '',
        $trip_length,
        $itinerary_total_nights
    );
    $departure = esc_html( $travel_dates['range'] );

    $holiday_rows = atg_email_row( 'Trip Selected', esc_html( $trip_selected ) )
        // "Trip Option" for Footloose/Independent only; Escorted and Customise
        // keep "Trip Length" (client request, 2026-10).
        . atg_email_row( ( empty( $itinerary_rows ) && ! $is_escorted_tour ) ? 'Trip Option' : 'Trip Length', esc_html( $trip_length ) )
        . atg_email_row( 'Travel Dates', $departure, $itinerary_inner === '' )
        . $itinerary_inner;

    // ---- Lead Passenger Details ----
    $lead_title = isset( $fields['title_field'] ) ? $fields['title_field'] : '';
    $first_name = isset( $fields['first_name'] ) ? $fields['first_name'] : '';
    $last_name = isset( $fields['last_name'] ) ? $fields['last_name'] : '';
    $lead_name = esc_html( trim( preg_replace( '/\s+/', ' ', $lead_title . ' ' . $first_name . ' ' . $last_name ) ) );
    $email_display = isset( $fields['email'] ) ? esc_html( $fields['email'] ) : '';
    $phone = isset( $fields['phone'] ) ? esc_html( $fields['phone'] ) : '';
    $address = isset( $fields['full_address'] ) && $fields['full_address'] !== '' ? nl2br( esc_html( $fields['full_address'] ) ) : 'N/A';

    $lead_rows = atg_email_row( 'Name', $lead_name )
        . atg_email_row( 'Email', $email_display )
        . atg_email_row( 'Phone', $phone )
        . atg_email_row( 'Address', $address, true );

    // ---- Room Details: main room + each additional room, own white card per room ----
    $room_cards = array();
    $total_passengers = 0;
    $booking_total = 0;
    $i = 0;
    while ( true ) {
        $suffix = $i > 0 ? '_' . $i : '';
        $room_key = 'select_room' . $suffix;

        if ( empty( $fields[ $room_key ] ) ) {
            break;
        }

        $room_type = rawRoomTypeToDisplayRoomType( $fields[ $room_key ] );
        $passenger_count = isset( $fields[ 'number_of_passenger' . $suffix ] ) ? intval( $fields[ 'number_of_passenger' . $suffix ] ) : 0;
        $total_passengers += $passenger_count;
        $subtotal_raw = isset( $fields[ 'sub_total' . $suffix ] ) ? $fields[ 'sub_total' . $suffix ] : '';
        $subtotal = $subtotal_raw !== '' ? atg_format_currency( $subtotal_raw ) : '';
        $booking_total += (float) preg_replace( '/[^0-9.]/', '', (string) $subtotal_raw );

        // DOB (passenger_dob_N / passenger_dob_<room>_N) is a plain text field
        // typed as dd-mm-yyyy on the intake form (see the .atg-dob-input
        // auto-format logic in jetform-enhancement.js) - shown here, on the
        // thank-you page (atg_render_booking_detail_boxes(), same pattern),
        // and on the review page (generateCompleteSummary() in
        // jetform-enhancement.js, reads it live from the DOM). Like the name
        // fields above, it's not a real JetFormBuilder field block, so it's
        // only present in $fields via the generic $_POST backfill hook
        // (jet-form-builder/form-record/save-record-action, above).
        $names = array();
        for ( $j = 1; $j <= $passenger_count; $j++ ) {
            $t = isset( $fields[ 'passenger_title' . $suffix . '_' . $j ] ) ? $fields[ 'passenger_title' . $suffix . '_' . $j ] : '';
            $fn = isset( $fields[ 'passenger_first_name' . $suffix . '_' . $j ] ) ? $fields[ 'passenger_first_name' . $suffix . '_' . $j ] : '';
            $ln = isset( $fields[ 'passenger_last_name' . $suffix . '_' . $j ] ) ? $fields[ 'passenger_last_name' . $suffix . '_' . $j ] : '';
            $dob = isset( $fields[ 'passenger_dob' . $suffix . '_' . $j ] ) ? $fields[ 'passenger_dob' . $suffix . '_' . $j ] : '';
            $full = trim( preg_replace( '/\s+/', ' ', $t . ' ' . $fn . ' ' . $ln ) );
            if ( $dob !== '' ) {
                $full .= ' (DOB: ' . $dob . ')';
            }
            if ( $full !== '' ) {
                $names[] = $full;
            }
        }

        // Passenger Details is listed before Room Type/Passengers/Subtotal,
        // matching the review page's generateCompleteSummary() ordering.
        $room_cards[] = atg_email_row( 'Passenger Details', esc_html( implode( ', ', $names ) ) )
            . atg_email_row( 'Room Type', esc_html( $room_type ) )
            . atg_email_row( 'Passengers', esc_html( $passenger_count ), ! $show_pricing )
            . ( $show_pricing ? atg_email_row( 'Subtotal', $subtotal, true ) : '' );

        $i++;
    }

    $rooms_inner = '';
    $room_card_count = count( $room_cards );
    foreach ( $room_cards as $idx => $card_rows ) {
        $margin = ( $idx === $room_card_count - 1 ) ? '0' : '0 0 12px';
        $rooms_inner .= '<div style="border:1px solid ' . ATG_EMAIL_BORDER . ';border-radius:6px;background-color:#ffffff;padding:14px 16px;margin:' . $margin . ';">' . $card_rows . '</div>';
    }
    if ( $rooms_inner === '' ) {
        $rooms_inner = '<div style="font-size:14px;color:#333333;">No room data available</div>';
    }

    // ---- Additional Requests ----
    $additional_requests = isset( $fields['additional_requests'] ) ? trim( $fields['additional_requests'] ) : '';
    $additional_html = '';
    if ( $additional_requests !== '' ) {
        $additional_html = atg_email_section( 'Additional Requests', '<div style="font-size:14px;color:#333333;line-height:1.6;">' . nl2br( esc_html( $additional_requests ) ) . '</div>' );
    }

    // ---- Total Holiday Cost ---- mirrors the review page's Total Holiday
    // Cost section (generateCompleteSummary() in jetform-enhancement.js).
    // Only relevant for 31190 (which takes payment) - $show_pricing is false
    // for 31192 (the customise-itinerary form), which has no deposit/prices.
    $total_holiday_cost_html = '';
    if ( $show_pricing && isset( $fields['deposit'] ) && $fields['deposit'] !== '' ) {
        $deposit_total = (float) preg_replace( '/[^0-9.]/', '', (string) $fields['deposit'] );
        $per_passenger = $total_passengers > 0 ? $deposit_total / $total_passengers : $deposit_total;
        $total_holiday_cost_rows = atg_email_row( 'Booking total', atg_format_currency( $booking_total ) )
            . atg_email_row(
                'Deposit Paid',
                atg_format_currency( $deposit_total ) . ( $total_passengers > 1 ? ' (' . atg_format_currency( $per_passenger ) . ' per passenger)' : '' )
            )
            . '<div style="margin:8px 0 0;font-size:13px;font-style:italic;color:' . ATG_EMAIL_MUTED . ';">Your deposit is FULLY REFUNDABLE if we cannot arrange your holiday exactly as you wish.</div>';
        $total_holiday_cost_html = atg_email_section( 'Total Holiday Cost', $total_holiday_cost_rows );
    }

    return atg_email_section( 'Holiday Details', $holiday_rows )
        . atg_email_section( 'Lead Passenger Details', $lead_rows )
        . atg_email_section( 'Passenger and Room Details', $rooms_inner )
        . $additional_html
        . $total_holiday_cost_html;
}

/**
 * Email version of atg_render_staff_only_booking_info() - same fields
 * (promo code, consent checkboxes, marketing opt-in, how they heard about
 * us), styled as an orange-accented card consistent with the rest of the
 * email instead of ad-hoc inline styles.
 *
 * @param array      $fields Associative array of submitted field_name => field_value.
 * @param int|string $ref    Booking reference (DB record ID) to display, if known.
 * @return string HTML for a "staff only" card.
 */
function atg_render_staff_only_booking_info_email( $fields, $ref = '' ) {
    $how_heard_map = array(
        'travelled_previously' => 'Travelled with ATG previously',
        'word_of_mouth'        => 'Word of mouth',
        'referral_friend'      => 'Referral - friend',
        'referral_family'      => 'Referral - family',
        'internet'             => 'Internet search',
        'travel_agent'         => 'Travel Agent',
        'magazine'             => 'Magazine',
        'newspaper'            => 'Newspaper',
    );

    $promo_code = isset( $fields['promo_code'] ) ? trim( $fields['promo_code'] ) : '';
    $how_heard_raw = isset( $fields['how_did_you_hear_about_us'] ) ? trim( $fields['how_did_you_hear_about_us'] ) : '';
    $how_heard = $how_heard_raw !== ''
        ? ( isset( $how_heard_map[ $how_heard_raw ] ) ? $how_heard_map[ $how_heard_raw ] : $how_heard_raw )
        : 'Not specified';

    $marketing_opt_in = ! empty( $fields['promotions_and_marketing_material'] ) ? 'Yes' : 'No';
    $booking_conditions = ! empty( $fields['accept_atg_booking_conditions'] ) ? 'Yes' : 'No';
    $privacy_policy = ! empty( $fields['accept_atg_privacy_policy'] ) ? 'Yes' : 'No';
    $travel_insurance = ! empty( $fields['travel_insurance'] ) ? 'Yes' : 'No';

    $rows = '';
    if ( $ref !== '' ) {
        $rows .= atg_email_row( 'Reference', '#' . esc_html( $ref ) );
    }
    // Only shown when the customer actually entered a promo code - skip the
    // row entirely rather than displaying "Promo Code Used: None".
    if ( $promo_code !== '' ) {
        $rows .= atg_email_row( 'Promo Code Used', esc_html( $promo_code ) );
    }
    $rows .= atg_email_row( 'How Did You Hear About Us', esc_html( $how_heard ) )
        . atg_email_row( 'Opted Into Marketing', $marketing_opt_in )
        . atg_email_row( 'Accepted Booking Conditions', $booking_conditions )
        . atg_email_row( 'Accepted Privacy Policy', $privacy_policy )
        . atg_email_row( 'Confirmed Travel Insurance', $travel_insurance, true );

    return '
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 20px;border:1px solid #f0c39a;border-radius:6px;background-color:#fff8f0;">
            <tr>
                <td style="padding:16px 18px;">
                    <div style="font-size:14px;font-weight:700;color:#b35c00;border-bottom:2px solid ' . ATG_EMAIL_ACCENT . ';padding-bottom:8px;margin-bottom:12px;">Additional Booking Information (Staff Only)</div>
                    ' . $rows . '
                </td>
            </tr>
        </table>';
}

/**
 * Builds the greeting + headline + detail sections + closing note that goes
 * inside atg_build_confirmation_email()'s content cell. Shared by both
 * 31190's deposit-confirmation email and 31192's enquiry-confirmation email.
 *
 * @param string $greeting     "Dear Mr Smith," (already HTML-safe).
 * @param string $headline     Main confirmation sentence (already HTML-safe, may include inline markup).
 * @param string $trip_name    Trip/tour name - escaped internally.
 * @param array  $fields       Submitted field_name => field_value.
 * @param bool   $is_internal  True to also include the staff-only info card.
 * @param mixed  $ref          Booking/enquiry reference, only used when $is_internal is true.
 * @param bool   $show_pricing False omits the Subtotal row from Room Details - see
 *                             atg_render_booking_detail_boxes_email().
 * @return string
 */
/**
 * The logo URL saved in Settings > ATG Booking Settings defaults to the old
 * atg-oxford.co.uk address, which doesn't load on this site (the thank-you
 * page banner and confirmation emails showed a broken image - client report,
 * 2026-10). If the URL points at any site's /wp-content/uploads/ folder,
 * rebuild it against THIS site's uploads folder so it works on staging and on
 * the live domain alike. Anything else is returned untouched.
 *
 * @param string $url Saved logo URL.
 * @return string URL to use.
 */
function atg_resolve_logo_url( $url ) {
    if ( empty( $url ) ) {
        return $url;
    }
    if ( preg_match( '#/wp-content/uploads/(.+)$#', $url, $m ) ) {
        $uploads = wp_upload_dir();
        return trailingslashit( $uploads['baseurl'] ) . $m[1];
    }
    return $url;
}

function atg_build_confirmation_email_content( $greeting, $headline, $trip_name, $fields, $is_internal = false, $ref = '', $show_pricing = true, $custom_note = null ) {
    $settings = function_exists( 'atg_get_booking_settings' ) ? atg_get_booking_settings() : array();
    $note_message = isset( $settings['atg_booking_note_message'] ) ? str_replace( 'if you have and questions', 'if you have any questions', $settings['atg_booking_note_message'] ) : '';
    $note_closing_line = isset( $settings['atg_booking_note_closing_line'] ) ? $settings['atg_booking_note_closing_line'] : '';
    if ( $custom_note !== null ) {
        // Customise-itinerary enquiries (31192) have their own wording.
        $note_message = $custom_note;
        $note_closing_line = '';
    }

    $team_name = ! empty( $settings['atg_footer_team_name'] ) ? $settings['atg_footer_team_name'] : 'ATG Reservations';

    $html = '';

    // Client email only: greeting + headline (no orange "Book <trip>" line - the
    // trip name is already in Holiday Details). The staff email (trip-enquiry)
    // starts straight at the details, with no greeting/headline.
    if ( ! $is_internal ) {
        $html .= '<p style="margin:0 0 16px;font-size:15px;">' . $greeting . '</p>'
            . '<h2 style="margin:0 0 24px;font-size:18px;color:' . ATG_EMAIL_DARK . ';font-weight:700;line-height:1.4;">' . $headline . '</h2>';
    }

    $html .= atg_render_booking_detail_boxes_email( $fields, $show_pricing );

    if ( $is_internal ) {
        $html .= atg_render_staff_only_booking_info_email( $fields, $ref );
        // No closing note / sign-off on the staff email.
        return $html;
    }

    $html .= '<div style="margin-top:8px;padding-top:20px;border-top:1px solid ' . ATG_EMAIL_BORDER . ';font-size:13px;color:' . ATG_EMAIL_MUTED . ';line-height:1.6;">';
    if ( $note_message !== '' ) {
        $html .= '<p style="margin:0 0 10px;">' . nl2br( esc_html( $note_message ) ) . '</p>';
    }
    if ( $note_closing_line !== '' ) {
        $html .= '<p style="margin:0 0 10px;color:' . ATG_EMAIL_TEXT . ';">' . esc_html( $note_closing_line ) . '</p>';
    }
    $html .= '<p style="margin:0;color:' . ATG_EMAIL_TEXT . ';">Best wishes,<br>' . esc_html( $team_name ) . '</p>';
    $html .= '</div>';

    return $html;
}

/**
 * Wraps confirmation-email content in a full, table-based HTML email shell:
 * branded dark-green header with the logo, the content cell, then a contact
 * footer band (team name/phone/email). Self-contained inline styles only -
 * no <style> block or external stylesheet, since most inboxes strip or
 * ignore both.
 *
 * @param string $inner_html Content built by atg_build_confirmation_email_content().
 * @param string $preheader  Optional short preview text shown next to the subject line in inbox lists.
 * @return string Full <html>...</html> document, ready to hand to wp_mail().
 */
function atg_build_confirmation_email( $inner_html, $preheader = '' ) {
    $settings = function_exists( 'atg_get_booking_settings' ) ? atg_get_booking_settings() : array();
    $logo_url = isset( $settings['atg_logo_url'] ) ? esc_url( atg_resolve_logo_url( $settings['atg_logo_url'] ) ) : '';
    $team_name = isset( $settings['atg_footer_team_name'] ) ? esc_html( $settings['atg_footer_team_name'] ) : 'ATG Reservations';
    $footer_phone = isset( $settings['atg_footer_phone'] ) ? esc_html( $settings['atg_footer_phone'] ) : '';
    $footer_email = isset( $settings['atg_footer_email'] ) ? esc_html( $settings['atg_footer_email'] ) : '';

    $preheader_html = '';
    if ( $preheader !== '' ) {
        $preheader_html = '<div style="display:none;max-height:0;overflow:hidden;mso-hide:all;">' . esc_html( $preheader ) . '</div>';
    }

    $logo_html = $logo_url !== ''
        ? '<img src="' . $logo_url . '" alt="' . esc_attr( $team_name ) . '" width="150" style="display:block;margin:0 auto;max-width:150px;height:auto;border:0;">'
        : '<span style="color:#ffffff;font-size:18px;font-weight:700;">' . $team_name . '</span>';

    return '<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>' . $team_name . '</title>
</head>
<body style="margin:0;padding:0;background-color:#eef1f4;">
' . $preheader_html . '
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#eef1f4;">
<tr>
<td align="center" style="padding:24px 12px;">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:600px;max-width:600px;background-color:#ffffff;border-radius:8px;border:1px solid ' . ATG_EMAIL_BORDER . ';font-family:Arial, Helvetica, sans-serif;">
<tr>
<td style="background-color:' . ATG_EMAIL_DARK . ';padding:26px 30px;text-align:center;border-radius:8px 8px 0 0;">
' . $logo_html . '
</td>
</tr>
<tr>
<td style="padding:32px 30px;color:' . ATG_EMAIL_TEXT . ';font-size:14px;line-height:1.6;">
' . $inner_html . '
</td>
</tr>
<tr>
<td style="background-color:#f4f6f8;border-top:1px solid ' . ATG_EMAIL_BORDER . ';border-radius:0 0 8px 8px;padding:20px 30px;text-align:center;">
<p style="margin:0 0 4px;font-weight:700;color:' . ATG_EMAIL_DARK . ';font-size:13px;">' . $team_name . '</p>
<p style="margin:0 0 2px;color:' . ATG_EMAIL_MUTED . ';font-size:12px;">Tel: ' . $footer_phone . '</p>
<p style="margin:0;color:' . ATG_EMAIL_MUTED . ';font-size:12px;">Email: <a href="mailto:' . $footer_email . '" style="color:' . ATG_EMAIL_ACCENT . ';text-decoration:none;">' . $footer_email . '</a></p>
</td>
</tr>
</table>
</td>
</tr>
</table>
</body>
</html>';
}

/**
 * Has the deposit for this booking record actually been paid?
 *
 * The thank-you page used to email "Thank you for your deposit" whenever it was
 * displayed, without checking Stripe at all - so a booking abandoned at Stripe
 * (or one that skipped the gateway) still produced confirmation emails
 * (test booking 2026-12-08). JetFormBuilder's Stripe gateway stores each payment in
 * jet_fb_payments (status CREATED -> COMPLETED once Stripe confirms, or VOIDED),
 * linked to the booking via jet_fb_payments_to_records.
 *
 * - If the payments tables don't exist (gateways module unused), nothing can be
 *   verified, so this returns true (old behaviour).
 * - Otherwise true only when a COMPLETED payment is linked to the record.
 * - Filter 'atg_require_completed_payment' (default true) can switch the check
 *   off, e.g. on a site with gateways disabled.
 *
 * @param int $record_id jet_fb_records.id
 * @return bool
 */
function atg_booking_payment_completed( $record_id ) {
    global $wpdb;

    if ( ! apply_filters( 'atg_require_completed_payment', true, $record_id ) ) {
        return true;
    }

    $payments_table = $wpdb->prefix . 'jet_fb_payments';
    $links_table    = $wpdb->prefix . 'jet_fb_payments_to_records';

    foreach ( array( $payments_table, $links_table ) as $table ) {
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
            return true;
        }
    }

    $completed = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM $payments_table p
         INNER JOIN $links_table l ON l.payment_id = p.id
         WHERE l.record_id = %d AND p.status = 'COMPLETED'",
        $record_id
    ) );

    return $completed > 0;
}

/**
 * ID of the most recent saved booking (jet_fb_records.id) for an email address -
 * the same booking atg_get_latest_jetformbuilder_submission_by_email() returns,
 * so the thank-you page can check that booking's payment.
 *
 * @return int 0 when none found.
 */
function atg_get_latest_booking_record_id_by_email( $form_id, $email ) {
    global $wpdb;

    if ( empty( $email ) ) {
        return 0;
    }

    $records_table = $wpdb->prefix . 'jet_fb_records';
    $fields_table  = $wpdb->prefix . 'jet_fb_records_fields';

    return (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT r.id FROM $records_table r
         INNER JOIN $fields_table f ON f.record_id = r.id AND f.field_name = 'email'
         WHERE r.form_id = %d AND LOWER(TRIM(f.field_value)) = %s
         ORDER BY r.id DESC LIMIT 1",
        $form_id,
        strtolower( trim( $email ) )
    ) );
}

/**
 * Footloose Option 1 / Option 2: the booking form appends " (Option 1)" (budget) or
 * " (Option 2)" to the saved `triptitle` field, but ONLY when the customer actually
 * had a choice (the itinerary has both options). Returns that label, e.g.
 * "(Option 1)", or '' when there is none. Older test bookings used "(Budget)".
 */
function atg_booking_option_label( $fields ) {
    $title = is_array( $fields ) && isset( $fields['triptitle'] ) && is_string( $fields['triptitle'] ) ? trim( $fields['triptitle'] ) : '';
    if ( preg_match( '/\((Option [12]|Budget)\)\s*$/i', $title, $m ) ) {
        return '(' . $m[1] . ')';
    }
    return '';
}

/**
 * Signed booking reference (cookie).
 *
 * The thank-you page used to pick the booking to show from the email in its address
 * alone - so anyone who typed an email into the URL saw that person's latest booking
 * (name, phone, address, DOB), and two bookings from one email could be mixed up.
 * Now, when a booking is saved, the visitor's browser gets a signed cookie holding
 * that booking's record ID. The thank-you page shows ONLY the booking named in a
 * valid cookie (HMAC-signed with the site's salt, so it can't be forged or guessed).
 * Without a valid cookie the page shows a generic thank-you with no personal data.
 */
function atg_booking_cookie_name() {
    return 'atg_booking_ref';
}

function atg_booking_cookie_signature( $record_id ) {
    return hash_hmac( 'sha256', 'atg-booking-' . (int) $record_id, wp_salt( 'auth' ) );
}

function atg_set_booking_cookie( $record_id ) {
    $record_id = (int) $record_id;
    if ( $record_id <= 0 || headers_sent() ) {
        return;
    }

    $value = $record_id . '.' . atg_booking_cookie_signature( $record_id );
    setcookie( atg_booking_cookie_name(), $value, array(
        'expires'  => time() + 2 * DAY_IN_SECONDS,
        'path'     => defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/',
        'domain'   => defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
        'secure'   => is_ssl(),
        'httponly' => true,
        // Lax: the cookie must still arrive when Stripe sends the customer back.
        'samesite' => 'Lax',
    ) );
}

/**
 * @return int Booking record ID from a valid signed cookie, or 0.
 */
function atg_get_booking_id_from_cookie() {
    $name = atg_booking_cookie_name();
    if ( empty( $_COOKIE[ $name ] ) || ! is_string( $_COOKIE[ $name ] ) ) {
        return 0;
    }

    $parts = explode( '.', wp_unslash( $_COOKIE[ $name ] ), 2 );
    if ( count( $parts ) !== 2 || ! ctype_digit( $parts[0] ) ) {
        return 0;
    }

    $record_id = (int) $parts[0];
    if ( $record_id <= 0 || ! hash_equals( atg_booking_cookie_signature( $record_id ), $parts[1] ) ) {
        return 0;
    }

    return $record_id;
}

add_action( 'jet-form-builder/form-record/save-record-action', function( $record_id, $request ) {
    if ( ! is_array( $request ) || (int) ( $request['__form_id'] ?? 0 ) !== (int) atg_booking_form_id() ) {
        return;
    }
    atg_set_booking_cookie( $record_id );
}, 10, 2 );

/**
 * All saved fields of one booking record as field_name => value.
 *
 * @return array Empty when the record has no fields.
 */
function atg_get_booking_fields_by_record_id( $record_id ) {
    global $wpdb;

    $fields_table = $wpdb->prefix . 'jet_fb_records_fields';
    $rows         = $wpdb->get_results( $wpdb->prepare(
        "SELECT field_name, field_value FROM $fields_table WHERE record_id = %d",
        (int) $record_id
    ), ARRAY_A );

    $data = array();
    foreach ( (array) $rows as $row ) {
        $data[ $row['field_name'] ] = $row['field_value'];
    }

    return $data;
}

function booking_summary_shortcode() {
    // This page shows one customer's booking and is where the Stripe payment is
    // confirmed (the payment plugin reads ?session_id= on this request) and the
    // confirmation emails are sent, so it must never be served from the page cache:
    // a cached copy skips PHP entirely (2026-12-31 check: LiteSpeed was caching it).
    if ( ! defined( 'DONOTCACHEPAGE' ) ) {
        define( 'DONOTCACHEPAGE', true );
    }
    do_action( 'litespeed_control_set_nocache', 'ATG booking thank-you page' );

    if (empty($_GET)) {
        return "<p>No booking details found.</p>";
    }

    global $wpdb;

    // Start with whatever the redirect URL carried, then overlay the full submitted
    // record - the DB record has every field the form collected. The record is the
    // one named in the visitor's signed booking cookie (NOT looked up by the email in
    // the address - see atg_get_booking_id_from_cookie()).
    $get_fields = array();
    foreach ($_GET as $key => $value) {
        $get_fields[$key] = is_string($value) ? wp_unslash($value) : $value;
    }

    $email = isset($get_fields['email']) ? sanitize_email($get_fields['email']) : '';
    $cookie_record_id = atg_get_booking_id_from_cookie();
    $submission = $cookie_record_id ? atg_get_booking_fields_by_record_id($cookie_record_id) : array();
    $fields = !empty($submission) ? array_merge($get_fields, $submission) : $get_fields;

    if (empty($fields)) {
        return "<p>No booking details found.</p>";
    }

    $deposit = isset($fields['deposit']) ? atg_format_currency($fields['deposit']) : '';
    $trip_length = isset($fields['triptitle']) ? esc_html($fields['triptitle']) : '';
    $return_url = esc_url(home_url('/'));

    // Logo, team name, phone, and contact email are editable under Settings > ATG
    // Booking Settings instead of being hardcoded in this file.
    $settings = function_exists( 'atg_get_booking_settings' ) ? atg_get_booking_settings() : array();
    $logo_url = isset($settings['atg_logo_url']) ? esc_url(atg_resolve_logo_url($settings['atg_logo_url'])) : '';
    $team_name = isset($settings['atg_footer_team_name']) ? esc_html($settings['atg_footer_team_name']) : 'ATG Reservations';
    $footer_phone = isset($settings['atg_footer_phone']) ? esc_html($settings['atg_footer_phone']) : '';
    $footer_email = isset($settings['atg_footer_email']) ? esc_html($settings['atg_footer_email']) : '';

    // If the booking this page would show hasn't been paid, don't show its details
    // (privacy: this page identifies the booking by email alone) and don't claim a
    // deposit was received. Reached by going straight to the address, by refreshing,
    // or after abandoning Stripe (2026-12-09 test).
    if ($cookie_record_id) {
        if (!atg_booking_payment_completed($cookie_record_id)) {
            return '
    <div class="booking-summary">
		<div class="summary-logo-wrapper"><img class="booking-summary-logo" src="' . $logo_url . '"></div>
		<h2>Your booking has not been completed</h2>
		<p class="booking-summary-deposit" style="text-align:center;max-width:800px;margin:24px auto;">We cannot proceed with your booking unless we receive your deposit.<br>If you have just paid, please wait a minute and refresh this page.<br>If you need help, please contact us at:<br><a href="mailto:' . $footer_email . '">' . $footer_email . '</a>' . ( $footer_phone !== '' ? ' or ' . $footer_phone : '' ) . '<br>Thank you.</p>
		<div class="summary-btn">
			<a class="elementor-button elementor-button-link elementor-size-sm elementor-animation-shrink" href="' . $return_url . '">
			<span class="elementor-button-content-wrapper">
			<span class="elementor-button-text">Go to Homepage</span></span>
			</a>
		</div>
    </div>
    ';
        }
    }

    // Send the confirmation emails (once per record) using its own full submission data.
    if ($email) {
        $fields_table = $wpdb->prefix . 'jet_fb_records_fields';
        $results = get_jetformbuilder_no_notification_records_by_email(atg_booking_form_id(), $email);
        foreach ($results as $result) {
            $ref = $result['id']; // DB record ID, used as the booking reference

            // Don't email "thank you for your deposit" for a booking whose deposit
            // hasn't been paid (abandoned at Stripe, or the gateway was skipped).
            // Skipped BEFORE the lock/marker below, so the emails still go out
            // later if the customer does come back and pay.
            if ( ! atg_booking_payment_completed( $ref ) ) {
                continue;
            }

            // Atomic lock: add_option() fails (returns false) if the option name already
            // exists, because wp_options.option_name has a UNIQUE key at the DB level.
            // This closes the race window in the "check not-yet-notified, then mark
            // notified" logic above - if two near-simultaneous requests both reach this
            // point for the same record, only the first one wins the lock and sends.
            if (!add_option('atg_booking_email_lock_' . $ref, time(), '', 'no')) {
                continue;
            }

            $formFields = $result['form_fields'];

            $emailDeposit = isset($formFields['deposit']) ? atg_format_currency($formFields['deposit']) : '';

            // Resolve the tour name the same way the page does (post title beats the raw triptitle field)
            $email_post_id = 0;
            if (!empty($formFields['post_id'])) {
                $email_post_id = intval($formFields['post_id']);
            } elseif (!empty($formFields['__queried_post_id'])) {
                $email_post_id = intval($formFields['__queried_post_id']);
            }
            // Keep this raw (unescaped) - it's used in the plain-text subject line as well
            // as the HTML body, so it gets esc_html()'d only where it's inserted into HTML.
            $tour_name = $email_post_id ? get_the_title($email_post_id) : '';
            if (empty($tour_name)) {
                $tour_name = isset($formFields['triptitle']) ? $formFields['triptitle'] : 'Tour';
            }
            // Footloose Option 1 / Option 2: flag it in the subject/title too.
            $option_label = atg_booking_option_label($formFields);
            if ($option_label !== '' && atg_booking_option_label(array('triptitle' => $tour_name)) === '') {
                $tour_name .= ' ' . $option_label;
            }

            // "Dear <<Title>> <<Surname>>" greeting
            $greet_title = isset($formFields['title_field']) ? trim($formFields['title_field']) : '';
            $greet_surname = isset($formFields['last_name']) ? trim($formFields['last_name']) : '';
            $greeting_name = trim($greet_title . ' ' . $greet_surname);
            $greeting = $greeting_name !== '' ? 'Dear ' . esc_html($greeting_name) . ',' : 'Dear Customer,';

            // Full lead name, for the internal subject line
            $lead_full_name = trim(preg_replace(
                '/\s+/',
                ' ',
                ($formFields['title_field'] ?? '') . ' ' . ($formFields['first_name'] ?? '') . ' ' . ($formFields['last_name'] ?? '')
            ));

            // Beautified, inline-styled HTML email (wp_mail() never loads
            // jetform-enhancement.css, so the .summary-* classes used by
            // atg_render_booking_detail_boxes() render unstyled in an inbox -
            // see atg_build_confirmation_email()/atg_build_confirmation_email_content()).
            $email_headline = 'Thank you for your deposit of ' . $emailDeposit . ', your booking is now being processed by our Reservations Team.';
            $email_trip_heading = 'Book ' . $tour_name;

            $emailContentCustomer = atg_build_confirmation_email(
                atg_build_confirmation_email_content( $greeting, $email_headline, $email_trip_heading, $formFields, false ),
                wp_strip_all_tags( $email_headline )
            );

            $emailContentInternal = atg_build_confirmation_email(
                atg_build_confirmation_email_content( $greeting, $email_headline, $email_trip_heading, $formFields, true, $ref ),
                wp_strip_all_tags( $email_headline )
            );

            $wpdb->insert($fields_table, array('record_id' => $result['id'], 'field_name' => 'email_notification', 'field_value' => 'yes'), array('%d', '%s', '%s'));

            $headers = array('Content-Type: text/html; charset=UTF-8');
            // get_the_title() returns HTML entities ("&#8211;" for an en dash), which
            // showed up literally in inbox subjects - decode them for plain-text subjects.
            $subject_tour_name = atg_plain_subject_text( $tour_name );
            // Client subject: "Booking Request: A Fresco Trail - Escorted" (client request, 2026-12).
            $client_subject = 'Booking Request: ' . $subject_tour_name;
            $internal_subject = 'New Booking Notification - #' . $ref . ' - ' . $subject_tour_name . ' - ' . $lead_full_name;

            wp_mail($email, $client_subject, $emailContentCustomer, $headers);

            // Internal recipients are editable under Settings > ATG Booking Settings
            // (comma-separated list), rather than hardcoded email addresses here.
            $internal_recipients = function_exists( 'atg_get_internal_notification_emails' )
                ? atg_get_internal_notification_emails()
                : array( 'trip-enquiry@atg-oxford.com' );
            foreach ( $internal_recipients as $internal_recipient ) {
                wp_mail($internal_recipient, $internal_subject, $emailContentInternal, $headers);
            }
        }
    }

    // No valid signed booking cookie (different browser/device, expired, or a typed
    // URL): show no personal details - just a generic thank-you.
    if (!$cookie_record_id) {
        return '
    <div class="booking-summary">
		<div class="summary-logo-wrapper"><img class="booking-summary-logo" src="' . $logo_url . '"></div>
		<h2>Thank you for your booking.</h2>
		<p class="booking-summary-deposit" style="text-align:center;max-width:800px;margin:24px auto;">If your deposit has been paid, a confirmation email is on its way to you. For your privacy, booking details are only shown in the browser you booked from. If you need help, please contact us at <a href="mailto:' . $footer_email . '">' . $footer_email . '</a>.</p>
		<div class="summary-btn">
			<a class="elementor-button elementor-button-link elementor-size-sm elementor-animation-shrink" href="' . $return_url . '">
			<span class="elementor-button-content-wrapper">
			<span class="elementor-button-text">Go to Homepage</span></span>
			</a>
		</div>
    </div>
    ';
    }

    // Build HTML for the page
    $output = '
    <div class="booking-summary">
	<div class="summary-logo-wrapper"><img class="booking-summary-logo" src="' . $logo_url . '"></div>
		<h2>Thank you for your deposit of <span>' . $deposit . '</span>, your booking is now being processed by our Reservations Team.</h2>
        ' . atg_render_booking_detail_boxes($fields) . '
		<div class="summary-btn">
			<a class="elementor-button elementor-button-link elementor-size-sm elementor-animation-shrink" href="' . $return_url . '">
			<span class="elementor-button-content-wrapper">
			<span class="elementor-button-text">Go to Homepage</span></span>
			</a>
		</div>
    </div>
    ';

    return $output;
}
add_shortcode('booking_summary', 'booking_summary_shortcode');

function rawRoomTypeToDisplayRoomType($room_type = ''){
    $room_type = (string) $room_type;
    if ($room_type === '') {
        return '';
    }
    // Mirrors the same substring checks used in generateCompleteSummary() (jetform-enhancement.js)
    // so both pages label rooms identically. Upgrade variants must be checked first -
    // "twin_room_upgrade" and "single_occupancy_upgrade" both contain the base room's
    // string too, so checking the base first would always match it and never reach
    // the upgrade case.
    if (strpos($room_type, 'double_upgrade') !== false) return 'Double Room (Upgrade)';
    if (strpos($room_type, 'twin_room_upgrade') !== false) return 'Twin Room (Upgrade)';
    if (strpos($room_type, 'single_occupancy_upgrade') !== false) return 'Single Occupancy (Double Room) (Upgrade)';
    if (strpos($room_type, 'double_room') !== false) return 'Double Room';
    if (strpos($room_type, 'twin_room') !== false) return 'Twin Room';
    if (strpos($room_type, 'single_occupancy') !== false) return 'Single Occupancy (Double Room)';
    return 'Unknown';
}

function rawSubtotalToDisplayTotal($subtotal_raw = '', $additional_rooms_raw = ''){
    $total_subtotal = 0;
    if (!empty($subtotal_raw)) {
        $numeric_subtotal = preg_replace('/[^0-9.]/', '', $subtotal_raw);
        $total_subtotal += floatval($numeric_subtotal);
    }
    if (!empty($additional_rooms_raw)) {
        $room_entries = preg_split('/Additional Room \d+:/', $additional_rooms_raw);
        foreach ($room_entries as $entry) {
            if (empty($entry)) continue;
            if (preg_match('/=\s*[£$\x{00A3}]?\s*([\d,]+\.?\d*)/u', $entry, $match)) {
                $clean_amount = str_replace(',', '', $match[1]);
                $total_subtotal += floatval($clean_amount);
            }
        }
    }
    return '£' . number_format($total_subtotal, 2); 
}

function rawPassengerNamesToDisplayNames($additional_rooms_raw = ''){
    $passenger_names = '';
    if (!empty($additional_rooms_raw)) {
        $rooms = preg_split('/(Additional Room \d+:)/', $additional_rooms_raw, -1, PREG_SPLIT_DELIM_CAPTURE);
        $formatted_rooms = '';
        for ($i = 1; $i < count($rooms); $i += 2) {
            if (isset($rooms[$i]) && isset($rooms[$i + 1])) {
                $room_header = $rooms[$i];
                $room_details = $rooms[$i + 1];
                $formatted_rooms .= '<strong>' . esc_html($room_header) . '</strong>' . nl2br(esc_html($room_details)) . '<br><br>';
            }
        }
        $passenger_names = $formatted_rooms;
    }
    if (empty($passenger_names)) {
        $passenger_names = 'No additional room data available';
    }
    return $passenger_names;
}

add_filter( 'jet-tabs/widget/loop-items', function( $items, $list, $widget ) {

  $settings = $widget->get_settings();
   
  if ( false === strpos( $settings['_css_classes'] ?? '', 'query-first-active' ) ) {
    return $items;
  }
   
  foreach ( $items as $key => $item ) {
    if ( ! $key ) {
      continue;
    }
    $items[ $key ]['item_active'] = false;
  }
   
  return $items;  

}, 1000, 3 );


// Location by Hotel
// NOTE (2026-09): This block (and its near-duplicate below) target select[name="location"]
// and select[name="hotel"], which no longer exist on the customize form (31192) — those
// fields were restructured into a repeater (Itinerary[N][hotel_location] / [hotel_name])
// during the Add-Your-Stay rework, and hotel options are now populated by JetFormBuilder's
// own dynamic-field logic per itinerary stop. This jQuery/AJAX handler never fires as a
// result and is effectively dead code. Left in place for now; safe to remove later.
// Enqueue jQuery if not already loaded
add_action( 'wp_enqueue_scripts', function() {
    wp_enqueue_script( 'jquery' );
});

// Add custom JavaScript for dynamic filtering
add_action( 'wp_footer', function() {
    // Remove the is_page check or replace with your actual page ID/slug
    ?>
    <script type="text/javascript">
    jQuery(document).ready(function($) {
        ////console.log('Hotel filter script loaded'); // Debug line
        
        // When location field changes - using name="location"
        $('select[name="location"]').change(function() {
            //console.log('Location changed to:', $(this).val()); // Debug line
            
            var selectedLocation = $(this).val();
            
            if (selectedLocation) {
                // Show loading state - using name="hotel"
                $('select[name="hotel"]').html('<option value="">Loading hotels...</option>');
                
                // AJAX request to get filtered hotels
                $.ajax({
                    url: '<?php echo admin_url('admin-ajax.php'); ?>',
                    type: 'POST',
                    data: {
                        action: 'get_hotels_by_location',
                        location_id: selectedLocation,
                        nonce: '<?php echo wp_create_nonce('hotel_filter_nonce'); ?>'
                    },
                    success: function(response) {
                        //console.log('AJAX response:', response); // Debug line
                        if (response.success) {
                            var hotels = response.data;
                            var options = '<option value="">Select Hotel</option>';
                            
                            $.each(hotels, function(index, hotel) {
                                options += '<option value="' + hotel.id + '">' + hotel.title + '</option>';
                            });
                            
                            $('select[name="hotel"]').html(options);
                        } else {
                            $('select[name="hotel"]').html('<option value="">No hotels found</option>');
                        }
                    },
                    error: function(xhr, status, error) {
                        //console.log('AJAX error:', error); // Debug line
                        $('select[name="hotel"]').html('<option value="">Error loading hotels</option>');
                    }
                });
            } else {
                // Clear hotels if no location selected
                $('select[name="hotel"]').html('<option value="">Select Hotel</option>');
            }
        });
    });
    </script>
    <?php
});


// NOTE (2026-09): Duplicate of the dead block above — same select[name="location"]/[name="hotel"]
// selectors that don't match anything on the current form. Also dead code.
// Enqueue jQuery
add_action( 'wp_enqueue_scripts', function() {
    wp_enqueue_script( 'jquery' );
});

// Add dynamic filtering JavaScript
add_action( 'wp_footer', function() {
    ?>
    <script type="text/javascript">
    jQuery(document).ready(function($) {
        // When location field changes
        $('select[name="location"]').change(function() {
            var selectedLocation = $(this).val();
            
            if (selectedLocation) {
                // Show loading
                $('select[name="hotel"]').html('<option value="">Loading hotels...</option>');
                
                // AJAX request
                $.ajax({
                    url: '<?php echo admin_url('admin-ajax.php'); ?>',
                    type: 'POST',
                    data: {
                        action: 'get_hotels_by_location',
                        location_id: selectedLocation,
                        nonce: '<?php echo wp_create_nonce('hotel_filter_nonce'); ?>'
                    },
                    success: function(response) {
                        if (response.success) {
                            var options = '<option value="">Select Hotel</option>';
                            $.each(response.data, function(index, hotel) {
                                options += '<option value="' + hotel.id + '">' + hotel.title + '</option>';
                            });
                            $('select[name="hotel"]').html(options);
                        }
                    },
                    error: function() {
                        $('select[name="hotel"]').html('<option value="">Error loading hotels</option>');
                    }
                });
            } else {
                $('select[name="hotel"]').html('<option value="">Select Location First</option>');
            }
        });
    });
    </script>
    <?php
});

// AJAX handler
add_action('wp_ajax_get_hotels_by_location', 'get_hotels_by_location');
add_action('wp_ajax_nopriv_get_hotels_by_location', 'get_hotels_by_location');

function get_hotels_by_location() {
    if (!wp_verify_nonce($_POST['nonce'], 'hotel_filter_nonce')) {
        wp_die('Security check failed');
    }
    
    $location_id = intval($_POST['location_id']);
    
    $args = array(
        'post_type' => 'hotel',
        'posts_per_page' => -1,
        'post_status' => 'publish',
        'tax_query' => array(
            array(
                'taxonomy' => 'test-location',
                'field' => 'term_id',
                'terms' => $location_id,
            )
        )
    );
    
    $hotels = get_posts($args);
    $hotel_data = array();
    
    foreach ($hotels as $hotel) {
        $hotel_data[] = array(
            'id' => $hotel->ID,
            'title' => $hotel->post_title
        );
    }
    
    wp_send_json_success($hotel_data);
}

function get_jetformbuilder_no_notification_records_by_email($form_id, $email) {
    global $wpdb;
    $records_table = $wpdb->prefix . 'jet_fb_records';
    $fields_table = $wpdb->prefix . 'jet_fb_records_fields';
    $records_query = $wpdb->prepare("SELECT * FROM $records_table WHERE form_id = %d",$form_id);
    $records = $wpdb->get_results($records_query, ARRAY_A);
    if (empty($records)) {
        return [];
    }

    $all_submissions = [];
    foreach ($records as $record) {
        $record_id = $record['id'];
        $fields_query = $wpdb->prepare("SELECT field_name, field_value FROM $fields_table WHERE record_id = %d",$record_id);
        $fields = $wpdb->get_results($fields_query, ARRAY_A);

        $submission_data = [];
        if (!empty($fields)) {
            foreach ($fields as $field) {
                $submission_data[$field['field_name']] = $field['field_value'];
            }
        } else {
            if (!empty($record['meta_data'])) {
                $meta_data = maybe_unserialize($record['meta_data']);
                if (!empty($meta_data['_form_data'])) {
                    $submission_data = $meta_data['_form_data'];
                }
            }
        }
        $record['form_fields'] = $submission_data;
        if(isset($record['form_fields']['email']) && $record['form_fields']['email'] == $email && ( ! isset($record['form_fields']['email_notification']) || $record['form_fields']['email_notification'] !== 'yes' ) ){
            // NB: form 31190 also has its own (empty) checkbox field called "email_notification"
            // which newer JetFormBuilder saves as "[]" on every record - only our own "yes"
            // marker means "already emailed".
            $all_submissions[] = $record;
        }
    }
    return $all_submissions;
}

/**
 * Stripe Checkout Session: make sure a Stripe Customer is created for every
 * deposit payment (customer_creation) and that the card used is saved for the
 * later balance payment (payment_intent_data.setup_future_usage), and prefill
 * the Checkout email from the "email" field on the lead customer step.
 *
 * The Stripe gateway plugin (jet-form-builder-stripe-gateway) fires
 * 'jet-form-builder/gateways/before-create' with the request object right
 * before it POSTs to /v1/checkout/sessions via wp_remote_post(). We read the
 * body it already built (mode/line_items/payment_method_types/urls) via the
 * public action_body() method, merge our extra params in, and hand the whole
 * thing back via set_body() - this avoids touching any vendor plugin file.
 *
 * NOTE: calling set_body() with ONLY the extra params (without first merging
 * action_body()'s output) would break checkout entirely - Base_Gateway_Action
 * only calls action_body() when its internal body is still empty, so a
 * premature/partial set_body() call silently drops mode/line_items/etc.
 */
add_action( 'jet-form-builder/gateways/before-create', 'atg_add_stripe_customer_params' );
function atg_add_stripe_customer_params( $request ) {
    if ( ! is_object( $request ) || ! method_exists( $request, 'action_body' ) || ! method_exists( $request, 'set_body' ) ) {
        return;
    }

    $body = $request->action_body();

    $body['customer_creation'] = 'always';
    $body['payment_intent_data'] = array(
        'setup_future_usage' => 'off_session',
    );

    if ( function_exists( 'jet_fb_context' ) ) {
        $email = jet_fb_context()->get_value( 'email' );
        if ( ! empty( $email ) && is_email( $email ) ) {
            $body['customer_email'] = sanitize_email( $email );
        }
    }

    $request->set_body( $body );
}

/**
 * Form 31192 (the customise-itinerary form) has JetFormBuilder's own built-in
 * "Send Email" action configured (mail_to: the customer's email field, BCC:
 * internal addresses) - but its content is a raw 4-line macro string
 * ("Departure: %expected_departure%..."), marked as text/html so the \n line
 * breaks don't even render, and it throws during processing (confirmed live:
 * submitting the form always returns {"status":"failed"} regardless of any
 * of our own hooks - this is pre-existing and not something we introduced).
 *
 * Rather than editing the form's stored action config in the database, strip
 * that action out of the run right before actions execute (form_actions is
 * already loaded by this point - see Form_Handler::send_form()) and replace
 * it with our own richer, working implementation below (atg_send_customize_form_emails()).
 */
add_action( 'jet-form-builder/form-handler/before-send', function( $form_handler ) {
    if ( ! is_object( $form_handler ) || ! method_exists( $form_handler, 'get_form_id' ) ) {
        return;
    }
    if ( ! atg_is_customise_form_id( $form_handler->get_form_id() ) ) {
        return;
    }
    if ( isset( $form_handler->action_handler ) && method_exists( $form_handler->action_handler, 'unregister_action' ) ) {
        $form_handler->action_handler->unregister_action( 'send_email' );
    }
} );

/**
 * Plain-text version of a trip/post title for email subjects: strips tags,
 * decodes entities (&#8211; etc.) and turns en/em dashes into a normal hyphen.
 */
function atg_plain_subject_text( $text ) {
    $text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' );
    $text = str_replace( array( "\u{2013}", "\u{2014}" ), '-', $text );
    return trim( preg_replace( '/\s+/', ' ', $text ) );
}

/**
 * Is this tour an escorted one? Same rule as the front-end data class
 * (tour_type post meta, serialized array with "Escorted" => "true").
 */
function atg_post_is_escorted( $post_id ) {
    $tour_type = get_post_meta( (int) $post_id, 'tour_type', true );
    $tour_type = maybe_unserialize( $tour_type );
    return is_array( $tour_type ) && isset( $tour_type['Escorted'] ) && $tour_type['Escorted'] === 'true';
}

/**
 * Server-side deposit check for the paid booking form (35362 / 31190).
 *
 * JetFormBuilder's "Secure payment amount" can't be used because the deposit
 * is a text field the browser fills in (jetform-enhancement.js), so a visitor
 * could edit it in dev tools before paying. This recomputes the deposit on the
 * server the same way the JS does - deposit rate (independent vs escorted, from
 * Settings > ATG Booking Settings) x total passengers, with the optional promo
 * discount - and refuses the submission, before any payment is created, if the
 * submitted amount doesn't match. Passengers are counted from the chosen room
 * types (single = 1, double/twin = 2), not from the editable passenger-count
 * fields. Return false from the 'atg_validate_booking_deposit' filter to
 * switch the check off.
 */
add_action( 'jet-form-builder/form-handler/before-send', function( $form_handler ) {
    if ( ! is_object( $form_handler ) || ! method_exists( $form_handler, 'get_form_id' ) ) {
        return;
    }
    if ( ! in_array( (int) $form_handler->get_form_id(), array_map( 'intval', atg_booking_form_ids() ), true ) ) {
        return;
    }
    if ( ! apply_filters( 'atg_validate_booking_deposit', true ) ) {
        return;
    }

    $request = ( isset( $form_handler->request_handler ) && method_exists( $form_handler->request_handler, 'get_request' ) )
        ? (array) $form_handler->request_handler->get_request()
        : array();
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- JetFormBuilder verifies the request; runtime-created inputs (extra rooms) are only in $_POST.
    $raw = wp_unslash( $_POST );
    $all = array_merge( (array) $raw, $request );

    $post_id = 0;
    foreach ( array( 'post_id', '__queried_post_id' ) as $key ) {
        if ( ! empty( $all[ $key ] ) ) {
            $post_id = (int) $all[ $key ];
            break;
        }
    }

    // Passengers from room types: select_room, select_room_1, select_room_2, ...
    $passengers = 0;
    foreach ( $all as $name => $value ) {
        if ( ! preg_match( '/^select_room(_\d+)?$/', (string) $name ) || ! is_string( $value ) || $value === '' ) {
            continue;
        }
        $passengers += ( strpos( $value, 'single_occupancy' ) !== false ) ? 1 : 2;
    }

    $settings = function_exists( 'atg_get_booking_settings' ) ? atg_get_booking_settings() : array();
    $rate = atg_post_is_escorted( $post_id )
        ? ( isset( $settings['atg_deposit_escorted'] ) ? (float) $settings['atg_deposit_escorted'] : 500.0 )
        : ( isset( $settings['atg_deposit_independent'] ) ? (float) $settings['atg_deposit_independent'] : 200.0 );

    $expected = $passengers * $rate;

    $promo_code = isset( $settings['atg_promo_code'] ) ? strtoupper( trim( (string) $settings['atg_promo_code'] ) ) : '';
    $entered    = isset( $all['promo_code'] ) ? strtoupper( trim( (string) $all['promo_code'] ) ) : '';
    if ( $promo_code !== '' && $entered === $promo_code && ! empty( $settings['atg_promo_discount_applies_to_deposit'] ) ) {
        $percent  = isset( $settings['atg_promo_discount_percent'] ) ? (float) $settings['atg_promo_discount_percent'] : 0.0;
        $expected = $expected * ( 1 - $percent / 100 );
    }

    $submitted = isset( $all['deposit'] ) ? (float) preg_replace( '/[^0-9.]/', '', (string) $all['deposit'] ) : 0.0;

    if ( $passengers < 1 || abs( $submitted - $expected ) > 0.01 ) {
        error_log( sprintf(
            '[atg-oxford-helper] Booking deposit mismatch on form %d: submitted %.2f, expected %.2f (%d passengers, post %d).',
            (int) $form_handler->get_form_id(),
            $submitted,
            $expected,
            $passengers,
            $post_id
        ) );
        // Same status JetFormBuilder uses for a failed payment ("Payment failed. Please try again.").
        throw new \Jet_Form_Builder\Exceptions\Action_Exception( 'failed' );
    }
}, 5 );

/**
 * Root cause of "Passenger Names" (and previously Subtotal) silently missing
 * from BOTH forms' confirmation emails, despite being filled in and visible
 * on the review page: JetFormBuilder's own field-saving pipeline
 * (Controller::get_prepared_fields() in
 * modules/form-record/controller.php) walks jet_fb_context()->generate_request(),
 * which only knows about fields that are real JetFormBuilder field BLOCKS
 * registered on the form. The passenger_title_N / passenger_first_name_N /
 * passenger_last_name_N inputs are not blocks at all - they're raw
 * <input>s created at runtime by generatePassengerFields() /
 * generateAdditionalPassengerFields() (jetform-enhancement.js) once the
 * customer picks a room - so that pipeline never sees them, and they're
 * silently absent from *_jet_fb_records_fields even though they were
 * genuinely submitted. The review page doesn't have this problem because it
 * reads passenger names straight out of the live DOM instead (see the
 * comment on this in generateCompleteSummary()).
 *
 * This backfills any submitted $_POST field JetFormBuilder didn't already
 * save for a record, straight into *_jet_fb_records_fields, on every form's
 * submission (not just 31192's) - so every later reader of the saved record
 * (31190's thank-you-page/email pipeline, which queries this table on a
 * separate pageview after the original POST is long gone; any admin
 * tooling) sees the complete submission. Priority 5 so this has already run
 * by the time the two form-specific email-sending hooks below (both
 * priority 10, the default) read the data.
 */
add_action( 'jet-form-builder/form-record/save-record-action', function( $record_id, $request ) {
    global $wpdb;

    if ( empty( $record_id ) || empty( $_POST ) ) {
        return;
    }

    $fields_table = $wpdb->prefix . 'jet_fb_records_fields';

    $already_saved = $wpdb->get_col( $wpdb->prepare(
        "SELECT field_name FROM $fields_table WHERE record_id = %d",
        $record_id
    ) );
    $already_saved = array_flip( $already_saved );

    // 'email_notification' is the "already emailed" marker booking_summary_shortcode()
    // writes itself - if the form also posts a field of that name, backfilling it
    // here would make every new booking look already-emailed (no emails sent).
    $skip_keys = array( '__form_id', '__refer', '__is_ajax', 'action', '_wp_http_referer', 'email_notification' );

    foreach ( $_POST as $key => $value ) {
        if (
            isset( $already_saved[ $key ] ) ||
            in_array( $key, $skip_keys, true ) ||
            is_array( $value ) || // Nested fields (e.g. Itinerary[...]) are already handled by JFB's own pipeline.
            strpos( $key, '_jfb_' ) === 0 ||
            stripos( $key, 'nonce' ) !== false
        ) {
            continue;
        }

        $value = sanitize_text_field( wp_unslash( $value ) );
        if ( $value === '' ) {
            continue;
        }

        $wpdb->insert(
            $fields_table,
            array(
                'record_id'   => $record_id,
                'field_name'  => sanitize_text_field( $key ),
                'field_type'  => 'computed',
                'field_value' => $value,
                // JetFormBuilder reads this column back as JSON when a Stripe
                // payment returns to the site (Form_Record\Tools::apply_context()
                // -> Parser_Context::set_field_settings(), which is typed to
                // `array`). A NULL here decodes to null and crashed the
                // Footloose/Escorted thank-you pages with a fatal TypeError
                // (2026-10). "{}" is what JetFormBuilder itself saves for
                // fields with no special settings. Fixing it here at the
                // source means it doesn't depend on patching the vendor
                // plugin, which an update wipes out.
                'field_attrs' => '{}',
            ),
            array( '%d', '%s', '%s', '%s', '%s' )
        );
    }
}, 5, 2 );

/**
 * One-off repair for records saved before the fix above: give every record
 * field with an empty/NULL field_attrs a "{}" so the Stripe return flow can
 * rebuild form context from old submissions too. Runs once (flagged via an
 * option), on the first request after deploy.
 */
add_action( 'init', function() {
    if ( get_option( 'atg_field_attrs_repaired_v1' ) ) {
        return;
    }

    global $wpdb;
    $fields_table = $wpdb->prefix . 'jet_fb_records_fields';

    // Only proceed if the table exists (JetFormBuilder records enabled).
    if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $fields_table ) ) !== $fields_table ) {
        return;
    }

    $wpdb->query( "UPDATE $fields_table SET field_attrs = '{}' WHERE field_attrs IS NULL OR field_attrs = ''" );
    update_option( 'atg_field_attrs_repaired_v1', 1, false );
} );

// One-off: remove the bogus email_notification rows the backfill created
// (value "email_notification", not the "yes" the real sender writes) so those
// recent bookings are emailed when their thank-you page is next viewed.
add_action( 'init', function() {
    if ( get_option( 'atg_email_notification_repaired_v2' ) ) {
        return;
    }
    global $wpdb;
    $fields_table = $wpdb->prefix . 'jet_fb_records_fields';
    $wpdb->query( "DELETE FROM $fields_table WHERE field_name = 'email_notification' AND field_value = 'email_notification'" );
    update_option( 'atg_email_notification_repaired_v2', 1, false );
} );

/**
 * Sends confirmation emails for form 31192 (customise-itinerary), mirroring
 * 31190's booking_summary_shortcode(): a customer copy plus a separate
 * internal/admin copy with an extra staff-only info box, both built from
 * atg_render_booking_detail_boxes() (shared with the review-page summary and
 * 31190's emails, so all three read identically for the same submission).
 *
 * Unlike 31190 - which only sends its emails when the customer's browser
 * *views* the thank-you page after a successful Stripe payment (there's no
 * such page/gateway for this form) - this fires directly off the save_record
 * action, exactly once per submission, via jet_fb_context()->resolve_request(),
 * which returns a flat field_name => value array (repeater fields like
 * "Itinerary" resolve to a nested array of rows) - see
 * Action_Handler::process_single_action() in jetformbuilder. Firing once per
 * submission (rather than once per page view) means the add_option() dedupe
 * lock 31190 needs doesn't apply here.
 */
add_action( 'jet-form-builder/form-record/save-record-action', function( $record_id, $request ) {
    if ( ! is_array( $request ) || ! atg_is_customise_form_id( $request['__form_id'] ?? 0 ) ) {
        return;
    }

    // $request (jet_fb_context()->resolve_request()) only reflects real
    // JetFormBuilder field blocks - the passenger name fields aren't blocks
    // (see the backfill hook above), so they're missing from $request even
    // though they were genuinely submitted. Merge in $_POST as a fallback
    // for anything $request is missing, keeping $request's own resolved
    // values (proper types/sanitisation) as the source of truth wherever
    // both have the same key - this doesn't depend on the backfill hook
    // above having already run, so it's correct even if hook order ever
    // changes.
    $post_fallback = array();
    foreach ( $_POST as $post_key => $post_value ) {
        if ( ! is_array( $post_value ) ) {
            $post_fallback[ $post_key ] = sanitize_text_field( wp_unslash( $post_value ) );
        }
    }
    $fields = array_merge( $post_fallback, $request );
    $email = isset( $fields['email'] ) ? sanitize_email( $fields['email'] ) : '';
    if ( empty( $email ) ) {
        return;
    }

    $ref = $record_id; // DB record ID, used as the booking/enquiry reference.

    // Resolve the trip name the same way atg_render_booking_detail_boxes() does.
    $post_id = 0;
    if ( ! empty( $fields['post_id'] ) ) {
        $post_id = intval( $fields['post_id'] );
    } elseif ( ! empty( $fields['__queried_post_id'] ) ) {
        $post_id = intval( $fields['__queried_post_id'] );
    }
    $tour_name = $post_id ? get_the_title( $post_id ) : '';
    if ( empty( $tour_name ) ) {
        $tour_name = ! empty( $fields['triptitle'] ) ? $fields['triptitle'] : 'Custom Itinerary Request';
    }

    // "Dear <<Title>> <<Surname>>" greeting, same pattern as 31190's emails.
    $greet_title = isset( $fields['title_field'] ) ? trim( $fields['title_field'] ) : '';
    $greet_surname = isset( $fields['last_name'] ) ? trim( $fields['last_name'] ) : '';
    $greeting_name = trim( $greet_title . ' ' . $greet_surname );
    $greeting = $greeting_name !== '' ? 'Dear ' . esc_html( $greeting_name ) . ',' : 'Dear Customer,';

    // Full lead name, for the internal subject line.
    $lead_full_name = trim( preg_replace(
        '/\s+/',
        ' ',
        ( $fields['title_field'] ?? '' ) . ' ' . ( $fields['first_name'] ?? '' ) . ' ' . ( $fields['last_name'] ?? '' )
    ) );

    // No deposit line here (this form doesn't take payment) - just a plain
    // acknowledgement, matching the popup's own success message ("Thankyou
    // for submitting the information. We will get in touch with you with the
    // customised plan shortly."). Beautified, inline-styled HTML email - see
    // atg_build_confirmation_email()/atg_build_confirmation_email_content().
    $email_headline = 'Thank you for your booking request.';
    $custom_note = 'Our Reservations team will now prepare a quotation for you based on your requested itinerary and will be in touch with you shortly. In the meantime if you have any questions relating to your booking request please do not hesitate to contact us.';

    // This form has no pricing (customer builds their own itinerary and gets
    // a bespoke quote back), so the Subtotal row is omitted from Room Details.
    $email_content_customer = atg_build_confirmation_email(
        atg_build_confirmation_email_content( $greeting, $email_headline, $tour_name, $fields, false, '', false, $custom_note ),
        wp_strip_all_tags( $email_headline )
    );

    $email_content_internal = atg_build_confirmation_email(
        atg_build_confirmation_email_content( $greeting, $email_headline, $tour_name, $fields, true, $ref, false, $custom_note ),
        wp_strip_all_tags( $email_headline )
    );

    $headers = array( 'Content-Type: text/html; charset=UTF-8' );
    $subject_tour_name = atg_plain_subject_text( $tour_name );
    $client_subject = 'Booking Request: ' . $subject_tour_name;
    $internal_subject = 'New Custom Itinerary Request - #' . $ref . ' - ' . $subject_tour_name . ' - ' . $lead_full_name;

    wp_mail( $email, $client_subject, $email_content_customer, $headers );

    // Internal recipients are editable under Settings > ATG Booking Settings
    // (comma-separated list), same as 31190.
    $internal_recipients = function_exists( 'atg_get_internal_notification_emails' )
        ? atg_get_internal_notification_emails()
        : array( 'trip-enquiry@atg-oxford.com' );
    foreach ( $internal_recipients as $internal_recipient ) {
        wp_mail( $internal_recipient, $internal_subject, $email_content_internal, $headers );
    }
}, 10, 2 );

/**
 * Reliable "Customise my Itinerary" CTA render (2026-09).
 *
 * The "Customise my Itinerary" accordion tab on independent tour pages
 * (JetElements Accordion widget, template #27999 set as its tab content)
 * has intermittently rendered empty — the button/text just disappears with
 * no content change on our end. This is NOT a publishing/draft issue: the
 * template's own standalone permalink has always rendered fine every time
 * we've checked; only JetElements' own internal fetch of that template into
 * the accordion tab goes stale. Elementor's "Clear Files & Data" cache-clear
 * fixes it temporarily, but it has recurred more than once, so it isn't a
 * durable fix.
 *
 * Workaround: render the template ourselves via Elementor's own
 * get_builder_content_for_display() — the same reliable core function used
 * by Elementor's native Template widget/shortcode, and the exact code path
 * that has always worked on the standalone permalink. We output it into a
 * hidden container in wp_footer (with CSS inlined, since we're rendering
 * outside the normal <head> CSS pipeline), then move it into the accordion
 * panel via JS on page load — completely bypassing JetElements' own flaky
 * nested-template fetch/cache. If this template is ever restructured, only
 * the accordion's visual position needs to keep matching
 * data-template-id="27999" on its .jet-toggle__content panel.
 */
add_action( 'wp_footer', function() {
    if ( ! is_singular( 'tour' ) ) {
        return;
    }

    if ( ! class_exists( '\Elementor\Plugin' ) || empty( \Elementor\Plugin::$instance->frontend ) ) {
        return;
    }

    $customise_template_id = 27999;

    $content = \Elementor\Plugin::$instance->frontend->get_builder_content_for_display( $customise_template_id, true );

    if ( empty( $content ) ) {
        return;
    }
    ?>
    <div id="atg-customise-cta-source" style="display:none" aria-hidden="true"><?php echo $content; // phpcs:ignore -- Elementor-rendered trusted template markup. ?></div>
    <script type="text/javascript">
    (function() {
        function moveCustomiseCta() {
            var source = document.getElementById('atg-customise-cta-source');
            if ( ! source ) {
                return;
            }
            var target = document.querySelector('.jet-toggle__content[data-template-id="<?php echo esc_js( $customise_template_id ); ?>"]');
            if ( ! target ) {
                // No matching accordion tab on this page (e.g. escorted tours don't have
                // this section) - nothing to do, just clean up the hidden source.
                source.remove();
                return;
            }
            // Replace whatever JetElements' own (unreliable) template fetch put here,
            // regardless of whether it succeeded, rendered stale, or rendered empty.
            target.innerHTML = source.innerHTML;
            source.remove();
        }

        if ( document.readyState === 'loading' ) {
            document.addEventListener( 'DOMContentLoaded', moveCustomiseCta );
        } else {
            moveCustomiseCta();
        }
    })();
    </script>
    <?php
}, 20 );
