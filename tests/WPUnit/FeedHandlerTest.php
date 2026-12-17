<?php

namespace Tests\WPUnit;

use SeriouslySimplePodcasting\Handlers\Feed_Handler;
use SeriouslySimplePodcasting\Handlers\Settings_Handler;
use SeriouslySimplePodcasting\Handlers\UUID_Handler;

class FeedHandlerTest extends \Codeception\TestCase\WPTestCase {

	/**
	 * @var Feed_Handler
	 */
	protected $feed_handler;

	/**
	 * @var array
	 */
	protected $server;

	/**
	 * @var Settings_Handler
	 */
	protected $settings_handler;

	protected function setUp(): void {
		parent::setUp();

		$this->server           = $_SERVER;
		$this->settings_handler = ssp_app()->get_service( 'settings_handler' );

		$app      = new \ReflectionClass( 'SeriouslySimplePodcasting\Controllers\App_Controller' );
		$property = $app->getProperty( 'feed_handler' );
		$property->setAccessible( true );
		$this->feed_handler = $property->getValue( ssp_app() );
	}

	protected function tearDown(): void {
		$_SERVER = $this->server;
		unregister_setting( 'ss_podcasting', 'ss_podcasting_protection_password' );
		parent::tearDown();
	}

	/**
	 * Configure a protected feed and its submitted credential.
	 *
	 * @param string $stored_value    Stored credential value.
	 * @param string $submitted_value Submitted credential value.
	 */
	protected function setProtectedFeed( $stored_value, $submitted_value ) {
		update_option( 'ss_podcasting_protect', 'on' );
		update_option( 'ss_podcasting_protection_username', 'feed-reader' );
		update_option( 'ss_podcasting_protection_password', $stored_value );
		$_SERVER['PHP_AUTH_USER'] = 'feed-reader';
		$_SERVER['PHP_AUTH_PW']   = $submitted_value;
	}

	protected function registerPasswordSetting(): void {
		register_setting(
			'ss_podcasting',
			'ss_podcasting_protection_password',
			array( $this->settings_handler, 'encode_password' )
		);
	}

	/**
	 * A protected feed accepts a saved credential without changing its stored value.
	 */
	public function testProtectedFeedAcceptsSavedCredentialWithoutChangingStoredValue() {
		$credential   = 'reader-entry';
		$stored_value = wp_hash_password( $credential );
		$this->setProtectedFeed( $stored_value, $credential );

		$this->assertTrue( $this->feed_handler->has_password_protected_access() );
		$this->assertSame( $stored_value, get_option( 'ss_podcasting_protection_password' ) );
	}

	/**
	 * A saved credential remains available after a successful request.
	 */
	public function testProtectedFeedUpdatesEarlierStoredValueAndKeepsAccess() {
		$credential   = 'reader-entry';
		// Value saved by an earlier plugin version.
		$stored_value = 'd2910ce52004da08310b96a408ec222e';
		$this->setProtectedFeed( $stored_value, $credential );

		$this->assertTrue( $this->feed_handler->has_password_protected_access() );

		$updated_value = get_option( 'ss_podcasting_protection_password' );
		$this->assertNotSame( $stored_value, $updated_value, 'The stored value uses the current format.' );
		$this->assertTrue( $this->feed_handler->has_password_protected_access() );
	}

	/**
	 * An earlier stored value is updated when a custom hasher is active.
	 */
	public function testProtectedFeedUpdatesEarlierStoredValueWithCustomHasher() {
		require_once ABSPATH . WPINC . '/class-phpass.php';

		$has_hasher = array_key_exists( 'wp_hasher', $GLOBALS );
		$hasher     = $has_hasher ? $GLOBALS['wp_hasher'] : null;
		$GLOBALS['wp_hasher'] = new \PasswordHash( 8, true );

		try {
			$credential   = 'reader-entry';
			$stored_value = 'd2910ce52004da08310b96a408ec222e';
			$this->setProtectedFeed( $stored_value, $credential );

			$this->assertTrue( $this->feed_handler->has_password_protected_access() );
			$updated_value = get_option( 'ss_podcasting_protection_password' );
			$this->assertNotSame( $stored_value, $updated_value );
			$this->assertTrue( $this->feed_handler->has_password_protected_access() );
		} finally {
			if ( $has_hasher ) {
				$GLOBALS['wp_hasher'] = $hasher;
			} else {
				unset( $GLOBALS['wp_hasher'] );
			}
		}
	}

