<?php
/**
 * A queued email.
 *
 * @package EmailitSMTP
 */

namespace Emailit\SMTP;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's properties are CamelCase.

defined( 'ABSPATH' ) || exit;

/**
 * Captures a fully built email from PHPMailer so it can be sent later.
 *
 * WordPress builds the email from wp_mail()'s arguments and from filters such
 * as wp_mail_from and wp_mail_content_type. Plugins often add those filters
 * only for the moment they call wp_mail() (WooCommerce does), so the queue
 * keeps the finished result, not the arguments. Attachment files are kept,
 * because plugins often delete them right after wp_mail() returns: their
 * content is stored base64 encoded, under a random name ending in .b64, in
 * uploads/emailit-smtp/, so a stored file can never run as code.
 */
final class Message {

	/**
	 * Serializable data.
	 *
	 * @var array<string, mixed>
	 */
	public $data = array();

	/**
	 * Capture the email a PHPMailer instance is about to send.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $mailer     Mailer.
	 * @param array<int, string>|null        $recipients Only these addresses (lowercase), or null for all.
	 * @return self
	 */
	public static function capture( $mailer, $recipients = null ) {
		$keep = static function ( array $addresses ) use ( $recipients ) {
			$out = array();
			foreach ( $addresses as $address ) {
				if ( null === $recipients || in_array( strtolower( $address[0] ), $recipients, true ) ) {
					$out[] = array( (string) $address[0], (string) $address[1] );
				}
			}
			return $out;
		};

		$headers = array();
		foreach ( $mailer->getCustomHeaders() as $header ) {
			$headers[] = array( (string) $header[0], (string) $header[1] );
		}

		$message       = new self();
		$message->data = array(
			'from'         => (string) $mailer->From,
			'from_name'    => (string) $mailer->FromName,
			'sender'       => (string) $mailer->Sender,
			'to'           => $keep( $mailer->getToAddresses() ),
			'cc'           => $keep( $mailer->getCcAddresses() ),
			'bcc'          => $keep( $mailer->getBccAddresses() ),
			'reply_to'     => array_values( array_map( 'array_values', $mailer->getReplyToAddresses() ) ),
			'subject'      => (string) $mailer->Subject,
			'body'         => (string) $mailer->Body,
			'alt_body'     => (string) $mailer->AltBody,
			'content_type' => (string) $mailer->ContentType,
			'charset'      => (string) $mailer->CharSet,
			'encoding'     => (string) $mailer->Encoding,
			'headers'      => $headers,
			'attachments'  => self::capture_attachments( $mailer->getAttachments() ),
		);
		return $message;
	}

