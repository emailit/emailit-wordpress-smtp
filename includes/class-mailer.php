<?php
/**
 * PHPMailer that sends through Emailit.
 *
 * Loaded only after WordPress has loaded PHPMailer.
 *
 * @package EmailitSMTP
 */

namespace Emailit\SMTP;

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- These classes extend PHPMailer and can only load after it.

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's properties are CamelCase.

defined( 'ABSPATH' ) || exit;

/**
 * SMTP client that recognizes the email IDs in Emailit's `250 2.0.0 OK: queued as em_...` reply.
 */
class Transport extends \PHPMailer\PHPMailer\SMTP {

	/**
	 * Add Emailit's reply format to the transaction ID patterns.
	 */
	public function __construct() {
		$this->smtp_transaction_id_patterns = array( 'emailit' => '/[\d]{3} 2\.0\.0 OK: queued as (em_[A-Za-z0-9]+)/i' ) + $this->smtp_transaction_id_patterns;
	}
}

/**
 * The outcome of one send attempt.
 */
final class Delivery {

	/**
	 * Whether every recipient was accepted.
	 *
	 * @var bool
	 */
	public $ok = false;

	/**
	 * Emailit email ID of the first recipient, from the 250 reply.
	 *
	 * @var string
	 */
	public $emailit_id = '';

	/**
	 * What went wrong.
	 *
	 * @var Smtp_Error|null
	 */
	public $error = null;

	/**
	 * What PHPMailer threw.
	 *
	 * @var \Exception|null
	 */
	public $exception = null;

	/**
	 * Recipients that were accepted (lowercase).
	 *
	 * @var array<int, string>
	 */
	public $sent = array();

	/**
	 * Recipients that weren't (lowercase).
	 *
	 * @var array<int, string>
	 */
	public $failed = array();
}

/**
 * Replaces WordPress's PHPMailer instance.
 *
 * WordPress's wp_mail() reuses the global $phpmailer when it's a PHPMailer, so it builds
 * every email into this object as usual, runs phpmailer_init, and then calls
 * send(). send() decides whether to deliver now or queue (throttling), sends
 * over SMTP, and queues the email again when the failure is temporary. A
 * queued email counts as accepted, so wp_mail() returns true.
 */
class Mailer extends \PHPMailer\PHPMailer\PHPMailer {

	/**
	 * When true, send() behaves like plain PHPMailer. Used by the test email screen and the queue.
	 *
	 * @var bool
	 */
	public $emailit_direct = false;

	/**
	 * Create with exceptions on, like wp_mail() does.
	 */
	public function __construct() {
		parent::__construct( true );
		static::$validator = static function ( $email ) {
			return (bool) is_email( $email );
		};
	}

	/**
	 * Send, queue or retry.
	 *
	 * @return bool
	 * @throws \PHPMailer\PHPMailer\Exception When the email can't be sent and won't be retried.
	 */
	public function send() {
		if ( $this->emailit_direct || ! Settings::is_configured() || ! Plugin::is_active_mailer() ) {
			return parent::send();
		}

		Plugin::apply_sender_rules( $this );
		$this->emailit_dequeue_idn();
		$count = count( $this->emailit_recipients() );

		if ( 'queue' === Throttle::decide( $count ) ) {
			$state  = Throttle::state();
			$reason = Throttle::paused_until() && '' !== $state['pause_reason'] ? $state['pause_reason'] : 'throttled';
			if ( ! Queue::enqueue( Message::capture( $this ), $reason, 0 ) ) {
				throw new \PHPMailer\PHPMailer\Exception( esc_html__( 'The email could not be saved to the queue.', 'emailit-smtp' ) );
			}
			return true;
		}

		$delivery = $this->deliver();
		if ( $delivery->ok ) {
			Throttle::record_sent( $count );
			Queue::log_sent( $this, $delivery->emailit_id );
			return true;
		}

		$error = $delivery->error;
		$delay = Throttle::record_error( $error );

		// Over the per-second limit before anything was sent: wait the second out and try once more.
		if ( Smtp_Error::RATE === $error->type && empty( $delivery->sent ) && 'send' === Throttle::decide( $count ) ) {
			$delivery = $this->deliver();
			if ( $delivery->ok ) {
				Throttle::record_sent( $count );
				Queue::log_sent( $this, $delivery->emailit_id );
				return true;
			}
			$error = $delivery->error;
			$delay = Throttle::record_error( $error );
		}

		if ( ! empty( $delivery->sent ) ) {
			Throttle::record_sent( count( $delivery->sent ) );
			Queue::log_sent( $this, $delivery->emailit_id, $delivery->sent );
		}

		if ( $error->is_retryable() && Settings::get( 'retry' ) ) {
			if ( Queue::enqueue( Message::capture( $this, $delivery->failed ), $error->type, $delay, $error->message, in_array( $error->type, array( Smtp_Error::RATE, Smtp_Error::DAILY ), true ) ? 0 : 1 ) ) {
				return true;
			}
		}

		Queue::log_failed( $this, $error->message, $delivery->failed );
		throw $delivery->exception;
	}

