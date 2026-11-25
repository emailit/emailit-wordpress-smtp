<?php
/**
 * Plugin settings.
 *
 * @package EmailitSMTP
 */

namespace Emailit\SMTP;

defined( 'ABSPATH' ) || exit;

/**
 * Reads, sanitizes and stores the plugin settings.
 *
 * Everything lives in one option. The API key can also come from a constant in
 * wp-config.php (EMAILIT_SMTP_API_KEY, or EMAILIT_API_KEY shared with the
 * Emailit plugin), which keeps it out of the database. A key saved from the
 * settings screen is encrypted with a key derived from the site's auth salts.
 */
final class Settings {

	const OPTION   = 'emailit_smtp_settings';
	const HOST     = 'smtp.emailit.com';
	const USERNAME = 'emailit';

	/**
	 * Ports the relay listens on, with their encryption.
	 *
	 * @return array<int, string>
	 */
	public static function ports() {
		return array(
			587  => 'tls',
			465  => 'ssl',
			2525 => 'tls',
			2587 => 'tls',
			25   => 'tls',
		);
	}

	/**
	 * Default values.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults() {
		return array(
			'api_key'         => '',
			'from_email'      => '',
			'from_name'       => '',
			'sender_mode'     => 'domain',
			'force_from_name' => false,
			'port'            => 587,
			'retry'           => true,
			'rate_mode'       => 'auto',
			'rate_limit'      => 2,
			'log'             => true,
		);
	}

	/**
	 * All settings merged with the defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting name.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Name of the constant that holds the API key, if one is defined.
	 *
	 * @return string
	 */
	public static function api_key_constant() {
		foreach ( array( 'EMAILIT_SMTP_API_KEY', 'EMAILIT_API_KEY' ) as $name ) {
			if ( defined( $name ) && '' !== (string) constant( $name ) ) {
				return $name;
			}
		}
		return '';
	}

	/**
	 * The API key used as the SMTP password.
	 *
	 * @return string
	 */
	public static function api_key() {
		$constant = self::api_key_constant();
		if ( '' !== $constant ) {
			return trim( (string) constant( $constant ) );
		}
		return self::decrypt( (string) self::get( 'api_key' ) );
	}

	/**
	 * Whether an API key is stored but can no longer be decrypted (the salts changed).
	 *
	 * @return bool
	 */
	public static function api_key_unreadable() {
		$stored = (string) self::get( 'api_key' );
		return '' === self::api_key_constant() && '' !== $stored && '' === self::decrypt( $stored );
	}

	/**
	 * Whether the plugin has what it needs to send.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		return '' !== self::api_key();
	}

	/**
	 * SMTP host. Overridable for testing with EMAILIT_SMTP_HOST.
	 *
	 * @return string
	 */
	public static function host() {
		$host = defined( 'EMAILIT_SMTP_HOST' ) ? (string) EMAILIT_SMTP_HOST : self::HOST;
		/**
		 * Filters the SMTP host.
		 *
		 * @param string $host Host name.
		 */
		return (string) apply_filters( 'emailit_smtp_host', $host );
	}

	/**
	 * SMTP port.
	 *
	 * @return int
	 */
	public static function port() {
		if ( defined( 'EMAILIT_SMTP_PORT' ) ) {
			return (int) EMAILIT_SMTP_PORT;
		}
		$port = (int) self::get( 'port' );
		return array_key_exists( $port, self::ports() ) ? $port : 587;
	}

	/**
	 * Encryption for the port: 'tls' (STARTTLS), 'ssl' (implicit TLS) or '' (none, testing only).
	 *
	 * @return string
	 */
	public static function encryption() {
		if ( defined( 'EMAILIT_SMTP_ENCRYPTION' ) ) {
			return (string) EMAILIT_SMTP_ENCRYPTION;
		}
		$ports = self::ports();
		$port  = self::port();
		return isset( $ports[ $port ] ) ? $ports[ $port ] : 'tls';
	}