	/**
	 * Keep attachments until the email is sent.
	 *
	 * @param array<int, array<int, mixed>> $attachments PHPMailer attachments.
	 * @return array<int, array<string, mixed>>
	 */
	private static function capture_attachments( array $attachments ) {
		$out = array();
		foreach ( $attachments as $attachment ) {
			// PHPMailer: 0 path or content, 1 filename, 2 name, 3 encoding, 4 type, 5 is string, 6 disposition, 7 cid.
			$item = array(
				'name'        => (string) $attachment[2],
				'encoding'    => (string) $attachment[3],
				'type'        => (string) $attachment[4],
				'disposition' => (string) $attachment[6],
				'cid'         => (string) $attachment[7],
			);
			if ( ! empty( $attachment[5] ) ) {
				$item['content'] = base64_encode( (string) $attachment[0] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary attachment stored in JSON.
			} else {
				$stored = self::store( (string) $attachment[0] );
				if ( '' === $stored ) {
					continue;
				}
				$item['stored'] = $stored;
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * Store a file's content base64 encoded, under a random name, in the plugin's folder.
	 *
	 * @param string $path Source file.
	 * @return string The stored file's name, or '' if it couldn't be stored.
	 */
	private static function store( $path ) {
		$dir = self::storage_dir();
		if ( '' === $dir || '' === $path || ! is_readable( $path ) ) {
			return '';
		}
		$raw = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local attachment file.
		if ( false === $raw ) {
			return '';
		}
		$name = wp_generate_password( 32, false ) . '.b64';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encoded, so the stored file is never executable.
		return false !== file_put_contents( $dir . '/' . $name, base64_encode( $raw ) ) ? $name : '';
	}

	/**
	 * A stored attachment's content.
	 *
	 * @param string $name Stored file name.
	 * @return string|null Null when it's gone.
	 */
	private static function stored_content( $name ) {
		$file = self::stored_path( $name );
		if ( '' === $file || ! is_readable( $file ) ) {
			return null;
		}
		$raw = base64_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Attachments are stored base64 encoded.
		return false === $raw ? null : $raw;
	}

	/**
	 * The full path of a stored attachment.
	 *
	 * @param string $name Stored file name.
	 * @return string '' when the name isn't one the plugin gives.
	 */
	private static function stored_path( $name ) {
		$dir = self::storage_dir();
		return '' !== $dir && preg_match( '/^[A-Za-z0-9]{32}\.b64$/', $name ) ? $dir . '/' . $name : '';
	}

	/**
	 * The folder where version 2.0 and older copied attachments.
	 *
	 * @return string
	 */
	public static function legacy_dir() {
		$uploads = wp_upload_dir( null, false );
		return empty( $uploads['error'] ) ? trailingslashit( $uploads['basedir'] ) . 'emailit-smtp-queue' : '';
	}

	/**
	 * Remove the folder version 2.0 and older used, once nothing in it is waiting to be sent.
	 *
	 * @return void
	 */
	public static function remove_legacy_dir() {
		$dir = self::legacy_dir();
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}
		if ( array_diff( (array) scandir( $dir ), array( '.', '..', '.htaccess', 'index.php' ) ) ) {
			return;
		}
		wp_delete_file( $dir . '/.htaccess' );
		wp_delete_file( $dir . '/index.php' );
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Empty folder the plugin created.
	}

	/**
	 * The plugin's folder in uploads, for stored attachments. It's created with an index file and a
	 * .htaccess that denies web access.
	 *
	 * @return string
	 */
	public static function storage_dir() {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) ) {
			return '';
		}
		$dir = trailingslashit( $uploads['basedir'] ) . 'emailit-smtp';
		if ( ! is_dir( $dir ) ) {
			if ( ! wp_mkdir_p( $dir ) ) {
				return '';
			}
			// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Small static files written once.
			file_put_contents( $dir . '/.htaccess', "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n" );
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
			// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		return $dir;
	}

	/**
	 * Load the email into a PHPMailer instance.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $mailer Mailer.
	 * @return void
	 * @throws \PHPMailer\PHPMailer\Exception When an address or attachment is invalid.
	 */
	public function apply_to( $mailer ) {
		$d = wp_parse_args(
			$this->data,
			array(
				'from'         => '',
				'from_name'    => '',
				'sender'       => '',
				'to'           => array(),
				'cc'           => array(),
				'bcc'          => array(),
				'reply_to'     => array(),
				'subject'      => '',
				'body'         => '',
				'alt_body'     => '',
				'content_type' => 'text/plain',
				'charset'      => 'UTF-8',
				'encoding'     => '8bit',
				'headers'      => array(),
				'attachments'  => array(),
			)
		);

		$mailer->clearAllRecipients();
		$mailer->clearAttachments();
		$mailer->clearCustomHeaders();
		$mailer->clearReplyTos();
		$mailer->Body    = '';
		$mailer->AltBody = '';

		$mailer->setFrom( $d['from'], $d['from_name'], false );
		$mailer->Sender = $d['sender'];
		foreach ( $d['to'] as $address ) {
			$mailer->addAddress( $address[0], $address[1] );
		}
		foreach ( $d['cc'] as $address ) {
			$mailer->addCC( $address[0], $address[1] );
		}
		foreach ( $d['bcc'] as $address ) {
			$mailer->addBCC( $address[0], $address[1] );
		}
		foreach ( $d['reply_to'] as $address ) {
			$mailer->addReplyTo( $address[0], isset( $address[1] ) ? $address[1] : '' );
		}
		$mailer->Subject     = $d['subject'];
		$mailer->Body        = $d['body'];
		$mailer->AltBody     = $d['alt_body'];
		$mailer->ContentType = $d['content_type'];
		$mailer->CharSet     = $d['charset'];
		$mailer->Encoding    = $d['encoding'];
		foreach ( $d['headers'] as $header ) {
			$mailer->addCustomHeader( $header[0], $header[1] );
		}
		foreach ( $d['attachments'] as $a ) {
			$inline = 'inline' === $a['disposition'] && '' !== $a['cid'];
			if ( isset( $a['content'] ) ) {
				$content = (string) base64_decode( $a['content'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary attachment stored in JSON.
				if ( $inline ) {
					$mailer->addStringEmbeddedImage( $content, $a['cid'], $a['name'], $a['encoding'], $a['type'], $a['disposition'] );
				} else {
					$mailer->addStringAttachment( $content, $a['name'], $a['encoding'], $a['type'], $a['disposition'] );
				}
			} elseif ( ! empty( $a['stored'] ) ) {
				$content = self::stored_content( (string) $a['stored'] );
				if ( null === $content ) {
					continue;
				}
				if ( $inline ) {
					$mailer->addStringEmbeddedImage( $content, $a['cid'], $a['name'], $a['encoding'], $a['type'], $a['disposition'] );
				} else {
					$mailer->addStringAttachment( $content, $a['name'], $a['encoding'], $a['type'], $a['disposition'] );
				}
			} elseif ( isset( $a['path'] ) && is_readable( $a['path'] ) ) {
				// A raw copy that version 2.0 or older queued.
				if ( $inline ) {
					$mailer->addEmbeddedImage( $a['path'], $a['cid'], $a['name'], $a['encoding'], $a['type'], $a['disposition'] );
				} else {
					$mailer->addAttachment( $a['path'], $a['name'], $a['encoding'], $a['type'], $a['disposition'] );
				}
			}
		}
	}

	/**
	 * All recipient addresses, lowercase.
	 *
	 * @return array<int, string>
	 */
	public function recipients() {
		$out = array();
		foreach ( array( 'to', 'cc', 'bcc' ) as $field ) {
			if ( ! empty( $this->data[ $field ] ) ) {
				foreach ( $this->data[ $field ] as $address ) {
					$out[] = strtolower( $address[0] );
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * The To addresses for display.
	 *
	 * @return string
	 */
	public function to_display() {
		$list = array();
		foreach ( array( 'to', 'cc', 'bcc' ) as $field ) {
			if ( ! empty( $this->data[ $field ] ) ) {
				foreach ( $this->data[ $field ] as $address ) {
					$list[] = $address[0];
				}
			}
		}
		return implode( ', ', $list );
	}

	/**
	 * Delete the stored attachments.
	 *
	 * @return void
	 */
	public function delete_files() {
		if ( empty( $this->data['attachments'] ) ) {
			return;
		}
		$legacy = self::legacy_dir();
		foreach ( $this->data['attachments'] as $a ) {
			$file = '';
			if ( ! empty( $a['stored'] ) ) {
				$file = self::stored_path( (string) $a['stored'] );
			} elseif ( isset( $a['path'] ) && '' !== $legacy && 0 === strpos( wp_normalize_path( $a['path'] ), trailingslashit( wp_normalize_path( $legacy ) ) ) ) {
				$file = (string) $a['path'];
			}
			if ( '' !== $file && file_exists( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * JSON for storage.
	 *
	 * @return string
	 */
	public function to_json() {
		$data = $this->data;
		// Text in a legacy charset isn't valid JSON: store it base64 encoded.
		foreach ( array( 'subject', 'body', 'alt_body', 'from_name' ) as $field ) {
			if ( isset( $data[ $field ] ) && '' !== $data[ $field ] && ! preg_match( '//u', $data[ $field ] ) ) {
				$data[ $field . '_b64' ] = base64_encode( $data[ $field ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Non-UTF-8 text stored in JSON.
				unset( $data[ $field ] );
			}
		}
		return (string) wp_json_encode( $data, JSON_INVALID_UTF8_SUBSTITUTE );
	}

	/**
	 * Restore from storage.
	 *
	 * @param string $json Stored JSON.
	 * @return self|null
	 */
	public static function from_json( $json ) {
		$data = json_decode( (string) $json, true );
		if ( ! is_array( $data ) ) {
			return null;
		}
		foreach ( array( 'subject', 'body', 'alt_body', 'from_name' ) as $field ) {
			if ( isset( $data[ $field . '_b64' ] ) ) {
				$data[ $field ] = (string) base64_decode( $data[ $field . '_b64' ], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Non-UTF-8 text stored in JSON.
				unset( $data[ $field . '_b64' ] );
			}
		}
		$message       = new self();
		$message->data = $data;
		return $message;
	}
}