	/**
	 * A saved credential remains available when its setting uses the registered callback.
	 */
	public function testProtectedFeedKeepsSavedCredentialAvailableWhenSettingIsRegistered() {
		$credential   = 'registered-entry';
		// Value saved by an earlier plugin version.
		$stored_value = '426286bfd47bb7dd4f16e6b5f21c4a55';
		$this->setProtectedFeed( $stored_value, $credential );
		$this->registerPasswordSetting();

		$this->assertTrue( $this->feed_handler->has_password_protected_access() );

		$updated_value = get_option( 'ss_podcasting_protection_password' );
		$this->assertNotSame( $stored_value, $updated_value, 'The stored value uses the current format.' );
		$this->assertTrue( $this->feed_handler->has_password_protected_access() );
	}

	/**
	 * A credential saved in an older WordPress format is updated after a successful request.
	 */
	public function testProtectedFeedUpdatesOlderWordPressFormatAndKeepsAccess() {
		require_once ABSPATH . WPINC . '/class-phpass.php';

		$credential   = 'reader-entry';
		$stored_value = ( new \PasswordHash( 8, true ) )->HashPassword( $credential );
		$this->setProtectedFeed( $stored_value, $credential );

		$this->assertTrue( $this->feed_handler->has_password_protected_access() );

		$updated_value = get_option( 'ss_podcasting_protection_password' );
		$this->assertNotSame( $stored_value, $updated_value, 'The stored value uses the current format.' );
		$this->assertTrue( $this->feed_handler->has_password_protected_access() );
	}

	/**
	 * A different username is rejected without changing the stored value.
	 */
	public function testProtectedFeedRejectsDifferentUsername() {
		$credential   = 'reader-entry';
		// Value saved by an earlier plugin version.
		$stored_value = 'd2910ce52004da08310b96a408ec222e';
		$this->setProtectedFeed( $stored_value, $credential );
		$_SERVER['PHP_AUTH_USER'] = 'another-reader';

		$this->assertFalse( $this->feed_handler->has_password_protected_access() );
		$this->assertSame( $stored_value, get_option( 'ss_podcasting_protection_password' ) );
	}

	/**
	 * A different credential is rejected without changing the stored value.
	 */
	public function testProtectedFeedRejectsDifferentCredentialWithoutChangingStoredValue() {
		$credential    = 'reader-entry';
		$stored_values = array(
			'current format' => wp_hash_password( $credential ),
			// Value saved by an earlier plugin version.
			'earlier format' => 'd2910ce52004da08310b96a408ec222e',
		);

		foreach ( $stored_values as $label => $stored_value ) {
			$this->setProtectedFeed( $stored_value, 'different-entry' );

			$this->assertFalse( $this->feed_handler->has_password_protected_access(), $label );
			$this->assertSame( $stored_value, get_option( 'ss_podcasting_protection_password' ), $label );
		}
	}

	/**
	 * A protected feed rejects access when no password is saved.
	 */
	public function testProtectedFeedRejectsAccessWhenNoPasswordIsSaved() {
		update_option( 'ss_podcasting_protect', 'on' );
		update_option( 'ss_podcasting_protection_username', 'feed-reader' );
		delete_option( 'ss_podcasting_protection_password' );
		$_SERVER['PHP_AUTH_USER'] = 'feed-reader';
		$_SERVER['PHP_AUTH_PW']   = 'reader-entry';

		$this->assertFalse( $this->feed_handler->has_password_protected_access() );
	}

	/**
	 * A request without a password is rejected without a warning.
	 */
	public function testProtectedFeedRejectsRequestWithoutPasswordWithoutWarning() {
		$credential = 'reader-entry';
		$this->setProtectedFeed( wp_hash_password( $credential ), $credential );
		unset( $_SERVER['PHP_AUTH_PW'] );

		$this->assertFalse( $this->feed_handler->has_password_protected_access() );
	}

