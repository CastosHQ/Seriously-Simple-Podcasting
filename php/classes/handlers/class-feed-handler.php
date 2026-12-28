<?php
/**
 * Feed handler implementation.
 *
 * @package Seriously Simple Podcasting
 */

namespace SeriouslySimplePodcasting\Handlers;

use SeriouslySimplePodcasting\Interfaces\Service;
use SeriouslySimplePodcasting\Renderers\Renderer;
use SeriouslySimplePodcasting\Helpers\Episode_Membership_Query;
use SeriouslySimplePodcasting\Traits\Useful_Variables;
use WP_Query;

/**
 * SSP Feed Handler
 *
 * @package Seriously Simple Podcasting
 * @author Serhiy Zakharchenko, Jonathan Bossenger
 * @since 2.8.2
 */
class Feed_Handler implements Service {

	use Useful_Variables;

	/**
	 * Unique "podcast" namespace UUID
	 *
	 * @see https://github.com/Podcastindex-org/podcast-namespace/blob/main/docs/1.0.md#guid
	 * */
	const PODCAST_NAMESPACE_UUID = 'ead4c236-bf58-58c6-a2c6-a6b28d128cb6';

	/**
	 * RFC 4122 URL namespace UUID for episode GUID generation
	 *
	 * @see https://tools.ietf.org/html/rfc4122#section-4.3
	 */
	const EPISODE_NAMESPACE_UUID = '6ba7b810-9dad-11d1-80b4-00c04fd430c8';

	/** Most episodes checked for membership restrictions before the feed query. */
	const RESTRICTION_CHECK_LIMIT = 500;

	/** Episodes loaded at once for that check. */
	const RESTRICTION_CHECK_BATCH = 50;

	/**
	 * Settings handler.
	 *
	 * @var Settings_Handler
	 */
	protected $settings_handler;

	/**
	 * Feed renderer.
	 *
	 * @var Renderer
	 */
	protected $renderer;


	/**
	 * Feed_Handler constructor.
	 *
	 * @param Settings_Handler $settings_handler Settings handler.
	 * @param Renderer         $renderer         Feed renderer.
	 */
	public function __construct( $settings_handler, $renderer ) {
		$this->settings_handler = $settings_handler;
		$this->renderer         = $renderer;
		$this->init_useful_variables();
	}

	/**
	 * Suppress all errors to make sure the feed is not broken.
	 *
	 * @return void
	 */
	public function suppress_errors() {
		$suppress_errors = apply_filters( 'ssp_suppress_feed_errors', true );

		if ( $suppress_errors ) {
			error_reporting( 0 );
		}
	}