	/**
	 * Sanitize the settings form.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string, mixed>
	 */
	public static function sanitize( $input ) {
		$current = self::all();
		$input   = is_array( $input ) ? $input : array();
		$clean   = $current;

		if ( isset( $input['api_key'] ) ) {
			$key = trim( sanitize_text_field( wp_unslash( $input['api_key'] ) ) );
			if ( ! empty( $input['api_key_clear'] ) ) {
				$clean['api_key'] = '';
			} elseif ( 0 === strpos( $key, 'enc:v1:' ) ) {
				// WordPress sanitizes a new option twice: the second pass gets the encrypted key.
				$clean['api_key'] = $key;
			} elseif ( '' !== $key && false === strpos( $key, '•' ) ) {
				$clean['api_key'] = self::encrypt( $key );
			}
		}

		$clean['from_email'] = isset( $input['from_email'] ) ? sanitize_email( wp_unslash( $input['from_email'] ) ) : '';
		$clean['from_name']  = isset( $input['from_name'] ) ? sanitize_text_field( wp_unslash( $input['from_name'] ) ) : '';

		$mode                 = isset( $input['sender_mode'] ) ? sanitize_key( $input['sender_mode'] ) : 'domain';
		$clean['sender_mode'] = in_array( $mode, array( 'domain', 'always', 'never' ), true ) ? $mode : 'domain';

		$clean['force_from_name'] = ! empty( $input['force_from_name'] );

		$port          = isset( $input['port'] ) ? absint( $input['port'] ) : 587;
		$clean['port'] = array_key_exists( $port, self::ports() ) ? $port : 587;

		$clean['retry'] = ! empty( $input['retry'] );
		$clean['log']   = ! empty( $input['log'] );

		$rate_mode           = isset( $input['rate_mode'] ) ? sanitize_key( $input['rate_mode'] ) : 'auto';
		$clean['rate_mode']  = 'custom' === $rate_mode ? 'custom' : 'auto';
		$rate                = isset( $input['rate_limit'] ) ? absint( $input['rate_limit'] ) : 2;
		$clean['rate_limit'] = max( 1, min( 1000, $rate ) );

		// New credentials or settings: let paused sending try again right away.
		Throttle::clear_pause();

		return $clean;
	}

	/**
	 * Encrypt a secret for storage.
	 *
	 * @param string $plain Plain text.
	 * @return string
	 */
	public static function encrypt( $plain ) {
		if ( '' === $plain || ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return $plain;
		}
		try {
			$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher = sodium_crypto_secretbox( $plain, $nonce, self::secret() );
			return 'enc:v1:' . base64_encode( $nonce . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary ciphertext stored as text.
		} catch ( \Exception $e ) {
			return $plain;
		}
	}

	/**
	 * Decrypt a stored secret. Plain values (saved before encryption was available) pass through.
	 *
	 * @param string $stored Stored value.
	 * @return string
	 */
	public static function decrypt( $stored ) {
		if ( 0 !== strpos( $stored, 'enc:v1:' ) ) {
			return $stored;
		}
		if ( ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
			return '';
		}
		$raw = base64_decode( substr( $stored, 7 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary ciphertext stored as text.
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		try {
			$plain = sodium_crypto_secretbox_open(
				substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				self::secret()
			);
		} catch ( \Exception $e ) {
			return '';
		}
		return false === $plain ? '' : $plain;
	}

	/**
	 * Encryption key derived from the site's auth key and salt.
	 *
	 * @return string
	 */
	private static function secret() {
		return hash( 'sha256', wp_salt( 'auth' ) . '|emailit-smtp', true );
	}

	/**
	 * The API key with everything but its prefix and last four characters hidden.
	 *
	 * @param string $key API key.
	 * @return string
	 */
	public static function mask( $key ) {
		if ( '' === $key ) {
			return '';
		}
		$prefix = 0 === strpos( $key, 'secret_' ) ? 'secret_' : '';
		return $prefix . str_repeat( '•', 12 ) . substr( $key, -4 );
	}
}
