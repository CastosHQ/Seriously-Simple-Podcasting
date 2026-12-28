<?php
/**
 * Episode Visibility Query class.
 *
 * @package SeriouslySimplePodcasting
 * @since 3.18.1
 */

namespace SeriouslySimplePodcasting\Rest;

use WP_Post_Type;
use WP_Query;

/**
 * Runs episode queries limited to the episodes the current user may read, so that
 * items, totals and page counts agree with the per-item read check.
 *
 * @package SeriouslySimplePodcasting
 * @since 3.18.1
 */
class Episode_Visibility_Query {

	/**
	 * Runs one episode query limited to the episodes the current user may read.
	 *
	 * @since 3.18.1
	 *
	 * @param array  $query_args Query arguments after all query filters.
	 * @param string $context    Requested REST context.
	 *
	 * @return WP_Query
	 */
	public function query( $query_args, $context ) {
		$posts_query      = new WP_Query();
		$visibility_where = $this->get_where_clause( $query_args, $context );

		if ( '' === $visibility_where ) {
			$posts_query->query( $query_args );

			return $posts_query;
		}

		$where_filter = function ( $where, $query ) use ( $posts_query, $visibility_where ) {
			return $query === $posts_query ? $where . $visibility_where : $where;
		};

		add_filter( 'posts_where', $where_filter, 10, 2 );

		try {
			$posts_query->query( $query_args );
		} finally {
			remove_filter( 'posts_where', $where_filter, 10 );
		}

		return $posts_query;
	}

	/**
	 * Builds the visibility condition for the queried post types and statuses.
	 *
	 * Only post types exposed in the REST API are returned, as the per-item check requires. In view context,
	 * public statuses of those types are readable by everyone. In edit context, every status needs the same
	 * edit rights as the per-item edit check, so published episodes count only when the user may edit them.
	 *
	 * @since 3.18.1
	 *
	 * @param array  $query_args Query arguments after all query filters.
	 * @param string $context    Requested REST context.
	 *
	 * @return string Empty when the current user may read every queried episode.
	 */
	private function get_where_clause( $query_args, $context ) {
		$post_types = (array) $query_args['post_type'];
		if ( in_array( 'any', $post_types, true ) ) {
			$post_types = array_merge(
				get_post_types( array( 'exclude_from_search' => false ), 'names' ),
				array_diff( $post_types, array( 'any' ) )
			);
		}
		$post_types = array_values( array_unique( $post_types ) );
		$rest_types = array_values( array_filter( $post_types, array( $this, 'is_rest_post_type' ) ) );

		$is_edit     = 'edit' === $context;
		$post_status = isset( $query_args['post_status'] ) ? $query_args['post_status'] : 'any';
		if (
			! $is_edit
			&& array( 'publish' ) === array_values( (array) $post_status )
			&& count( $rest_types ) === count( $post_types )
		) {
			return '';
		}

		$restricted_statuses = get_post_stati( array( 'public' => false ), 'objects' );
		$clauses             = array();
		if ( $is_edit ) {
			$restricted_statuses = array_merge( get_post_stati( array( 'public' => true ), 'objects' ), $restricted_statuses );
		} elseif ( ! empty( $rest_types ) ) {
			$public_statuses = array_unique( array_merge( array( 'publish' ), get_post_stati( array( 'public' => true ) ) ) );
			$clauses[]       = '(' . $this->get_in_clause( 'post_status', $public_statuses ) . ' AND '
				. $this->get_in_clause( 'post_type', $rest_types ) . ')';
		}
		$user_id           = get_current_user_id();
		$full_access_types = array();

		foreach ( $post_types as $post_type ) {
			$type_clause = $this->get_post_type_clause( $post_type, $restricted_statuses, $context, $user_id );
			if ( null === $type_clause ) {
				$full_access_types[] = $post_type;
			} elseif ( '' !== $type_clause ) {
				$clauses[] = $type_clause;
			}
		}

		if ( count( $full_access_types ) === count( $post_types ) ) {
			return '';
		}

		if ( ! empty( $full_access_types ) ) {
			$clauses[] = $this->get_in_clause( 'post_type', $full_access_types );
		}

		if ( empty( $clauses ) ) {
			return ' AND 1 = 0';
		}

		return ' AND (' . implode( ' OR ', $clauses ) . ')';
	}

	/**
	 * Builds the condition for the episodes of the given post types that the current user may edit.
	 *
	 * @since 3.18.2
	 *
	 * @param string[] $post_types Post types.
	 *
	 * @return string Empty when the user may edit none of them.
	 */
	public function get_editable_condition( $post_types ) {
		$statuses = get_post_stati( array(), 'objects' );
		$clauses  = array();
		foreach ( $post_types as $post_type ) {
			$clause = $this->get_post_type_clause( $post_type, $statuses, 'edit', get_current_user_id() );
			if ( null === $clause ) {
				$clause = $this->get_in_clause( 'post_type', array( $post_type ) );
			}
			if ( '' !== $clause ) {
				$clauses[] = $clause;
			}
		}

		return $clauses ? '(' . implode( ' OR ', $clauses ) . ')' : '';
	}

