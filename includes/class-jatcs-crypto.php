<?php
/**
 * Encrypts secrets at rest: OAuth client secrets and refresh tokens, CalDAV app passwords,
 * iCal feed links, Stripe keys and the tokens behind emailed manage links.
 *
 * Uses AES-256-GCM. The key comes from JATCS_ENCRYPTION_KEY in wp-config.php when it is
 * defined, which keeps the key out of the database. Otherwise the plugin keeps its own key in
 * the jatcs_secret_key option. That key was first derived from the site's auth salt (so values
 * written by earlier versions still decrypt), and once kept it no longer depends on the salts:
 * changing the salts in wp-config.php, a normal step after cleaning up a hack, no longer
 * disconnects calendars or Stripe.
 *
 * @package JATCalendarSync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Small symmetric-encryption helper.
 */
final class JATCS_Crypto {

	const PREFIX = 'jcs1:';

	/**
	 * Marker of values written by the plugin's earlier name (Anderson Appointment Booking).
	 * They are read with the original key, so a migrated site keeps its connections.
	 */
	const LEGACY_PREFIX = 'aab1:';

	/**
	 * Option that keeps the plugin's own key (hex) when JATCS_ENCRYPTION_KEY isn't defined.
	 */
	const KEY_OPTION = 'jatcs_secret_key';

