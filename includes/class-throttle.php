<?php
/**
 * Automatic throttling.
 *
 * @package EmailitSMTP
 */

namespace Emailit\SMTP;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps sending within the workspace's limits.
 *
 * - Paces bursts to the per-second limit. The limit starts at 2 (where every
 *   Emailit workspace starts) and is learned from the relay's
 *   `452 4.4.5 ... (2/2)` replies, unless a fixed rate is set.
 * - Lets a page load send a few emails right away and queues the rest, so a
 *   plugin that sends hundreds of emails in a loop doesn't time out.
 * - Pauses sending until 00:00 UTC when the daily limit is reached, and for a
 *   few minutes after connection or login failures, so page loads don't each
 *   wait for a timeout. Paused emails go to the queue.
 */
final class Throttle {

	const OPTION             = 'emailit_smtp_throttle';
	const DEFAULT_PER_SECOND = 2;

	/**
	 * Emails sent during this PHP request.
	 *
	 * @var int
	 */
	private static $sent_in_request = 0;

	/**
	 * Recent sends in this process: list of [microtime, recipients].
	 *
	 * @var array<int, array{0: float, 1: int}>
	 */
	private static $window = array();

	/**
	 * Seconds this request has waited for the per-second limit.
	 *
	 * @var float
	 */
	private static $waited = 0.0;

	/**
	 * Stored state.
	 *
	 * @return array<string, mixed>
	 */
	public static function state() {
		$state = get_option( self::OPTION, array() );
		return wp_parse_args(
			is_array( $state ) ? $state : array(),
			array(
				'per_second'   => null,
				'daily_limit'  => null,
				'paused_until' => 0,
				'pause_reason' => '',
				'last_error'   => '',
				'probed_at'    => 0,
				'updated_at'   => 0,
			)
		);
	}

	/**
	 * Save state.
	 *
	 * @param array<string, mixed> $state State.
	 * @return void
	 */
	private static function save( array $state ) {
		$state['updated_at'] = time();
		update_option( self::OPTION, $state, false );
	}

	/**
	 * Emails per second to send at.
	 *
	 * @return int
	 */
	public static function per_second() {
		if ( 'custom' === Settings::get( 'rate_mode' ) ) {
			return max( 1, (int) Settings::get( 'rate_limit' ) );
		}
		$state = self::state();
		return ! empty( $state['per_second'] ) ? (int) $state['per_second'] : self::DEFAULT_PER_SECOND;
	}

	/**
	 * How many emails a page load may send before the rest is queued.
	 *
	 * @return int
	 */
	public static function inline_limit() {
		/**
		 * Filters how many emails one page load sends before queueing the rest.
		 *
		 * @param int $limit Emails. Default 10.
		 */
		return max( 1, (int) apply_filters( 'emailit_smtp_inline_limit', 10 ) );
	}

	/**
	 * Unix time sending is paused until, or 0.
	 *
	 * @return int
	 */
	public static function paused_until() {
		$state = self::state();
		return (int) $state['paused_until'] > time() ? (int) $state['paused_until'] : 0;
	}

	/**
	 * Decide what to do with an email that's about to be sent during a page load.
	 *
	 * @param int $recipients Number of recipients.
	 * @return string 'send' or 'queue'.
	 */
	public static function decide( $recipients ) {
		if ( self::paused_until() ) {
			return 'queue';
		}
		if ( self::$sent_in_request >= self::inline_limit() ) {
			return 'queue';
		}
		/**
		 * Filters how long one page load may wait in total for the per-second limit.
		 *
		 * @param float $seconds Seconds. Default 2.
		 */
		$budget = (float) apply_filters( 'emailit_smtp_inline_wait', 2.0 ) - self::$waited;
		return self::pace( $recipients, max( 0.0, $budget ) ) ? 'send' : 'queue';
	}

	/**
	 * Wait, if needed and allowed, until the email fits in the per-second limit.
	 *
	 * @param int   $recipients Number of recipients.
	 * @param float $max_wait   Longest wait in seconds.
	 * @return bool Whether the email can be sent now.
	 */
	public static function pace( $recipients, $max_wait ) {
		$limit = self::per_second();
		$now   = microtime( true );
		self::prune( $now );

		$used = 0;
		foreach ( self::$window as $entry ) {
			$used += $entry[1];
		}
		if ( 0 === $used || $used + $recipients <= $limit ) {
			return true;
		}

		// Once an hour, try one email over the learned limit: if Emailit accepts
		// it, the workspace's limit was raised and record_sent() learns the new one.
		if ( self::may_probe() ) {
			return true;
		}

		$wait = ( self::$window[0][0] + 1.0 ) - $now + 0.02;
		if ( $wait > $max_wait ) {
			return false;
		}
		self::sleep( $wait );
		self::$waited += $wait;
		return self::pace( $recipients, $max_wait - $wait );
	}

