<?php
/**
 * Popup Maker's trigger and cookie registries, as doubles for the Popup
 * Maker ops tests (issue #1273), for tests that run without Popup Maker
 * loaded.
 *
 * Taken from Popup Maker 1.25.0's classes/Triggers.php and
 * classes/Cookies.php: PUM_Triggers::instance()->get_triggers() and
 * PUM_Cookies::instance()->get_cookies() register, once per request, the
 * built-in types filtered through pum_registered_triggers and
 * pum_registered_cookies (where extensions add theirs) and return them keyed
 * by id. Only the ids and names are kept here.
 */

if ( ! class_exists( 'PUM_Triggers' ) ) {
	// phpcs:disable -- doubles of third-party classes, named and shaped as Popup Maker has them.
	class PUM_Triggers {
		public static $instance;
		public $triggers;

		public static function instance() {
			if ( ! isset( self::$instance ) ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		public function get_triggers() {
			if ( ! isset( $this->triggers ) ) {
				$triggers = apply_filters(
					'pum_registered_triggers',
					[
						'click_open'      => [ 'name' => 'Click Open' ],
						'auto_open'       => [ 'name' => 'Time Delay / Auto Open' ],
						'form_submission' => [ 'name' => 'Form Submission' ],
					]
				);
				$this->triggers = [];
				foreach ( $triggers as $id => $trigger ) {
					$this->triggers[ $id ] = [ 'id' => $id ] + $trigger;
				}
			}
			return $this->triggers;
		}
	}

	class PUM_Cookies {
		public static $instance;
		public $cookies;

		public static function instance() {
			if ( ! isset( self::$instance ) ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		public function get_cookies() {
			if ( ! isset( $this->cookies ) ) {
				$cookies = apply_filters(
					'pum_registered_cookies',
					[
						'on_popup_close'                  => [ 'name' => 'On Popup Close' ],
						'on_popup_open'                   => [ 'name' => 'On Popup Open' ],
						'on_popup_conversion'             => [ 'name' => 'On Popup Conversion' ],
						'form_submission'                 => [ 'name' => 'Form Submission' ],
						'pum_sub_form_success'            => [ 'name' => 'Subscription Form: Successful' ],
						'pum_sub_form_already_subscribed' => [ 'name' => 'Subscription Form: Already Subscribed' ],
						'manual'                          => [ 'name' => 'Manual' ],
					]
				);
				$this->cookies = [];
				foreach ( $cookies as $id => $cookie ) {
					$this->cookies[ $id ] = [ 'id' => $id ] + $cookie;
				}
			}
			return $this->cookies;
		}
	}
	// phpcs:enable
}
