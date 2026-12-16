<?php
/**
 * Classifies a failed SMTP send.
 *
 * @package EmailitSMTP
 */

namespace Emailit\SMTP;

defined( 'ABSPATH' ) || exit;

/**
 * What went wrong with a send, and whether trying again can help.
 *
 * Emailit's relay answers `452 4.4.5 Messages per second limit exceeded (2/2)`
 * when a workspace sends faster than its per-second limit and
 * `452 4.5.3 Daily message limit exceeded (5000/5000)` (or `Daily message
 * limit reached: 3 recipient(s) left today`) when the day's limit is used up.
 * Both carry the limit, which the throttle learns from. `452 4.5.3 Too many
 * recipients` shares the code but only means one email had too many
 * recipients for one transaction.
 */
final class Smtp_Error {

	const RATE       = 'rate';
	const DAILY      = 'daily';
	const AUTH       = 'auth';
	const CONNECTION = 'connection';
	const TEMPORARY  = 'temporary';
	const PERMANENT  = 'permanent';

	/**
	 * One of the constants above.
	 *
	 * @var string
	 */
	public $type = self::PERMANENT;

	/**
	 * SMTP reply code, or 0 when the server never answered.
	 *
	 * @var int
	 */
	public $code = 0;

	/**
	 * Human readable message.
	 *
	 * @var string
	 */
	public $message = '';

	/**
	 * The limit from a rate limit reply, if it had one.
	 *
	 * @var int|null
	 */
	public $limit = null;

	/**
	 * Build from an exception thrown by PHPMailer.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $mailer    Mailer that failed.
	 * @param \Exception                     $exception What it threw.
	 * @return self
	 */
	public static function from_mailer( $mailer, $exception ) {
		$smtp   = $mailer->getSMTPInstance();
		$last   = $smtp ? $smtp->getError() : array();
		$code   = isset( $last['smtp_code'] ) ? (int) $last['smtp_code'] : 0;
		$detail = isset( $last['detail'] ) ? trim( (string) $last['detail'] ) : '';
		$text   = trim( $exception->getMessage() );
		// The server's own reply reads better than PHPMailer's wrapper around it.
		if ( $code && '' !== $detail ) {
			$enhanced = isset( $last['smtp_code_ex'] ) ? trim( (string) $last['smtp_code_ex'] ) : '';
			$text     = trim( $code . ' ' . $enhanced . ' ' . preg_replace( '/\s+/', ' ', $detail ) );
		}
		return self::classify( $text, $code );
	}

	/**
	 * Classify an error message and reply code.
	 *
	 * @param string $text Error text.
	 * @param int    $code SMTP reply code, 0 if unknown.
	 * @return self
	 */
	public static function classify( $text, $code = 0 ) {
		$error          = new self();
		$error->message = $text;
		$error->code    = (int) $code;

		if ( preg_match( '/per second limit|4\.4\.5/i', $text ) ) {
			$error->type  = self::RATE;
			$error->limit = self::parse_limit( $text );
		} elseif ( preg_match( '/too many recipients/i', $text ) ) {
			// `452 4.5.3 Too many recipients`: one email had more recipients than the relay takes at once.
			// The recipients it refused are sent again on their own; the day's limit isn't involved.
			$error->type = self::TEMPORARY;
		} elseif ( preg_match( '/daily message limit|4\.5\.3/i', $text ) ) {
			$error->type  = self::DAILY;
			$error->limit = self::parse_limit( $text );
		} elseif ( 535 === $error->code || preg_match( '/could not authenticate|authentication failed/i', $text ) ) {
			$error->type = 454 === $error->code ? self::TEMPORARY : self::AUTH;
		} elseif ( preg_match( '/could not connect|failed to connect|connection (?:refused|timed out|reset)|timed out|network is unreachable|getaddrinfo|php_network_getaddresses|stream_socket_client|unable to connect/i', $text ) ) {
			$error->type = self::CONNECTION;
		} elseif ( $error->code >= 400 && $error->code < 500 ) {
			$error->type = self::TEMPORARY;
		} elseif ( preg_match( '/temporary|try again|4\.\d\.\d/i', $text ) && $error->code < 500 ) {
			$error->type = self::TEMPORARY;
		} else {
			$error->type = self::PERMANENT;
		}
		return $error;
	}

	/**
	 * The limit in `(current/limit)`.
	 *
	 * @param string $text Reply text.
	 * @return int|null
	 */
	private static function parse_limit( $text ) {
		if ( preg_match( '/\((\d+)\s*\/\s*(\d+)\)/', $text, $m ) ) {
			return (int) $m[2] > 0 ? (int) $m[2] : null;
		}
		return null;
	}

	/**
	 * Whether the email may go through if it's sent again later.
	 *
	 * @return bool
	 */
	public function is_retryable() {
		return self::PERMANENT !== $this->type;
	}
}