	/**
	 * Builds the condition for the episodes of one post type, in statuses that need rights, that the current
	 * user may receive.
	 *
	 * @since 3.18.1
	 *
	 * @param string   $post_type           Queried post type.
	 * @param object[] $restricted_statuses Registered statuses that need rights, keyed by name.
	 * @param string   $context             Requested REST context.
	 * @param int      $user_id             Current user ID.
	 *
	 * @return string|null Null when the user may receive every episode of the type; an empty string when none of
	 *                     its episodes in those statuses.
	 */
	private function get_post_type_clause( $post_type, $restricted_statuses, $context, $user_id ) {
		global $wpdb;

		if ( ! $this->is_rest_post_type( $post_type ) ) {
			return '';
		}

		$post_type_object = get_post_type_object( $post_type );

		if ( ! $post_type_object->map_meta_cap ) {
			$capability = 'edit' === $context ? $post_type_object->cap->edit_post : $post_type_object->cap->read_post;

			return current_user_can( $capability ) ? null : '';
		}

		$all_statuses    = array();
		$own_statuses    = array();
		$others_statuses = array();
		foreach ( $restricted_statuses as $status => $status_object ) {
			$access_level = $this->get_status_access_level( $post_type_object, $status, $status_object, $context, $user_id );
			if ( 'all' === $access_level ) {
				$all_statuses[] = $status;
			} elseif ( 'own' === $access_level ) {
				$own_statuses[] = $status;
			} elseif ( 'others' === $access_level ) {
				$others_statuses[] = $status;
			}
		}

		if ( count( $all_statuses ) === count( $restricted_statuses ) ) {
			return null;
		}

		$status_clauses = array();
		if ( ! empty( $all_statuses ) ) {
			$status_clauses[] = $this->get_in_clause( 'post_status', $all_statuses );
		}
		if ( ! empty( $own_statuses ) ) {
			$status_clauses[] = '(' . $this->get_in_clause( 'post_status', $own_statuses ) . ' AND '
				. $wpdb->prepare( "{$wpdb->posts}.post_author = %d", $user_id ) . ')';
		}
		if ( ! empty( $others_statuses ) ) {
			$status_clauses[] = '(' . $this->get_in_clause( 'post_status', $others_statuses ) . ' AND '
				. $wpdb->prepare( "{$wpdb->posts}.post_author <> %d", $user_id ) . ')';
		}

		if ( empty( $status_clauses ) ) {
			return '';
		}

		return $wpdb->prepare( "({$wpdb->posts}.post_type = %s AND (", $post_type )
			. implode( ' OR ', $status_clauses ) . '))';
	}

	/**
	 * Determines the current user's access level for one status that needs rights, for a post type that maps
	 * meta capabilities. Mirrors core's `read_post` and `edit_post` mapping.
	 *
	 * @since 3.18.1
	 *
	 * @param WP_Post_Type $post_type_object Post type object.
	 * @param string       $status           Post status.
	 * @param object       $status_object    Post status object.
	 * @param string       $context          Requested REST context.
	 * @param int          $user_id          Current user ID.
	 *
	 * @return string all, own, others (other authors' posts only), or none.
	 */
	private function get_status_access_level( $post_type_object, $status, $status_object, $context, $user_id ) {
		$caps = $post_type_object->cap;

		$is_published       = in_array( $status, array( 'publish', 'future' ), true );
		$own_capability     = 'edit' === $context
			? ( $is_published ? $caps->edit_published_posts : $caps->edit_posts )
			: $caps->read;
		$other_capabilities = ( 'edit' !== $context && ! empty( $status_object->private ) )
			? array( $caps->read_private_posts )
			: array( $caps->edit_others_posts );

		if ( $is_published ) {
			$other_capabilities[] = $caps->edit_published_posts;
		} elseif ( 'edit' === $context && 'private' === $status ) {
			$other_capabilities[] = $caps->edit_private_posts;
		}

		$has_own_access   = $user_id > 0 && current_user_can( $own_capability );
		$has_other_access = ! in_array( false, array_map( 'current_user_can', $other_capabilities ), true );

		if ( $has_own_access ) {
			return $has_other_access ? 'all' : 'own';
		}

		return $has_other_access ? 'others' : 'none';
	}

	/**
	 * Reports whether a post type is registered and exposed in the REST API, as the per-item check requires.
	 *
	 * @since 3.18.1
	 *
	 * @param string $post_type Post type name.
	 *
	 * @return bool
	 */
	private function is_rest_post_type( $post_type ) {
		$post_type_object = get_post_type_object( $post_type );

		return $post_type_object && ! empty( $post_type_object->show_in_rest );
	}

	/**
	 * Builds a prepared `IN (...)` condition on one posts table column.
	 *
	 * @since 3.18.1
	 *
	 * @param string   $column Posts table column, never user input.
	 * @param string[] $values Values to match.
	 *
	 * @return string
	 */
	private function get_in_clause( $column, $values ) {
		global $wpdb;

		$placeholders = implode( ', ', array_fill( 0, count( $values ), '%s' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The column is internal and the placeholders are built above.
		return $wpdb->prepare( "{$wpdb->posts}.{$column} IN ({$placeholders})", array_values( $values ) );
	}
}
