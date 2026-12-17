<?php
/**
 * Castos Request Authenticator class.
 *
 * @package SeriouslySimplePodcasting
 * @since 3.18.1
 */

namespace SeriouslySimplePodcasting\Rest;

/**
 * Verifies the action-bound HMAC signature that Castos sends with its REST requests.
 *
 * @package SeriouslySimplePodcasting
 * @since 3.18.1
 */
class Castos_Request_Authenticator {

	/**
	 * The last request that passed Castos authentication.
	 *
	 * The nonce is single-use, so later checks on the same request read this instead.
	 *
	 * @since 3.17.1
	 * @since 3.18.1 Moved from Episodes_Rest_Controller::$castos_authenticated_request.
	 *
	 * @var \WP_REST_Request|null
	 */
	private static $authenticated_request;

	/**
	 * Validates Castos authentication headers.
	 *
	 * Requires the action-bound headers (X-Castos-Signature, X-Castos-Timestamp, X-Castos-Nonce),
	 * verifies the signature against the stored API token over the method/path/body/timestamp/nonce
	 * canonical message, and rejects reused nonces.
	 *
	 * @since 3.14.0
	 * @since 3.18.1 Moved from Episodes_Rest_Controller::validate_castos_authentication().
	 *
	 * @param \WP_REST_Request $request      Full data about the request.
	 * @param array            $request_data Request data to use for signature calculation (typically JSON body or empty array for GET).
	 *
	 * @return bool|\WP_Error True if authentication is valid, WP_Error if invalid (with appropriate error code).
	 */
	public static function validate( $request, $request_data = array() ) {
		if ( null !== self::$authenticated_request && $request === self::$authenticated_request ) {
			return true;
		}

		$signature  = $request->get_header( 'X-Castos-Signature' );
		$timestamp  = $request->get_header( 'X-Castos-Timestamp' );
		$status_401 = array( 'status' => 401 );

		if ( empty( $signature ) || empty( $timestamp ) ) {
			return new \WP_Error( 'missing_signature', 'No signature or timestamp provided.', $status_401 );
		}

		if ( ! ctype_digit( (string) $timestamp ) || abs( time() - (int) $timestamp ) > self::signature_freshness() ) {
			return new \WP_Error( 'invalid_timestamp', 'Invalid timestamp provided.', $status_401 );
		}

		$stored_key = ssp_get_option( 'podmotor_account_api_token' );

		if ( empty( $stored_key ) ) {
			return new \WP_Error( 'no_api_key', 'Request signature invalid.', $status_401 );
		}

		$nonce = $request->get_header( 'X-Castos-Nonce' );

		// Require the action-bound nonce. Castos sends it for every authenticated request to
		// SSP >= 3.16.2, so a missing nonce is never a legitimate request to this version.
		if ( empty( $nonce ) ) {
			return new \WP_Error( 'missing_nonce', 'Request signature invalid.', $status_401 );
		}

		$expected_signature = self::action_bound_signature( $request, $request_data, $timestamp, $nonce, $stored_key );

		if ( ! hash_equals( $expected_signature, $signature ) ) {
			return new \WP_Error( 'invalid_signature', 'Request signature invalid.', $status_401 );
		}

		// Reject nonce reuse within the freshness window. Checked after signature verification so
		// the nonce store can only ever hold values an attacker could not have forged.
		if ( self::is_nonce_used( $nonce, (int) $timestamp ) ) {
			return new \WP_Error( 'replayed_nonce', 'Request signature invalid.', $status_401 );
		}

		self::$authenticated_request = $request;

		return true;
	}

	/**
	 * Checks whether a GET request carries valid Castos authentication.
	 *
	 * Safe to call repeatedly for the same request, e.g. from REST field callbacks.
	 *
	 * @since 3.17.1
	 * @since 3.18.1 Moved from Episodes_Rest_Controller::is_castos_authenticated().
	 *
	 * @param \WP_REST_Request $request Full data about the request.
	 *
	 * @return bool
	 */
	public static function is_authenticated( $request ) {
		return true === self::validate( $request, array() );
	}

