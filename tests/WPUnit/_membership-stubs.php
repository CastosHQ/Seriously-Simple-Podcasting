<?php
/**
 * Stand-ins for the membership plugins. Without test data they report no memberships and no restrictions.
 *
 * Test data: ssp_test_levels (user ID => level IDs), ssp_test_own_levels (post ID => level IDs)
 * and ssp_test_mepr_rules (post ID => rules).
 */

namespace {
	function ssp_test_data( $name, $id ) {
		return $GLOBALS[ 'ssp_test_' . $name ][ $id ] ?? array();
	}

	function ssp_test_objects( $ids, $title_key = 'name' ) {
		$objects = array();
		foreach ( $ids as $id ) {
			$objects[] = (object) array(
				'id'       => $id,
				'ID'       => $id,
				$title_key => 'Level ' . $id,
			);
		}
		return $objects;
	}

	function pmpro_getMembershipLevelsForUser( $user_id ) {
		return ssp_test_objects( ssp_test_data( 'levels', $user_id ) );
	}

	function pmpro_get_no_access_message( $content = '', $levels = array() ) {
		return 'Membership required.';
	}

	// Like the real function, prefers the queried object when only its ID matches, and refuses restricted posts in feeds.
	function pmpro_has_membership_access( $post_id = null, $user_id = null, $return_membership_levels = false ) {
		$queried = is_admin() ? null : get_queried_object();
		$post_id = $post_id ? $post_id : get_the_ID();
		if ( ! $post_id ) {
			return true;
		}
		$post = ! empty( $queried->ID ) && $post_id === $queried->ID ? $queried : get_post( $post_id );
		$user = $user_id ? get_userdata( $user_id ) : wp_get_current_user();
		$post = apply_filters( 'pmpro_membership_access_post', $post, $user );
		$ids  = ssp_test_data( 'own_levels', $post->ID );
		$access = ! $ids || ( ! is_feed() && array_intersect( $ids, ssp_test_data( 'levels', $user->ID ) ) );
		$access = apply_filters( 'pmpro_has_membership_access_filter', (bool) $access, $post, $user, ssp_test_objects( $ids ) );
		return $return_membership_levels ? array( $access, $ids, array() ) : $access;
	}

	class MeprRule {
		public $ID;
		public $mepr_type;
		private $rule;

		public function __construct( $rule ) {
			$this->rule      = $rule;
			$this->ID        = 100 + $rule['levels'][0];
			$this->mepr_type = $rule['type'] ?? 'single_podcast';
		}

		public static function get_rules( $post ) {
			$rules = array();
			foreach ( ssp_test_data( 'mepr_rules', $post->ID ) as $rule ) {
				$rules[] = new self( $rule );
			}
			return $rules;
		}

		public function has_dripped( $user_id = false ) {
			return empty( $this->rule['undripped'] );
		}

		public function has_expired( $user_id = false ) {
			return ! empty( $this->rule['expired'] );
		}
	}

	class MeprUser {
		private $id;

		public function __construct( $id = null ) {
			$this->id = $id;
		}

		// The stand-in rules use 100 plus their level as ID, so that a level ID is never a valid rule ID.
		public function has_access_from_rule( $rule_id ) {
			return in_array( $rule_id - 100, ssp_test_data( 'levels', $this->id ), true );
		}
	}

	class LLMS_Student {
		private $id;

		public function __construct( $user = null ) {
			$this->id = $user instanceof \WP_User ? $user->ID : $user;
		}

		public function is_enrolled( $product_id ) {
			return in_array( $product_id, ssp_test_data( 'levels', $this->id ), true );
		}
	}

	// Like the real function, returns a membership ID for enrolled users too.
	function llms_is_post_restricted_by_membership( $post_id, $user_id = null ) {
		$memberships = ssp_test_data( 'own_levels', $post_id );
		$enrolled    = array_intersect( $memberships, ssp_test_data( 'levels', $user_id ) );
		return $enrolled ? reset( $enrolled ) : reset( $memberships );
	}

	function wc_memberships_is_post_content_restricted( $post_id = null ) {
		return (bool) ssp_test_data( 'own_levels', $post_id );
	}

	class SSP_Test_WC_Membership {
		private $plan_id;

		public function __construct( $plan_id ) {
			$this->plan_id = $plan_id;
		}

		public function get_plan_id() {
			return $this->plan_id;
		}
	}

	function wc_memberships_get_user_active_memberships( $user_id = null ) {
		$memberships = array();
		foreach ( ssp_test_data( 'levels', $user_id ) as $plan_id ) {
			$memberships[] = new SSP_Test_WC_Membership( $plan_id );
		}
		return $memberships;
	}
}

// The integrations check their plugin's main class. Defining it would activate them for the whole suite,
// so it only seems to exist while ssp_test_integrations_active is set.
namespace SeriouslySimplePodcasting\Integrations\Paid_Memberships_Pro {
	function class_exists( $name ) {
		return ( 'PMPro_Membership_Level' === $name && ! empty( $GLOBALS['ssp_test_integrations_active'] ) ) || \class_exists( $name );
	}
}

namespace SeriouslySimplePodcasting\Integrations\Memberpress {
	function class_exists( $name ) {
		return ( 'MeprUser' === $name && ! empty( $GLOBALS['ssp_test_integrations_active'] ) );
	}
}

namespace SeriouslySimplePodcasting\Integrations\Lifterlms {
	function class_exists( $name ) {
		return ( 'LifterLMS' === $name && ! empty( $GLOBALS['ssp_test_integrations_active'] ) ) || \class_exists( $name );
	}
}

namespace SeriouslySimplePodcasting\Integrations\Woocommerce {
	function class_exists( $name ) {
		return ( 'WC_Memberships_Loader' === $name && ! empty( $GLOBALS['ssp_test_integrations_active'] ) ) || \class_exists( $name );
	}
}