	/**
	 * Whether real encryption is available on this server.
	 *
	 * @return bool
	 */
	public static function available() {
		return function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true );
	}

	/**
	 * Derive the encryption key.
	 *
	 * @param bool $legacy Key used by the plugin's earlier name.
	 * @return string Raw 32-byte key.
	 */
	private static function key( $legacy = false ) {
		if ( $legacy ) {
			// Exactly what the old plugin used: its own constant, otherwise the auth salt.
			$salt = defined( 'AAB_ENCRYPTION_KEY' ) ? AAB_ENCRYPTION_KEY : wp_salt( 'auth' );
			return hash( 'sha256', 'anderson-appointment-booking|' . $salt, true );
		}
		if ( defined( 'JATCS_ENCRYPTION_KEY' ) ) {
			return hash( 'sha256', 'jat-calendar-sync|' . JATCS_ENCRYPTION_KEY, true );
		}
		static $kept = null;
		if ( null !== $kept ) {
			return $kept;
		}
		$hex = get_option( self::KEY_OPTION );
		if ( ! is_string( $hex ) || ! preg_match( '/^[0-9a-f]{64}$/', $hex ) ) {
			// First run: keep the key earlier versions derived from the auth salt, so every
			// stored token still decrypts, and stop depending on the salt from now on.
			// The derived key is a hash, so the salt itself is not stored.
			$derived = bin2hex( hash( 'sha256', 'jat-calendar-sync|' . wp_salt( 'auth' ), true ) );
			if ( ! add_option( self::KEY_OPTION, $derived, '', false ) ) {
				wp_cache_delete( 'notoptions', 'options' );
				wp_cache_delete( self::KEY_OPTION, 'options' );
			}
			$hex = get_option( self::KEY_OPTION ); // Another request may have stored it first.
			if ( ! is_string( $hex ) || ! preg_match( '/^[0-9a-f]{64}$/', $hex ) ) {
				return hex2bin( $derived ); // Database refused the write: behave as before.
			}
		}
		$kept = hex2bin( $hex );
		return $kept;
	}

	/**
	 * Stored secrets that are set but can no longer be decrypted, for example after the
	 * salts changed on a site that ran a version without its own key, or after
	 * JATCS_ENCRYPTION_KEY was added or changed.
	 *
	 * @return string[] Human-readable names of what needs reconnecting or re-entering.
	 */
	public static function unreadable() {
		if ( ! self::available() ) {
			return array();
		}
		$broken   = array();
		$settings = get_option( 'jatcs_settings', array() );
		$labels   = array(
			'client_secret'         => __( 'Google client secret', 'jat-calendar-sync' ),
			'ms_client_secret'      => __( 'Microsoft client secret', 'jat-calendar-sync' ),
			'stripe_secret'         => __( 'Stripe secret key', 'jat-calendar-sync' ),
			'stripe_webhook_secret' => __( 'Stripe webhook signing secret', 'jat-calendar-sync' ),
		);
		foreach ( $labels as $key => $label ) {
			if ( is_array( $settings ) && ! empty( $settings[ $key ] ) && '' === self::decrypt( (string) $settings[ $key ] ) ) {
				$broken[] = $label;
			}
		}
		$tokens = array(
			'jatcs_google' => __( 'Google Calendar connection', 'jat-calendar-sync' ),
			'jatcs_ms'     => __( 'Outlook connection', 'jat-calendar-sync' ),
		);
		foreach ( array_keys( (array) get_option( 'jatcs_hosts', array() ) ) as $host ) {
			/* translators: %s: person's slug */
			$tokens[ 'jatcs_google__' . sanitize_key( (string) $host ) ] = sprintf( __( 'Google Calendar connection for %s', 'jat-calendar-sync' ), sanitize_key( (string) $host ) );
		}
		foreach ( $tokens as $option => $label ) {
			$data = get_option( $option, array() );
			if ( is_array( $data ) && ! empty( $data['refresh_token'] ) && '' === self::decrypt( (string) $data['refresh_token'] ) ) {
				$broken[] = $label;
			}
		}
		$caldav = get_option( 'jatcs_caldav', array() );
		if ( is_array( $caldav ) && ! empty( $caldav['password'] ) && '' === self::decrypt( (string) $caldav['password'] ) ) {
			$broken[] = __( 'CalDAV app password', 'jat-calendar-sync' );
		}
		return $broken;
	}

	/**
	 * Encrypt a string.
	 *
	 * @param string $plain Plain text.
	 * @return string Encoded cipher text, or '' for empty input.
	 */
	public static function encrypt( $plain ) {
		$plain = (string) $plain;
		if ( '' === $plain ) {
			return '';
		}
		if ( ! self::available() ) {
			// Fallback keeps the plugin usable on hosts without OpenSSL; the admin screen warns about it.
			return 'plain:' . base64_encode( $plain ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		$iv     = random_bytes( 12 );
		$tag    = '';
		$cipher = openssl_encrypt( $plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag );
		if ( false === $cipher ) {
			return '';
		}
		return self::PREFIX . base64_encode( $iv . $tag . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Re-encrypt a value written under the plugin's earlier name with the current key.
	 * Anything else is returned unchanged.
	 *
	 * @param string $encoded Encoded value.
	 * @return string
	 */
	public static function upgrade( $encoded ) {
		$encoded = (string) $encoded;
		if ( 0 !== strpos( $encoded, self::LEGACY_PREFIX ) ) {
			return $encoded;
		}
		$plain = self::decrypt( $encoded );
		return '' !== $plain ? self::encrypt( $plain ) : $encoded;
	}

	/**
	 * Decrypt a string produced by encrypt().
	 *
	 * @param string $encoded Encoded cipher text.
	 * @return string Plain text, or '' if it cannot be decrypted.
	 */
	public static function decrypt( $encoded ) {
		$encoded = (string) $encoded;
		if ( '' === $encoded ) {
			return '';
		}
		if ( 0 === strpos( $encoded, 'plain:' ) ) {
			return (string) base64_decode( substr( $encoded, 6 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		}
		$legacy = 0 === strpos( $encoded, self::LEGACY_PREFIX );
		if ( ( ! $legacy && 0 !== strpos( $encoded, self::PREFIX ) ) || ! self::available() ) {
			return '';
		}
		$raw = base64_decode( substr( $encoded, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) < 29 ) {
			return '';
		}
		$iv     = substr( $raw, 0, 12 );
		$tag    = substr( $raw, 12, 16 );
		$cipher = substr( $raw, 28 );
		$plain  = openssl_decrypt( $cipher, 'aes-256-gcm', self::key( $legacy ), OPENSSL_RAW_DATA, $iv, $tag );
		return false === $plain ? '' : $plain;
	}
}
