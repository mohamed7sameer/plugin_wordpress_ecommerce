<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Soft-tune WoodMart wishlist email crons: daily + staggered overnight.
 * Uses WoodMart's own schedule filters so theme upgrades stay compatible.
 */
class BookApp_API_Woodmart_Cron_Tune {

	const OPT_VERSION = 'bookapp_woodmart_wishlist_cron_tune';
	const VERSION     = 1;

	/** @var array<string,array{filter:string,hour:int}> */
	private static $jobs = array(
		'woodmart_wishlist_send_back_in_stock_email' => array(
			'filter' => 'woodmart_schedule_send_back_in_stock_email',
			'hour'   => 2,
		),
		'woodmart_wishlist_on_sales_products_email'  => array(
			'filter' => 'woodmart_schedule_on_sales_products_email',
			'hour'   => 3,
		),
		'woodmart_wishlist_send_promotional_email'   => array(
			'filter' => 'woodmart_schedule_send_promotional_email',
			'hour'   => 4,
		),
	);

	public static function init() {
		foreach ( self::$jobs as $job ) {
			add_filter( $job['filter'], array( __CLASS__, 'force_daily' ) );
		}
		add_action( 'init', array( __CLASS__, 'ensure_schedules' ), 40 );
	}

	public static function force_daily( $schedule ) {
		return 'daily';
	}

	public static function ensure_schedules() {
		$needs = (int) get_option( self::OPT_VERSION, 0 ) < self::VERSION;
		foreach ( self::$jobs as $hook => $job ) {
			$event = function_exists( 'wp_get_scheduled_event' ) ? wp_get_scheduled_event( $hook ) : false;
			if ( $needs || ! $event || empty( $event->schedule ) || 'daily' !== $event->schedule ) {
				self::reschedule( $hook, (int) $job['hour'] );
				$needs = true;
			}
		}

		// Already daily in WoodMart, but keep it away from the email batch (05:00).
		$register_hook = 'woodmart_wishlist_register_on_sales_products';
		$reg_event     = function_exists( 'wp_get_scheduled_event' ) ? wp_get_scheduled_event( $register_hook ) : false;
		if ( $needs || ! $reg_event || empty( $reg_event->schedule ) || 'daily' !== $reg_event->schedule ) {
			self::reschedule( $register_hook, 5 );
			$needs = true;
		}

		if ( $needs ) {
			update_option( self::OPT_VERSION, self::VERSION, false );
		}
	}

	/**
	 * @param string $hook Cron hook.
	 * @param int    $hour Local site hour (0-23).
	 */
	private static function reschedule( $hook, $hour ) {
		wp_clear_scheduled_hook( $hook );
		$ts = self::next_local_hour_timestamp( $hour );
		wp_schedule_event( $ts, 'daily', $hook );
	}

	/**
	 * Next occurrence of HH:00 in the site timezone.
	 *
	 * @param int $hour Hour 0-23.
	 * @return int Unix timestamp.
	 */
	private static function next_local_hour_timestamp( $hour ) {
		try {
			$tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
			$now = new DateTimeImmutable( 'now', $tz );
			$next = $now->setTime( $hour, 0, 0 );
			if ( $next <= $now ) {
				$next = $next->modify( '+1 day' );
			}
			return $next->getTimestamp();
		} catch ( Exception $e ) {
			return time() + ( $hour * HOUR_IN_SECONDS );
		}
	}
}
