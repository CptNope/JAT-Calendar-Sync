<?php
/**
 * Public REST endpoints used by the booking widget.
 *
 * GET  /wp-json/jatcs/v1/availability?from=Y-m-d&to=Y-m-d
 * POST /wp-json/jatcs/v1/bookings
 *
 * @package JATCalendarSync
 */

defined( 'ABSPATH' ) || exit;

/**
 * REST controller.
 */
final class JATCS_Rest {

	const NS = 'jatcs/v1';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Register a route under the current namespace and the one used before the rename
	 * (aab/v1), so Stripe webhooks and booking pages cached before the switch keep working.
	 *
	 * @param string $ns   Namespace (self::NS).
	 * @param string $path      Route.
	 * @param array  $args      Route arguments.
	 */
	private static function route( $ns, $path, array $args ) {
		register_rest_route( $ns, $path, $args );
		register_rest_route( 'aab/v1', $path, $args );
	}

	/**
	 * Register routes.
	 */
	public static function routes() {
		self::reschedule_route();
		self::route(
			self::NS,
			'/stripe',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'stripe_webhook' ),
				// Authenticated by Stripe's signature, checked in the callback.
				'permission_callback' => '__return_true',
			)
		);
		self::route(
			self::NS,
			'/availability',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'availability' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'from'    => array(
						'type'     => 'string',
						'required' => true,
					),
					'to'      => array(
						'type'     => 'string',
						'required' => true,
					),
					'type'    => array(
						'type'    => 'string',
						'default' => '',
					),
					'booking' => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'token'   => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
		self::route(
			self::NS,
			'/bookings',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'book' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'start'   => array(
						'type'     => 'integer',
						'required' => true,
					),
					'name'    => array(
						'type'     => 'string',
						'required' => true,
					),
					'email'   => array(
						'type'     => 'string',
						'required' => true,
					),
					'notes'   => array(
						'type'    => 'string',
						'default' => '',
					),
					'phone'   => array(
						'type'    => 'string',
						'default' => '',
					),
					'type'    => array(
						'type'    => 'string',
						'default' => '',
					),
					'answers' => array(
						'type'    => 'object',
						'default' => array(),
					),
					'consent' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'website' => array(
						'type'    => 'string',
						'default' => '',
					),
					'elapsed' => array(
						'type'    => 'integer',
						'default' => 0,
					),
				),
			)
		);
	}

	/**
	 * Register the reschedule route (called from routes()).
	 */
	private static function reschedule_route() {
		self::route(
			self::NS,
			'/bookings/(?P<id>\d+)/reschedule',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'reschedule' ),
				// The emailed token authenticates the visitor; it's checked in the callback.
				'permission_callback' => '__return_true',
				'args'                => array(
					'start' => array(
						'type'     => 'integer',
						'required' => true,
					),
					'token' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * The appointment type a request asks for (an active one, or the first active one).
	 *
	 * @param string $id Requested type ID.
	 * @return array|WP_Error
	 */
	private static function requested_type( $id ) {
		$id = sanitize_key( (string) $id );
		if ( '' === $id ) {
			$type = JATCS_Types::first();
		} else {
			$type = JATCS_Types::get( $id );
			$type = $type && $type['active'] && ( ! JATCS_Payments::is_paid( $type ) || JATCS_Payments::ready() ) ? $type : null;
		}
		return $type ? $type : new WP_Error( 'jatcs_bad_type', __( 'That appointment type isn’t available. Reload the page and pick another.', 'jat-calendar-sync' ), array( 'status' => 404 ) );
	}

	/**
	 * A booking the request may change, checked against its emailed token.
	 *
	 * @param int    $id    Booking ID.
	 * @param string $token Token.
	 * @return array|WP_Error
	 */
	private static function owned_booking( $id, $token ) {
		$booking = JATCS_Bookings::get( (int) $id );
		if ( ! $booking || ! JATCS_Bookings::verify_token( (int) $id, (string) $token ) ) {
			return new WP_Error( 'jatcs_bad_link', __( 'This link is no longer valid. Reply to your confirmation email and we’ll sort it out.', 'jat-calendar-sync' ), array( 'status' => 403 ) );
		}
		return $booking;
	}

	/**
	 * Stripe webhook: confirms paid bookings and releases expired holds.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function stripe_webhook( WP_REST_Request $request ) {
		$payload = (string) $request->get_body();
		if ( ! JATCS_Stripe::verify_signature( $payload, (string) $request->get_header( 'stripe_signature' ) ) ) {
			return new WP_Error( 'jatcs_bad_signature', 'Invalid signature', array( 'status' => 400 ) );
		}
		$event = json_decode( $payload, true );
		if ( ! is_array( $event ) ) {
			return new WP_Error( 'jatcs_bad_payload', 'Invalid payload', array( 'status' => 400 ) );
		}
		return rest_ensure_response( array( 'result' => JATCS_Payments::handle_event( $event ) ) );
	}

	/**
	 * Move a booking to a new time.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function reschedule( WP_REST_Request $request ) {
		if ( self::rate_limited( 'move', 10, HOUR_IN_SECONDS, true ) ) {
			return new WP_Error( 'jatcs_rate', __( 'Too many attempts. Wait a few minutes and try again.', 'jat-calendar-sync' ), array( 'status' => 429 ) );
		}
		$booking = self::owned_booking( (int) $request['id'], (string) $request['token'] );
		if ( is_wp_error( $booking ) ) {
			return $booking;
		}
		JATCS_Hosts::enter( JATCS_Hosts::of_booking( $booking ) );
		if ( ! JATCS_Calendars::ready() ) {
			return self::unavailable();
		}
		$moved = JATCS_Bookings::reschedule( $booking['id'], (int) $request['start'] );
		if ( is_wp_error( $moved ) ) {
			$code = $moved->get_error_code();
			if ( in_array( $code, array( 'jatcs_slot_taken', 'jatcs_google_failed', 'jatcs_too_late', 'jatcs_same_time', 'jatcs_not_confirmed', 'jatcs_too_many_moves' ), true ) ) {
				return $moved;
			}
			return self::unavailable();
		}
		return rest_ensure_response(
			array(
				'start' => $moved['start'],
				'end'   => $moved['end'],
				'meet'  => $moved['meet_link'],
			)
		);
	}

	/**
	 * Unavailable error shared by both endpoints.
	 *
	 * @return WP_Error
	 */
	private static function unavailable() {
		return new WP_Error( 'jatcs_unavailable', __( 'Online booking is unavailable right now. Please get in touch another way.', 'jat-calendar-sync' ), array( 'status' => 503 ) );
	}

	/**
	 * Open slots for a date range.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function availability( WP_REST_Request $request ) {
		$from = (string) $request['from'];
		$to   = (string) $request['to'];
		if ( ! JATCS_Availability::is_valid_date( $from ) || ! JATCS_Availability::is_valid_date( $to ) || $to < $from ) {
			return new WP_Error( 'jatcs_bad_range', __( 'Invalid date range.', 'jat-calendar-sync' ), array( 'status' => 400 ) );
		}
		$span = ( strtotime( $to ) - strtotime( $from ) ) / DAY_IN_SECONDS;
		if ( $span > 42 ) {
			return new WP_Error( 'jatcs_bad_range', __( 'Ask for at most six weeks at a time.', 'jat-calendar-sync' ), array( 'status' => 400 ) );
		}
		if ( self::rate_limited( 'avail', 300, HOUR_IN_SECONDS ) ) {
			return new WP_Error( 'jatcs_rate', __( 'Too many requests. Wait a few minutes and try again.', 'jat-calendar-sync' ), array( 'status' => 429 ) );
		}
		$exclude = null;
		if ( (int) $request['booking'] > 0 ) {
			// Rescheduling: show times as if this booking weren't there, using its own type.
			$exclude = self::owned_booking( (int) $request['booking'], (string) $request['token'] );
			if ( is_wp_error( $exclude ) ) {
				return $exclude;
			}
			$type = JATCS_Bookings::type_of( $exclude );
		} else {
			$type = self::requested_type( (string) $request['type'] );
			if ( is_wp_error( $type ) ) {
				return $type;
			}
		}
		JATCS_Hosts::enter( $exclude ? JATCS_Hosts::of_booking( $exclude ) : JATCS_Hosts::of_type( $type ) );
		if ( ! JATCS_Calendars::ready() ) {
			return self::unavailable();
		}

		$slots = JATCS_Availability::slots( $from, $to, false, $type, $exclude );
		if ( is_wp_error( $slots ) ) {
			return self::unavailable();
		}

		list( $first, $last ) = JATCS_Availability::window();
		$response             = rest_ensure_response(
			array(
				'timezone' => wp_timezone_string(),
				'type'     => $type['id'],
				'duration' => (int) $type['duration'],
				'first'    => $first,
				'last'     => $last,
				'days'     => (object) $slots,
			)
		);
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Create a booking.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function book( WP_REST_Request $request ) {
		// Honeypot field and a minimum time on the form stop most bots without a CAPTCHA.
		// The widget waits until 3 seconds have passed before sending, so a real visitor never sees this.
		if ( '' !== trim( (string) $request['website'] ) || (int) $request['elapsed'] < 3 ) {
			return new WP_Error( 'jatcs_spam', __( 'The booking could not be submitted. Reload the page and try again.', 'jat-calendar-sync' ), array( 'status' => 400 ) );
		}
		if ( self::rate_limited( 'book', 5, HOUR_IN_SECONDS ) || self::rate_limited( 'try', 20, HOUR_IN_SECONDS, true ) ) {
			return new WP_Error( 'jatcs_rate', __( 'Too many bookings from your connection. Try again later or get in touch directly.', 'jat-calendar-sync' ), array( 'status' => 429 ) );
		}

		$name  = sanitize_text_field( (string) $request['name'] );
		$email = sanitize_email( (string) $request['email'] );
		$notes = sanitize_textarea_field( (string) $request['notes'] );
		$phone = sanitize_text_field( (string) $request['phone'] );
		$start = (int) $request['start'];
		$ask   = (string) JATCS_Settings::get( 'phone_field' );
		$type  = self::requested_type( (string) $request['type'] );
		if ( is_wp_error( $type ) ) {
			return $type;
		}
		JATCS_Hosts::enter( JATCS_Hosts::of_type( $type ) );
		if ( empty( $type['notes'] ) ) {
			$notes = '';
		}
		$checked = JATCS_Types::check_answers( $type, $request['answers'] );

		$errors = array();
		if ( '' === $name || mb_strlen( $name ) > 100 ) {
			$errors['name'] = __( 'Enter your name.', 'jat-calendar-sync' );
		}
		if ( ! is_email( $email ) ) {
			$errors['email'] = __( 'Enter a valid email address.', 'jat-calendar-sync' );
		}
		if ( 'off' === $ask ) {
			$phone = '';
		} elseif ( '' === $phone && 'required' === $ask ) {
			$errors['phone'] = __( 'Enter your phone number.', 'jat-calendar-sync' );
		} elseif ( '' !== $phone && ! preg_match( '/^\+?[0-9\s().\-\/]{6,25}(\s*(x|ext\.?)\s*[0-9]{1,6})?$/i', $phone ) ) {
			$errors['phone'] = __( 'Enter a valid phone number.', 'jat-calendar-sync' );
		}
		if ( mb_strlen( $notes ) > 2000 ) {
			$errors['notes'] = __( 'Keep notes under 2,000 characters.', 'jat-calendar-sync' );
		}
		if ( '' !== trim( (string) JATCS_Settings::get( 'consent_text' ) ) && ! $request['consent'] ) {
			$errors['consent'] = __( 'Check the box to continue.', 'jat-calendar-sync' );
		}
		$errors = array_merge( $errors, $checked['errors'] );
		if ( $errors ) {
			return new WP_Error(
				'jatcs_invalid',
				__( 'Check the highlighted fields.', 'jat-calendar-sync' ),
				array(
					'status' => 400,
					'fields' => $errors,
				)
			);
		}
		if ( ! JATCS_Calendars::ready() ) {
			return self::unavailable();
		}

		$max = (int) JATCS_Settings::get( 'max_per_email' );
		if ( $max > 0 && JATCS_Bookings::upcoming_count_for_email( $email ) >= $max ) {
			return new WP_Error(
				'jatcs_too_many',
				sprintf(
					/* translators: %d: number of upcoming appointments allowed */
					_n( 'You already have %d upcoming appointment. Cancel it from your confirmation email or reply to it to change it.', 'You already have %d upcoming appointments. Cancel one from its confirmation email or reply to it to make a change.', $max, 'jat-calendar-sync' ),
					$max
				),
				array( 'status' => 403 )
			);
		}

		$booking = JATCS_Bookings::create(
			$start,
			array(
				'name'    => $name,
				'email'   => $email,
				'notes'   => $notes,
				'phone'   => $phone,
				'answers' => $checked['answers'],
			),
			$type
		);
		if ( is_wp_error( $booking ) ) {
			$data   = $booking->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500;
			if ( 'jatcs_slot_taken' === $booking->get_error_code() ) {
				return $booking;
			}
			if ( in_array( $booking->get_error_code(), array( 'jatcs_payments_failed', 'jatcs_payments_off' ), true ) ) {
				return $booking;
			}
			if ( 'jatcs_google_failed' === $booking->get_error_code() ) {
				return new WP_Error( $booking->get_error_code(), $booking->get_error_message(), array( 'status' => $status ) );
			}
			return self::unavailable();
		}

		self::rate_limited( 'book', 5, HOUR_IN_SECONDS, true );

		if ( ! empty( $booking['checkout_url'] ) ) {
			return rest_ensure_response(
				array(
					'checkout' => $booking['checkout_url'],
					'start'    => $booking['start'],
				)
			);
		}

		return rest_ensure_response(
			array(
				'start'   => $booking['start'],
				'end'     => $booking['end'],
				'meet'    => $booking['meet_link'],
				'type'    => $booking['type'],
				'message' => (string) JATCS_Settings::get( 'confirmation_message' ),
			)
		);
	}

	/**
	 * Cloudflare's published edge ranges (https://www.cloudflare.com/ips/).
	 *
	 * @var string[]
	 */
	const CLOUDFLARE = array(
		'173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
		'108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
		'162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
		'2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
		'2a06:98c0::/29', '2c0f:f248::/32',
	);

	/**
	 * The visitor's IP address.
	 *
	 * Many hosts put a cache or proxy in front of PHP (Cloudways' Varnish, nginx, Cloudflare),
	 * so REMOTE_ADDR can be the proxy's own address and every visitor would share one
	 * rate-limit bucket. A forwarding header is only believed when the connection that
	 * delivered it comes from a proxy we trust, and only the part that proxy added:
	 *
	 * - X-Forwarded-For is read from the right. Each proxy appends the address it saw, so
	 *   hops added by our own private-network proxies are skipped and the first public
	 *   address from the right is the visitor (or the edge in front of them). Entries to
	 *   its left were sent by the visitor and can be anything.
	 * - CF-Connecting-IP is used only when that address is one of Cloudflare's edges, so
	 *   a visitor who reaches the server directly cannot name their own address.
	 * - X-Real-IP is not used: some proxies pass a visitor's copy through untouched.
	 *
	 * When JAT Site Shield is active, its IP detection (and its Trusted proxies setting)
	 * is used instead, so both plugins agree on who the visitor is.
	 *
	 * @return string
	 */
	public static function client_ip() {
		static $cached = null;
		if ( null !== $cached ) {
			return $cached;
		}
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? self::clean_ip( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) ) : '';
		$ip     = $remote;

		// Site Shield's answer is used when it names a public address. If it still sees a
		// local proxy (its IP source left at the default behind nginx or Varnish), fall
		// through so visitors don't all share the proxy's rate-limit bucket.
		$shield = '';
		if ( class_exists( '\JATSiteShield\Request' ) && is_callable( array( '\JATSiteShield\Request', 'ip' ) ) ) {
			$shield = self::clean_ip( (string) \JATSiteShield\Request::ip() );
			$shield = ( '' !== $shield && ! self::is_trusted_proxy( $shield ) ) ? $shield : '';
		}
		if ( '' !== $shield ) {
			$ip = $shield;
		} elseif ( '' !== $remote ) {
			$edge = $remote;
			if ( self::is_trusted_proxy( $remote ) && ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
				$hops = array_reverse( array_map( 'trim', explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) ) ) );
				foreach ( $hops as $hop ) {
					$hop = self::clean_ip( $hop );
					if ( '' === $hop ) {
						break; // Garbage in the chain: stop rather than skip past it.
					}
					$edge = $hop;
					if ( ! self::is_trusted_proxy( $hop ) ) {
						break;
					}
				}
			}
			$ip = $edge;
			if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) && self::is_cloudflare( $edge ) ) {
				$cf = self::clean_ip( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) );
				if ( '' !== $cf ) {
					$ip = $cf;
				}
			}
		}

		/**
		 * Filter the client IP used for rate limiting.
		 *
		 * @param string $ip     Detected client IP.
		 * @param string $remote The raw REMOTE_ADDR.
		 */
		$cached = (string) apply_filters( 'jatcs_client_ip', $ip, $remote );
		return $cached;
	}

	/**
	 * A valid IP address, or ''.
	 *
	 * @param string $raw Candidate.
	 * @return string
	 */
	private static function clean_ip( $raw ) {
		$raw = trim( (string) $raw );
		return filter_var( $raw, FILTER_VALIDATE_IP ) ? $raw : '';
	}

	/**
	 * Whether an address is a proxy whose forwarding header we believe: loopback or
	 * private network (nginx or Varnish on the same server), or a listed range.
	 *
	 * @param string $ip Address.
	 * @return bool
	 */
	private static function is_trusted_proxy( $ip ) {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return true;
		}
		/**
		 * Extra proxy addresses or CIDR ranges to trust, such as a load balancer
		 * with a public address. JATCS_TRUSTED_PROXIES in wp-config.php (comma- or
		 * space-separated) is added to this list.
		 *
		 * @param string[] $ranges IPs or CIDR ranges.
		 */
		$ranges = defined( 'JATCS_TRUSTED_PROXIES' ) ? preg_split( '/[\s,]+/', (string) JATCS_TRUSTED_PROXIES ) : array();
		foreach ( (array) apply_filters( 'jatcs_trusted_proxies', array_filter( $ranges ) ) as $range ) {
			if ( self::ip_in_range( $ip, (string) $range ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether an address belongs to Cloudflare's edge network.
	 *
	 * @param string $ip Address.
	 * @return bool
	 */
	private static function is_cloudflare( $ip ) {
		/**
		 * Filters Cloudflare's IP ranges, in case they change before the plugin is updated.
		 *
		 * @param string[] $ranges CIDR ranges.
		 */
		foreach ( (array) apply_filters( 'jatcs_cloudflare_ranges', self::CLOUDFLARE ) as $range ) {
			if ( self::ip_in_range( $ip, (string) $range ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether an IP falls inside an IP or CIDR range.
	 *
	 * @param string $ip    IP to test.
	 * @param string $range IP or CIDR.
	 * @return bool
	 */
	private static function ip_in_range( $ip, $range ) {
		$range = trim( $range );
		if ( '' === $range ) {
			return false;
		}
		if ( false === strpos( $range, '/' ) ) {
			return @inet_pton( $ip ) === @inet_pton( $range ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		list( $net, $bits ) = explode( '/', $range, 2 );
		$ip_bin  = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$net_bin = @inet_pton( $net ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $ip_bin || false === $net_bin || strlen( $ip_bin ) !== strlen( $net_bin ) || ! ctype_digit( $bits ) ) {
			return false;
		}
		$bits  = min( (int) $bits, 8 * strlen( $ip_bin ) );
		$bytes = intdiv( $bits, 8 );
		if ( substr( $ip_bin, 0, $bytes ) !== substr( $net_bin, 0, $bytes ) ) {
			return false;
		}
		$rem = $bits % 8;
		if ( 0 === $rem ) {
			return true;
		}
		$mask = chr( ( 0xff << ( 8 - $rem ) ) & 0xff );
		return ( $ip_bin[ $bytes ] & $mask ) === ( $net_bin[ $bytes ] & $mask );
	}

	/**
	 * Simple per-IP rate limiter.
	 *
	 * @param string $bucket Bucket name.
	 * @param int    $limit  Max hits per window.
	 * @param int    $window Window in seconds.
	 * @param bool   $hit    Record a hit (otherwise only checks, except for read buckets which always count).
	 * @return bool True when over the limit.
	 */
	private static function rate_limited( $bucket, $limit, $window, $hit = false ) {
		$ip  = self::client_ip();
		$key = 'jatcs_rl_' . $bucket . '_' . substr( hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) ), 0, 20 );
		// Fixed window: the count and when its window ends are stored together, so later hits
		// don't keep extending the window (a steady trickle would otherwise never reset).
		$data = get_transient( $key );
		$now  = time();
		if ( ! is_array( $data ) || empty( $data['until'] ) || (int) $data['until'] <= $now ) {
			$data = array(
				'count' => 0,
				'until' => $now + (int) $window,
			);
		}
		if ( (int) $data['count'] >= $limit ) {
			return true;
		}
		if ( $hit || 'avail' === $bucket ) {
			++$data['count'];
			set_transient( $key, $data, max( 1, (int) $data['until'] - $now ) );
		}
		return false;
	}
}
