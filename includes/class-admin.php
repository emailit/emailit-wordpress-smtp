<?php
/**
 * Settings screen.
 *
 * @package EmailitSMTP
 */

namespace Emailit\SMTP;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's properties are CamelCase.

defined( 'ABSPATH' ) || exit;

/**
 * Settings > Emailit SMTP: settings, a test email, and the queue and log.
 */
final class Admin {

	const PAGE = 'emailit-smtp';

	/**
	 * Hook up the admin screens.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_post_emailit_smtp_test', array( __CLASS__, 'handle_test' ) );
		add_action( 'admin_post_emailit_smtp_queue', array( __CLASS__, 'handle_queue_action' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( EMAILIT_SMTP_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * URL of the settings screen.
	 *
	 * @param array<string, string> $args Extra query arguments.
	 * @return string
	 */
	public static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'options-general.php' ) );
	}

	/**
	 * Add the menu item.
	 *
	 * @return void
	 */
	public static function menu() {
		add_options_page(
			__( 'Emailit SMTP', 'emailit-smtp' ),
			__( 'Emailit SMTP', 'emailit-smtp' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Register the option.
	 *
	 * @return void
	 */
	public static function register_settings() {
		register_setting(
			'emailit_smtp',
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( Settings::class, 'sanitize' ),
				'default'           => Settings::defaults(),
			)
		);
	}

	/**
	 * Styles for our screen only.
	 *
	 * @param string $hook Current screen hook.
	 * @return void
	 */
	public static function assets( $hook ) {
		if ( 'settings_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_enqueue_style( 'emailit-smtp-admin', EMAILIT_SMTP_URL . 'assets/admin.css', array( 'dashicons' ), EMAILIT_SMTP_VERSION );
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array<int|string, string> $links Links.
	 * @return array<int|string, string>
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'emailit-smtp' ) . '</a>' );
		return $links;
	}

	/**
	 * Notices about sending problems, on the Dashboard, Plugins and our screen.
	 *
	 * @return void
	 */
	public static function notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins', 'settings_page_' . self::PAGE ), true ) ) {
			return;
		}

		if ( ! Plugin::is_active_mailer() ) {
			self::notice( 'info', __( 'The Emailit plugin is active and sends your email, so Emailit SMTP is idle. You can deactivate Emailit SMTP.', 'emailit-smtp' ) );
			return;
		}

		if ( ! Settings::is_configured() ) {
			if ( 'settings_page_' . self::PAGE !== $screen->id ) {
				/* translators: %s: link to the settings screen. */
				self::notice( 'warning', sprintf( __( 'Emailit SMTP isn\'t sending email yet. %s', 'emailit-smtp' ), '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Add your API key', 'emailit-smtp' ) . '</a>' ), true );
			}
			return;
		}

		$conflicts = Plugin::conflicts();
		if ( $conflicts ) {
			self::notice(
				'warning',
				sprintf(
					/* translators: %s: plugin names. */
					__( '%s also changes how WordPress sends email. Deactivate it so all email goes through Emailit.', 'emailit-smtp' ),
					esc_html( implode( ', ', $conflicts ) )
				)
			);
		}

		$state  = Throttle::state();
		$paused = Throttle::paused_until();
		if ( $paused && 'daily' === $state['pause_reason'] ) {
			self::notice(
				'warning',
				sprintf(
					/* translators: 1: number of emails, 2: time until the limit resets. */
					__( 'Your Emailit workspace reached its daily sending limit. %1$s queued emails will be sent automatically in about %2$s, after the limit resets at 00:00 UTC.', 'emailit-smtp' ),
					'<strong>' . esc_html( number_format_i18n( Queue::count( 'queued' ) ) ) . '</strong>',
					esc_html( human_time_diff( time(), $paused ) )
				)
			);
		} elseif ( 'auth' === $state['pause_reason'] ) {
			self::notice(
				'error',
				sprintf(
					/* translators: %s: link to the settings screen. */
					__( 'Emailit rejected the API key, so emails are being queued. Check the key in %s.', 'emailit-smtp' ),
					'<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Emailit SMTP settings', 'emailit-smtp' ) . '</a>'
				)
			);
		}

		$failed = Queue::count( 'failed' );
		if ( $failed && 'settings_page_' . self::PAGE !== $screen->id ) {
			self::notice(
				'warning',
				sprintf(
					/* translators: 1: number of emails, 2: link to the email log. */
					_n( '%1$s email could not be delivered. %2$s', '%1$s emails could not be delivered. %2$s', $failed, 'emailit-smtp' ),
					esc_html( number_format_i18n( $failed ) ),
					'<a href="' . esc_url(
						self::url(
							array(
								'tab'    => 'emails',
								'status' => 'failed',
							)
						)
					) . '">' . esc_html__( 'See why', 'emailit-smtp' ) . '</a>'
				),
				true
			);
		}
	}

	/**
	 * Print a notice.
	 *
	 * @param string $type        info, warning, error or success.
	 * @param string $html        Message HTML (already escaped).
	 * @param bool   $dismissible Whether it can be dismissed.
	 * @return void
	 */
	private static function notice( $type, $html, $dismissible = false ) {
		printf(
			'<div class="notice notice-%1$s%2$s"><p><strong>%3$s</strong> %4$s</p></div>',
			esc_attr( $type ),
			$dismissible ? ' is-dismissible' : '',
			esc_html__( 'Emailit SMTP:', 'emailit-smtp' ),
			wp_kses_post( $html )
		);
	}

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		Queue::maybe_install();
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'settings'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only.
		$tab = 'emails' === $tab ? 'emails' : 'settings';
		?>
		<div class="wrap emailit-smtp">
			<h1 class="emailit-smtp__title">
				<svg class="emailit-smtp__mark" viewBox="0 0 67.8 53.2" aria-hidden="true" focusable="false"><path fill="#007b5e" fill-rule="evenodd" d="M33.82 26.46c7.45.24 14.34-6.45 32.62-19.58C64.48 2.82 60.31 0 55.52 0H12.12C7.33 0 3.17 2.82 1.2 6.88c18.29 13.12 25.18 19.82 32.62 19.58Z"/><path fill="#15c182" fill-rule="evenodd" d="M18.11 25.91c4.71 3.17 9.84 6.13 15.71 5.99 5.87.13 11-2.82 15.71-5.99 6.14-4.13 12.1-8.78 18.11-13.18v28.39c0 6.66-5.45 12.12-12.12 12.12H12.12C5.46 53.24 0 47.79 0 41.12V12.73c6.02 4.39 11.97 9.05 18.11 13.18Z"/></svg>
				<?php esc_html_e( 'Emailit SMTP', 'emailit-smtp' ); ?>
			</h1>
			<?php self::flash(); ?>
			<nav class="nav-tab-wrapper">
				<a href="<?php echo esc_url( self::url() ); ?>" class="nav-tab <?php echo 'settings' === $tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Settings', 'emailit-smtp' ); ?></a>
				<a href="<?php echo esc_url( self::url( array( 'tab' => 'emails' ) ) ); ?>" class="nav-tab <?php echo 'emails' === $tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Emails', 'emailit-smtp' ); ?>
					<?php
					$waiting = Queue::count( 'queued' ) + Queue::count( 'failed' );
					if ( $waiting ) {
						echo ' <span class="emailit-smtp__count">' . esc_html( number_format_i18n( $waiting ) ) . '</span>';
					}
					?>
				</a>
			</nav>
			<?php
			if ( 'emails' === $tab ) {
				self::render_emails();
			} else {
				self::render_settings();
			}
			?>
		</div>
		<?php
	}

	/**
	 * Show the result of the last test or queue action.
	 *
	 * @return void
	 */
	private static function flash() {
		$key   = 'emailit_smtp_flash_' . get_current_user_id();
		$flash = get_transient( $key );
		if ( ! is_array( $flash ) ) {
			return;
		}
		delete_transient( $key );
		?>
		<div class="notice notice-<?php echo esc_attr( $flash['type'] ); ?> is-dismissible">
			<p><?php echo wp_kses_post( $flash['message'] ); ?></p>
			<?php if ( ! empty( $flash['log'] ) ) : ?>
				<details><summary><?php esc_html_e( 'SMTP conversation', 'emailit-smtp' ); ?></summary><pre class="emailit-smtp__log"><?php echo esc_html( $flash['log'] ); ?></pre></details>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Store a message for the next page load.
	 *
	 * @param string $type    Notice type.
	 * @param string $message Message HTML.
	 * @param string $log     Optional transcript.
	 * @return void
	 */
	private static function set_flash( $type, $message, $log = '' ) {
		set_transient(
			'emailit_smtp_flash_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
				'log'     => $log,
			),
			5 * MINUTE_IN_SECONDS
		);
	}

	/**
	 * The status card.
	 *
	 * @return void
	 */
	private static function render_status() {
		$state     = Throttle::state();
		$paused    = Throttle::paused_until();
		$queued    = Queue::count( 'queued' );
		$failed    = Queue::count( 'failed' );
		$learned   = 'custom' !== Settings::get( 'rate_mode' ) && ! empty( $state['per_second'] );
		$encrypted = Settings::encryption();
		?>
		<div class="emailit-smtp__card emailit-smtp__status">
			<?php if ( ! Settings::is_configured() ) : ?>
				<p class="emailit-smtp__state is-off"><span class="dashicons dashicons-warning" aria-hidden="true"></span> <?php esc_html_e( 'Not sending yet', 'emailit-smtp' ); ?></p>
				<p>
					<?php
					printf(
						/* translators: 1: link to Emailit sign-up, 2: link to the API keys docs. */
						esc_html__( 'Paste an Emailit API key below. No account yet? %1$s. Then add and verify your domain and %2$s.', 'emailit-smtp' ),
						'<a href="https://dash.emailit.com/register" target="_blank" rel="noopener">' . esc_html__( 'Create one for free', 'emailit-smtp' ) . '</a>',
						'<a href="https://emailit.com/docs/developers/api-keys/" target="_blank" rel="noopener">' . esc_html__( 'create an API key', 'emailit-smtp' ) . '</a>'
					);
					?>
				</p>
			<?php elseif ( $paused ) : ?>
				<p class="emailit-smtp__state is-paused"><span class="dashicons dashicons-clock" aria-hidden="true"></span>
					<?php
					/* translators: %s: time until sending resumes. */
					echo esc_html( sprintf( __( 'Paused, resumes in %s', 'emailit-smtp' ), human_time_diff( time(), $paused ) ) );
					?>
				</p>
				<p><?php echo esc_html( self::pause_reason( (string) $state['pause_reason'] ) ); ?></p>
			<?php else : ?>
				<p class="emailit-smtp__state is-on"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> <?php esc_html_e( 'Sending through Emailit', 'emailit-smtp' ); ?></p>
			<?php endif; ?>
			<dl class="emailit-smtp__facts">
				<div><dt><?php esc_html_e( 'Server', 'emailit-smtp' ); ?></dt><dd><code><?php echo esc_html( Settings::host() . ':' . Settings::port() ); ?></code> <?php echo esc_html( 'ssl' === $encrypted ? 'TLS' : ( 'tls' === $encrypted ? 'STARTTLS' : __( 'unencrypted', 'emailit-smtp' ) ) ); ?></dd></div>
				<div><dt><?php esc_html_e( 'Speed', 'emailit-smtp' ); ?></dt><dd>
					<?php
					/* translators: %s: emails per second. */
					echo esc_html( sprintf( __( '%s emails per second', 'emailit-smtp' ), number_format_i18n( Throttle::per_second() ) ) );
					echo ' <span class="description">' . esc_html( 'custom' === Settings::get( 'rate_mode' ) ? __( '(fixed)', 'emailit-smtp' ) : ( $learned ? __( '(learned from Emailit)', 'emailit-smtp' ) : __( '(automatic)', 'emailit-smtp' ) ) ) . '</span>';
					?>
				</dd></div>
				<div><dt><?php esc_html_e( 'Queue', 'emailit-smtp' ); ?></dt><dd>
					<?php
					printf(
						'<a href="%1$s">%2$s</a>, <a href="%3$s">%4$s</a>',
						esc_url(
							self::url(
								array(
									'tab'    => 'emails',
									'status' => 'queued',
								)
							)
						),
						/* translators: %s: number of emails. */
						esc_html( sprintf( _n( '%s waiting', '%s waiting', $queued, 'emailit-smtp' ), number_format_i18n( $queued ) ) ),
						esc_url(
							self::url(
								array(
									'tab'    => 'emails',
									'status' => 'failed',
								)
							)
						),
						/* translators: %s: number of emails. */
						esc_html( sprintf( _n( '%s failed', '%s failed', $failed, 'emailit-smtp' ), number_format_i18n( $failed ) ) )
					);
					?>
				</dd></div>
			</dl>
		</div>
		<?php
	}

	/**
	 * Explain why sending is paused.
	 *
	 * @param string $reason Pause reason.
	 * @return string
	 */
	private static function pause_reason( $reason ) {
		switch ( $reason ) {
			case 'daily':
				return __( 'Your workspace reached its daily sending limit. New emails are queued and sent after the limit resets at 00:00 UTC.', 'emailit-smtp' );
			case 'auth':
				return __( 'Emailit rejected the API key. New emails are queued. Save a valid key to resume.', 'emailit-smtp' );
			case 'connection':
				return __( 'WordPress couldn\'t connect to smtp.emailit.com. New emails are queued and sent when the connection works again. If this persists, try another port.', 'emailit-smtp' );
		}
		return __( 'New emails are queued and sent automatically.', 'emailit-smtp' );
	}

	/**
	 * The settings tab.
	 *
	 * @return void
	 */
	private static function render_settings() {
		$s        = Settings::all();
		$constant = Settings::api_key_constant();
		$key      = Settings::api_key();
		$name     = Settings::OPTION;
		$conflict = Plugin::conflicts();
		?>
		<div class="emailit-smtp__layout">
			<div class="emailit-smtp__main">
				<?php self::render_status(); ?>
				<?php if ( $conflict ) : ?>
					<div class="notice notice-warning inline"><p>
						<?php
						/* translators: %s: plugin names. */
						echo esc_html( sprintf( __( '%s is active too. Only one plugin can send WordPress email; deactivate the others.', 'emailit-smtp' ), implode( ', ', $conflict ) ) );
						?>
					</p></div>
				<?php endif; ?>
				<form method="post" action="options.php" class="emailit-smtp__card">
					<?php settings_fields( 'emailit_smtp' ); ?>
					<h2><?php esc_html_e( 'Connection', 'emailit-smtp' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="emailit-smtp-key"><?php esc_html_e( 'API key', 'emailit-smtp' ); ?></label></th>
							<td>
								<?php if ( $constant ) : ?>
									<code><?php echo esc_html( Settings::mask( $key ) ); ?></code>
									<p class="description">
										<?php
										/* translators: %s: constant name. */
										echo esc_html( sprintf( __( 'Set with %s in wp-config.php.', 'emailit-smtp' ), $constant ) );
										?>
									</p>
								<?php else : ?>
									<input type="password" id="emailit-smtp-key" name="<?php echo esc_attr( $name ); ?>[api_key]" value="<?php echo esc_attr( Settings::mask( $key ) ); ?>" class="regular-text code" autocomplete="off" spellcheck="false" placeholder="secret_…" />
									<?php if ( '' !== $key ) : ?>
										<label class="emailit-smtp__inline"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[api_key_clear]" value="1" /> <?php esc_html_e( 'Remove', 'emailit-smtp' ); ?></label>
									<?php endif; ?>
									<?php if ( Settings::api_key_unreadable() ) : ?>
										<p class="description emailit-smtp__error"><?php esc_html_e( 'The saved key can\'t be read because the site\'s security keys changed. Paste the key again.', 'emailit-smtp' ); ?></p>
									<?php endif; ?>
									<p class="description">
										<?php
										printf(
											/* translators: 1: dashboard path, 2: constant example. */
											esc_html__( 'Your API key is the SMTP password. Create one in Emailit under %1$s; a Sending Only key restricted to your domain is enough. To keep it out of the database, add %2$s to wp-config.php instead.', 'emailit-smtp' ),
											'<strong>' . esc_html__( 'Email API > API Keys', 'emailit-smtp' ) . '</strong>',
											"<code>define( 'EMAILIT_API_KEY', 'secret_…' );</code>"
										);
										?>
									</p>
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="emailit-smtp-port"><?php esc_html_e( 'Port', 'emailit-smtp' ); ?></label></th>
							<td>
								<select id="emailit-smtp-port" name="<?php echo esc_attr( $name ); ?>[port]">
									<?php
									$labels = array(
										587  => __( '587 with STARTTLS (recommended)', 'emailit-smtp' ),
										465  => __( '465 with TLS', 'emailit-smtp' ),
										2525 => __( '2525 with STARTTLS', 'emailit-smtp' ),
										2587 => __( '2587 with STARTTLS', 'emailit-smtp' ),
										25   => __( '25 with STARTTLS', 'emailit-smtp' ),
									);
									foreach ( $labels as $port => $label ) {
										printf( '<option value="%1$d" %2$s>%3$s</option>', (int) $port, selected( (int) $s['port'], $port, false ), esc_html( $label ) );
									}
									?>
								</select>
								<p class="description"><?php esc_html_e( 'If your host blocks 587, try 2525 or 465.', 'emailit-smtp' ); ?></p>
							</td>
						</tr>
					</table>

					<h2><?php esc_html_e( 'Sender', 'emailit-smtp' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="emailit-smtp-from"><?php esc_html_e( 'From email', 'emailit-smtp' ); ?></label></th>
							<td>
								<input type="email" id="emailit-smtp-from" name="<?php echo esc_attr( $name ); ?>[from_email]" value="<?php echo esc_attr( $s['from_email'] ); ?>" class="regular-text" placeholder="hello@example.com" />
								<p class="description"><?php esc_html_e( 'An address on a domain you verified in Emailit.', 'emailit-smtp' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="emailit-smtp-from-name"><?php esc_html_e( 'From name', 'emailit-smtp' ); ?></label></th>
							<td>
								<input type="text" id="emailit-smtp-from-name" name="<?php echo esc_attr( $name ); ?>[from_name]" value="<?php echo esc_attr( $s['from_name'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>" />
								<label class="emailit-smtp__block"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[force_from_name]" value="1" <?php checked( $s['force_from_name'] ); ?> /> <?php esc_html_e( 'Use this name for every email, even when a plugin sets its own', 'emailit-smtp' ); ?></label>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Other From addresses', 'emailit-smtp' ); ?></th>
							<td>
								<fieldset>
									<label class="emailit-smtp__block"><input type="radio" name="<?php echo esc_attr( $name ); ?>[sender_mode]" value="domain" <?php checked( $s['sender_mode'], 'domain' ); ?> /> <?php esc_html_e( 'Replace addresses on other domains (recommended)', 'emailit-smtp' ); ?></label>
									<label class="emailit-smtp__block"><input type="radio" name="<?php echo esc_attr( $name ); ?>[sender_mode]" value="always" <?php checked( $s['sender_mode'], 'always' ); ?> /> <?php esc_html_e( 'Always send from my From email', 'emailit-smtp' ); ?></label>
									<label class="emailit-smtp__block"><input type="radio" name="<?php echo esc_attr( $name ); ?>[sender_mode]" value="never" <?php checked( $s['sender_mode'], 'never' ); ?> /> <?php esc_html_e( 'Keep what plugins set (only replace the WordPress default)', 'emailit-smtp' ); ?></label>
									<p class="description"><?php esc_html_e( 'Emailit only sends from verified domains. When a plugin sends from another domain, for example a contact form using the visitor\'s address, the email goes out from your From email and replies still reach the original address.', 'emailit-smtp' ); ?></p>
								</fieldset>
							</td>
						</tr>
					</table>

					<h2><?php esc_html_e( 'Throttling and retries', 'emailit-smtp' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Sending speed', 'emailit-smtp' ); ?></th>
							<td>
								<fieldset>
									<label class="emailit-smtp__block"><input type="radio" name="<?php echo esc_attr( $name ); ?>[rate_mode]" value="auto" <?php checked( $s['rate_mode'], 'auto' ); ?> /> <?php esc_html_e( 'Automatic: follow my workspace\'s per-second limit (recommended)', 'emailit-smtp' ); ?></label>
									<label class="emailit-smtp__block"><input type="radio" name="<?php echo esc_attr( $name ); ?>[rate_mode]" value="custom" <?php checked( $s['rate_mode'], 'custom' ); ?> />
										<?php
										printf(
											/* translators: %s: number input. */
											esc_html__( 'At most %s emails per second', 'emailit-smtp' ),
											'<input type="number" min="1" max="1000" step="1" class="small-text" name="' . esc_attr( $name ) . '[rate_limit]" value="' . esc_attr( (string) $s['rate_limit'] ) . '" />'
										);
										?>
									</label>
									<p class="description"><?php esc_html_e( 'Bursts are paced to this speed. A page load sends up to 10 emails right away; the rest are queued and sent in the background. When the daily limit is reached, emails wait in the queue until it resets.', 'emailit-smtp' ); ?></p>
								</fieldset>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Retries', 'emailit-smtp' ); ?></th>
							<td>
								<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[retry]" value="1" <?php checked( $s['retry'] ); ?> /> <?php esc_html_e( 'Queue emails that fail for a temporary reason and retry them for up to 30 hours', 'emailit-smtp' ); ?></label>
								<p class="description"><?php esc_html_e( 'Covers connection problems, timeouts, limits and other 4xx replies. Emails Emailit refuses for good, such as from an unverified domain, aren\'t retried.', 'emailit-smtp' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Log', 'emailit-smtp' ); ?></th>
							<td>
								<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[log]" value="1" <?php checked( $s['log'] ); ?> /> <?php esc_html_e( 'List sent emails for 14 days, by recipients and subject only', 'emailit-smtp' ); ?></label>
								<p class="description"><?php esc_html_e( 'Failed emails are listed for 14 days either way. Those that can be retried keep their content until then.', 'emailit-smtp' ); ?></p>
							</td>
						</tr>
					</table>
					<?php submit_button(); ?>
				</form>
			</div>
			<aside class="emailit-smtp__side">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="emailit-smtp__card">
					<h2><?php esc_html_e( 'Send a test email', 'emailit-smtp' ); ?></h2>
					<input type="hidden" name="action" value="emailit_smtp_test" />
					<?php wp_nonce_field( 'emailit_smtp_test' ); ?>
					<p><label for="emailit-smtp-test-to"><?php esc_html_e( 'Send to', 'emailit-smtp' ); ?></label><br />
					<input type="email" id="emailit-smtp-test-to" name="to" value="<?php echo esc_attr( wp_get_current_user()->user_email ); ?>" class="regular-text" required /></p>
					<p class="description"><?php esc_html_e( 'Sent right away, without the queue. Until your workspace has production access, Emailit only delivers to the account emails of workspace members.', 'emailit-smtp' ); ?></p>
					<?php submit_button( __( 'Send test email', 'emailit-smtp' ), 'secondary', 'submit', false, Settings::is_configured() ? array() : array( 'disabled' => 'disabled' ) ); ?>
				</form>
				<div class="emailit-smtp__card">
					<h2><?php esc_html_e( 'Need more?', 'emailit-smtp' ); ?></h2>
					<p><?php esc_html_e( 'The Emailit plugin sends through the Emailit API instead, keeps a full email log with delivery status, and connects WooCommerce and form plugins to your Emailit contacts and automations.', 'emailit-smtp' ); ?></p>
					<p><a href="https://emailit.com/docs/frameworks/wordpress/" target="_blank" rel="noopener"><?php esc_html_e( 'WordPress guide', 'emailit-smtp' ); ?></a> · <a href="https://emailit.com/docs/smtp/troubleshooting/" target="_blank" rel="noopener"><?php esc_html_e( 'SMTP troubleshooting', 'emailit-smtp' ); ?></a></p>
				</div>
			</aside>
		</div>
		<?php
	}

	/**
	 * The emails tab: queue and log.
	 *
	 * @return void
	 */
	private static function render_emails() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Filters and paging only.
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$status   = in_array( $status, array( 'queued', 'failed', 'sent' ), true ) ? $status : '';
		$per_page = 50;
		$rows     = Queue::rows( $status, $per_page + 1, ( $paged - 1 ) * $per_page );
		$has_more = count( $rows ) > $per_page;
		$rows     = array_slice( $rows, 0, $per_page );
		$counts   = array(
			''       => null,
			'queued' => Queue::count( 'queued' ),
			'failed' => Queue::count( 'failed' ),
			'sent'   => Queue::count( 'sent' ),
		);
		$labels   = array(
			''       => __( 'All', 'emailit-smtp' ),
			'queued' => __( 'Queued', 'emailit-smtp' ),
			'failed' => __( 'Failed', 'emailit-smtp' ),
			'sent'   => __( 'Sent', 'emailit-smtp' ),
		);
		?>
		<ul class="subsubsub">
			<?php
			$links = array();
			foreach ( $labels as $key => $label ) {
				$links[] = sprintf(
					'<li><a href="%1$s" class="%2$s">%3$s%4$s</a>',
					esc_url(
						self::url(
							array_filter(
								array(
									'tab'    => 'emails',
									'status' => $key,
								)
							)
						)
					),
					$status === $key ? 'current' : '',
					esc_html( $label ),
					null === $counts[ $key ] ? '' : ' <span class="count">(' . esc_html( number_format_i18n( $counts[ $key ] ) ) . ')</span>'
				);
			}
			echo implode( ' | </li>', $links ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			?>
		</ul>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="emailit-smtp__bulk">
			<input type="hidden" name="action" value="emailit_smtp_queue" />
			<?php wp_nonce_field( 'emailit_smtp_queue' ); ?>
			<?php if ( $counts['queued'] ) : ?>
				<button type="submit" name="do" value="run" class="button"><?php esc_html_e( 'Send queued emails now', 'emailit-smtp' ); ?></button>
			<?php endif; ?>
			<?php if ( $counts['failed'] ) : ?>
				<button type="submit" name="do" value="retry_failed" class="button"><?php esc_html_e( 'Retry failed emails', 'emailit-smtp' ); ?></button>
				<button type="submit" name="do" value="delete_failed" class="button"><?php esc_html_e( 'Delete failed emails', 'emailit-smtp' ); ?></button>
			<?php endif; ?>
			<?php if ( $counts['sent'] ) : ?>
				<button type="submit" name="do" value="delete_sent" class="button"><?php esc_html_e( 'Clear sent log', 'emailit-smtp' ); ?></button>
			<?php endif; ?>
		</form>
		<table class="widefat striped emailit-smtp__table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Date', 'emailit-smtp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'To', 'emailit-smtp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Subject', 'emailit-smtp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'emailit-smtp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Details', 'emailit-smtp' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'emailit-smtp' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $rows ) ) : ?>
					<tr><td colspan="6"><?php esc_html_e( 'No emails here yet.', 'emailit-smtp' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<td><?php echo esc_html( self::date( $row->created_at ) ); ?></td>
						<td class="emailit-smtp__to"><?php echo esc_html( $row->recipients ); ?></td>
						<td><?php echo esc_html( $row->subject ); ?></td>
						<td><?php self::status_badge( $row ); ?></td>
						<td class="emailit-smtp__details">
							<?php if ( '' !== $row->emailit_id ) : ?>
								<code><?php echo esc_html( $row->emailit_id ); ?></code>
							<?php endif; ?>
							<?php if ( '' !== (string) $row->last_error && 'sent' !== $row->status ) : ?>
								<span class="emailit-smtp__error"><?php echo esc_html( $row->last_error ); ?></span>
							<?php endif; ?>
						</td>
						<td class="emailit-smtp__actions">
							<?php if ( in_array( $row->status, array( 'queued', 'failed' ), true ) ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<input type="hidden" name="action" value="emailit_smtp_queue" />
									<input type="hidden" name="id" value="<?php echo esc_attr( (string) $row->id ); ?>" />
									<?php wp_nonce_field( 'emailit_smtp_queue' ); ?>
									<?php if ( ! empty( $row->has_message ) ) : ?>
										<button type="submit" name="do" value="retry" class="button-link"><?php echo esc_html( 'queued' === $row->status ? __( 'Send now', 'emailit-smtp' ) : __( 'Retry', 'emailit-smtp' ) ); ?></button>
									<?php endif; ?>
									<button type="submit" name="do" value="delete" class="button-link button-link-delete"><?php esc_html_e( 'Delete', 'emailit-smtp' ); ?></button>
								</form>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<div class="tablenav bottom">
			<div class="tablenav-pages">
				<?php if ( $paged > 1 ) : ?>
					<a class="button" href="
					<?php
					echo esc_url(
						self::url(
							array_filter(
								array(
									'tab'    => 'emails',
									'status' => $status,
									'paged'  => (string) ( $paged - 1 ),
								)
							)
						)
					);
					?>
											">&lsaquo; <?php esc_html_e( 'Newer', 'emailit-smtp' ); ?></a>
				<?php endif; ?>
				<?php if ( $has_more ) : ?>
					<a class="button" href="
					<?php
					echo esc_url(
						self::url(
							array_filter(
								array(
									'tab'    => 'emails',
									'status' => $status,
									'paged'  => (string) ( $paged + 1 ),
								)
							)
						)
					);
					?>
											"><?php esc_html_e( 'Older', 'emailit-smtp' ); ?> &rsaquo;</a>
				<?php endif; ?>
			</div>
		</div>
		<?php
		if ( ! Settings::get( 'log' ) ) {
			echo '<p class="description">' . esc_html__( 'The log is off, so only queued and failed emails are listed.', 'emailit-smtp' ) . '</p>';
		}
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			echo '<p class="description">' . esc_html__( 'WP-Cron is disabled on this site. Make sure a system cron job runs wp-cron.php every minute, or queued emails wait until you send them from here.', 'emailit-smtp' ) . '</p>';
		}
	}

	/**
	 * Status badge with the reason or next attempt.
	 *
	 * @param object $row Table row.
	 * @return void
	 */
	private static function status_badge( $row ) {
		$labels = array(
			'queued'  => __( 'Queued', 'emailit-smtp' ),
			'sending' => __( 'Sending', 'emailit-smtp' ),
			'sent'    => __( 'Sent', 'emailit-smtp' ),
			'failed'  => __( 'Failed', 'emailit-smtp' ),
		);
		$label  = isset( $labels[ $row->status ] ) ? $labels[ $row->status ] : $row->status;
		echo '<span class="emailit-smtp__badge is-' . esc_attr( $row->status ) . '">' . esc_html( $label ) . '</span>';
		if ( 'queued' === $row->status && $row->next_attempt_at ) {
			$at = strtotime( $row->next_attempt_at . ' UTC' );
			echo '<br /><span class="description">';
			if ( $at > time() ) {
				/* translators: %s: time until the next attempt. */
				echo esc_html( sprintf( __( 'next try in %s', 'emailit-smtp' ), human_time_diff( time(), $at ) ) );
			} else {
				esc_html_e( 'sending shortly', 'emailit-smtp' );
			}
			echo '</span>';
		}
		if ( (int) $row->attempts > 1 ) {
			/* translators: %s: number of attempts. */
			echo '<br /><span class="description">' . esc_html( sprintf( __( '%s attempts', 'emailit-smtp' ), number_format_i18n( (int) $row->attempts ) ) ) . '</span>';
		}
	}

	/**
	 * Format a UTC database date in the site's time zone.
	 *
	 * @param string $mysql_utc Date.
	 * @return string
	 */
	private static function date( $mysql_utc ) {
		$ts = strtotime( $mysql_utc . ' UTC' );
		return $ts ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) : '';
	}

	/**
	 * Send a test email right away and report the SMTP conversation.
	 *
	 * @return void
	 */
	public static function handle_test() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'emailit-smtp' ), 403 );
		}
		check_admin_referer( 'emailit_smtp_test' );
		$to = isset( $_POST['to'] ) ? sanitize_email( wp_unslash( $_POST['to'] ) ) : '';

		if ( ! is_email( $to ) ) {
			self::set_flash( 'error', esc_html__( 'Enter a valid email address.', 'emailit-smtp' ) );
		} elseif ( ! Settings::is_configured() ) {
			self::set_flash( 'error', esc_html__( 'Save your API key first.', 'emailit-smtp' ) );
		} else {
			$result = self::send_test( $to );
			self::set_flash( $result['ok'] ? 'success' : 'error', $result['message'], $result['log'] );
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Send the test email.
	 *
	 * @param string $to Recipient.
	 * @return array{ok: bool, message: string, log: string}
	 */
	public static function send_test( $to ) {
		$mailer = Plugin::new_mailer();
		$log    = array();

		$mailer->emailit_direct = true;
		$mailer->SMTPDebug      = 3;
		$in_auth                = false;
		$in_data                = false;
		$mailer->Debugoutput    = static function ( $line ) use ( &$log, &$in_auth, &$in_data ) {
			$line = rtrim( (string) $line );
			if ( 0 === strpos( $line, 'CLIENT -> SERVER: ' ) ) {
				$command = substr( $line, 18 );
				if ( $in_auth ) {
					// AUTH sends the API key base64 encoded: never show it.
					$log[] = 'CLIENT -> SERVER: [hidden]';
					return;
				}
				if ( preg_match( '/^AUTH\s+(\S+)/i', $command, $m ) ) {
					$in_auth = true;
					$log[]   = 'CLIENT -> SERVER: AUTH ' . strtoupper( $m[1] ) . ' [hidden]';
					return;
				}
				if ( $in_data ) {
					return;
				}
				if ( 0 === stripos( $command, 'DATA' ) ) {
					$in_data = true;
				}
			} elseif ( 0 === strpos( $line, 'SERVER -> CLIENT: ' ) ) {
				$reply = substr( $line, 18 );
				if ( $in_auth && preg_match( '/^[245]\d\d/', $reply ) && 0 !== strpos( $reply, '334' ) ) {
					$in_auth = false;
				}
				if ( $in_data && preg_match( '/^(?:250|[45]\d\d)/', $reply ) ) {
					$in_data = false;
					$log[]   = 'CLIENT -> SERVER: [message]';
				}
			}
			$log[] = $line;
		};

		$from      = (string) Settings::get( 'from_email' );
		$from_name = (string) Settings::get( 'from_name' );
		try {
			$mailer->setFrom( is_email( $from ) ? $from : get_option( 'admin_email' ), '' !== $from_name ? $from_name : get_bloginfo( 'name' ), false );
			$mailer->addAddress( $to );
			$mailer->CharSet = 'UTF-8';
			$mailer->Subject = sprintf(
				/* translators: %s: site name. */
				__( 'Emailit SMTP test from %s', 'emailit-smtp' ),
				wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
			);
			$mailer->isHTML( true );
			$mailer->Body    = '<p>' . esc_html__( 'This test email was sent by the Emailit SMTP plugin. WordPress can now send email through Emailit.', 'emailit-smtp' ) . '</p><p style="color:#5f6b66">' . esc_html( home_url() ) . '</p>';
			$mailer->AltBody = __( 'This test email was sent by the Emailit SMTP plugin. WordPress can now send email through Emailit.', 'emailit-smtp' );
			Plugin::apply_sender_rules( $mailer );
		} catch ( \Exception $e ) {
			return array(
				'ok'      => false,
				'message' => esc_html( $e->getMessage() ),
				'log'     => '',
			);
		}

		$delivery = $mailer->deliver();
		if ( $delivery->ok ) {
			Throttle::record_sent( 1 );
			Queue::log_sent( $mailer, $delivery->emailit_id );
			$message = sprintf(
				/* translators: %s: recipient. */
				esc_html__( 'Test email sent to %s.', 'emailit-smtp' ),
				'<strong>' . esc_html( $to ) . '</strong>'
			);
			if ( '' !== $delivery->emailit_id ) {
				/* translators: %s: Emailit email ID. */
				$message .= ' ' . sprintf( esc_html__( 'Emailit ID: %s', 'emailit-smtp' ), '<code>' . esc_html( $delivery->emailit_id ) . '</code>' );
			}
			return array(
				'ok'      => true,
				'message' => $message,
				'log'     => '',
			);
		}

		Throttle::record_error( $delivery->error );
		return array(
			'ok'      => false,
			'message' => esc_html__( 'The test email wasn\'t sent:', 'emailit-smtp' ) . ' ' . esc_html( $delivery->error->message ) . ' ' . self::hint( $delivery->error ),
			'log'     => implode( "\n", $log ),
		);
	}

	/**
	 * A hint for common failures.
	 *
	 * @param Smtp_Error $error Error.
	 * @return string HTML.
	 */
	private static function hint( Smtp_Error $error ) {
		$text = $error->message;
		if ( Smtp_Error::AUTH === $error->type ) {
			return esc_html__( 'Check that the API key is complete and still exists in Emailit.', 'emailit-smtp' );
		}
		if ( Smtp_Error::CONNECTION === $error->type ) {
			return esc_html__( 'Your host may block this port. Try 2525 or 465.', 'emailit-smtp' );
		}
		if ( false !== stripos( $text, 'not verified' ) || 530 === $error->code ) {
			return esc_html__( 'Use a From email on a domain you verified in Emailit.', 'emailit-smtp' );
		}
		if ( false !== stripos( $text, 'Unverified workspace' ) ) {
			return esc_html__( 'Your workspace doesn\'t have production access yet, so you can only send to workspace members.', 'emailit-smtp' );
		}
		return '';
	}

	/**
	 * Queue actions: retry, delete, send now.
	 *
	 * @return void
	 */
	public static function handle_queue_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'emailit-smtp' ), 403 );
		}
		check_admin_referer( 'emailit_smtp_queue' );
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;

		switch ( $do ) {
			case 'retry':
				Queue::retry( array( $id ) );
				Queue::run();
				self::set_flash( 'success', esc_html__( 'The email was sent again. Check its status below.', 'emailit-smtp' ) );
				break;
			case 'delete':
				Queue::delete( array( $id ) );
				self::set_flash( 'success', esc_html__( 'Email deleted.', 'emailit-smtp' ) );
				break;
			case 'run':
				Queue::send_now();
				Queue::run();
				/* translators: %s: number of emails. */
				self::set_flash( 'success', esc_html( sprintf( __( 'Queue processed. %s emails are still waiting.', 'emailit-smtp' ), number_format_i18n( Queue::count( 'queued' ) ) ) ) );
				break;
			case 'retry_failed':
				$count = Queue::retry( null );
				Queue::run();
				/* translators: %s: number of emails. */
				self::set_flash( 'success', esc_html( sprintf( _n( '%s email sent again.', '%s emails sent again.', $count, 'emailit-smtp' ), number_format_i18n( $count ) ) ) );
				break;
			case 'delete_failed':
				Queue::delete( 'failed' );
				self::set_flash( 'success', esc_html__( 'Failed emails deleted.', 'emailit-smtp' ) );
				break;
			case 'delete_sent':
				Queue::delete( 'sent' );
				self::set_flash( 'success', esc_html__( 'Sent log cleared.', 'emailit-smtp' ) );
				break;
		}
		wp_safe_redirect( self::url( array( 'tab' => 'emails' ) ) );
		exit;
	}
}
