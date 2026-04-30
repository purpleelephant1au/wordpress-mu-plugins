<?php
/**
 * Plugin Name: Amelia Employee Notification BCC
 * Description: Adds a BCC to a central email address for all Amelia employee notifications only.
 * Author: Nathaniel Smith
 * Version: 1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'AMELIA_EMPLOYEE_BCC_EMAIL' ) ) {
	define( 'AMELIA_EMPLOYEE_BCC_EMAIL', 'admin@shoalhavenskirmish.com.au' );
}

if ( ! function_exists( 'amelia_employee_bcc_normalize_email' ) ) {
	/**
	 * Normalizes and validates an email value.
	 *
	 * @param mixed $email Raw email value.
	 *
	 * @return string
	 */
	function amelia_employee_bcc_normalize_email( $email ) {
		if ( ! is_string( $email ) ) {
			return '';
		}

		$email = strtolower( trim( $email ) );
		$email = sanitize_email( $email );

		return is_email( $email ) ? $email : '';
	}
}

if ( ! function_exists( 'amelia_employee_bcc_add_email' ) ) {
	/**
	 * Adds one or more emails into the provided list.
	 *
	 * @param array $collector List being populated.
	 * @param mixed $value     Email string or comma-separated list.
	 *
	 * @return void
	 */
	function amelia_employee_bcc_add_email( array &$collector, $value ) {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return;
		}

		foreach ( preg_split( '/[,;]+/', $value ) as $part ) {
			$normalized = amelia_employee_bcc_normalize_email( $part );
			if ( '' !== $normalized ) {
				$collector[] = $normalized;
			}
		}
	}
}

if ( ! function_exists( 'amelia_employee_bcc_extract_provider_emails' ) ) {
	/**
	 * Extracts provider/employee emails from Amelia reservation payload.
	 *
	 * @param array $reservation Reservation payload.
	 *
	 * @return array
	 */
	function amelia_employee_bcc_extract_provider_emails( array $reservation ) {
		$emails = array();

		if ( ! empty( $reservation['provider']['email'] ) ) {
			amelia_employee_bcc_add_email( $emails, $reservation['provider']['email'] );
		}

		if ( ! empty( $reservation['employee']['email'] ) ) {
			amelia_employee_bcc_add_email( $emails, $reservation['employee']['email'] );
		}

		if ( ! empty( $reservation['organizer']['email'] ) ) {
			amelia_employee_bcc_add_email( $emails, $reservation['organizer']['email'] );
		}

		if ( ! empty( $reservation['onlyOneEmployee']['email'] ) ) {
			amelia_employee_bcc_add_email( $emails, $reservation['onlyOneEmployee']['email'] );
		}

		if ( ! empty( $reservation['providers'] ) && is_array( $reservation['providers'] ) ) {
			foreach ( $reservation['providers'] as $provider ) {
				if ( is_array( $provider ) && ! empty( $provider['email'] ) ) {
					amelia_employee_bcc_add_email( $emails, $provider['email'] );
				}
			}
		}

		if ( ! empty( $reservation['employees'] ) && is_array( $reservation['employees'] ) ) {
			foreach ( $reservation['employees'] as $employee ) {
				if ( is_array( $employee ) && ! empty( $employee['email'] ) ) {
					amelia_employee_bcc_add_email( $emails, $employee['email'] );
				}
			}
		}

		if ( ! empty( $reservation['recurring'] ) && is_array( $reservation['recurring'] ) ) {
			foreach ( $reservation['recurring'] as $recurring_item ) {
				if (
					is_array( $recurring_item ) &&
					! empty( $recurring_item['appointment']['provider']['email'] )
				) {
					amelia_employee_bcc_add_email( $emails, $recurring_item['appointment']['provider']['email'] );
				}
			}
		}

		return array_values( array_unique( $emails ) );
	}
}

if ( ! function_exists( 'amelia_employee_bcc_normalize_bcc_list' ) ) {
	/**
	 * Normalizes Amelia bcc payload into a clean email list.
	 *
	 * @param mixed $bcc Raw bcc value.
	 *
	 * @return array
	 */
	function amelia_employee_bcc_normalize_bcc_list( $bcc ) {
		$list = array();

		if ( is_string( $bcc ) ) {
			amelia_employee_bcc_add_email( $list, $bcc );
		} elseif ( is_array( $bcc ) ) {
			foreach ( $bcc as $item ) {
				amelia_employee_bcc_add_email( $list, $item );
			}
		}

		return array_values( array_unique( $list ) );
	}
}