	/**
	 * Saved credentials with quotes and backslashes are accepted.
	 */
	public function testProtectedFeedAcceptsCredentialsWithQuotesAndBackslashes() {
		$username     = "reader\"'\\entry";
		$password     = "entry\"'\\value";
		$stored_value = wp_hash_password( $password );
		$this->setProtectedFeed( $stored_value, wp_slash( $password ) );
		update_option( 'ss_podcasting_protection_username', $username );
		$_SERVER['PHP_AUTH_USER'] = wp_slash( $username );

		$this->assertTrue( $this->feed_handler->has_password_protected_access() );
		$this->assertSame( $stored_value, get_option( 'ss_podcasting_protection_password' ) );
	}

	/**
	 * Saved credentials with quotes and backslashes remain available after access.
	 */
	public function testProtectedFeedUpdatesEarlierValueForCredentialsWithQuotesAndBackslashes() {
		$username     = "reader\"'\\entry";
		$password     = "entry\"'\\value";
		// Value saved by an earlier plugin version.
		$stored_value = '910f04bba4b2127dc8e1a3e1038ea2da';
		$this->setProtectedFeed( $stored_value, wp_slash( $password ) );
		update_option( 'ss_podcasting_protection_username', $username );
		$_SERVER['PHP_AUTH_USER'] = wp_slash( $username );

		$this->assertTrue( $this->feed_handler->has_password_protected_access() );

		$updated_value = get_option( 'ss_podcasting_protection_password' );
		$this->assertNotSame( $stored_value, $updated_value, 'The stored value uses the current format.' );
		$this->assertTrue( $this->feed_handler->has_password_protected_access() );
	}

	/**
	 * A credential with surrounding spaces remains available after access.
	 */
	public function testProtectedFeedKeepsSpacedCredentialAvailableAfterAccess() {
		$credential   = ' reader-entry ';
		// Value saved by an earlier plugin version.
		$stored_value = '1fe83641f56a29ec3f21deaadad7a58a';
		$this->setProtectedFeed( $stored_value, wp_slash( $credential ) );

		$this->assertTrue( $this->feed_handler->has_password_protected_access() );
		$this->assertSame( $stored_value, get_option( 'ss_podcasting_protection_password' ) );
		$this->assertTrue( $this->feed_handler->has_password_protected_access() );
	}

	/**
	 * Create an episode post with explicit GMT date to avoid timezone issues in assertions.
	 *
	 * @param string $gmt_date GMT datetime string (Y-m-d H:i:s).
	 *
	 * @return int Post ID.
	 */
	protected function create_episode( $gmt_date ) {
		return $this->factory()->post->create( [
			'post_type'     => SSP_CPT_PODCAST,
			'post_status'   => 'publish',
			'post_date_gmt' => $gmt_date,
			'post_date'     => $gmt_date,
		] );
	}

	/**
	 * Set up the global $post so get_post_time() works for a given post.
	 *
	 * @param int $post_id
	 */
	protected function setup_global_post( $post_id ) {
		$this->go_to( '/?p=' . $post_id );
		global $post;
		$post = get_post( $post_id );
		setup_postdata( $post );
	}