	/**
	 * Determine whether the request can access a password-protected feed.
	 *
	 * @return bool Whether the request has access.
	 */
	public function has_password_protected_access() {
		if ( 'on' !== get_option( 'ss_podcasting_protect', '' ) ) {
			return true;
		}

		if ( ! isset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] ) ) {
			return false;
		}

		// WordPress slashes Basic Auth values before this method, so unslash them before comparison.
		$stored_username = get_option( 'ss_podcasting_protection_username' );

		if ( ! is_string( $stored_username ) || ! hash_equals( $stored_username, wp_unslash( $_SERVER['PHP_AUTH_USER'] ) ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitizing would change the password; it is only hashed and compared, never output or stored as entered.
		return $this->check_feed_password( wp_unslash( $_SERVER['PHP_AUTH_PW'] ) );
	}

	/**
	 * Check a password against the stored feed password and refresh an outdated hash.
	 *
	 * @since 3.18.1
	 *
	 * @param string $password Password from the request.
	 *
	 * @return bool Whether the password matches.
	 */
	protected function check_feed_password( $password ) {
		$stored_password = get_option( 'ss_podcasting_protection_password' );

		if ( ! is_string( $stored_password ) || '' === $stored_password ) {
			return false;
		}

		if ( ! wp_check_password( $password, $stored_password ) ) {
			return false;
		}

		if ( ! $this->feed_password_needs_rehash( $stored_password ) ) {
			return true;
		}

		$rehash = $this->settings_handler->encode_password( $password );
		// Save the rehash only when it accepts this password; hashing trims surrounding spaces.
		if ( wp_check_password( $password, $rehash ) ) {
			update_option( 'ss_podcasting_protection_password', $rehash );
		}

		return true;
	}

	/**
	 * Determine whether the stored feed password hash should be replaced.
	 *
	 * @since 3.18.1
	 *
	 * @param string $hash Stored password hash.
	 *
	 * @return bool Whether the hash is outdated.
	 */
	protected function feed_password_needs_rehash( $hash ) {
		// Checked first: wp_password_needs_rehash() returns false for every hash when a custom hasher is set.
		if ( preg_match( '/^[a-f0-9]{32}$/', $hash ) ) {
			return true;
		}

		return function_exists( 'wp_password_needs_rehash' ) && wp_password_needs_rehash( $hash );
	}

	/**
	 * Get podcast series
	 *
	 * @return string
	 */
	public function get_series_slug() {
		global $wp_query;

		$podcast_series = '';

		if ( isset( $wp_query->query_vars['podcast_series'] ) ) {
			$podcast_series = esc_attr( $wp_query->query_vars['podcast_series'] );
		}

		if ( empty( $podcast_series ) && isset( $_GET['podcast_series'] ) ) {
			$podcast_series = esc_attr( $_GET['podcast_series'] );
		}

		return untrailingslashit( $podcast_series );
	}

	/**
	 * Redirect the default feed to the default series feed
	 *
	 * @since 3.0.0
	 * */
	public function redirect_default_feed() {
		$default_series_id = ssp_get_option( 'default_series' );
		if ( ! $default_series_id ) {
			return;
		}
		$default_term = get_term_by( 'id', $default_series_id, ssp_series_taxonomy() );
		if ( ! $default_term ) {
			return;
		}

		$url = ssp_get_feed_url( $default_term->slug );
		wp_redirect( $url );
		exit();
	}

	/**
	 * Get series id.
	 *
	 * @param string $series_slug Series slug.
	 *
	 * @return int Series id.
	 */
	public function get_series_id( $series_slug ) {
		$series_id = 0;
		if ( $series_slug ) {
			$series    = get_term_by( 'slug', $series_slug, ssp_series_taxonomy() );
			$series_id = $series ? $series->term_id : null;
		}

		return $series_id;
	}


	/**
	 * Close access to password protected feed ( Podcast->Settings->Security ).
	 *
	 * @param int $series_id Series term ID.
	 */
	public function maybe_protect_unauthorized_access( $series_id ) {

		// Allow dynamic access control.
		$has_access = apply_filters( 'ssp_feed_access', $this->has_password_protected_access(), $series_id );

		if ( $has_access ) {
			return;
		}

		// Set default message.
		$default_message = __( 'You are not permitted to view this podcast feed.', 'seriously-simple-podcasting' );

		// Check message option from plugin settings.
		$message = get_option( 'ss_podcasting_protection_no_access_message', $default_message );

		// Allow message to be filtered dynamically.
		$message = apply_filters( 'ssp_feed_no_access_message', $message, $series_id );

		header( 'WWW-Authenticate: Basic realm="Podcast Feed"' );

		$this->render_feed_no_access( $series_id, $message );
	}


	/**
	 * Close access to private feed ( Podcast->Settings->Feed details->Set Podcast To Private ).
	 *
	 * @param int $series_id Series term ID.
	 */
	public function maybe_protect_private_feed( $series_id ) {
		if ( ! ssp_is_series_private( $series_id ) ) {
			return;
		}

		$message = __( 'This content is Private. To access this podcast, contact the site owner.', 'seriously-simple-podcasting' );

		$message = apply_filters( 'ssp_private_feed_message', $message, $series_id );

		$this->render_feed_no_access( $series_id, $message );
	}


	/**
	 * Render the no-access response for a protected feed.
	 *
	 * @param int    $series_id  Series term ID.
	 * @param string $description No-access description.
	 */
	public function render_feed_no_access( $series_id, $description ) {
		header( 'HTTP/1.0 401 Unauthorized' );

		$title = esc_html( $this->get_podcast_title( $series_id ) );
		$args  = apply_filters( 'ssp_feed_no_access_args', compact( 'title', 'description' ), $series_id );
		$path  = apply_filters( 'ssp_feed_no_access_path', 'feed/feed-no-access', $series_id );

		$this->renderer->render( $path, $args );
		exit;
	}

	/**
	 * Render the not-found response for a feed.
	 *
	 * @return void
	 */
	public function render_feed_404() {
		header( 'HTTP/1.0 404 Not Found' );

		$title       = apply_filters( 'ssp_feed_404_title', __( 'Podcast feed does not exist', 'seriously-simple-podcasting' ) );
		$description = apply_filters( 'ssp_feed_404_description', __( 'Please check the podcast feed URL', 'seriously-simple-podcasting' ) );
		$args        = apply_filters( 'ssp_feed_404_args', compact( 'title', 'description' ) );
		$path        = apply_filters( 'ssp_feed_404_path', 'feed/feed-no-access' );

		$this->renderer->render( $path, $args );
		exit;
	}

	/**
	 * If redirect is on, redirect user to the new url.
	 *
	 * @param int $series_id Series term ID.
	 *
	 * @return void
	 */
	public function maybe_redirect_to_the_new_feed( $series_id ) {
		$redirect = ssp_get_option( 'redirect_feed', '', $series_id );
		if ( 'on' !== $redirect ) {
			return;
		}

		$new_feed_url = $this->get_new_feed_url( $series_id );

		$current_url = home_url( add_query_arg( null, null ) );

		if ( $new_feed_url && trailingslashit( $new_feed_url ) !== trailingslashit( $current_url ) ) {
			wp_redirect( $new_feed_url, 301 );
			exit;
		}
	}

	/**
	 * Gets the new feed URL option.
	 *
	 * @since 3.8.1
	 *
	 * @param int $series_id Series term ID.
	 *
	 * @return string New feed URL.
	 */
	public function get_new_feed_url( $series_id ) {
		return ssp_get_option( 'new_feed_url', '', $series_id );
	}

	/**
	 * Gets the series excluded from the default feed.
	 *
	 * Private series are left out separately, in get_feed_query().
	 *
	 * @param int $series_id Series term ID.
	 *
	 * @return array Array of excluded series slugs.
	 */
	public function get_excluded_series( $series_id ) {
		$exclude_series    = array();
		$default_series_id = ssp_get_default_series_id();

		if ( $series_id && intval( $series_id ) !== $default_series_id ) {
			return $exclude_series;
		}

		$series = get_terms(
			array(
				'taxonomy'   => ssp_series_taxonomy(),
				'hide_empty' => false,
			)
		);

		foreach ( $series as $feed ) {
			if ( (int) $feed->term_id === $default_series_id ) {
				continue;
			}

			if ( 'on' === get_option( 'ss_podcasting_exclude_feed_' . $feed->term_id, 'off' ) ) {
				$exclude_series[] = $feed->slug;
			}
		}

		return $exclude_series;
	}

	/**
	 * Adds query clauses that leave out episodes of private series. Each private series is
	 * matched exactly, so public child series keep their episodes. Episodes with no series
	 * are left out when the plain private option is set.
	 *
	 * @since 3.18.0
	 *
	 * @param array $args      Query arguments.
	 * @param int   $series_id Feed series term ID; 0 for the default feed.
	 *
	 * @return array Query arguments.
	 */
	protected function exclude_private_series( $args, $series_id ) {
		$feed_series_id = $this->resolve_feed_series_id( $series_id );
		$clauses        = array();

		$term_ids = get_terms(
			array(
				'taxonomy'   => ssp_series_taxonomy(),
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);

		$private_ids = array();
		if ( is_array( $term_ids ) ) {
			foreach ( $term_ids as $term_id ) {
				if ( (int) $term_id !== $feed_series_id && ssp_is_series_private( $term_id ) ) {
					$private_ids[] = (int) $term_id;
				}
			}
		}

		if ( $private_ids ) {
			$clauses[] = array(
				'taxonomy'         => ssp_series_taxonomy(),
				'field'            => 'term_id',
				'terms'            => $private_ids,
				'operator'         => 'NOT IN',
				'include_children' => false,
			);
		}

		if ( ssp_is_series_private( 0 ) ) {
			$clauses[] = array(
				'taxonomy' => ssp_series_taxonomy(),
				'operator' => 'EXISTS',
			);
		}

		if ( $clauses ) {
			// Keep the existing query as one group, so its own relation can't loosen these clauses.
			if ( ! empty( $args['tax_query'] ) ) {
				array_unshift( $clauses, $args['tax_query'] );
			}
			$args['tax_query'] = array_merge( array( 'relation' => 'AND' ), $clauses ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		}

		return $args;
	}


	/**
	 * Gets podcast title.
	 *
	 * @param int $series_id Series term ID.
	 *
	 * @return string Podcast title.
	 */
	public function get_podcast_title( $series_id ) {
		$title = $this->settings_handler->get_feed_option( 'data_title', $series_id );

		return apply_filters( 'ssp_feed_title', $title, $series_id );
	}

	/**
	 * Gets podcast description.
	 *
	 * @param int $series_id Series term ID.
	 *
	 * @return string Podcast description.
	 */
	public function get_podcast_description( $series_id ) {
		$description = $this->settings_handler->get_feed_option( 'data_description', $series_id, get_bloginfo( 'description' ) );

		$podcast_description = mb_substr( strip_tags( strval( $description ) ), 0, 3999 );

		return apply_filters( 'ssp_feed_description', $podcast_description, $series_id );
	}

	/**
	 * Gets podcast language.
	 *
	 * @param int $series_id Series term ID.
	 *
	 * @return string Podcast language.
	 */
	public function get_podcast_language( $series_id ) {
		$language = $this->settings_handler->get_feed_option( 'data_language', $series_id, get_bloginfo( 'language' ) );

		return apply_filters( 'ssp_feed_language', $language, $series_id );
	}


	/**
	 * Gets podcast copyright.
	 *
	 * @param int $series_id Series term ID.
	 *
	 * @return string Podcast copyright.
	 */
	public function get_podcast_copyright( $series_id ) {
		$default   = date( 'Y' ) . ' ' . get_bloginfo( 'name' );
		$copyright = $this->settings_handler->get_feed_option( 'data_copyright', $series_id, $default );

		return apply_filters( 'ssp_feed_copyright', $copyright, $series_id );
	}

	/**
	 * Get podcast subtitle.
	 *
	 * @param int $series_id Series term ID.
	 *
	 * @return string Podcast subtitle.
	 */
	public function get_podcast_subtitle( $series_id ) {
		$subtitle = $this->settings_handler->get_feed_option( 'data_subtitle', $series_id, get_bloginfo( 'description' ) );

		return apply_filters( 'ssp_feed_subtitle', $subtitle, $series_id );
	}

	/**
	 * Gets podcast author.
	 *
	 * @param int $series_id Series term ID.
	 *
	 * @return string Podcast author.
	 */
	public function get_podcast_author( $series_id ) {
		$author = $this->settings_handler->get_feed_option( 'data_author', $series_id, get_bloginfo( 'name' ) );

		return apply_filters( 'ssp_feed_author', $author, $series_id );
	}

	/**
	 * Gets podcast owner name.
	 *
	 * @param int $series_id Series term ID.
	 *
	 * @return string Podcast owner name.
	 */
	public function get_podcast_owner_name( $series_id ) {
		$owner_name = $this->settings_handler->get_feed_option( 'data_owner_name', $series_id, get_bloginfo( 'name' ) );

		return apply_filters( 'ssp_feed_owner_name', $owner_name, $series_id );
	}

	/**
	 * Gets podcast owner email.
	 *
	 * @param int $series_id Series term ID.
	 *
	 * @return string Podcast owner email.
	 */
	public function get_podcast_owner_email( $series_id ) {
		$owner_email = $this->settings_handler->get_feed_option( 'data_owner_email', $series_id );

		return apply_filters( 'ssp_feed_owner_email', $owner_email, $series_id );
	}

	/**
	 * Gets explicit option.
	 *
	 * @param int $series_id Series term ID.
	 *
	 * @return bool Whether the podcast is explicit.
	 */
	public function is_explicit( $series_id ) {
		$explicit_option = $this->settings_handler->get_feed_option( 'explicit', $series_id );

		$explicit_option = apply_filters( 'ssp_feed_explicit', $explicit_option, $series_id );

		return 'on' === $explicit_option;
	}

	/**
	 * Checks complete setting.
	 *
	 * @param int $series_id Series term ID.
	 *
	 * @return string Complete setting value.
	 */
	public function get_complete( $series_id ) {
		$complete_option = $this->settings_handler->get_feed_option( 'complete', $series_id );

		$complete_option = apply_filters( 'ssp_feed_complete', $complete_option, $series_id );

		return 'on' === $complete_option ? 'yes' : '';
	}


	/**
	 * Gets feed image.
	 *
	 * @param int $series_id Series term ID.
	 *
	 * @return string Feed image URL.
	 */
	public function get_feed_image( $series_id ) {
		$image = $this->settings_handler->get_feed_option( 'data_image', $series_id );

		// Here we'll sanitize the image, if it's not valid - it will be just empty string.
		return apply_filters( 'ssp_feed_image', $image, $series_id );
	}

	/**
	 * Gets turbo setting.
	 *
	 * @param int $series_id Series term ID.
	 *
	 * @return string Turbo setting.
	 */
	public function get_turbo( $series_id ) {
		if ( $series_id ) {
			$turbo = get_option( 'ss_podcasting_turbocharge_feed_' . $series_id, null );
		}

		if ( ! isset( $turbo ) ) {
			$turbo = get_option( 'ss_podcasting_turbocharge_feed_' . ssp_get_default_series_id(), null );
		}

		if ( ! isset( $turbo ) ) {
			$turbo = get_option( 'ss_podcasting_turbocharge_feed', 'off' );
		}

		return $turbo;
	}

	/**
	 * Gets media prefix.
	 *
	 * @param int $series_id Series term ID.
	 *
	 * @return string Media prefix.
	 *
	 * @since 2.20.0 Do not carry over the media prefix to subsequent podcasts.
	 */
	public function get_media_prefix( $series_id ) {
		return ssp_get_media_prefix( $series_id );
	}

	/**
	 * Checks whether the current feed is in excerpt mode or not.
	 *
	 * @param int $series_id Series term ID.
	 *
	 * @return bool Whether excerpt mode is enabled.
	 */
	public function is_excerpt_mode( $series_id ) {

		$description_mode = ssp_get_option( 'episode_description', 'excerpt', $series_id );

		return 'excerpt' === $description_mode;
	}

	/**
	 * Checks whether the current feed is in excerpt mode or not.
	 *
	 * @param int $series_id Series term ID.
	 *
	 * @return string Yes|No.
	 */
	public function get_locked( $series_id ) {
		$locked = ssp_get_option( 'locked', 'on', $series_id );

		return 'on' === $locked ? 'yes' : 'no';
	}

	/**
	 * Checks whether the podcast feed is blocked from iTunes.
	 *
	 * @since 3.13.0
	 *
	 * @param int $series_id Series term ID.
	 *
	 * @return bool Whether the feed is blocked.
	 */
	public function is_blocked( $series_id ) {
		$blocked = ssp_get_option( 'blocked', '', $series_id );

		$is_blocked = 'on' === $blocked;

		return apply_filters( 'ssp_feed_is_blocked', $is_blocked, $series_id );
	}

	/**
	 * Gets funding settings.
	 *
	 * @see https://github.com/Podcastindex-org/podcast-namespace/blob/main/docs/1.0.md#funding
	 *
	 * @param int $series_id Series term ID.
	 *
	 * @return array|null Funding settings.
	 */
	public function get_funding( $series_id ) {
		if ( $series_id ) {
			$funding = get_option( 'ss_podcasting_funding_' . $series_id, null );
		} else {
			$funding = get_option( 'ss_podcasting_funding', null );
		}

		return $funding;
	}

	/**
	 * Gets podcast value settings ( recipient wallet address ).
	 *
	 * @see https://github.com/Podcastindex-org/podcast-namespace/blob/main/docs/1.0.md#value
	 *
	 * @param int $series_id Series term ID.
	 *
	 * @return array|null Podcast value settings.
	 */
	public function get_podcast_value( $series_id ) {
		if ( $series_id ) {
			$value = get_option( 'ss_podcasting_podcast_value_' . $series_id, null );
		} else {
			$value = get_option( 'ss_podcasting_podcast_value', null );
		}

		return $value;
	}

	/**
	 * Get the podcast GUID, storing it when none resolves.
	 *
	 * @param string $series_slug Series slug.
	 *
	 * @return string Podcast GUID.
	 */
	public function get_guid( $series_slug ) {
		return $this->ensure_stored_guid( $series_slug );
	}

	/**
	 * Resolve the podcast GUID, storing a derived GUID only when none resolves.
	 *
	 * @since 3.18.0
	 *
	 * @param string   $series_slug Series slug.
	 * @param int|null $series_id   Resolved series term ID; null to look up by slug.
	 *
	 * @return string Podcast GUID.
	 */
	public function ensure_stored_guid( $series_slug, $series_id = null ) {
		$feed_url = ssp_get_feed_url( $series_slug );
		if ( null === $series_id ) {
			$term      = get_term_by( 'slug', $series_slug, ssp_series_taxonomy() );
			$series_id = isset( $term->term_id ) ? $term->term_id : null;
		}

		$option     = $series_id ? 'ss_podcasting_data_guid_' . $series_id : 'ss_podcasting_data_guid';
		$saved_guid = ssp_get_podcast_guid( (int) $series_id );

		if ( empty( $saved_guid ) ) {
			$guid = $this->derive_guid_from_feed_url( $feed_url );
			update_option( $option, $guid );
		} else {
			$guid = $saved_guid;
		}

		return $guid;
	}

	/**
	 * Derive this site's podcast GUID from its feed URL without reading or storing it.
	 *
	 * @since 3.18.0
	 *
	 * @param string $series_slug Series slug.
	 *
	 * @return string Derived podcast GUID.
	 */
	public function get_derived_guid( $series_slug ) {
		return $this->derive_guid_from_feed_url( ssp_get_feed_url( $series_slug ) );
	}

	/**
	 * Derive a podcast GUID from a feed URL.
	 *
	 * @since 3.18.0
	 *
	 * @param string $feed_url Feed URL.
	 *
	 * @return string Derived podcast GUID.
	 */
	protected function derive_guid_from_feed_url( $feed_url ) {
		$url_data = parse_url( $feed_url );
		$url      = $url_data['host'] . rtrim( $url_data['path'], '/' );

		if ( ! empty( $url_data['query'] ) ) {
			parse_str( $url_data['query'], $query_args );
			if ( ! empty( $query_args['podcast_series'] ) && is_string( $query_args['podcast_series'] ) ) {
				$url .= '?podcast_series=' . rtrim( $query_args['podcast_series'], '/' );
			}
		}

		return UUID_Handler::v5( self::PODCAST_NAMESPACE_UUID, $url );
	}

	/**
	 * Gets the variant of publication date type.
	 *
	 * @param int $series_id Series term ID.
	 *
	 * @return string Either 'published' or 'recorded'.
	 */
	public function get_pub_date_type( $series_id ) {
		return ssp_get_option( 'publish_date', 'published', $series_id );
	}

	/**
	 * Gets the series a feed belongs to.
	 *
	 * @since 3.18.2
	 *
	 * @param int $series_id Feed series ID, or zero for the default feed.
	 * @return int
	 */
	protected function resolve_feed_series_id( $series_id ) {
		return $series_id ? (int) $series_id : ssp_get_default_series_id();
	}

	/**
	 * Checks whether a feed belongs to a series with membership requirements.
	 *
	 * @since 3.18.2
	 *
	 * @param int $series_id Feed series ID, or zero for the default feed.
	 * @return bool
	 */
	public function is_membership_restricted_feed( $series_id ) {
		$series_id = $this->resolve_feed_series_id( $series_id );

		return $series_id && Episode_Membership_Query::is_series_restricted( $series_id );
	}

	/**
	 * Gets the feed query.
	 *
	 * @param string $series_slug  Series slug.
	 * @param array  $exclude_series Series slugs to exclude.
	 * @param string $pub_date_type Publication date type.
	 *
	 * @return WP_Query Feed query.
	 */
	public function get_feed_query( $series_slug, $exclude_series, $pub_date_type ) {
		$series_id = $this->get_series_id( $series_slug );
		$num_posts = ssp_feed_max_episodes( $series_id );

		$args = ssp_episodes( $num_posts, $series_slug, true, 'feed', $exclude_series );
		$args = $this->exclude_private_series( $args, $series_id );

		if ( ! ssp_feed_includes_password_protected( $series_id ) ) {
			$args['has_password'] = false;
		}

		if ( 'recorded' === $pub_date_type ) {
			$args['orderby'] = 'meta_value';
			$args['meta_key'] = 'date_recorded';
		}

		return new WP_Query( $this->apply_membership_rules( $args, $series_id ) );
	}

	/**
	 * Leaves out the episodes that membership rules keep from a feed. Needs the final query arguments.
	 *
	 * @since 3.18.2
	 *
	 * @param array $args      Feed query arguments.
	 * @param int   $series_id Feed series ID, or zero for the default feed.
	 * @return array
	 */
	protected function apply_membership_rules( $args, $series_id ) {
		$membership_query = Episode_Membership_Query::instance();
		if ( $this->is_membership_restricted_feed( $series_id ) ) {
			return $membership_query->prepare_query( $args, Episode_Membership_Query::MODE_VISITOR );
		}

		$args = $membership_query->prepare_query( $args, Episode_Membership_Query::MODE_PUBLIC );
		return has_filter( 'ssp_episode_has_membership_restrictions' ) ? $this->exclude_restricted_episodes( $args ) : $args;
	}

	/**
	 * Checks whether membership rules let an episode into a feed.
	 *
	 * A members-only feed follows the current user's access. Other feeds may be cached, so they leave out
	 * restricted episodes for everyone.
	 *
	 * @since 3.18.2
	 *
	 * @param int $episode_id Episode ID.
	 * @param int $series_id  Feed series ID, or zero for the default feed.
	 * @return bool
	 */
	public function is_episode_allowed_in_feed( $episode_id, $series_id ) {
		return $this->is_membership_restricted_feed( $series_id )
			? ssp_can_access_episode( $episode_id )
			: ! $this->is_membership_restricted_episode( get_post( $episode_id ) );
	}

	/**
	 * Checks whether the membership plugin itself restricts an episode.
	 *
	 * @since 3.18.2
	 *
	 * @param \WP_Post $episode Episode post.
	 * @return bool
	 */
	protected function is_membership_restricted_episode( $episode ) {
		// Internal hook, answered by the membership integrations.
		return (bool) apply_filters( 'ssp_episode_has_membership_restrictions', false, $episode );
	}

	/**
	 * Excludes restricted episodes, so that public ones fill the feed up to its limit.
	 *
	 * Checks up to RESTRICTION_CHECK_LIMIT episodes. Restricted ones beyond that are skipped when the feed is rendered.
	 *
	 * @since 3.18.2
	 *
	 * @param array $args Feed query arguments.
	 * @return array
	 */
	protected function exclude_restricted_episodes( $args ) {
		$limit      = (int) $args['posts_per_page'];
		$first      = (int) ( $args['offset'] ?? 0 );
		$allowed    = 0;
		$restricted = array();

		for ( $offset = 0; $offset < self::RESTRICTION_CHECK_LIMIT && $allowed < $limit; $offset += self::RESTRICTION_CHECK_BATCH ) {
			$batch_args = array(
				'posts_per_page' => self::RESTRICTION_CHECK_BATCH,
				'offset'         => $first + $offset,
				'nopaging'       => false,
				'no_found_rows'  => true,
			);
			$episodes   = ( new WP_Query( array_merge( $args, $batch_args ) ) )->posts;

			foreach ( $episodes as $episode ) {
				if ( $this->is_membership_restricted_episode( $episode ) ) {
					$restricted[] = $episode->ID;
				} elseif ( ++$allowed >= $limit ) {
					break;
				}
			}

			if ( count( $episodes ) < self::RESTRICTION_CHECK_BATCH ) {
				break;
			}
		}

		if ( $restricted ) {
			$args['post__not_in'] = array_merge( $args['post__not_in'] ?? array(), $restricted );
		}

		return $args;
	}

	/**
	 * Gets the feed link.
	 *
	 * @param int $podcast_id Podcast series term ID.
	 *
	 * @return string Feed link.
	 */
	public function get_feed_link( $podcast_id ) {
		$link = get_term_link( $podcast_id, ssp_series_taxonomy() );

		if ( is_wp_error( $link ) || ! $link ) {
			$link = trailingslashit( home_url() );
		}

		return apply_filters( 'ssp_feed_channel_link_tag', $link, $podcast_id );
	}


	/**
	 * Gets feed item description.
	 *
	 * @param int  $post_id          Episode post ID.
	 * @param bool $is_excerpt_mode  Whether to use excerpt mode.
	 * @param int  $turbo_post_count Number of feed items processed.
	 *
	 * @return string Feed item description.
	 */
	public function get_feed_item_description( $post_id, $is_excerpt_mode, $turbo_post_count = 0 ) {
		if ( $is_excerpt_mode ) {
			$output = get_the_excerpt( $post_id );
			// Remove filter convert_chars, because our feed is already escaped with CDATA.
			remove_filter( 'the_excerpt_rss', 'convert_chars' );
			$content = apply_filters( 'the_excerpt_rss', $output, $post_id, $is_excerpt_mode );
		} else {
			$content = ssp_get_the_feed_item_content( $post_id );
			if ( $turbo_post_count > 10 ) {
				// If turbo is on, limit the full html description to 4000 chars.
				$content = mb_substr( $content, 0, 3999 );
			}
		}

		return apply_filters( 'ssp_feed_item_description', $content, $post_id );
	}

	/**
	 * Get episode image (cover or featured image).
	 *
	 * @param int $post_id Episode post ID.
	 *
	 * @return mixed|void Episode image URL.
	 */
	public function get_feed_item_image( $post_id ) {
		$episode_image = ssp_frontend_controller()->get_episode_image_url( $post_id );
		return apply_filters( 'ssp_feed_item_image', $episode_image, $post_id );
	}

	/**
	 * Get feed item duration.
	 * Episode duration (default to 0:00 to ensure there is always a value for this).
	 *
	 * @param int $post_id Episode post ID.
	 *
	 * @return mixed|void Feed item duration.
	 */
	public function get_feed_item_duration( $post_id ) {
		$duration = get_post_meta( $post_id, 'duration', true );
		if ( ! $duration ) {
			$duration = '0:00';
		}
		return apply_filters( 'ssp_feed_item_duration', $duration, $post_id );
	}

	/**
	 * Get feed item file size in bytes.
	 *
	 * @param int $post_id Episode post ID.
	 *
	 * @return int Feed item file size.
	 */
	public function get_feed_item_file_size( $post_id ) {
		$size = get_post_meta( $post_id, 'filesize_raw', true );

		if ( ! $size ) {
			$formatted_size = get_post_meta( $post_id, 'filesize', true );
			if ( ssp_is_connected_to_castos() || $formatted_size ) {
				$size = convert_human_readable_to_bytes( $formatted_size );
			} else {
				$size = 1;
			}
		}
		return apply_filters( 'ssp_feed_item_size', $size, $post_id );
	}

	/**
	 * Get feed item mime type.
	 * Default to MP3/MP4 to ensure there is always a value for this.
	 *
	 * @param string $audio_file Audio file reference.
	 * @param int    $post_id    Episode post ID.
	 *
	 * @return mixed|void Feed item MIME type.
	 */
	public function get_feed_item_mime_type( $audio_file, $post_id ) {

		$ss_podcasting = ssp_frontend_controller();
		$mime_type     = $ss_podcasting->get_attachment_mimetype( $audio_file );
		if ( ! $mime_type ) {

			// Get the episode type (audio or video) to determine the appropriate default MIME type.
			$episode_type = $ss_podcasting->get_episode_type( $post_id );
			switch ( $episode_type ) {
				case 'audio':
					$mime_type = 'audio/mpeg';
					break;
				case 'video':
					$mime_type = 'video/mp4';
					break;
			}
		}

		return apply_filters( 'ssp_feed_item_mime_type', $mime_type, $post_id );
	}

	/**
	 * Get feed item itunes summary.
	 * iTunes summary excludes HTML and must be shorter than 4000 characters.
	 *
	 * @param string $description Episode description.
	 * @param int    $post_id    Episode post ID.
	 *
	 * @return mixed|void Feed item summary.
	 */
	public function get_feed_item_itunes_summary( $description, $post_id ) {
		$itunes_summary = wp_strip_all_tags( $description );
		$itunes_summary = mb_substr( $itunes_summary, 0, 3999 );
		return apply_filters( 'ssp_feed_item_itunes_summary', $itunes_summary, $post_id );
	}

	/**
	 * Get feed item Google Play description.
	 * Google Play description is the same as iTunes summary, but must be shorter than 1000 characters.
	 *
	 * @param string $description Episode description.
	 * @param int    $post_id    Episode post ID.
	 *
	 * @return mixed|void Google Play description.
	 */
	public function get_feed_item_google_play_description( $description, $post_id ) {
		$gp_description = wp_strip_all_tags( $description );
		$gp_description = mb_substr( $gp_description, 0, 999 );
		return apply_filters( 'ssp_feed_item_gp_description', $gp_description, $post_id );
	}

	/**
	 * Get feed item iTunes subtitle.
	 * iTunes subtitle excludes HTML and must be shorter than 255 characters.
	 *
	 * @param string $description Episode description.
	 * @param int    $post_id    Episode post ID.
	 *
	 * @return mixed|void iTunes subtitle.
	 */
	public function get_feed_item_itunes_subtitle( $description, $post_id ) {
		$itunes_subtitle = wp_strip_all_tags( $description );
		$itunes_subtitle = str_replace(
			array(
				'>',
				'<',
				'\'',
				'"',
				'`',
				'[andhellip;]',
				'[&hellip;]',
				'[&#8230;]',
			),
			array( '', '', '', '', '', '', '', '' ),
			$itunes_subtitle
		);

		$itunes_subtitle = mb_substr( $itunes_subtitle, 0, 254 );
		return apply_filters( 'ssp_feed_item_itunes_subtitle', $itunes_subtitle, $post_id );
	}

	/**
	 * Get feed item publication date.
	 *
	 * @param string $pub_date_type 'published' or 'recorded'.
	 * @param int    $post_id        Episode post ID.
	 *
	 * @return string RFC 2822 formatted date string.
	 */
	public function get_feed_item_pub_date( $pub_date_type, $post_id ) {
		$post_timestamp = get_post_time( 'U', true, $post_id );
		$pub_date       = ( 'published' === $pub_date_type )
			? gmdate( 'Y-m-d H:i:s', $post_timestamp )
			: get_post_meta( $post_id, 'date_recorded', true );

		// For date-only recorded values, append post publish time for unique feed pubDates.
		if ( $pub_date && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $pub_date ) ) {
			$pub_date = $pub_date . ' ' . gmdate( 'H:i:s', $post_timestamp );
		}

		$pub_date = esc_html( mysql2date( 'D, d M Y H:i:s +0000', $pub_date, false ) );

		return apply_filters( 'ssp_feed_item_pub_date', $pub_date, $post_id, $pub_date_type );
	}

	/**
	 * Get the feed item's explicit flag.
	 *
	 * @param int $post_id Episode post ID.
	 *
	 * @return string Explicit flag.
	 */
	public function get_feed_item_explicit_flag( $post_id ) {
		$ep_explicit = get_post_meta( $post_id, 'explicit', true );
		return apply_filters( 'ssp_feed_item_explicit', $ep_explicit, $post_id );
	}

	/**
	 * Build a Castos category name.
	 *
	 * @param string $category    Parent category.
	 * @param string $subcategory Child category.
	 *
	 * @return string Combined category name.
	 */
	public function get_castos_category_name( $category, $subcategory ) {
		if ( $category && $subcategory ) {
			$category .= ': ' . $subcategory;
		}

		return $category;
	}
}
