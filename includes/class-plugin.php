<?php
/**
 * Plugin bootstrap.
 *
 * @package EmailitSMTP
 */

namespace Emailit\SMTP;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's properties are CamelCase.

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin into WordPress.
 */
final class Plugin {

	/**
	 * Hook everything up. Runs on plugins_loaded.
	 *
	 * @return void
	 */
	public static function boot() {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- The queue runs every minute while it has emails.
		add_action( Queue::CRON_HOOK, array( Queue::class, 'run' ) );
		add_action( Queue::CLEAN_HOOK, array( Queue::class, 'cleanup' ) );
		add_action( 'init', array( __CLASS__, 'maybe_upgrade' ) );

		if ( self::is_active_mailer() ) {
			// Last, so the email is final when it reaches the mailer.
			add_filter( 'wp_mail', array( __CLASS__, 'install_mailer' ), PHP_INT_MAX );
		}

		Privacy::boot();

		if ( is_admin() ) {
			Admin::boot();
		}
	}

	/**
	 * Whether this plugin sends WordPress email. The Emailit plugin takes over when it's active.
	 *
	 * @return bool
	 */
	public static function is_active_mailer() {
		return ! ( defined( 'EMAILIT_VERSION' ) && class_exists( '\Emailit\WordPress\Settings' ) && \Emailit\WordPress\Settings::is_configured() );
	}

