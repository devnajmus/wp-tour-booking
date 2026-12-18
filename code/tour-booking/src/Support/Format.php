<?php
/**
 * Display helpers. Dates are shown with wp_date() so they follow the site timezone
 * and the site's date/time format settings.
 *
 * @package TourBooking
 */

namespace TourBooking\Support;

use TourBooking\Tours\Departure;

defined( 'ABSPATH' ) || exit;

final class Format {

	private const SYMBOLS = array(
		'USD' => '$',
		'EUR' => '€',
		'GBP' => '£',
		'JPY' => '¥',
		'AUD' => 'A$',
		'CAD' => 'C$',
		'CHF' => 'CHF ',
		'ISK' => 'ISK ',
	);

	public static function departure( Departure $departure ): string {
		return (string) wp_date(
			get_option( 'date_format' ) . ' ' . get_option( 'time_format' ),
			$departure->starts_at()->getTimestamp()
		);
	}

	/** Long date for departure pickers, e.g. "Sat, 27 Dec 2026". */
	public static function departure_day( Departure $departure ): string {
		/* translators: PHP date format for a departure day in the booking form. */
		return (string) wp_date( __( 'D, j M Y', 'tour-booking' ), $departure->starts_at()->getTimestamp() );
	}

	/** Compact date for tour cards, e.g. "27 Dec". */
	public static function departure_short( Departure $departure ): string {
		/* translators: PHP date format for a compact departure date on tour cards. */
		return (string) wp_date( __( 'j M', 'tour-booking' ), $departure->starts_at()->getTimestamp() );
	}

	public static function departure_time( Departure $departure ): string {
		return (string) wp_date( (string) get_option( 'time_format' ), $departure->starts_at()->getTimestamp() );
	}

	/**
	 * "$59.00" for known currencies, "59.00 XYZ" otherwise. Filter: wptb_currency_symbol.
	 * $compact drops ".00" from whole amounts ("$59") for display on the site.
	 */
	public static function money( string $amount, string $currency, bool $compact = false ): string {
		$whole  = abs( (float) $amount - round( (float) $amount ) ) < 0.005;
		$number = number_format_i18n( (float) $amount, $compact && $whole ? 0 : 2 );
		$symbol = self::symbol( $currency );
		return '' !== $symbol ? $symbol . $number : sprintf( '%s %s', $number, $currency );
	}

	public static function symbol( string $currency ): string {
		$currency = strtoupper( $currency );
		return (string) apply_filters( 'wptb_currency_symbol', self::SYMBOLS[ $currency ] ?? '', $currency );
	}

	/**
	 * Number/currency settings for the booking form's live price summary (JS), so the
	 * browser formats totals exactly like money() does on the server.
	 *
	 * @return array{symbol:string,code:string,decimal:string,thousands:string}
	 */
	public static function money_config( string $currency ): array {
		global $wp_locale;
		return array(
			'symbol'    => self::symbol( $currency ),
			'code'      => strtoupper( $currency ),
			'decimal'   => $wp_locale ? (string) $wp_locale->number_format['decimal_point'] : '.',
			'thousands' => $wp_locale ? (string) $wp_locale->number_format['thousands_sep'] : ',',
		);
	}

	/**
	 * Availability state of a departure for badges: available | limited | sold-out.
	 * "limited" threshold is filterable (wptb_low_availability_threshold, default 3).
	 */
	public static function availability( Departure $departure ): string {
		$left = $departure->seats_left();
		if ( $left < 1 ) {
			return 'sold-out';
		}
		return $left <= (int) apply_filters( 'wptb_low_availability_threshold', 3, $departure ) ? 'limited' : 'available';
	}

	public static function availability_label( Departure $departure ): string {
		$left = $departure->seats_left();
		switch ( self::availability( $departure ) ) {
			case 'sold-out':
				return __( 'Sold out', 'tour-booking' );
			case 'limited':
				/* translators: %d: seats left */
				return sprintf( _n( 'Only %d seat left', 'Only %d seats left', $left, 'tour-booking' ), $left );
			default:
				/* translators: %d: seats left */
				return sprintf( _n( '%d seat left', '%d seats left', $left, 'tour-booking' ), $left );
		}
	}

	/** "1 day" / "3 days", or '' when unknown. */
	public static function duration( int $days ): string {
		/* translators: %d: number of days */
		return $days > 0 ? sprintf( _n( '%d day', '%d days', $days, 'tour-booking' ), $days ) : '';
	}
}
