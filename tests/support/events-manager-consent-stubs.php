<?php
/**
 * Events Manager's consent checks for front-end event submissions, as
 * doubles for the Events Manager ops tests (issue #1272).
 *
 * Taken from Events Manager 7.2.3.1's classes/consent/consent.php,
 * privacy-consent.php and comms-consent.php: Consent::init() hooks hooks()
 * on init whenever ! is_admin(), which is true for a REST request, and
 * hooks() adds cpt_validate on em_event_validate and cpt_save on
 * em_event_save when the events option is 1, or 2 while no user is logged
 * in (still the case on init, before an application password user is set).
 * cpt_validate refuses a new event without the consent attribute, and
 * cpt_save, for a consent that is not required (comms), deletes the post
 * author's stored consent. em_get_option() is get_option() here.
 */

namespace EM\Consent;

if ( ! class_exists( Consent::class ) ) {
	// phpcs:disable -- doubles of third-party classes, named and shaped as Events Manager has them.
	class Consent {
		public static $options  = [];
		public static $prefix   = 'consent';
		public static $required = true;

		public static function hooks() {
			$events = get_option( 'dbem_data_' . static::$prefix . '_events' );
			if ( 1 == $events || ( 2 == $events && ! is_user_logged_in() ) ) {
				add_action( 'em_event_validate', [ static::class, 'cpt_validate' ], 10, 2 );
				add_action( 'em_event_save', [ static::class, 'cpt_save' ], 10, 2 );
			}
		}

		public static function cpt_validate( $result, $EM_Object ) {
			if ( ! empty( $EM_Object->post_id ) ) {
				return $result;
			}
			if ( is_user_logged_in() ) {
				$consent_given_already = get_user_meta( get_current_user_id(), static::$options['meta_key'], true );
				if ( ! empty( $consent_given_already ) && get_option( static::$options['remember'] ) == 1 ) {
					return $result;
				}
			}
			if ( empty( $EM_Object->event_attributes[ '_' . static::$options['meta_key'] ] ) && static::$required ) {
				$EM_Object->add_error( get_option( 'dbem_data_' . static::$prefix . '_cpt_error' ) );
				$result = false;
			}
			return $result;
		}

		public static function cpt_save( $result, $EM_Object ) {
			if ( $result && ! empty( $EM_Object->event_attributes[ '_' . static::$prefix ] ) ) {
				update_user_meta( $EM_Object->post_author, static::$options['meta_key'], current_time( 'mysql', true ) );
			} elseif ( $result && ! static::$required ) {
				delete_user_meta( $EM_Object->post_author, static::$options['meta_key'] );
			}
			return $result;
		}
	}

	class Privacy extends Consent {
		public static $options  = [
			'remember' => 'dbem_data_privacy_consent_remember',
			'meta_key' => 'em_data_privacy_consent',
		];
		public static $prefix   = 'privacy_consent';
		public static $required = true;
	}

	class Comms extends Consent {
		public static $options  = [
			'remember' => 'dbem_data_comms_consent_remember',
			'meta_key' => 'em_comms_consent',
		];
		public static $prefix   = 'comms_consent';
		public static $required = false;
	}
	// phpcs:enable
}