	/**
	 * Add the every-minute schedule.
	 *
	 * @param array<string, array<string, mixed>> $schedules Schedules.
	 * @return array<string, array<string, mixed>>
	 */
	public static function cron_schedules( $schedules ) {
		$schedules[ Queue::SCHEDULE ] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => __( 'Every minute (Emailit SMTP queue)', 'emailit-smtp' ),
		);
		return $schedules;
	}

	/**
	 * Create or update the table after an update, and keep the cleanup scheduled.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		Queue::maybe_install();
		if ( ! wp_next_scheduled( Queue::CLEAN_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', Queue::CLEAN_HOOK );
		}
	}

	/**
	 * Replace the global PHPMailer with ours. Runs on the wp_mail filter, just before wp_mail() checks it.
	 *
	 * @param array<string, mixed> $atts wp_mail() arguments, unchanged.
	 * @return array<string, mixed>
	 */
	public static function install_mailer( $atts ) {
		global $phpmailer;
		if ( ! Settings::is_configured() ) {
			return $atts;
		}
		if ( ! ( $phpmailer instanceof Mailer ) ) {
			$phpmailer = self::new_mailer(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- wp_mail() reuses this instance; replacing it is how the email reaches Emailit.
		}
		return $atts;
	}

	/**
	 * A new Mailer, loading PHPMailer first.
	 *
	 * @return Mailer
	 */
	public static function new_mailer() {
		if ( ! class_exists( '\PHPMailer\PHPMailer\PHPMailer', false ) ) {
			require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
			require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
			require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
		}
		if ( ! class_exists( __NAMESPACE__ . '\Mailer', false ) ) {
			require_once EMAILIT_SMTP_DIR . 'includes/class-mailer.php';
		}
		return new Mailer();
	}

	/**
	 * Apply the From settings to an email that's about to be sent.
	 *
	 * - The WordPress default (wordpress@yoursite) always becomes your From address.
	 * - "domain": addresses on other domains (often a contact form visitor's
	 *   address) are replaced, and the original goes to Reply-To. Emailit only
	 *   sends from verified domains, so this avoids `530` rejections.
	 * - "always": every email uses your From address.
	 * - "never": only the WordPress default is replaced.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $mailer Mailer.
	 * @return void
	 */
	public static function apply_sender_rules( $mailer ) {
		$from_email = (string) Settings::get( 'from_email' );
		$from_name  = (string) Settings::get( 'from_name' );
		if ( '' === $from_email || ! is_email( $from_email ) ) {
			return;
		}

		$current      = strtolower( (string) $mailer->From );
		$is_default   = self::is_default_sender( $current );
		$mode         = (string) Settings::get( 'sender_mode' );
		$other_domain = strtolower( (string) substr( strrchr( $current, '@' ), 1 ) ) !== strtolower( (string) substr( strrchr( $from_email, '@' ), 1 ) );

		$replace = $is_default || 'always' === $mode || ( 'domain' === $mode && $other_domain );
		if ( ! $replace || strtolower( $from_email ) === $current ) {
			if ( '' !== $from_name && ( Settings::get( 'force_from_name' ) || 'WordPress' === $mailer->FromName ) ) {
				$mailer->FromName = $from_name;
			}
			return;
		}

		// Keep replies going to the original sender, e.g. the visitor who filled in a form.
		if ( ! $is_default && '' !== $current && empty( $mailer->getReplyToAddresses() ) ) {
			$mailer->addReplyTo( $mailer->From, $mailer->FromName );
		}

		$name = $mailer->FromName;
		if ( '' !== $from_name && ( $is_default || Settings::get( 'force_from_name' ) || 'WordPress' === $name || '' === $name ) ) {
			$name = $from_name;
		}
		$mailer->setFrom( $from_email, $name, false );
		if ( '' !== $mailer->Sender && strtolower( $mailer->Sender ) !== strtolower( $from_email ) ) {
			$mailer->Sender = '';
		}
	}

	/**
	 * Whether an address is the default WordPress sender (wordpress@ the site's domain).
	 *
	 * @param string $address Address.
	 * @return bool
	 */
	public static function is_default_sender( $address ) {
		if ( '' === $address ) {
			return true;
		}

		// Match wp_mail() on multisite and on sites with a www prefix.
		$host = (string) wp_parse_url( network_home_url(), PHP_URL_HOST );
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}

		return 0 === strcasecmp( $address, 'wordpress@' . $host );
	}

	/**
	 * Other plugins that replace how WordPress sends email.
	 *
	 * @return array<int, string> Plugin names.
	 */
	public static function conflicts() {
		$known  = array(
			'wp-mail-smtp/wp_mail_smtp.php'     => 'WP Mail SMTP',
			'wp-mail-smtp-pro/wp_mail_smtp.php' => 'WP Mail SMTP Pro',
			'fluent-smtp/fluent-smtp.php'       => 'FluentSMTP',
			'post-smtp/postman-smtp.php'        => 'Post SMTP',
			'easy-wp-smtp/easy-wp-smtp.php'     => 'Easy WP SMTP',
			'wp-smtp/wp-smtp.php'               => 'WP SMTP',
			'smtp-mailer/main.php'              => 'SMTP Mailer',
			'gmail-smtp/main.php'               => 'Gmail SMTP',
			'mailgun/mailgun.php'               => 'Mailgun',
			'sendgrid-email-delivery-simplified/wpsendgrid.php' => 'SendGrid',
			'wp-ses/wp-ses.php'                 => 'WP Offload SES',
			'suremails/suremails.php'           => 'SureMail',
		);
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$found = array();
		foreach ( $known as $file => $name ) {
			if ( in_array( $file, $active, true ) ) {
				$found[] = $name;
			}
		}
		return $found;
	}

	/**
	 * Activation: create the table and schedule cleanup.
	 *
	 * @return void
	 */
	public static function activate() {
		Queue::install();
		if ( ! wp_next_scheduled( Queue::CLEAN_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', Queue::CLEAN_HOOK );
		}
		// Emails left in the queue from before a deactivation.
		if ( Queue::count( 'queued' ) || Queue::count( 'sending' ) ) {
			Queue::schedule();
		}
	}

	/**
	 * Deactivation: stop the cron jobs. Queued emails stay until the plugin is deleted.
	 *
	 * @param bool $network_wide Deactivated for the whole network.
	 * @return void
	 */
	public static function deactivate( $network_wide = false ) {
		$sites = $network_wide && is_multisite() ? get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) : array( 0 );
		foreach ( $sites as $site_id ) {
			if ( $site_id ) {
				switch_to_blog( $site_id );
			}
			wp_clear_scheduled_hook( Queue::CRON_HOOK );
			wp_clear_scheduled_hook( Queue::CLEAN_HOOK );
			if ( $site_id ) {
				restore_current_blog();
			}
		}
	}
}