if ( ! function_exists( 'amelia_employee_bcc_extract_customer_emails' ) ) {
	/**
	 * Extracts customer emails from Amelia reservation payload.
	 *
	 * @param array $reservation Reservation payload.
	 *
	 * @return array
	 */
	function amelia_employee_bcc_extract_customer_emails( array $reservation ) {
		$emails = array();

		if ( ! empty( $reservation['customer']['email'] ) ) {
			amelia_employee_bcc_add_email( $emails, $reservation['customer']['email'] );
		}

		if ( ! empty( $reservation['customerEmail'] ) ) {
			amelia_employee_bcc_add_email( $emails, $reservation['customerEmail'] );
		}

		if ( ! empty( $reservation['bookings'] ) && is_array( $reservation['bookings'] ) ) {
			foreach ( $reservation['bookings'] as $booking ) {
				if ( ! is_array( $booking ) ) {
					continue;
				}

				if ( ! empty( $booking['customer']['email'] ) ) {
					amelia_employee_bcc_add_email( $emails, $booking['customer']['email'] );
				}

				if ( ! empty( $booking['email'] ) ) {
					amelia_employee_bcc_add_email( $emails, $booking['email'] );
				}

				if ( ! empty( $booking['info'] ) && is_string( $booking['info'] ) ) {
					$decoded_info = json_decode( $booking['info'], true );

					if ( is_array( $decoded_info ) && ! empty( $decoded_info['email'] ) ) {
						amelia_employee_bcc_add_email( $emails, $decoded_info['email'] );
					}
				}
			}
		}

		return array_values( array_unique( $emails ) );
	}
}

add_filter(
	'amelia_before_send_notification',
	function ( $notification ) {
		if ( ! is_array( $notification ) ) {
			return $notification;
		}

		$notification_key = '';

		if ( ! empty( $notification['type'] ) && is_string( $notification['type'] ) ) {
			$notification_key = $notification['type'];
		} elseif ( ! empty( $notification['name'] ) && is_string( $notification['name'] ) ) {
			$notification_key = $notification['name'];
		}

		if ( '' === $notification_key ) {
			return $notification;
		}

		$notification_key = strtolower( $notification_key );

		if (
			strpos( $notification_key, 'employee' ) === false &&
			strpos( $notification_key, 'provider' ) === false
		) {
			return $notification;
		}

		if ( ! isset( $notification['headers'] ) ) {
			$notification['headers'] = array();
		}

		if ( is_string( $notification['headers'] ) ) {
			$notification['headers'] = array( $notification['headers'] );
		} elseif ( ! is_array( $notification['headers'] ) ) {
			$notification['headers'] = array();
		}

		$header_value = 'BCC: ' . AMELIA_EMPLOYEE_BCC_EMAIL;

		if ( ! in_array( $header_value, $notification['headers'], true ) ) {
			$notification['headers'][] = $header_value;
		}

		return $notification;
	},
	10,
	1
);

add_filter(
	'amelia_manipulate_email_data',
	function ( $email_data ) {
		if ( ! is_array( $email_data ) ) {
			return $email_data;
		}

		if ( empty( $email_data['email'] ) ) {
			return $email_data;
		}

		$recipient_email = amelia_employee_bcc_normalize_email( $email_data['email'] );
		if ( '' === $recipient_email ) {
			return $email_data;
		}

		$reservation = array();
		if (
			! empty( $email_data['data'] ) &&
			is_array( $email_data['data'] ) &&
			! empty( $email_data['data']['reservation'] ) &&
			is_array( $email_data['data']['reservation'] )
		) {
			$reservation = $email_data['data']['reservation'];
		}

		$provider_emails = amelia_employee_bcc_extract_provider_emails( $reservation );
		$customer_emails = amelia_employee_bcc_extract_customer_emails( $reservation );

		$is_provider_recipient = ! empty( $provider_emails ) && in_array( $recipient_email, $provider_emails, true );

		if ( ! $is_provider_recipient ) {
			$has_provider_context =
				! empty( $reservation['providerId'] ) ||
				! empty( $reservation['providers'] ) ||
				! empty( $reservation['organizerId'] ) ||
				! empty( $reservation['onlyOneEmployee'] );

			$is_customer_recipient = in_array( $recipient_email, $customer_emails, true );

			if ( ! $has_provider_context || $is_customer_recipient ) {
				return $email_data;
			}
		}

		$bcc_list   = amelia_employee_bcc_normalize_bcc_list( isset( $email_data['bcc'] ) ? $email_data['bcc'] : array() );
		$bcc_target = amelia_employee_bcc_normalize_email( AMELIA_EMPLOYEE_BCC_EMAIL );

		if ( '' !== $bcc_target && ! in_array( $bcc_target, $bcc_list, true ) ) {
			$bcc_list[] = $bcc_target;
		}

		$email_data['bcc'] = array_values( array_unique( $bcc_list ) );

		return $email_data;
	},
	10,
	1
);
