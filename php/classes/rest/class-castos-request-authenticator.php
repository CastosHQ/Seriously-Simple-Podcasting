<?php
/**
 * Castos Request Authenticator class.
 *
 * @package SeriouslySimplePodcasting
 * @since 3.18.1
 */

namespace SeriouslySimplePodcasting\Rest;

use SeriouslySimplePodcasting\Helpers\Log_Helper;

/**
 * Verifies the action-bound HMAC signature that Castos sends with its REST requests.
 *
 * @package SeriouslySimplePodcasting
 * @since 3.18.1
 */
class Castos_Request_Authenticator {

	/**
	 * Prefix of the option names that store nonce claims.
	 *
	 * @since 3.18.2
	 */
	const NONCE_CLAIM_PREFIX = 'ssp_castos_nonce_';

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
		if ( ! self::claim_nonce( $nonce, (int) $timestamp ) ) {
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
	 * Claims a verified nonce, so that only one request can use it.
	 *
	 * Only valid (signature-verified) nonces reach this point, so the store
	 * cannot be flooded with forged values. The claim lasts until the signed timestamp
	 * leaves the freshness window, after which the timestamp check rejects the request
	 * anyway. Counting from the timestamp rather than from now keeps a request signed
	 * by a clock that runs ahead from being replayed after the claim expires.
	 *
	 * A nonce that could not be stored is accepted and logged: a database problem
	 * must not block valid Castos requests.
	 *
	 * @since 3.16.3
	 * @since 3.18.1 Moved from Episodes_Rest_Controller::is_nonce_used().
	 * @since 3.18.2 Renamed from is_nonce_used(), returns the opposite value, and stores
	 *               claims atomically in the options table.
	 *
	 * @param string $nonce     Per-request nonce header value.
	 * @param int    $timestamp Signed request timestamp.
	 *
	 * @return bool True if the request may proceed, false if the nonce was already used.
	 */
	private static function claim_nonce( $nonce, $timestamp ) {
		$name     = self::NONCE_CLAIM_PREFIX . hash( 'sha256', $nonce );
		$now      = time();
		$expires  = max( $now, $timestamp + self::signature_freshness() ) + 1;
		$inserted = self::insert_nonce_claim( $name, $expires );
		$stored   = self::count_nonce_claims( $name );

		// Without a count, only an ignored insert suggests that the nonce is already stored.
		if ( null === $stored ) {
			self::log_nonce_storage_failure();
			return 0 !== $inserted;
		}

		// The insert failed, or a damaged table ignored it.
		if ( 0 === $stored ) {
			self::log_nonce_storage_failure();
			return true;
		}

		// More than one row means the table lost its unique index and accepted a duplicate.
		if ( 1 !== $inserted || 1 !== $stored ) {
			return false;
		}

		self::cleanup_expired_nonce_claims( $now );

		return true;
	}

	/**
	 * Inserts a nonce claim unless one with the same name exists.
	 *
	 * The database decides which of several simultaneous requests gets the claim.
	 *
	 * @since 3.18.2
	 *
	 * @param string $name    Option name of the claim.
	 * @param int    $expires Unix timestamp from which the claim can be deleted.
	 *
	 * @return int|false Number of inserted rows, or false on a database error.
	 */
	private static function insert_nonce_claim( $name, $expires ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- add_option() is not atomic.
		return $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %d, 'no')",
				$name,
				$expires
			)
		);
	}

	/**
	 * Counts the stored claims with the given name.
	 *
	 * @since 3.18.2
	 *
	 * @param string $name Option name of the claim.
	 *
	 * @return int|null Number of claims, or null on a database error.
	 */
	private static function count_nonce_claims( $name ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The count must come from the database.
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", $name ) );

		return null === $count ? null : (int) $count;
	}

	/**
	 * Logs a nonce claim storage failure without including request data.
	 *
	 * @since 3.18.2
	 *
	 * @return void
	 */
	private static function log_nonce_storage_failure() {
		$logger = new Log_Helper();
		$logger->log( __METHOD__ . ': Could not store or verify a Castos nonce claim.' );
	}

	/**
	 * Deletes up to 100 expired nonce claims.
	 *
	 * Selects first and deletes by exact name, so the delete does not lock a range
	 * of rows that other requests are inserting into.
	 *
	 * @since 3.18.2
	 *
	 * @param int $now Current Unix timestamp.
	 *
	 * @return void
	 */
	private static function cleanup_expired_nonce_claims( $now ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Claims are never cached.
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) <= %d LIMIT 100",
				$wpdb->esc_like( self::NONCE_CLAIM_PREFIX ) . '%',
				$now
			)
		);

		if ( ! $names ) {
			return;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $names ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Claims are never cached; $placeholders holds only %s.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN ($placeholders)", $names ) );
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
