<?php
/**
 * The one place that talks to the Kothok backend.
 *
 * Only background jobs and admin actions call it, never a page request that
 * the shopper waits on. Every request has a timeout and a JSON body. The
 * ingest token goes in a header, never in a URL, so it stays out of server logs.
 *
 * @package Kothok
 */

defined( 'ABSPATH' ) || exit;

class Kothok_Api {

	const TIMEOUT = 10;
	// For calls made while an administrator waits on the Kothok page: the page
	// must not hang when Kothok is slow. Background jobs keep TIMEOUT.
	const INTERACTIVE_TIMEOUT = 3;
	// After a failed status request, the cached state stays in use this long
	// before the next try. So an outage costs one short wait, not one per page load.
	const RETRY_AFTER_FAILURE = 60;
	// While Kothok refuses the token, how often status() asks again.
	const AUTH_RECHECK = 15 * MINUTE_IN_SECONDS;
	// How long 401s must last before the plugin forgets the connection. A Kothok
	// bug or a bad deploy can answer 401 for hours. A revoked token stays
	// revoked. A week tells the two apart and keeps a working connection.
	const AUTH_GRACE = 7 * DAY_IN_SECONDS;

	/**
	 * @return array{code:int, body:mixed, error:string, retry_after:int}
	 */
	public static function request( $method, $path, $body = null, array $headers = array(), $authenticated = true, $timeout = self::TIMEOUT ) {
		$headers = array_merge(
			array(
				'Accept'                  => 'application/json',
				'X-Kothok-Plugin-Version' => KOTHOK_VERSION,
			),
			$headers
		);
		if ( $authenticated ) {
			$connection = Kothok_Options::connection();
			if ( '' === $connection['ingest_token'] ) {
				return array( 'code' => 0, 'body' => null, 'error' => 'not_connected', 'retry_after' => 0 );
			}
			$headers['X-Ingest-Token'] = $connection['ingest_token'];
		}
		$args = array(
			'method'      => $method,
			'timeout'     => (int) $timeout,
			'headers'     => $headers,
			'redirection' => 0,
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( untrailingslashit( KOTHOK_API_BASE ) . $path, $args );
		if ( is_wp_error( $response ) ) {
			return array( 'code' => 0, 'body' => null, 'error' => $response->get_error_message(), 'retry_after' => 0 );
		}
		$code    = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		$error   = '';
		if ( $code >= 400 ) {
			$detail = is_array( $decoded ) && isset( $decoded['detail'] ) ? $decoded['detail'] : '';
			if ( is_array( $detail ) ) {
				$detail = isset( $detail['message'] ) ? $detail['message'] : wp_json_encode( $detail );
			}
			$error = $detail ? (string) $detail : 'HTTP ' . $code;
		}
		if ( $authenticated && 401 === $code ) {
			self::unauthorized( $decoded, $error );
		} elseif ( $authenticated && $code >= 200 && $code < 300 ) {
			Kothok_Options::auth_recovered();
		}
		return array(
			'code'        => $code,
			'body'        => $decoded,
			'error'       => $error,
			'retry_after' => (int) wp_remote_retrieve_header( $response, 'retry-after' ),
		);
	}

	/**
	 * Kothok refused the token.
	 *
	 * The plugin does not forget the token at once. forget_connection()
	 * deletes the token, and a 401 from a Kothok bug would then cost the
	 * merchant a reconnect for nothing. Instead, jobs stop (Kothok_Jobs::allowed),
	 * the admin shows a banner and status() asks again every AUTH_RECHECK.
	 * The first success puts everything back. Only AUTH_GRACE of failures
	 * forgets the token. It never forgets the public key of the widget, so the
	 * chat stays up. Kothok does not send "connection_revoked" today. A
	 * disconnect in its dashboard clears the token, and a "revoked" answer
	 * would tell any caller that a connection exists. The check stays for a
	 * backend that may add it.
	 */
	private static function unauthorized( $body, $error ) {
		if ( ! Kothok_Options::is_connected() ) {
			return; // The site disconnected while this request was out. Nothing to mark.
		}
		$now     = time();
		$failing = Kothok_Options::auth_failing();
		$since   = $failing ? (int) $failing['since'] : $now;
		if ( self::revoked( $body ) || $now - $since > self::AUTH_GRACE ) {
			Kothok_Options::forget_connection( true );
			Kothok_Options::record_error( __( 'Kothok no longer accepts this site\'s connection. Connect again to resume syncing. The chat widget keeps working.', 'kothok' ) );
			return;
		}
		$message = $failing ? $failing['message'] : sprintf(
			/* translators: %s: error from Kothok */
			__( 'Kothok refused this site\'s connection (%s). Syncing is paused and is retried every 15 minutes; reconnect if it does not recover. The chat widget keeps working.', 'kothok' ),
			$error
		);
		if ( ! $failing ) {
			Kothok_Options::record_error( $message );
		}
		Kothok_Options::save_auth_failing(
			array(
				'since'   => $since,
				'checked' => $now,
				'message' => $message,
			)
		);
	}

	/** Kothok says the connection was revoked on purpose, at the top level or in FastAPI's detail. */
	private static function revoked( $body ) {
		if ( ! is_array( $body ) ) {
			return false;
		}
		$detail = isset( $body['detail'] ) && is_array( $body['detail'] ) ? $body['detail'] : array();
		return ( isset( $body['code'] ) && 'connection_revoked' === $body['code'] )
			|| ( isset( $detail['code'] ) && 'connection_revoked' === $detail['code'] );
	}

	/** Kothok refused the token. Jobs keep their work and wait (see unauthorized()). */
	public static function rejected( array $result ) {
		return 401 === $result['code'];
	}

	public static function ok( array $result ) {
		return $result['code'] >= 200 && $result['code'] < 300;
	}

	/** A failure to try again later: the network, a 5xx or a rate limit. A 4xx means that the plugin sent bad data. */
	public static function retryable( array $result ) {
		return 0 === $result['code'] || 429 === $result['code'] || $result['code'] >= 500;
	}

	public static function status( $timeout = self::TIMEOUT ) {
		$failing = Kothok_Options::auth_failing();
		if ( $failing && time() - (int) $failing['checked'] < self::AUTH_RECHECK ) {
			// Kothok refused a recent request. Without this return, every job,
			// admin page and order lookup would ask again on each run.
			return array( 'code' => 401, 'body' => null, 'error' => $failing['message'], 'retry_after' => 0 );
		}
		$result = self::request( 'GET', '/integrations/wordpress/v1/status', null, array(), true, $timeout );
		if ( self::retryable( $result ) ) {
			// Keep the last known state with a mark, and wait before the next request.
			$before = (array) get_option( Kothok_Options::STATUS, array() );
			$retry  = time() - max( 0, Kothok_Jobs::STATUS_TTL - self::RETRY_AFTER_FAILURE );
			update_option( Kothok_Options::STATUS, array_merge( $before, array( 'fetched_at' => $retry, 'unreachable' => true ) ), false );
		}
		if ( self::ok( $result ) && is_array( $result['body'] ) ) {
			$before = (array) get_option( Kothok_Options::STATUS, array() );
			update_option( Kothok_Options::STATUS, array_merge( $result['body'], array( 'fetched_at' => time(), 'unreachable' => false ) ), false );
			if ( isset( $result['body']['widget'] ) ) {
				Kothok_Options::sync_widget_look( $result['body']['widget'] );
			}
			// Kothok switched on a feature after the last request. Send the data
			// for it once now. Do not wait for the next edit or the next night.
			if ( ! empty( $result['body']['sync_enabled'] ) && empty( $before['sync_enabled'] ) ) {
				Kothok_Jobs::enqueue( Kothok_Full_Sync::HOOK_START );
			}
			if ( ! empty( $result['body']['content_push_enabled'] ) && empty( $before['content_push_enabled'] ) ) {
				Kothok_Jobs::enqueue( Kothok_Content::HOOK_FULL );
			}
		}
		$failing = Kothok_Options::auth_failing();
		if ( $failing && ! self::rejected( $result ) && ! self::ok( $result ) ) {
			// Kothok is unreachable while it refuses the token. Still wait
			// AUTH_RECHECK, so an outage does not add a timeout to every job.
			$failing['checked'] = time();
			Kothok_Options::save_auth_failing( $failing );
		}
		return $result;
	}

	public static function push_products( array $products, $idempotency_key, $session_id = '' ) {
		$headers = array( 'Idempotency-Key' => $idempotency_key );
		if ( $session_id ) {
			$headers['X-Sync-Session'] = $session_id;
		}
		return self::request( 'POST', '/stores/push/batches', array( 'products' => $products ), $headers );
	}

	public static function push_content( array $items, $idempotency_key ) {
		return self::request(
			'POST',
			'/integrations/wordpress/v1/content',
			array( 'items' => $items ),
			array( 'Idempotency-Key' => $idempotency_key )
		);
	}

	public static function start_session() {
		return self::request( 'POST', '/stores/push/sessions', new stdClass() );
	}

	public static function manifest( $session_id, array $items ) {
		return self::request( 'POST', '/stores/push/sessions/' . rawurlencode( $session_id ) . '/manifest', array( 'items' => $items ) );
	}

	public static function finish_session( $session_id ) {
		return self::request( 'POST', '/stores/push/sessions/' . rawurlencode( $session_id ) . '/finish', new stdClass() );
	}

	/**
	 * Give up a session that this site cannot finish. Then Kothok lets the next
	 * session start now, not after its 6-hour expiry. 204 on success. A backend
	 * older than this route answers 404, and the callers ignore it.
	 */
	public static function abort_session( $session_id ) {
		return self::request( 'POST', '/stores/push/sessions/' . rawurlencode( $session_id ) . '/abort', new stdClass() );
	}

	/**
	 * Switch selling in chat on or off at Kothok. Kothok pings the site's
	 * orders/ping route before it answers, so the call uses the full TIMEOUT.
	 *
	 * @return array{code:int, body:mixed, error:string, retry_after:int} body: {enabled, status, last_error}
	 */
	public static function selling( $enabled, $customer_emails ) {
		return self::request(
			'POST',
			'/integrations/wordpress/v1/selling',
			array(
				'enabled'         => (bool) $enabled,
				'capabilities'    => Kothok_Selling::CAPABILITIES,
				'customer_emails' => (bool) $customer_emails,
			)
		);
	}

	public static function disconnect() {
		return self::request( 'POST', '/integrations/wordpress/v1/disconnect', new stdClass() );
	}

	public static function redeem( array $body ) {
		return self::request( 'POST', '/integrations/wordpress/v1/redeem', $body, array(), false );
	}

	public static function verify( $challenge_id ) {
		return self::request( 'POST', '/integrations/wordpress/v1/verify', array( 'challenge_id' => $challenge_id ), array(), false );
	}

	public static function signup( array $body ) {
		return self::request( 'POST', '/integrations/wordpress/v1/signup', $body, array(), false );
	}

	public static function signup_verify( $challenge_id ) {
		return self::request( 'POST', '/integrations/wordpress/v1/signup/verify', array( 'challenge_id' => $challenge_id ), array(), false );
	}

	/** A one-time link into the Kothok dashboard, on one page. */
	public static function handoff( $to ) {
		return self::request( 'POST', '/integrations/wordpress/v1/handoff', array( 'to' => $to ) );
	}

	public static function billing( $timeout = self::TIMEOUT ) {
		return self::request( 'GET', '/integrations/wordpress/v1/billing', null, array(), true, $timeout );
	}

	public static function checkout( array $body ) {
		return self::request( 'POST', '/integrations/wordpress/v1/billing/checkout', $body );
	}

	public static function portal() {
		return self::request( 'POST', '/integrations/wordpress/v1/billing/portal', new stdClass() );
	}
}