	/**
	 * Records a verified nonce and reports whether it was already seen.
	 *
	 * Only valid (signature-verified) nonces reach this point, so the store
	 * cannot be flooded with forged values. The record lasts until the signed timestamp
	 * leaves the freshness window, after which the timestamp check rejects the request
	 * anyway. Counting from the timestamp rather than from now keeps a request signed
	 * by a clock that runs ahead from being replayed after the record expires.
	 *
	 * The first claim is atomic via wp_cache_add(), which fails if the key already
	 * exists — closing the read-then-write race between concurrent replays on sites
	 * with a persistent object cache. A transient provides the durable record (and
	 * the store itself on sites without a persistent object cache, where wp_cache_add
	 * is per-request only; there the residual replay is of the *same* request, which
	 * the action binding already renders idempotent).
	 *
	 * @since 3.16.3
	 * @since 3.18.1 Moved from Episodes_Rest_Controller::is_nonce_used().
	 *
	 * @param string $nonce     Per-request nonce header value.
	 * @param int    $timestamp Signed request timestamp.
	 *
	 * @return bool True if the nonce was already used (replay), false on first use.
	 */
	private static function is_nonce_used( $nonce, $timestamp ) {
		$key = 'ssp_castos_nonce_' . md5( $nonce );
		$ttl = max( 1, $timestamp + self::signature_freshness() - time() + 1 );

		if ( ! wp_cache_add( $key, 1, 'ssp_castos_nonce', $ttl ) ) {
			return true;
		}

		if ( false !== get_transient( $key ) ) {
			return true;
		}

		set_transient( $key, 1, $ttl );

		return false;
	}

	/**
	 * Returns the freshness window (in seconds) for Castos request timestamps and nonces.
	 *
	 * 5 minutes, per the Castos signer team's recommendation (no shorter than ~5 min) to
	 * tolerate WordPress host clock skew. Replay is handled by the one-time nonce, so this
	 * is a secondary guard rather than the primary defense.
	 *
	 * @since 3.16.3
	 * @since 3.18.1 Moved from Episodes_Rest_Controller::signature_freshness().
	 *
	 * @return int
	 */
	private static function signature_freshness() {
		return 5 * MINUTE_IN_SECONDS;
	}

	/**
	 * Builds the expected HMAC for the action-bound signature scheme.
	 *
	 * Binds the signature to the HTTP method, full request path (including the
	 * REST prefix and any sub-directory), URL query, body, timestamp and per-request
	 * nonce, matching the Castos client signer. The canonical message is
	 * METHOD\nPATH\ncanonical_query\njson_body\ntimestamp\nnonce.
	 *
	 * PATH is reconstructed as the canonical `{home path}/{rest-prefix}{route}`
	 * the Castos signer builds (it always signs the literal `/wp-json/` path),
	 * rather than the raw request URI or `rest_url()`. This matches regardless of
	 * the site's permalink structure, sub-directory install, or a reverse-proxy
	 * path prefix.
	 *
	 * @since 3.16.3
	 * @since 3.18.1 Moved from Episodes_Rest_Controller::action_bound_signature().
	 *
	 * @param \WP_REST_Request $request      Full data about the request.
	 * @param array            $request_data Request body used for signing.
	 * @param string           $timestamp    Request timestamp header value.
	 * @param string           $nonce        Per-request nonce header value.
	 * @param string           $stored_key   Shared API token used as the HMAC secret.
	 *
	 * @return string Hex-encoded HMAC-SHA256 signature.
	 */
	private static function action_bound_signature( $request, $request_data, $timestamp, $nonce, $stored_key ) {
		$home_path = rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		$path      = $home_path . '/' . trim( rest_get_url_prefix(), '/' ) . $request->get_route();

		$message = implode(
			"\n",
			array(
				strtoupper( $request->get_method() ),
				$path,
				self::canonical_query( $request->get_query_params() ),
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Must match the Castos signer byte for byte.
				json_encode( $request_data ),
				$timestamp,
				$nonce,
			)
		);

		return hash_hmac( 'sha256', $message, $stored_key );
	}

	/**
	 * Canonicalizes the URL query so signer and verifier hash byte-for-byte identical bytes:
	 * keys sorted, RFC3986 encoding (space as %20, not '+'), empty query collapses to ''.
	 * Mirrors App\Services\SSP\SspRequestSigner::canonicalQuery() in the Castos backend.
	 *
	 * Every received query param is bound — including Castos's `castos-nonce` cache-buster.
	 * Any param an attacker adds or alters on a signed GET therefore changes the signed
	 * message and fails verification: the query is authenticated, never trusted from the
	 * URL alone. Only flat params are signed (Castos never sends bracket/array notation).
	 *
	 * @since 3.16.3
	 * @since 3.18.1 Moved from Episodes_Rest_Controller::canonical_query().
	 *
	 * @param array $query Query parameters as received (WP_REST_Request::get_query_params()).
	 *
	 * @return string
	 */
	private static function canonical_query( $query ) {
		if ( empty( $query ) ) {
			return '';
		}

		ksort( $query );

		return http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
	}
}