	/**
	 * Whether to send one email over the learned per-second limit to find out if it was raised.
	 *
	 * @return bool
	 */
	private static function may_probe() {
		if ( 'custom' === Settings::get( 'rate_mode' ) ) {
			return false;
		}
		$state = self::state();
		if ( (int) $state['probed_at'] > time() - HOUR_IN_SECONDS ) {
			return false;
		}
		$state['probed_at'] = time();
		self::save( $state );
		return true;
	}

	/**
	 * Drop window entries older than one second.
	 *
	 * @param float $now Current microtime.
	 * @return void
	 */
	private static function prune( $now ) {
		while ( ! empty( self::$window ) && self::$window[0][0] <= $now - 1.0 ) {
			array_shift( self::$window );
		}
	}

	/**
	 * Sleep for a number of seconds.
	 *
	 * @param float $seconds Seconds.
	 * @return void
	 */
	public static function sleep( $seconds ) {
		if ( $seconds > 0 ) {
			usleep( (int) round( $seconds * 1000000 ) );
		}
	}

	/**
	 * Record a successful send.
	 *
	 * @param int  $recipients Number of recipients.
	 * @param bool $inline     Whether it was sent during a page load.
	 * @return void
	 */
	public static function record_sent( $recipients, $inline = true ) {
		$now = microtime( true );
		self::prune( $now );
		// Emailit checks the limit before each email: accepting one means fewer
		// than the limit had been sent in the second before it.
		$before = 0;
		foreach ( self::$window as $entry ) {
			$before += $entry[1];
		}
		self::$window[] = array( $now, max( 1, (int) $recipients ) );
		if ( $inline ) {
			++self::$sent_in_request;
		}

		$state   = self::state();
		$changed = false;
		if ( '' !== $state['pause_reason'] || '' !== $state['last_error'] ) {
			$state['pause_reason'] = '';
			$state['paused_until'] = 0;
			$state['last_error']   = '';
			$changed               = true;
		}
		// Accepted although the learned limit was already used up: it was raised.
		if ( 'custom' !== Settings::get( 'rate_mode' ) && $before + 1 > self::per_second() ) {
			$state['per_second'] = $before + 1;
			$changed             = true;
		}
		if ( $changed ) {
			self::save( $state );
		}
	}

	/**
	 * Learn from a failed send and pause when that helps.
	 *
	 * @param Smtp_Error $error What went wrong.
	 * @return int Seconds to wait before trying this email again.
	 */
	public static function record_error( Smtp_Error $error ) {
		$state               = self::state();
		$state['last_error'] = $error->message;
		$delay               = 0;

		switch ( $error->type ) {
			case Smtp_Error::RATE:
				if ( $error->limit ) {
					$state['per_second'] = $error->limit;
				}
				$state['probed_at'] = time();
				// Count the window as full so the next send waits a second.
				self::$window[] = array( microtime( true ), self::per_second() );
				$delay          = 1;
				break;

			case Smtp_Error::DAILY:
				if ( $error->limit ) {
					$state['daily_limit'] = $error->limit;
				}
				$delay                 = self::seconds_until_utc_midnight() + wp_rand( 30, 300 );
				$state['paused_until'] = time() + $delay;
				$state['pause_reason'] = 'daily';
				break;

			case Smtp_Error::AUTH:
				$delay                 = 5 * MINUTE_IN_SECONDS;
				$state['paused_until'] = time() + $delay;
				$state['pause_reason'] = 'auth';
				break;

			case Smtp_Error::CONNECTION:
				$delay                 = MINUTE_IN_SECONDS;
				$state['paused_until'] = time() + $delay;
				$state['pause_reason'] = 'connection';
				break;

			case Smtp_Error::TEMPORARY:
				$delay = MINUTE_IN_SECONDS;
				break;
		}

		self::save( $state );
		return $delay;
	}

	/**
	 * Resume sending now.
	 *
	 * @return void
	 */
	public static function clear_pause() {
		$state                 = self::state();
		$state['paused_until'] = 0;
		$state['pause_reason'] = '';
		self::save( $state );
	}

	/**
	 * Seconds until the daily limit resets.
	 *
	 * @return int
	 */
	public static function seconds_until_utc_midnight() {
		$now      = time();
		$midnight = (int) gmmktime( 0, 0, 0, (int) gmdate( 'n', $now ), (int) gmdate( 'j', $now ) + 1, (int) gmdate( 'Y', $now ) );
		return max( 1, $midnight - $now );
	}

	/**
	 * Forget what this request has sent. Used by tests and the queue runner.
	 *
	 * @return void
	 */
	public static function reset_request() {
		self::$sent_in_request = 0;
		self::$waited          = 0.0;
	}
}
