<?php
/**
 * Queue and log of emails.
 *
 * @package EmailitSMTP
 */

namespace Emailit\SMTP;

defined( 'ABSPATH' ) || exit;

/**
 * Stores queued emails and a short log of sent and failed ones in one table,
 * and sends the queue in the background with WP-Cron.
 *
 * Statuses: queued (waiting for its next attempt), sending (claimed by the
 * runner), sent, failed (gave up). The message column holds the email only
 * while it may still be sent.
 */
final class Queue {

	const DB_VERSION = '1';
	const CRON_HOOK  = 'emailit_smtp_process_queue';
	const CLEAN_HOOK = 'emailit_smtp_cleanup';
	const SCHEDULE   = 'emailit_smtp_every_minute';
	const LOCK       = 'emailit_smtp_queue_lock';

	/**
	 * Seconds to wait before each retry after an error. The email fails after the last one.
	 *
	 * @return array<int, int>
	 */
	public static function backoff() {
		/**
		 * Filters the retry schedule: seconds to wait before attempt 2, 3, ...
		 * The email is marked failed when the schedule runs out.
		 *
		 * @param array<int, int> $delays Seconds. Default about 30 hours in total.
		 */
		return (array) apply_filters( 'emailit_smtp_retry_delays', array( 60, 120, 300, 600, 1800, 3600, 7200, 14400, 28800, 43200 ) );
	}

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'emailit_smtp_emails';
	}

	/**
	 * Create or update the table.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = esc_sql( $wpdb->prefix . 'emailit_smtp_emails' );
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				status varchar(16) NOT NULL DEFAULT 'queued',
				recipients text NOT NULL,
				subject text NOT NULL,
				emailit_id varchar(64) NOT NULL DEFAULT '',
				attempts smallint(5) unsigned NOT NULL DEFAULT 0,
				reason varchar(32) NOT NULL DEFAULT '',
				last_error text NULL,
				message longtext NULL,
				next_attempt_at datetime NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY status_next (status,next_attempt_at),
				KEY created_at (created_at)
			) {$charset};"
		);
		update_option( 'emailit_smtp_db_version', self::DB_VERSION, true );
	}

	/**
	 * Install the table when it's missing or outdated.
	 *
	 * @return void
	 */
	public static function maybe_install() {
		if ( get_option( 'emailit_smtp_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Current time for the database (UTC).
	 *
	 * @param int $offset Seconds to add.
	 * @return string
	 */
	private static function time( $offset = 0 ) {
		return gmdate( 'Y-m-d H:i:s', time() + (int) $offset );
	}

	/**
	 * Text the database accepts: invalid UTF-8 replaced.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function utf8( $text ) {
		$text = (string) $text;
		if ( '' === $text || preg_match( '//u', $text ) ) {
			return $text;
		}
		return function_exists( 'mb_scrub' ) ? mb_scrub( $text, 'UTF-8' ) : (string) wp_check_invalid_utf8( $text, true );
	}

	/**
	 * Put an email in the queue.
	 *
	 * @param Message $message  The email.
	 * @param string  $reason   Why it's queued: throttled, daily_limit, rate, connection, auth, temporary...
	 * @param int     $delay    Seconds until the first attempt.
	 * @param string  $error    Last error, if any.
	 * @param int     $attempts Attempts so far.
	 * @return int Row ID, 0 on failure.
	 */
	public static function enqueue( Message $message, $reason, $delay = 0, $error = '', $attempts = 0 ) {
		global $wpdb;
		$paused = Throttle::paused_until();
		$at     = max( time() + (int) $delay, $paused );
		$ok     = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
			self::table(),
			array(
				'status'          => 'queued',
				'recipients'      => self::utf8( $message->to_display() ),
				'subject'         => self::utf8( isset( $message->data['subject'] ) ? (string) $message->data['subject'] : '' ),
				'attempts'        => (int) $attempts,
				'reason'          => substr( (string) $reason, 0, 32 ),
				'last_error'      => (string) $error,
				'message'         => $message->to_json(),
				'next_attempt_at' => gmdate( 'Y-m-d H:i:s', $at ),
				'created_at'      => self::time(),
				'updated_at'      => self::time(),
			)
		);
		if ( ! $ok ) {
			$message->delete_files();
			return 0;
		}
		self::schedule();
		/**
		 * Fires when an email is queued.
		 *
		 * @param int     $id      Row ID.
		 * @param Message $message The email.
		 * @param string  $reason  Why it was queued.
		 */
		do_action( 'emailit_smtp_queued', (int) $wpdb->insert_id, $message, $reason );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Log a sent email (when the log is on).
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $mailer     Mailer with the email.
	 * @param string                         $emailit_id Emailit email ID.
	 * @param array<int, string>|null        $only       Only these recipients.
	 * @return void
	 */
	public static function log_sent( $mailer, $emailit_id, $only = null ) {
		if ( ! Settings::get( 'log' ) ) {
			return;
		}
		self::log_row( 'sent', $mailer, $emailit_id, '', $only );
	}

	/**
	 * Log an email that failed for good (when the log is on).
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $mailer Mailer with the email.
	 * @param string                         $error  Error message.
	 * @param array<int, string>|null        $only   Only these recipients.
	 * @return void
	 */
	public static function log_failed( $mailer, $error, $only = null ) {
		if ( ! Settings::get( 'log' ) ) {
			return;
		}
		self::log_row( 'failed', $mailer, '', $error, $only );
	}

	/**
	 * Insert a log row without a stored message.
	 *
	 * @param string                         $status     sent or failed.
	 * @param \PHPMailer\PHPMailer\PHPMailer $mailer     Mailer.
	 * @param string                         $emailit_id Emailit email ID.
	 * @param string                         $error      Error.
	 * @param array<int, string>|null        $only       Only these recipients.
	 * @return void
	 */
	private static function log_row( $status, $mailer, $emailit_id, $error, $only ) {
		global $wpdb;
		$recipients = array();
		foreach ( array_merge( $mailer->getToAddresses(), $mailer->getCcAddresses(), $mailer->getBccAddresses() ) as $address ) {
			if ( null === $only || in_array( strtolower( $address[0] ), $only, true ) ) {
				$recipients[] = $address[0];
			}
		}
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
			self::table(),
			array(
				'status'     => $status,
				'recipients' => self::utf8( implode( ', ', $recipients ) ),
				'subject'    => self::utf8( (string) $mailer->Subject ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
				'emailit_id' => (string) $emailit_id,
				'attempts'   => 1,
				'last_error' => (string) $error,
				'created_at' => self::time(),
				'updated_at' => self::time(),
			)
		);
	}

	/**
	 * Make sure the queue runner is scheduled, and nudge WP-Cron at the end of this request.
	 *
	 * @return void
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time(), self::SCHEDULE, self::CRON_HOOK );
		}
		static $nudged = false;
		if ( ! $nudged && ! wp_doing_cron() ) {
			$nudged = true;
			add_action( 'shutdown', array( __CLASS__, 'nudge' ) );
		}
	}

	/**
	 * Start WP-Cron in the background so the queue doesn't wait for the next visitor.
	 *
	 * @return void
	 */
	public static function nudge() {
		if ( ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) || ! function_exists( 'spawn_cron' ) ) {
			return;
		}
		spawn_cron();
	}

	/**
	 * Take the runner lock. Expired locks (a run that died) are taken over.
	 *
	 * @param int $ttl Seconds the lock is valid.
	 * @return bool
	 */
	private static function lock( $ttl ) {
		global $wpdb;
		$now = time();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An atomic lock needs direct queries.
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK, (string) ( $now + $ttl ) ) );
		if ( $inserted ) {
			return true;
		}
		$taken = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d", (string) ( $now + $ttl ), self::LOCK, $now ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (bool) $taken;
	}

	/**
	 * Release the runner lock.
	 *
	 * @return void
	 */
	private static function unlock() {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::LOCK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock row, see lock().
	}

	/**
	 * Send due emails for up to about 20 seconds.
	 *
	 * @return void
	 */
	public static function run() {
		global $wpdb;
		if ( ! Settings::is_configured() || ! Plugin::is_active_mailer() ) {
			return;
		}
		/**
		 * Filters how long one queue run may send, in seconds.
		 *
		 * @param int $seconds Seconds. Default 20.
		 */
		$budget = max( 5, (int) apply_filters( 'emailit_smtp_run_seconds', 20 ) );
		if ( ! self::lock( $budget + 60 ) ) {
			return;
		}

		$table    = esc_sql( $wpdb->prefix . 'emailit_smtp_emails' );
		$deadline = microtime( true ) + $budget;
		$mailer   = Plugin::new_mailer();

		$mailer->emailit_direct = true;
		$mailer->SMTPKeepAlive  = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.

		// Rows a crashed run left in "sending" go back to the queue.
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'queued' WHERE status = 'sending' AND updated_at < %s", self::time( -10 * MINUTE_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table.

		try {
			while ( microtime( true ) < $deadline && ! Throttle::paused_until() ) {
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = 'queued' AND next_attempt_at <= %s ORDER BY next_attempt_at ASC, id ASC LIMIT 20", self::time() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table.
				if ( empty( $rows ) ) {
					break;
				}
				foreach ( $rows as $row ) {
					if ( microtime( true ) >= $deadline || Throttle::paused_until() ) {
						break 2;
					}
					self::process( $row, $mailer, $deadline );
				}
			}
		} finally {
			$mailer->smtpClose();
			self::unlock();
		}

		if ( 0 === self::count( 'queued' ) && 0 === self::count( 'sending' ) ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			// Something may have been queued while the schedule was being cleared.
			if ( self::count( 'queued' ) ) {
				self::schedule();
			}
		}
	}

	/**
	 * Send one queued email.
	 *
	 * @param object $row      Table row.
	 * @param Mailer $mailer   Mailer to send with.
	 * @param float  $deadline Microtime the run must end by.
	 * @return void
	 */
	private static function process( $row, $mailer, $deadline ) {
		global $wpdb;
		$table   = esc_sql( $wpdb->prefix . 'emailit_smtp_emails' );
		$message = Message::from_json( (string) $row->message );
		if ( ! $message || empty( $message->recipients() ) ) {
			self::finish( $row, 'failed', __( 'The queued email could not be read.', 'emailit-smtp' ) );
			return;
		}

		$count = count( $message->recipients() );
		if ( ! Throttle::pace( $count, max( 0.0, $deadline - microtime( true ) ) ) ) {
			return;
		}

		$claimed = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$table,
			array(
				'status'     => 'sending',
				'updated_at' => self::time(),
			),
			array(
				'id'     => $row->id,
				'status' => 'queued',
			)
		);
		if ( ! $claimed ) {
			return;
		}

		try {
			$message->apply_to( $mailer );
		} catch ( \Exception $e ) {
			self::finish( $row, 'failed', $e->getMessage(), $message );
			return;
		}

		$delivery = $mailer->deliver();
		if ( $delivery->ok ) {
			Throttle::record_sent( $count, false );
			self::finish( $row, 'sent', '', $message, $delivery->emailit_id );
			/**
			 * Fires when a queued email is sent.
			 *
			 * @param int     $id      Row ID.
			 * @param Message $message The email.
			 */
			do_action( 'emailit_smtp_sent', (int) $row->id, $message );
			return;
		}

		$error = $delivery->error;
		$delay = Throttle::record_error( $error );

		if ( ! empty( $delivery->sent ) ) {
			Throttle::record_sent( count( $delivery->sent ), false );
			$message = self::only( $message, $delivery->failed );
		}

		$counts   = in_array( $error->type, array( Smtp_Error::RATE, Smtp_Error::DAILY ), true ) ? 0 : 1;
		$attempts = (int) $row->attempts + $counts;
		$delays   = self::backoff();

		if ( $error->is_retryable() && $attempts <= count( $delays ) ) {
			$wait = $counts ? max( $delay, (int) $delays[ max( 0, $attempts - 1 ) ] ) : max( 1, $delay );
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
				$table,
				array(
					'status'          => 'queued',
					'attempts'        => $attempts,
					'reason'          => $error->type,
					'last_error'      => $error->message,
					'recipients'      => $message->to_display(),
					'message'         => $message->to_json(),
					'next_attempt_at' => self::time( $wait ),
					'updated_at'      => self::time(),
				),
				array( 'id' => $row->id )
			);
			return;
		}

		self::finish( $row, 'failed', $error->message, $message, '', $attempts );
		/** This action is documented in wp-includes/pluggable.php */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired when a queued email fails for good.
		do_action( 'wp_mail_failed', new \WP_Error( 'wp_mail_failed', $error->message, self::mail_data( $message ) ) );
	}

	/**
	 * Keep only some recipients of a message.
	 *
	 * @param Message            $message    The email.
	 * @param array<int, string> $recipients Lowercase addresses to keep.
	 * @return Message
	 */
	private static function only( Message $message, array $recipients ) {
		foreach ( array( 'to', 'cc', 'bcc' ) as $field ) {
			$list = isset( $message->data[ $field ] ) ? (array) $message->data[ $field ] : array();

			$message->data[ $field ] = array_values(
				array_filter(
					$list,
					static function ( $address ) use ( $recipients ) {
						return in_array( strtolower( $address[0] ), $recipients, true );
					}
				)
			);
		}
		return $message;
	}

	/**
	 * Arguments for the wp_mail_failed action, as wp_mail() passes them.
	 *
	 * @param Message $message The email.
	 * @return array<string, mixed>
	 */
	private static function mail_data( Message $message ) {
		$to = array();
		foreach ( isset( $message->data['to'] ) ? $message->data['to'] : array() as $address ) {
			$to[] = $address[0];
		}
		return array(
			'to'          => $to,
			'subject'     => isset( $message->data['subject'] ) ? $message->data['subject'] : '',
			'message'     => isset( $message->data['body'] ) ? $message->data['body'] : '',
			'headers'     => array(),
			'attachments' => array(),
		);
	}

	/**
	 * Mark a row sent or failed. A sent email's content is dropped; a failed one
	 * keeps it so it can be retried from the Emails screen until it's deleted.
	 *
	 * @param object       $row        Table row.
	 * @param string       $status     sent or failed.
	 * @param string       $error      Error.
	 * @param Message|null $message    The email.
	 * @param string       $emailit_id Emailit email ID.
	 * @param int|null     $attempts   Attempts.
	 * @return void
	 */
	private static function finish( $row, $status, $error, $message = null, $emailit_id = '', $attempts = null ) {
		global $wpdb;
		if ( $message && 'sent' === $status ) {
			$message->delete_files();
		}
		if ( 'sent' === $status && ! Settings::get( 'log' ) ) {
			$wpdb->delete( self::table(), array( 'id' => $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			return;
		}
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			self::table(),
			array(
				'status'          => $status,
				'attempts'        => null === $attempts ? (int) $row->attempts + 1 : (int) $attempts,
				'last_error'      => (string) $error,
				'emailit_id'      => (string) $emailit_id,
				'message'         => 'failed' === $status && $message ? $message->to_json() : null,
				'next_attempt_at' => null,
				'updated_at'      => self::time(),
			),
			array( 'id' => $row->id )
		);
	}

	/**
	 * Number of rows with a status.
	 *
	 * @param string $status Status.
	 * @return int
	 */
	public static function count( $status ) {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'emailit_smtp_emails' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s", $status ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table.
	}

	/**
	 * Rows for the admin screen.
	 *
	 * @param string $status Status filter, or '' for all.
	 * @param int    $limit  Rows per page.
	 * @param int    $offset Offset.
	 * @return array<int, object>
	 */
	public static function rows( $status, $limit = 50, $offset = 0 ) {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'emailit_smtp_emails' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table.
		if ( '' === $status ) {
			return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, status, recipients, subject, emailit_id, attempts, reason, last_error, next_attempt_at, created_at, updated_at, (message IS NOT NULL) AS has_message FROM {$table} ORDER BY id DESC LIMIT %d OFFSET %d", $limit, $offset ) );
		}
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, status, recipients, subject, emailit_id, attempts, reason, last_error, next_attempt_at, created_at, updated_at, (message IS NOT NULL) AS has_message FROM {$table} WHERE status = %s ORDER BY id DESC LIMIT %d OFFSET %d", $status, $limit, $offset ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Send queued or failed emails again as soon as possible.
	 *
	 * @param array<int, int>|null $ids Row IDs, or null for every failed email that still has its content.
	 * @return int Rows changed.
	 */
	public static function retry( $ids = null ) {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'emailit_smtp_emails' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Custom table, placeholders built from the ID count.
		if ( null === $ids ) {
			$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'queued', attempts = 0, next_attempt_at = %s, updated_at = %s WHERE status IN ('queued','failed') AND message IS NOT NULL", self::time(), self::time() ) );
		} else {
			$ids = array_filter( array_map( 'absint', $ids ) );
			if ( empty( $ids ) ) {
				return 0;
			}
			$in      = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'queued', attempts = 0, next_attempt_at = %s, updated_at = %s WHERE id IN ({$in}) AND status IN ('queued','failed') AND message IS NOT NULL", array_merge( array( self::time(), self::time() ), $ids ) ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( $changed ) {
			Throttle::clear_pause();
			self::schedule();
		}
		return (int) $changed;
	}

	/**
	 * Delete rows and their attachment copies.
	 *
	 * @param array<int, int>|string $which Row IDs, or 'failed' / 'sent' for all rows with that status.
	 * @return int Rows deleted.
	 */
	public static function delete( $which ) {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'emailit_smtp_emails' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Custom table, placeholders built from the ID count.
		if ( is_string( $which ) ) {
			$where = $wpdb->prepare( 'status = %s', $which );
		} else {
			$ids = array_filter( array_map( 'absint', (array) $which ) );
			if ( empty( $ids ) ) {
				return 0;
			}
			$where = $wpdb->prepare( 'id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids );
		}
		$stored = $wpdb->get_col( "SELECT message FROM {$table} WHERE {$where} AND ( message LIKE '%\"stored\":%' OR message LIKE '%emailit-smtp-queue%' )" );
		foreach ( $stored as $json ) {
			$message = Message::from_json( (string) $json );
			if ( $message ) {
				$message->delete_files();
			}
		}
		$deleted = $wpdb->query( "DELETE FROM {$table} WHERE {$where}" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		return (int) $deleted;
	}

	/**
	 * Make every queued email due now.
	 *
	 * @return int Rows changed.
	 */
	public static function send_now() {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'emailit_smtp_emails' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table.
		$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET next_attempt_at = %s WHERE status = 'queued'", self::time() ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		Throttle::clear_pause();
		return (int) $changed;
	}

	/**
	 * Daily cleanup: drop log rows older than the retention period.
	 *
	 * @return void
	 */
	public static function cleanup() {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'emailit_smtp_emails' );
		/**
		 * Filters how many days sent and failed emails stay in the log.
		 *
		 * @param int $days Days. Default 14.
		 */
		$days     = max( 1, (int) apply_filters( 'emailit_smtp_log_days', 14 ) );
		$cutoff   = self::time( -$days * DAY_IN_SECONDS );
		$deadline = microtime( true ) + 20;
		do {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE status IN ('sent','failed') AND updated_at < %s LIMIT 1000", $cutoff ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $ids ) {
				self::delete( array_map( 'intval', $ids ) );
			}
			$more = 1000 === count( $ids );
		} while ( $more && microtime( true ) < $deadline );
		Message::remove_legacy_dir();
		if ( self::count( 'queued' ) || self::count( 'sending' ) ) {
			self::schedule();
		}
	}
}
