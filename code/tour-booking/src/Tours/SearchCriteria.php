<?php
/**
 * A validated tour search: destination, departure date window, price range, sort.
 *
 * Built from visitor input (the search form's GET parameters) or from block
 * attributes. All rules live here:
 *
 * - Dates are strict Y-m-d calendar dates in the SITE timezone. A start date in the
 *   past moves to today; a reversed range is swapped; a window that has fully passed
 *   matches nothing.
 * - Prices are non-negative decimals (2 places); a reversed range is swapped.
 * - A filter is never silently dropped: a well-formed but unknown destination makes
 *   the search match nothing (with a notice) instead of showing every tour.
 *   Malformed input (arrays, garbage) is ignored WITH a visible notice.
 *
 * Immutable; notices are codes, turned into text by notice_messages().
 *
 * @package TourBooking
 */

namespace TourBooking\Tours;

defined( 'ABSPATH' ) || exit;

final class SearchCriteria {

	/** URL parameters of the search form (prefixed: no clash with WordPress query vars). */
	public const PARAM_DESTINATION = 'tour_dest';
	public const PARAM_FROM        = 'tour_from';
	public const PARAM_TO          = 'tour_to';
	public const PARAM_MIN_PRICE   = 'tour_min';
	public const PARAM_MAX_PRICE   = 'tour_max';
	public const PARAM_SORT        = 'tour_sort';

	public const SORT_DEFAULT    = '';
	public const SORT_PRICE_ASC  = 'price_asc';
	public const SORT_PRICE_DESC = 'price_desc';

	public const MAX_PRICE = '99999999.99';

	/**
	 * @param string[] $notices
	 */
	private function __construct(
		public readonly ?\WP_Term $destination,
		public readonly ?string $from,
		public readonly ?string $to,
		public readonly ?string $min_price,
		public readonly ?string $max_price,
		public readonly string $sort,
		public readonly bool $available_only,
		public readonly bool $matches_nothing,
		public readonly array $notices,
	) {}

	public static function none(): self {
		return new self( null, null, null, null, null, self::SORT_DEFAULT, false, false, array() );
	}

	/**
	 * From the search form's query string (e.g. $_GET, unslashed).
	 *
	 * @param array<string,mixed> $params
	 */
	public static function from_request( array $params, DepartureRules $rules ): self {
		$map = array(
			'destination' => self::PARAM_DESTINATION,
			'from'        => self::PARAM_FROM,
			'to'          => self::PARAM_TO,
			'min_price'   => self::PARAM_MIN_PRICE,
			'max_price'   => self::PARAM_MAX_PRICE,
			'sort'        => self::PARAM_SORT,
		);
		$input = array();
		foreach ( $map as $key => $param ) {
			if ( array_key_exists( $param, $params ) ) {
				$input[ $key ] = $params[ $param ];
			}
		}
		return self::from_array( $input, $rules );
	}

	/** True if the query string carries any search parameter (even an empty one). */
	public static function request_has_search( array $params ): bool {
		foreach ( self::params() as $param ) {
			if ( array_key_exists( $param, $params ) ) {
				return true;
			}
		}
		return false;
	}

	/** @return string[] */
	public static function params(): array {
		return array( self::PARAM_DESTINATION, self::PARAM_FROM, self::PARAM_TO, self::PARAM_MIN_PRICE, self::PARAM_MAX_PRICE, self::PARAM_SORT );
	}