	/**
	 * The feed's <podcast:guid> is the podcast's own GUID; the default podcast
	 * keeps its legacy one, and a podcast with none gets one derived and persisted.
	 */
	public function testGetGuidUsesOwnGuidOrDerivesAndPersists() {
		$legacy  = '9b1e7c34-2f5a-5d8e-b6c1-4a7f0e3d92aa';
		$default = get_term( $this->factory()->term->create( array( 'taxonomy' => ssp_series_taxonomy() ) ), ssp_series_taxonomy() );
		$other   = get_term( $this->factory()->term->create( array( 'taxonomy' => ssp_series_taxonomy() ) ), ssp_series_taxonomy() );

		// Model pre-update series to retain coverage of legacy fallback and lazy storage.
		delete_option( 'ss_podcasting_data_guid_' . $default->term_id );
		delete_option( 'ss_podcasting_data_guid_' . $other->term_id );

		update_option( 'ss_podcasting_default_series', $default->term_id );
		update_option( 'ss_podcasting_data_guid', $legacy );

		$this->assertSame( $legacy, $this->feed_handler->get_guid( $default->slug ), 'Default podcast renders its legacy GUID' );
		$this->assertFalse( get_option( 'ss_podcasting_data_guid_' . $default->term_id ), 'The legacy fallback is not copied into the suffixed option' );

		$derived = $this->feed_handler->get_guid( $other->slug );

		$this->assertNotSame( $legacy, $derived, 'Another podcast must not render the legacy GUID' );
		$this->assertMatchesRegularExpression( '/^[0-9a-f-]{36}$/', $derived );
		$this->assertSame( $derived, get_option( 'ss_podcasting_data_guid_' . $other->term_id ), 'A derived GUID is persisted' );
		$this->assertSame( $derived, $this->feed_handler->get_guid( $other->slug ), 'And reused on the next render' );

		delete_option( 'ss_podcasting_default_series' );
		delete_option( 'ss_podcasting_data_guid' );
		delete_option( 'ss_podcasting_data_guid_' . $other->term_id );
	}

	public function testPlainPermalinkNamedSeriesDeriveDistinctGuidsIncludingDefault() {
		update_option( 'home', 'https://guid.example.test' );
		update_option( 'permalink_structure', '' );
		$default = get_term( $this->factory()->term->create( array( 'taxonomy' => ssp_series_taxonomy(), 'slug' => 'plain-default' ) ), ssp_series_taxonomy() );
		$other   = get_term( $this->factory()->term->create( array( 'taxonomy' => ssp_series_taxonomy(), 'slug' => 'plain-other' ) ), ssp_series_taxonomy() );

		$default_guid = $this->feed_handler->get_derived_guid( $default->slug );
		$other_guid   = $this->feed_handler->get_derived_guid( $other->slug );
		$legacy_guid  = $this->feed_handler->get_derived_guid( '' );

		// Only the named-series query value joins the host, without a trailing slash.
		$expected_default = UUID_Handler::v5( Feed_Handler::PODCAST_NAMESPACE_UUID, 'guid.example.test?podcast_series=plain-default' );
		$expected_other   = UUID_Handler::v5( Feed_Handler::PODCAST_NAMESPACE_UUID, 'guid.example.test?podcast_series=plain-other' );
		$this->assertSame( 'https://guid.example.test/?feed=podcast&podcast_series=plain-other/', ssp_get_feed_url( $other->slug ) );
		$this->assertSame( $expected_default, $default_guid );
		$this->assertSame( $expected_other, $other_guid );
		$this->assertNotSame( $default_guid, $other_guid );
		$this->assertNotSame( $legacy_guid, $default_guid, 'A named default feed must not derive from the no-series feed' );
		$this->assertNotSame( $legacy_guid, $other_guid );
	}

	public function testPlainPermalinkNoSeriesDerivationKeepsHostOnlyGuid() {
		update_option( 'home', 'https://guid.example.test' );
		update_option( 'permalink_structure', '' );
		$expected = UUID_Handler::v5( Feed_Handler::PODCAST_NAMESPACE_UUID, 'guid.example.test' );

		parse_str( wp_parse_url( ssp_get_feed_url( '' ), PHP_URL_QUERY ), $query );
		$this->assertSame( 'podcast', rtrim( $query['feed'], '/' ) );
		$this->assertArrayNotHasKey( 'podcast_series', $query );
		$this->assertSame( $expected, $this->feed_handler->get_derived_guid( '' ) );
		$this->assertSame( $expected, $this->feed_handler->get_derived_guid( 'default' ) );
	}

