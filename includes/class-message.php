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
 * keeps the finished result, not the arguments. Attachment files are copied,
 * because plugins often delete them right after wp_mail() returns.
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
	 * Copy attachments somewhere they survive until the email is sent.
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
				$copy = self::copy_file( (string) $attachment[0] );
				if ( '' === $copy ) {
					continue;
				}
				$item['path'] = $copy;
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * Copy an attachment into the plugin's private uploads folder.
	 *
	 * @param string $path Source file.
	 * @return string The copy's path, or '' if it couldn't be copied.
	 */
	private static function copy_file( $path ) {
		if ( '' === $path || ! is_readable( $path ) ) {
			return '';
		}
		$dir = self::storage_dir();
		if ( '' === $dir ) {
			return '';
		}
		$target = trailingslashit( $dir ) . wp_generate_password( 20, false ) . '-' . sanitize_file_name( wp_basename( $path ) );
		return copy( $path, $target ) ? $target : '';
	}

	/**
	 * The folder for attachment copies, created with a deny-all .htaccess and an index file.
	 *
	 * @return string
	 */
	public static function storage_dir() {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) ) {
			return '';
		}
		$dir = trailingslashit( $uploads['basedir'] ) . 'emailit-smtp-queue';
		if ( ! is_dir( $dir ) ) {
			if ( ! wp_mkdir_p( $dir ) ) {
				return '';
			}
			// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Small static files written once.
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" );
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
			} elseif ( isset( $a['path'] ) && is_readable( $a['path'] ) ) {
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
	 * Delete the attachment copies.
	 *
	 * @return void
	 */
	public function delete_files() {
		if ( empty( $this->data['attachments'] ) ) {
			return;
		}
		$dir = self::storage_dir();
		foreach ( $this->data['attachments'] as $a ) {
			if ( isset( $a['path'] ) && '' !== $dir && 0 === strpos( $a['path'], $dir ) && file_exists( $a['path'] ) ) {
				wp_delete_file( $a['path'] );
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