	/**
	 * Send over SMTP now, without throttling or queueing.
	 *
	 * @return Delivery
	 */
	public function deliver() {
		$this->emailit_configure();

		$delivery = new Delivery();
		$outcomes = array();
		$previous = $this->action_function;

		$this->action_function = static function ( $is_sent, $to, $cc, $bcc, $subject, $body, $from, $extra ) use ( &$outcomes, &$delivery, $previous ) {
			foreach ( array_merge( (array) $to, (array) $cc, (array) $bcc ) as $address ) {
				$outcomes[ strtolower( $address[0] ) ] = (bool) $is_sent;
			}
			if ( '' === $delivery->emailit_id && ! empty( $extra['smtp_transaction_id'] ) && is_string( $extra['smtp_transaction_id'] ) ) {
				$delivery->emailit_id = $extra['smtp_transaction_id'];
			}
			if ( is_callable( $previous ) ) {
				call_user_func( $previous, $is_sent, $to, $cc, $bcc, $subject, $body, $from, $extra );
			}
		};

		try {
			parent::send();
			$delivery->ok   = true;
			$delivery->sent = $this->emailit_recipients();
		} catch ( \PHPMailer\PHPMailer\Exception $e ) {
			$delivery->exception = $e;
			$delivery->error     = Smtp_Error::from_mailer( $this, $e );
			$delivery->sent      = array_keys( array_filter( $outcomes ) );
			$delivery->failed    = array_values( array_diff( $this->emailit_recipients(), $delivery->sent ) );
			$this->smtpClose();
		}

		$this->action_function = $previous;
		return $delivery;
	}

	/**
	 * Point this instance at the Emailit relay.
	 *
	 * @return void
	 */
	public function emailit_configure() {
		if ( ! ( $this->getSMTPInstance() instanceof Transport ) ) {
			$this->setSMTPInstance( new Transport() );
		}
		$this->isSMTP();
		$this->Host        = Settings::host();
		$this->Port        = Settings::port();
		$this->SMTPSecure  = Settings::encryption();
		$this->SMTPAutoTLS = '' !== $this->SMTPSecure;
		$this->SMTPAuth    = true;
		$this->AuthType    = '';
		$this->Username    = Settings::USERNAME;
		$this->Password    = Settings::api_key();
		/**
		 * Filters the SMTP connection timeout in seconds.
		 *
		 * @param int $timeout Seconds. Default 15.
		 */
		$this->Timeout = (int) apply_filters( 'emailit_smtp_timeout', 15 );
	}

	/**
	 * PHPMailer holds addresses on internationalized domains (info@bücher.de) back until it
	 * builds the message. Add them now, with punycode domains, so a queued email keeps them.
	 *
	 * @return void
	 */
	private function emailit_dequeue_idn() {
		foreach ( array_merge( $this->RecipientsQueue, $this->ReplyToQueue ) as $params ) {
			$params[1] = $this->punyencodeAddress( $params[1] );
			call_user_func_array( array( $this, 'addAnAddress' ), $params );
		}
		$this->RecipientsQueue = array();
		$this->ReplyToQueue    = array();
	}

	/**
	 * All recipient addresses, lowercase.
	 *
	 * @return array<int, string>
	 */
	public function emailit_recipients() {
		return array_keys( $this->getAllRecipientAddresses() );
	}
}