	/**
	 * @param array{destination?:mixed,from?:mixed,to?:mixed,min_price?:mixed,max_price?:mixed,sort?:mixed,available?:mixed} $input
	 *        destination: term slug, term ID or WP_Term; '' / 0 = any.
	 */
	public static function from_array( array $input, DepartureRules $rules ): self {
		$notices = array();
		$nothing = false;

		// Destination.
		$destination = null;
		$raw         = $input['destination'] ?? '';
		if ( $raw instanceof \WP_Term ) {
			$destination = TourPostType::TAXONOMY === $raw->taxonomy ? $raw : null;
			if ( ! $destination ) {
				$nothing   = true;
				$notices[] = 'unknown_destination';
			}
		} elseif ( ! is_scalar( $raw ) || strlen( (string) $raw ) > 200 ) {
			$notices[] = 'invalid_input';
		} elseif ( '' !== (string) $raw && '0' !== (string) $raw ) {
			$term = ctype_digit( (string) $raw )
				? get_term( (int) $raw, TourPostType::TAXONOMY )
				: get_term_by( 'slug', sanitize_title( (string) $raw ), TourPostType::TAXONOMY );
			if ( $term instanceof \WP_Term ) {
				$destination = $term;
			} else {
				$nothing   = true;
				$notices[] = 'unknown_destination';
			}
		}

		// Dates (site timezone).
		$today = $rules->today();
		$from  = self::parse_date( $input['from'] ?? '', $notices );
		$to    = self::parse_date( $input['to'] ?? '', $notices );
		if ( null !== $from && null !== $to && $to < $from ) {
			array_push( $notices, 'dates_swapped' );
			[ $from, $to ] = array( $to, $from );
		}
		if ( null !== $to && $to < $today ) {
			$nothing   = true;
			$notices[] = 'dates_past';
		} elseif ( null !== $from && $from < $today ) {
			$from = $today; // Nothing before today can be booked; show today onwards.
		}

		// Prices.
		$min = self::parse_price( $input['min_price'] ?? '', $notices );
		$max = self::parse_price( $input['max_price'] ?? '', $notices );
		if ( null !== $min && null !== $max && (float) $max < (float) $min ) {
			$notices[]     = 'prices_swapped';
			[ $min, $max ] = array( $max, $min );
		}

		// Sort.
		$sort = $input['sort'] ?? '';
		if ( ! is_string( $sort ) || ! in_array( $sort, array( self::SORT_DEFAULT, self::SORT_PRICE_ASC, self::SORT_PRICE_DESC ), true ) ) {
			if ( '' !== $sort && null !== $sort ) {
				$notices[] = 'invalid_input';
			}
			$sort = self::SORT_DEFAULT;
		}

		// A date window always means "with seats available in it".
		$available = ! empty( $input['available'] ) || null !== $from || null !== $to;

		return new self( $destination, $from, $to, $min, $max, $sort, $available, $nothing, array_values( array_unique( $notices ) ) );
	}

	/** @param string[] $notices */
	private static function parse_date( $value, array &$notices ): ?string {
		if ( '' === $value || null === $value ) {
			return null;
		}
		if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) || (int) $m[1] < 2000 || (int) $m[1] > 2999 ) {
			$notices[] = 'invalid_date';
			return null;
		}
		return $value;
	}

	/** @param string[] $notices */
	private static function parse_price( $value, array &$notices ): ?string {
		if ( '' === $value || null === $value ) {
			return null;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			$value = (string) $value;
		}
		if ( ! is_string( $value ) || ! preg_match( '/^\d{1,8}(\.\d{1,2})?$/', trim( $value ) ) ) {
			$notices[] = 'invalid_price';
			return null;
		}
		return number_format( (float) trim( $value ), 2, '.', '' );
	}

	public function has_destination(): bool {
		return null !== $this->destination;
	}

	public function has_dates(): bool {
		return null !== $this->from || null !== $this->to;
	}

	public function has_price(): bool {
		return null !== $this->min_price || null !== $this->max_price;
	}

	/** Does the search narrow the result set (anything other than sort order)? */
	public function is_filtered(): bool {
		return $this->has_destination() || $this->has_dates() || $this->has_price() || $this->available_only || $this->matches_nothing;
	}

	/** The search as form/URL parameters (for "view all" links and pagination). */
	public function to_params(): array {
		return array_filter(
			array(
				self::PARAM_DESTINATION => $this->destination ? $this->destination->slug : '',
				self::PARAM_FROM        => (string) $this->from,
				self::PARAM_TO          => (string) $this->to,
				self::PARAM_MIN_PRICE   => self::display_price( $this->min_price ),
				self::PARAM_MAX_PRICE   => self::display_price( $this->max_price ),
				self::PARAM_SORT        => $this->sort,
			),
			static fn( $v ) => '' !== $v
		);
	}

	/** "150.00" => "150", "99.50" => "99.50" (for form fields and URLs). */
	public static function display_price( ?string $price ): string {
		if ( null === $price ) {
			return '';
		}
		return str_ends_with( $price, '.00' ) ? substr( $price, 0, -3 ) : $price;
	}

	/** @return string[] Human-readable notices for this search. */
	public function notice_messages(): array {
		$messages = array(
			'unknown_destination' => __( 'We could not find that destination, so no tours match. Please choose one from the list.', 'tour-booking' ),
			'invalid_input'       => __( 'Some search options were not understood and were ignored.', 'tour-booking' ),
			'invalid_date'        => __( 'A date was not valid and was ignored. Please use the date picker.', 'tour-booking' ),
			'dates_swapped'       => __( 'The end date was before the start date, so we swapped them.', 'tour-booking' ),
			'dates_past'          => __( 'Those dates have already passed. Please choose dates from today onwards.', 'tour-booking' ),
			'invalid_price'       => __( 'A price was not valid and was ignored. Please enter a whole amount, such as 150.', 'tour-booking' ),
			'prices_swapped'      => __( 'The maximum price was below the minimum, so we swapped them.', 'tour-booking' ),
		);
		return array_values( array_intersect_key( $messages, array_flip( $this->notices ) ) );
	}
}