	public function testPrettyPermalinkDerivationKeepsPreviousGuids() {
		update_option( 'home', 'https://guid.example.test/site' );
		update_option( 'permalink_structure', '/%postname%/' );

		// Explicit pre-change host + path inputs, without a scheme or trailing slash.
		$expected_default = UUID_Handler::v5( Feed_Handler::PODCAST_NAMESPACE_UUID, 'guid.example.test/site/feed/podcast' );
		$expected_first   = UUID_Handler::v5( Feed_Handler::PODCAST_NAMESPACE_UUID, 'guid.example.test/site/feed/podcast/pretty-first' );
		$expected_second  = UUID_Handler::v5( Feed_Handler::PODCAST_NAMESPACE_UUID, 'guid.example.test/site/feed/podcast/pretty-second' );

		$this->assertSame( $expected_default, $this->feed_handler->get_derived_guid( '' ) );
		$this->assertSame( $expected_default, $this->feed_handler->get_derived_guid( 'default' ) );
		$this->assertSame( $expected_first, $this->feed_handler->get_derived_guid( 'pretty-first' ) );
		$this->assertSame( $expected_second, $this->feed_handler->get_derived_guid( 'pretty-second' ) );
	}

	/**
	 * Test that full datetime in date_recorded is used as-is for pubDate.
	 */
	public function testPubDateUsesFullDatetimeFromDateRecorded() {
		$post_id = $this->create_episode( '2025-06-15 09:30:00' );
		update_post_meta( $post_id, 'date_recorded', '2025-03-10 14:25:00' );

		$this->setup_global_post( $post_id );

		$pub_date = $this->feed_handler->get_feed_item_pub_date( 'recorded', $post_id );

		$this->assertStringContainsString( '14:25:00', $pub_date );
		$this->assertStringContainsString( '10 Mar 2025', $pub_date );

		wp_reset_postdata();
	}

	/**
	 * Test that date-only date_recorded gets time from post_date (GMT).
	 */
	public function testPubDateAppendsPostTimeWhenDateRecordedHasNoTime() {
		$post_id = $this->create_episode( '2025-06-15 09:30:00' );
		update_post_meta( $post_id, 'date_recorded', '2025-03-10' );

		$this->setup_global_post( $post_id );

		$pub_date = $this->feed_handler->get_feed_item_pub_date( 'recorded', $post_id );

		$this->assertStringContainsString( '10 Mar 2025', $pub_date );
		$this->assertStringContainsString( '09:30:00', $pub_date );

		wp_reset_postdata();
	}

	/**
	 * Test that 'published' pub_date_type uses post_date regardless of date_recorded.
	 */
	public function testPubDateUsesPostDateWhenTypeIsPublished() {
		$post_id = $this->create_episode( '2025-06-15 09:30:00' );
		update_post_meta( $post_id, 'date_recorded', '2025-03-10' );

		$this->setup_global_post( $post_id );

		$pub_date = $this->feed_handler->get_feed_item_pub_date( 'published', $post_id );

		$this->assertStringContainsString( '15 Jun 2025', $pub_date );
		$this->assertStringContainsString( '09:30:00', $pub_date );

		wp_reset_postdata();
	}

	/**
	 * Test that two episodes with the same date-only date_recorded but different post times
	 * produce different pubDates in the feed.
	 */
	public function testSameDateRecordedDifferentPostTimesProduceUniquePubDates() {
		$post_id_1 = $this->create_episode( '2025-06-15 10:00:00' );
		$post_id_2 = $this->create_episode( '2025-06-15 14:30:00' );

		update_post_meta( $post_id_1, 'date_recorded', '2025-03-10' );
		update_post_meta( $post_id_2, 'date_recorded', '2025-03-10' );

		$this->setup_global_post( $post_id_1 );
		$pub_date_1 = $this->feed_handler->get_feed_item_pub_date( 'recorded', $post_id_1 );

		$this->setup_global_post( $post_id_2 );
		$pub_date_2 = $this->feed_handler->get_feed_item_pub_date( 'recorded', $post_id_2 );

		wp_reset_postdata();

		$this->assertNotEquals( $pub_date_1, $pub_date_2 );
		$this->assertStringContainsString( '10:00:00', $pub_date_1 );
		$this->assertStringContainsString( '14:30:00', $pub_date_2 );
	}
}
