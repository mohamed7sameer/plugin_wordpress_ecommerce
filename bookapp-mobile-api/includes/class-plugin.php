<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BookApp_API_Plugin {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'plugins_loaded', array( $this, 'init' ) );
	}

	public function init() {
		BookApp_API_Visibility::init();
		BookApp_API_Auth::init();
		BookApp_API_Auth_OTP::init();
		BookApp_API_Guest::init();
		BookApp_API_Banners::init();
		BookApp_API_Response_Cache::init();
		BookApp_API_Payments::init();
		BookApp_API_FCM::init();
		BookApp_API_Notifications::init();
		BookApp_API_Notification_Runner::init();
		BookApp_API_User_Notifications::init();
		if ( class_exists( 'BookApp_API_Woodmart_Cron_Tune' ) ) {
			BookApp_API_Woodmart_Cron_Tune::init();
		}
		BookApp_API_Admin_Picker::init();
		BookApp_API_REST::init();
		BookApp_API_AI_Settings::init();
		BookApp_API_Algolia::init();
		BookApp_API_Enricher::init();
		BookApp_API_AI_REST::init();
		BookApp_API_AI_Account::init();
		BookApp_API_AI_Complaints::init();
		BookApp_API_Feedback::init();
		BookApp_API_AI_Extras::init();
		BookApp_API_AI_Chat_Log::init();
		BookApp_API_Site_Search::init();
		BookApp_API_Chat_Widget::init();
		if ( is_admin() ) {
			BookApp_API_Admin::init();
			BookApp_API_Home_Builder_Admin::init();
			BookApp_API_Products_Builder_Admin::init();
		}
	}

	public static function activate() {
		BookApp_API_License::on_activate();
		BookApp_API_Guest::create_table();
		if ( class_exists( 'BookApp_API_User_Notifications' ) ) {
			BookApp_API_User_Notifications::create_table();
			BookApp_API_User_Notifications::ensure_schedule();
		}
		if ( ! get_option( 'bookapp_home' ) ) {
			update_option( 'bookapp_home', BookApp_API_Home::defaults(), false );
		}
		if ( ! get_option( 'bookapp_app_settings' ) ) {
			update_option( 'bookapp_app_settings', BookApp_API_Settings::defaults(), false );
		}
		if ( class_exists( 'BookApp_API_Notifications' ) ) {
			BookApp_API_Notifications::register_cpt();
		}
		if ( class_exists( 'BookApp_API_Notification_Runner' ) ) {
			BookApp_API_Notification_Runner::ensure_schedule();
		}
		flush_rewrite_rules();
	}
}
