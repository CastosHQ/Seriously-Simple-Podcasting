<?php
/**
 * Membership conditions for episode queries.
 *
 * @package SeriouslySimplePodcasting
 */

namespace SeriouslySimplePodcasting\Helpers;

use SeriouslySimplePodcasting\Rest\Castos_Request_Authenticator;
use SeriouslySimplePodcasting\Rest\Episode_Visibility_Query;
use SeriouslySimplePodcasting\Traits\Singleton;
use WP_Query;

/** Builds membership conditions for REST and feed queries. */
class Episode_Membership_Query {
	use Singleton;

	/** Leaves out the episodes the current user has no access to. */
	const MODE_VISITOR = 'visitor';

	/** Leaves out the episodes of every restricted series, whoever asks. */
	const MODE_PUBLIC = 'public';

	/** Query argument with the key of the condition to apply. */
	const CONDITION_ARG = '_ssp_membership_condition';

	/**
	 * Conditions of the prepared queries. Queries carry only the key, so no SQL travels in query arguments.
	 *
	 * @var string[]
	 */
	private $conditions = array();

	/**
	 * Registers the query condition, which REST lists and feeds both need, and the REST hooks.
	 *
	 * @since 3.18.2
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_filter( 'posts_where', array( $this, 'apply_membership_condition' ), PHP_INT_MAX, 2 );
		add_action( 'rest_api_init', array( $this, 'register_rest_hooks' ) );
	}

	/**
	 * Registers collection query hooks.
	 *
	 * @since 3.18.2
	 *
	 * @return void
	 */
	public function register_rest_hooks() {
		add_filter( 'rest_episode_query', array( $this, 'restrict_rest_query' ), PHP_INT_MAX, 2 );
		foreach ( ssp_post_types( true, false ) as $post_type ) {
			add_filter( "rest_{$post_type}_query", array( $this, 'restrict_rest_query' ), PHP_INT_MAX, 2 );
		}
	}

	/**
	 * Applies membership filtering to a REST collection.
	 *
	 * @since 3.18.2
	 *
	 * @param array            $args    Query arguments.
	 * @param \WP_REST_Request $request REST request.
	 * @return array
	 */
	public function restrict_rest_query( $args, $request ) {
		if ( Castos_Request_Authenticator::is_authenticated( $request ) ) {
			return $args;
		}
		$args = $this->prepare_query( $args, self::MODE_VISITOR );
		if ( isset( $args[ self::CONDITION_ARG ], $args['post_type'] ) && 'post' === $args['post_type'] ) {
			$args['ignore_sticky_posts'] = true;
		}
		return $args;
	}

	/**
	 * Checks whether a series has membership requirements.
	 *
	 * @since 3.18.2
	 *
	 * @param int $series_id Series ID.
	 * @return bool
	 */
	public static function is_series_restricted( $series_id ) {
		// Internal hook: each integration reports whether it has requirements for the series.
		return (bool) apply_filters( 'ssp_series_has_membership_requirements', false, $series_id );
	}

	/**
	 * Marks a query with its membership condition, if the mode restricts anything.
	 *
	 * @since 3.18.2
	 *
	 * @param array  $args Query arguments.
	 * @param string $mode One of the MODE_* constants.
	 * @return array
	 */
	public function prepare_query( $args, $mode ) {
		$condition = $this->membership_condition( $mode );
		if ( '' !== $condition ) {
			$key = md5( $condition );

			$this->conditions[ $key ]    = $condition;
			$args[ self::CONDITION_ARG ] = $key;
			$args['suppress_filters']    = false;
		}
		return $args;
	}

	/**
	 * Appends the membership condition to a marked query.
	 *
	 * @since 3.18.2
	 *
	 * @param string   $where Existing condition.
	 * @param WP_Query $query Query being executed.
	 * @return string
	 */
	public function apply_membership_condition( $where, $query ) {
		$key = $query->get( self::CONDITION_ARG );
		if ( ! $key ) {
			return $where;
		}

		// An unknown key returns nothing rather than everything.
		return $where . ' AND (' . ( $this->conditions[ $key ] ?? '1 = 0' ) . ')';
	}

	/**
	 * Builds the condition for one mode, or an empty string when nothing is restricted.
	 *
	 * @since 3.18.2
	 *
	 * @param string $mode One of the MODE_* constants.
	 * @return string
	 */
	private function membership_condition( $mode ) {
		global $wpdb;

		if ( ! has_filter( 'ssp_membership_query_rules' ) ) {
			return '';
		}

		// Read directly: other plugins filter term queries, for example by the requested language.
		$series = $wpdb->get_results(
			$wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s", ssp_series_taxonomy() )
		);
		if ( null === $series || $wpdb->last_error ) {
			return '1 = 0';
		}

		return self::MODE_PUBLIC === $mode ? $this->public_condition( $series ) : $this->visitor_condition( $series );
	}

	/**
	 * Leaves out the episodes of every restricted series, whoever asks.
	 *
	 * @since 3.18.2
	 *
	 * @param object[] $series Series terms.
	 * @return string
	 */
	private function public_condition( $series ) {
		$restricted = array();
		foreach ( $series as $term ) {
			if ( self::is_series_restricted( (int) $term->term_id ) ) {
				$restricted[] = $term->term_id;
			}
		}
		return $restricted ? 'NOT ' . $this->series_exists( $restricted ) : '';
	}

	/**
	 * Leaves out the episodes the current user has no access to, except those they can edit.
	 *
	 * @since 3.18.2
	 *
	 * @param object[] $series Series terms.
	 * @return string
	 */
	private function visitor_condition( $series ) {
		// Internal hook: collects the series rules of each integration for the current user.
		$rules = apply_filters( 'ssp_membership_query_rules', array(), $series, wp_get_current_user() );
		if ( ! $rules ) {
			return '';
		}

		$conditions = array();
		foreach ( $rules as $rule ) {
			$rule_condition = 'NOT ' . $this->series_exists( $rule['denied'] );
			if ( $rule['allowed'] ) {
				$rule_condition .= ' OR ' . $this->series_exists( $rule['allowed'] );
			}
			$conditions[] = "({$rule_condition})";
		}

		$condition = implode( ' AND ', $conditions );
		$editable  = ( new Episode_Visibility_Query() )->get_editable_condition( ssp_post_types( true, false ) );
		return $editable ? "({$condition}) OR {$editable}" : $condition;
	}

	/**
	 * Builds a condition matching the episodes assigned to any of the series, not counting child series.
	 *
	 * @since 3.18.2
	 *
	 * @param int[] $ids Series term IDs.
	 * @return string
	 */
	private function series_exists( $ids ) {
		global $wpdb;
		$ids      = implode( ',', array_map( 'absint', $ids ) );
		$taxonomy = $wpdb->prepare( '%s', ssp_series_taxonomy() );
		return "EXISTS (SELECT 1 FROM {$wpdb->term_relationships} AS ssp_rel INNER JOIN {$wpdb->term_taxonomy} AS ssp_tax ON ssp_tax.term_taxonomy_id = ssp_rel.term_taxonomy_id WHERE ssp_rel.object_id = {$wpdb->posts}.ID AND ssp_tax.taxonomy = {$taxonomy} AND ssp_tax.term_id IN ({$ids}))";
	}
}
