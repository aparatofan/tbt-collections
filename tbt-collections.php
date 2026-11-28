<?php
/**
 * Plugin Name:       TBT Collections
 * Description:       Groups lessons into collections without touching their single category. A lesson is in one collection at most; each collection keeps its lessons in a hand-made order and has its own archive at /collection/{slug}/. [tbtcol_count] shows how many lessons it holds.
 * Version:           0.3.0
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * Author:            TBT
 * License:           GPL-2.0-or-later
 * Text Domain:       tbt-collections
 */

defined( 'ABSPATH' ) || exit;

define( 'TBTCOL_VERSION', '0.3.0' );

/**
 * Term meta that holds a collection's lesson order (array of post IDs).
 */
const TBTCOL_ORDER_META = 'tbtcol_order';

/* -------------------------------------------------------------------------
 * Taxonomy
 * ---------------------------------------------------------------------- */

/**
 * Register the `tbt_collection` taxonomy on posts.
 *
 * Hierarchical only for core's UI (Quick Edit / Bulk Edit checklists).
 * Collections are not nested, and a lesson is in one collection at most
 * (0.3.0): the edit screen gets a radio box instead of the checkbox box,
 * and every other path is checked by tbtcol_guard().
 *
 * Categories are deliberately left alone: Learning History and the lesson
 * cards rely on every lesson having exactly one.
 */
function tbtcol_register_taxonomy() {
	$labels = array(
		'name'                  => __( 'Collections', 'tbt-collections' ),
		'singular_name'         => __( 'Collection', 'tbt-collections' ),
		'menu_name'             => __( 'Collections', 'tbt-collections' ),
		'all_items'             => __( 'All collections', 'tbt-collections' ),
		'edit_item'             => __( 'Edit collection', 'tbt-collections' ),
		'view_item'             => __( 'View collection', 'tbt-collections' ),
		'update_item'           => __( 'Update collection', 'tbt-collections' ),
		'add_new_item'          => __( 'Add new collection', 'tbt-collections' ),
		'new_item_name'         => __( 'New collection name', 'tbt-collections' ),
		'parent_item'           => __( 'Parent collection', 'tbt-collections' ),
		'parent_item_colon'     => __( 'Parent collection:', 'tbt-collections' ),
		'search_items'          => __( 'Search collections', 'tbt-collections' ),
		'not_found'             => __( 'No collections found.', 'tbt-collections' ),
		'no_terms'              => __( 'No collections', 'tbt-collections' ),
		'filter_by_item'        => __( 'Filter by collection', 'tbt-collections' ),
		'items_list_navigation' => __( 'Collections list navigation', 'tbt-collections' ),
		'items_list'            => __( 'Collections list', 'tbt-collections' ),
		'back_to_items'         => __( '&larr; Go to collections', 'tbt-collections' ),
		'item_link'             => __( 'Collection link', 'tbt-collections' ),
		'item_link_description' => __( 'A link to a collection.', 'tbt-collections' ),
	);

	register_taxonomy(
		'tbt_collection',
		array( 'post' ),
		array(
			'labels'             => $labels,
			'hierarchical'       => true,
			'public'             => true,
			'show_ui'            => true,
			'show_in_rest'       => true,
			'show_admin_column'  => true,
			'show_in_nav_menus'  => true,
			'show_in_quick_edit' => true,
			// The classic checkbox box is replaced by tbtcol_meta_box().
			'meta_box_cb'        => false,
			'rewrite'            => array(
				'slug'       => 'collection',
				'with_front' => false,
			),
		)
	);
}
add_action( 'init', 'tbtcol_register_taxonomy' );

/**
 * Block editor: hide core's taxonomy panel (it allows several collections).
 * The taxonomy stays in REST so writes there go through the guard; the
 * radio box shows in the block editor's meta-box area instead.
 *
 * @param WP_REST_Response $response Taxonomy response.
 * @param WP_Taxonomy      $taxonomy Taxonomy.
 * @return WP_REST_Response
 */
function tbtcol_rest_taxonomy( $response, $taxonomy ) {
	if ( 'tbt_collection' === $taxonomy->name && isset( $response->data['visibility'] ) ) {
		$response->data['visibility']['show_ui'] = false;
	}

	return $response;
}
add_filter( 'rest_prepare_taxonomy', 'tbtcol_rest_taxonomy', 10, 2 );

/* -------------------------------------------------------------------------
 * Order and public API
 * ---------------------------------------------------------------------- */

/**
 * Request cache for tbtcol_lessons(). Dropped whenever terms or order change.
 *
 * @param bool $flush Empty it.
 * @return array
 */
function &tbtcol_cache( $flush = false ) {
	static $cache = array();

	if ( $flush ) {
		$cache = array();
	}

	return $cache;
}

/**
 * Stored order of a collection (post IDs, may hold stale IDs).
 *
 * @param int $term_id Collection term ID.
 * @return int[]
 */
function tbtcol_get_order( $term_id ) {
	$order = get_term_meta( (int) $term_id, TBTCOL_ORDER_META, true );

	return is_array( $order ) ? array_values( array_unique( array_filter( array_map( 'absint', $order ) ) ) ) : array();
}

/**
 * Save a collection's order.
 *
 * @param int   $term_id Collection term ID.
 * @param int[] $order   Post IDs.
 * @return void
 */
function tbtcol_put_order( $term_id, array $order ) {
	update_term_meta( (int) $term_id, TBTCOL_ORDER_META, array_values( array_unique( array_filter( array_map( 'absint', $order ) ) ) ) );
	tbtcol_cache( true );
}

/**
 * Post types the taxonomy is on (only `post` today).
 *
 * @return string[]
 */
function tbtcol_object_types() {
	$tax = get_taxonomy( 'tbt_collection' );

	return $tax ? (array) $tax->object_type : array( 'post' );
}

/**
 * Lessons of a collection, in order: those in `tbtcol_order` that still
 * belong and have the status, then any others by date (oldest first).
 *
 * @param int          $term_id Collection term ID.
 * @param string|array $status  Post status(es). 'any' = every status but trash.
 * @return int[]
 */
function tbtcol_lessons( int $term_id, $status = 'publish' ): array {
	if ( $term_id <= 0 || ! taxonomy_exists( 'tbt_collection' ) ) {
		return array();
	}

	$statuses = 'any' === $status
		? array( 'publish', 'future', 'draft', 'pending', 'private' )
		: array_values( array_filter( array_map( 'sanitize_key', (array) $status ) ) );

	$cache = &tbtcol_cache();
	$key   = $term_id . '|' . implode( ',', $statuses );

	if ( isset( $cache[ $key ] ) ) {
		return $cache[ $key ];
	}

	$members = get_posts(
		array(
			'post_type'        => tbtcol_object_types(),
			'post_status'      => $statuses,
			'fields'           => 'ids',
			'numberposts'      => -1,
			'orderby'          => 'date',
			'order'            => 'ASC',
			'tax_query'        => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				array(
					'taxonomy'         => 'tbt_collection',
					'field'            => 'term_id',
					'terms'            => array( $term_id ),
					'include_children' => false,
				),
			),
			'suppress_filters' => true,
			'no_found_rows'    => true,
		)
	);

	$left    = array_flip( array_map( 'intval', (array) $members ) );
	$ordered = array();

	foreach ( tbtcol_get_order( $term_id ) as $id ) {
		if ( isset( $left[ $id ] ) ) {
			$ordered[] = $id;
			unset( $left[ $id ] );
		}
	}

	$ordered       = array_merge( $ordered, array_keys( $left ) );
	$cache[ $key ] = $ordered;

	return $ordered;
}

/**
 * The lesson's collection, or null.
 *
 * @param int $post_id Post ID.
 * @return WP_Term|null
 */
function tbtcol_post_collection( int $post_id ): ?WP_Term {
	if ( $post_id <= 0 || ! taxonomy_exists( 'tbt_collection' ) ) {
		return null;
	}

	$terms = get_the_terms( $post_id, 'tbt_collection' );

	if ( ! is_array( $terms ) || ! $terms ) {
		return null;
	}

	usort(
		$terms,
		static function ( $a, $b ) {
			return $a->term_id <=> $b->term_id;
		}
	);

	return $terms[0] instanceof WP_Term ? $terms[0] : null;
}

/* -------------------------------------------------------------------------
 * C1 — "Collection" radio box on the lesson edit screen
 * ---------------------------------------------------------------------- */

/**
 * Register the box (classic and block editor) on every post type the
 * taxonomy is on.
 *
 * @return void
 */
function tbtcol_add_meta_box() {
	foreach ( tbtcol_object_types() as $type ) {
		add_meta_box( 'tbtcol_collection', __( 'Collection', 'tbt-collections' ), 'tbtcol_meta_box', $type, 'side', 'default' );
	}
}
add_action( 'add_meta_boxes', 'tbtcol_add_meta_box' );

/**
 * The box: one radio per collection (name + published lesson count), plus
 * "— none —". Hierarchy is ignored.
 *
 * @param WP_Post $post Post being edited.
 * @return void
 */
function tbtcol_meta_box( $post ) {
	$terms   = get_terms(
		array(
			'taxonomy'   => 'tbt_collection',
			'hide_empty' => false,
			'orderby'    => 'name',
		)
	);
	$current = tbtcol_post_collection( (int) $post->ID );
	$current = $current ? $current->term_id : 0;
	$can     = current_user_can( get_taxonomy( 'tbt_collection' )->cap->assign_terms );

	wp_nonce_field( 'tbtcol_save_' . $post->ID, 'tbtcol_nonce' );
	echo '<input type="hidden" name="tbtcol_present" value="1">';
	echo '<ul class="tbtcol-radios" style="margin:0;max-height:260px;overflow:auto">';

	printf(
		'<li><label><input type="radio" name="tbtcol_term" value="0" %1$s %2$s> %3$s</label></li>',
		checked( 0, $current, false ),
		disabled( ! $can, true, false ),
		esc_html__( '— none —', 'tbt-collections' )
	);

	if ( is_array( $terms ) ) {
		foreach ( $terms as $term ) {
			printf(
				'<li><label><input type="radio" name="tbtcol_term" value="%1$d" %2$s %3$s> %4$s <span class="count" style="color:#646970">(%5$d)</span></label></li>',
				(int) $term->term_id,
				checked( (int) $term->term_id, $current, false ),
				disabled( ! $can, true, false ),
				esc_html( $term->name ),
				(int) $term->count
			);
		}
	}

	echo '</ul>';

	if ( ! is_array( $terms ) || ! $terms ) {
		printf(
			'<p class="description">%s</p>',
			esc_html__( 'No collections yet. Add one under Posts → Collections.', 'tbt-collections' )
		);
	}
}

/**
 * Save the box: exactly one collection or none.
 *
 * @param int $post_id Post ID.
 * @return void
 */
function tbtcol_save_meta_box( $post_id ) {
	if ( empty( $_POST['tbtcol_present'] ) || empty( $_POST['tbtcol_nonce'] ) ) {
		return;
	}

	if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['tbtcol_nonce'] ) ), 'tbtcol_save_' . $post_id ) ) {
		return;
	}

	if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
		return;
	}

	if ( ! in_array( get_post_type( $post_id ), tbtcol_object_types(), true ) ) {
		return;
	}

	if ( ! current_user_can( 'edit_post', $post_id ) || ! current_user_can( get_taxonomy( 'tbt_collection' )->cap->assign_terms ) ) {
		return;
	}

	$term_id = isset( $_POST['tbtcol_term'] ) ? absint( $_POST['tbtcol_term'] ) : 0;

	if ( $term_id && ! term_exists( $term_id, 'tbt_collection' ) ) {
		return;
	}

	wp_set_object_terms( $post_id, $term_id ? array( $term_id ) : array(), 'tbt_collection' );
}
add_action( 'save_post', 'tbtcol_save_meta_box' );

/* -------------------------------------------------------------------------
 * C2 — Guard: one collection per lesson on every path
 * C3 — Order upkeep: joiners go to the end, leavers are dropped
 * ---------------------------------------------------------------------- */

/**
 * Term IDs for term_taxonomy IDs of tbt_collection.
 *
 * @param int[] $tt_ids Term taxonomy IDs.
 * @return int[]
 */
function tbtcol_term_ids( array $tt_ids ) {
	$tt_ids = array_values( array_filter( array_map( 'absint', $tt_ids ) ) );

	if ( ! $tt_ids ) {
		return array();
	}

	$ids = get_terms(
		array(
			'taxonomy'         => 'tbt_collection',
			'term_taxonomy_id' => $tt_ids,
			'hide_empty'       => false,
			'fields'           => 'ids',
		)
	);

	return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
}

/**
 * Positions of lessons just dropped from an order in this request, so a
 * refused change can put them back where they were.
 *
 * @return array<int,array<int,int>> post ID → term ID → index.
 */
function &tbtcol_dropped() {
	static $dropped = array();

	return $dropped;
}

/**
 * A lesson left a collection (any path, also post deletion): drop it from
 * the order, remembering where it was.
 *
 * @param int    $object_id Post ID.
 * @param int[]  $tt_ids    Term taxonomy IDs removed.
 * @param string $taxonomy  Taxonomy.
 * @return void
 */
function tbtcol_on_removed( $object_id, $tt_ids, $taxonomy ) {
	if ( 'tbt_collection' !== $taxonomy ) {
		return;
	}

	$dropped = &tbtcol_dropped();

	foreach ( tbtcol_term_ids( (array) $tt_ids ) as $term_id ) {
		$order = tbtcol_get_order( $term_id );
		$index = array_search( (int) $object_id, $order, true );

		if ( false !== $index ) {
			$dropped[ (int) $object_id ][ $term_id ] = (int) $index;
			unset( $order[ $index ] );
			tbtcol_put_order( $term_id, $order );
		}
	}

	tbtcol_cache( true );
}
add_action( 'deleted_term_relationships', 'tbtcol_on_removed', 10, 3 );

/**
 * Put a lesson into a collection's order: back at its old place if it was
 * just dropped in this request, otherwise at the end.
 *
 * @param int $term_id Collection term ID.
 * @param int $post_id Post ID.
 * @return void
 */
function tbtcol_order_add( $term_id, $post_id ) {
	$order = tbtcol_get_order( $term_id );

	if ( in_array( (int) $post_id, $order, true ) ) {
		return;
	}

	$dropped = &tbtcol_dropped();

	if ( isset( $dropped[ $post_id ][ $term_id ] ) ) {
		array_splice( $order, min( $dropped[ $post_id ][ $term_id ], count( $order ) ), 0, array( (int) $post_id ) );
		unset( $dropped[ $post_id ][ $term_id ] );
	} else {
		$order[] = (int) $post_id;
	}

	tbtcol_put_order( $term_id, $order );
}

/**
 * Term taxonomy IDs inserted for each post during the current write
 * (core does not pass the old terms to `set_object_terms` when appending).
 *
 * @return array<int,int[]>
 */
function &tbtcol_inserted() {
	static $inserted = array();

	return $inserted;
}

/**
 * Remember each tbt_collection relationship as it is inserted.
 *
 * @param int    $object_id Post ID.
 * @param int    $tt_id     Term taxonomy ID.
 * @param string $taxonomy  Taxonomy.
 * @return void
 */
function tbtcol_on_inserted( $object_id, $tt_id, $taxonomy ) {
	if ( 'tbt_collection' === $taxonomy ) {
		$inserted                        = &tbtcol_inserted();
		$inserted[ (int) $object_id ][] = (int) $tt_id;
	}
}
add_action( 'added_term_relationship', 'tbtcol_on_inserted', 10, 3 );

/**
 * After any write of a lesson's collections: refuse a result with more than
 * one collection (restore the old ones and queue a notice), otherwise add
 * new members to the end of their collection's order.
 *
 * @param int    $object_id  Post ID.
 * @param array  $terms      Terms given.
 * @param array  $tt_ids     Term taxonomy IDs given.
 * @param string $taxonomy   Taxonomy.
 * @param bool   $append     Whether the terms were added to the old ones.
 * @param array  $old_tt_ids Term taxonomy IDs before the write.
 * @return void
 */
function tbtcol_guard( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
	static $busy = false;

	if ( 'tbt_collection' !== $taxonomy ) {
		return;
	}

	$object_id = (int) $object_id;
	$inserted  = &tbtcol_inserted();
	$new_tt    = $inserted[ $object_id ] ?? array();
	unset( $inserted[ $object_id ] );

	if ( $busy ) {
		return;
	}

	if ( $append ) {
		// Core passes no old terms when appending: old = now minus the
		// relationships this write inserted.
		$final_tt = array_map( 'intval', (array) wp_get_object_terms( $object_id, 'tbt_collection', array( 'fields' => 'tt_ids', 'orderby' => 'none' ) ) );
		$old_tt   = array_values( array_diff( $final_tt, $new_tt ) );
	} else {
		$old_tt   = array_map( 'intval', (array) $old_tt_ids );
		$final_tt = array_map( 'intval', (array) $tt_ids );
	}

	$final_tt = array_values( array_unique( $final_tt ) );
	$old      = tbtcol_term_ids( $old_tt );

	tbtcol_cache( true );

	if ( count( $final_tt ) > 1 ) {
		$busy = true;
		wp_set_object_terms( $object_id, $old, 'tbt_collection' );
		$busy = false;

		// Put back any position the refused write had dropped.
		foreach ( $old as $term_id ) {
			tbtcol_order_add( $term_id, $object_id );
		}

		tbtcol_queue_refusal( $object_id, $old );
		tbtcol_cache( true );
		return;
	}

	foreach ( array_diff( tbtcol_term_ids( $final_tt ), $old ) as $term_id ) {
		tbtcol_order_add( $term_id, $object_id );
	}

	$dropped = &tbtcol_dropped();
	unset( $dropped[ $object_id ] );
}
add_action( 'set_object_terms', 'tbtcol_guard', 10, 6 );

/**
 * Queue the "one collection only" notice for the current user.
 *
 * @param int   $post_id Refused lesson.
 * @param int[] $old     Collections it keeps.
 * @return void
 */
function tbtcol_queue_refusal( $post_id, array $old ) {
	$user_id = get_current_user_id();
	$title   = get_the_title( $post_id );
	$title   = '' !== $title ? $title : '#' . $post_id;

	if ( $old ) {
		$names = array();

		foreach ( $old as $term_id ) {
			$term = get_term( $term_id, 'tbt_collection' );

			if ( $term instanceof WP_Term ) {
				$names[] = $term->name;
			}
		}

		/* translators: 1: lesson title, 2: collection name. */
		$line = sprintf( __( 'TBT Collections: "%1$s" is already in "%2$s". A lesson can be in one collection only — remove it from there first.', 'tbt-collections' ), $title, implode( '", "', $names ) );
	} else {
		/* translators: %s: lesson title. */
		$line = sprintf( __( 'TBT Collections: "%s" was not added to several collections. A lesson can be in one collection only — choose one.', 'tbt-collections' ), $title );
	}

	if ( $user_id <= 0 ) {
		return;
	}

	$name    = 'tbtcol_notices_' . $user_id;
	$notices = get_transient( $name );
	$notices = is_array( $notices ) ? $notices : array();

	$notices[ $post_id ] = $line;
	set_transient( $name, $notices, 5 * MINUTE_IN_SECONDS );
}

/**
 * Show queued refusals once, one line per lesson.
 *
 * @return void
 */
function tbtcol_admin_notices() {
	$name    = 'tbtcol_notices_' . get_current_user_id();
	$notices = get_transient( $name );

	if ( ! is_array( $notices ) || ! $notices ) {
		return;
	}

	delete_transient( $name );

	echo '<div class="notice notice-error is-dismissible">';

	foreach ( $notices as $line ) {
		echo '<p>' . esc_html( $line ) . '</p>';
	}

	echo '</div>';
}
add_action( 'admin_notices', 'tbtcol_admin_notices' );

/* -------------------------------------------------------------------------
 * C3 — "Lessons in this collection" on the Edit collection screen
 * ---------------------------------------------------------------------- */

/**
 * Sortable lesson list in the term form.
 *
 * @param WP_Term $term Collection.
 * @return void
 */
function tbtcol_edit_form_lessons( $term ) {
	$ids = tbtcol_lessons( (int) $term->term_id, 'any' );

	wp_nonce_field( 'tbtcol_order_' . $term->term_id, 'tbtcol_order_nonce' );
	?>
	<tr class="form-field tbtcol-lessons-row">
		<th scope="row"><?php esc_html_e( 'Lessons in this collection', 'tbt-collections' ); ?></th>
		<td>
			<?php if ( ! $ids ) : ?>
				<p class="description"><?php esc_html_e( 'No lessons yet. Choose this collection in a lesson\'s Collection box.', 'tbt-collections' ); ?></p>
			<?php else : ?>
				<p class="description"><?php esc_html_e( 'Drag the lessons into order. The course page follows this order. Changes are saved with Update.', 'tbt-collections' ); ?></p>
				<ol class="tbtcol-sortable">
					<?php
					$n = 0;
					foreach ( $ids as $id ) :
						++$n;
						$status = get_post_status( $id );
						$label  = 'publish' === $status ? '' : get_post_status_object( $status );
						$title  = get_the_title( $id );
						$link   = get_edit_post_link( $id );
						?>
						<li class="tbtcol-item">
							<input type="hidden" name="tbtcol_order[]" value="<?php echo (int) $id; ?>">
							<span class="tbtcol-handle dashicons dashicons-menu" aria-hidden="true" title="<?php esc_attr_e( 'Drag to reorder', 'tbt-collections' ); ?>"></span>
							<span class="tbtcol-pos"><?php echo (int) $n; ?></span>
							<span class="tbtcol-title">
								<?php if ( $link ) : ?>
									<a href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( '' !== $title ? $title : '#' . $id ); ?></a>
								<?php else : ?>
									<?php echo esc_html( '' !== $title ? $title : '#' . $id ); ?>
								<?php endif; ?>
								<?php if ( $label ) : ?>
									<em class="tbtcol-status">— <?php echo esc_html( $label->label ); ?></em>
								<?php endif; ?>
							</span>
							<label class="tbtcol-remove">
								<input type="checkbox" name="tbtcol_remove[]" value="<?php echo (int) $id; ?>">
								<span><?php esc_html_e( 'Remove', 'tbt-collections' ); ?></span>
							</label>
						</li>
					<?php endforeach; ?>
				</ol>
			<?php endif; ?>
		</td>
	</tr>
	<?php
}
add_action( 'tbt_collection_edit_form_fields', 'tbtcol_edit_form_lessons' );

/**
 * Save the order and removals with the term form.
 *
 * @param int $term_id Collection term ID.
 * @return void
 */
function tbtcol_save_term_order( $term_id ) {
	if ( empty( $_POST['tbtcol_order_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['tbtcol_order_nonce'] ) ), 'tbtcol_order_' . $term_id ) ) {
		return;
	}

	if ( ! current_user_can( 'edit_term', $term_id ) ) {
		return;
	}

	$posted  = isset( $_POST['tbtcol_order'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['tbtcol_order'] ) ) : array();
	$removed = isset( $_POST['tbtcol_remove'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['tbtcol_remove'] ) ) : array();

	foreach ( $removed as $post_id ) {
		if ( $post_id && current_user_can( 'edit_post', $post_id ) ) {
			wp_remove_object_terms( $post_id, (int) $term_id, 'tbt_collection' );
		}
	}

	tbtcol_cache( true );

	// The posted order first, then members not on the form (joined meanwhile).
	$members = tbtcol_lessons( (int) $term_id, 'any' );
	$keep    = array_flip( $members );
	$order   = array();

	foreach ( $posted as $id ) {
		if ( isset( $keep[ $id ] ) ) {
			$order[] = $id;
			unset( $keep[ $id ] );
		}
	}

	foreach ( $members as $id ) {
		if ( isset( $keep[ $id ] ) ) {
			$order[] = $id;
		}
	}

	tbtcol_put_order( (int) $term_id, $order );
}
add_action( 'edited_tbt_collection', 'tbtcol_save_term_order' );

/**
 * Sortable script and styles on the Edit collection screen only.
 *
 * @param string $hook Admin page hook.
 * @return void
 */
function tbtcol_admin_assets( $hook ) {
	if ( 'term.php' !== $hook || empty( $_GET['taxonomy'] ) || 'tbt_collection' !== $_GET['taxonomy'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen check only.
		return;
	}

	wp_enqueue_script( 'jquery-ui-sortable' );
	wp_add_inline_script(
		'jquery-ui-sortable',
		'jQuery(function($){'
		. 'var $l=$(".tbtcol-sortable");if(!$l.length){return;}'
		. 'function n(){$l.children("li").each(function(i){$(this).find(".tbtcol-pos").text(i+1);});}'
		. '$l.sortable({handle:".tbtcol-handle",axis:"y",items:"> li",placeholder:"tbtcol-ph",forcePlaceholderSize:true,update:n});'
		. '$l.on("change",".tbtcol-remove input",function(){$(this).closest("li").toggleClass("is-removed",this.checked);});'
		. '});'
	);

	wp_register_style( 'tbtcol-admin', false, array(), TBTCOL_VERSION );
	wp_enqueue_style( 'tbtcol-admin' );
	wp_add_inline_style(
		'tbtcol-admin',
		'.tbtcol-sortable{margin:8px 0 0;max-width:720px;list-style:none;border:1px solid #c3c4c7;border-radius:4px;background:#fff}'
		. '.tbtcol-item{display:flex;align-items:center;gap:10px;margin:0;padding:8px 10px;border-top:1px solid #f0f0f1;min-height:28px}'
		. '.tbtcol-item:first-child{border-top:0}'
		. '.tbtcol-handle{cursor:move;color:#8c8f94}'
		. '.tbtcol-pos{min-width:2em;color:#646970;font-variant-numeric:tabular-nums}'
		. '.tbtcol-title{flex:1}'
		. '.tbtcol-status{color:#646970}'
		. '.tbtcol-remove{white-space:nowrap;color:#b32d2e}'
		. '.tbtcol-remove input{margin:0 4px 0 0!important;width:auto!important}'
		. '.tbtcol-item.is-removed .tbtcol-title{text-decoration:line-through;opacity:.6}'
		. '.tbtcol-ph{height:36px;background:#f0f6fc;border:1px dashed #2271b1;margin:0}'
	);
}
add_action( 'admin_enqueue_scripts', 'tbtcol_admin_assets' );

/* -------------------------------------------------------------------------
 * C4 — Collections list: Lessons (published / total) and Course columns
 * ---------------------------------------------------------------------- */

/**
 * Columns: core "Count" becomes "Lessons"; "Course" only when a plugin
 * (TBT Access) fills it through the `tbtcol_course_column` filter.
 *
 * @param array $columns Columns.
 * @return array
 */
function tbtcol_list_columns( $columns ) {
	$out = array();

	foreach ( $columns as $key => $label ) {
		if ( 'posts' === $key ) {
			$out['tbtcol_lessons'] = __( 'Lessons', 'tbt-collections' );

			if ( has_filter( 'tbtcol_course_column' ) ) {
				$out['tbtcol_course'] = __( 'Course', 'tbt-collections' );
			}

			continue;
		}

		$out[ $key ] = $label;
	}

	return $out;
}
add_filter( 'manage_edit-tbt_collection_columns', 'tbtcol_list_columns' );

/**
 * Column cells.
 *
 * @param string $content Cell HTML.
 * @param string $column  Column key.
 * @param int    $term_id Term ID.
 * @return string
 */
function tbtcol_list_cell( $content, $column, $term_id ) {
	if ( 'tbtcol_lessons' === $column ) {
		$published = count( tbtcol_lessons( (int) $term_id, 'publish' ) );
		$total     = count( tbtcol_lessons( (int) $term_id, 'any' ) );
		$term      = get_term( (int) $term_id, 'tbt_collection' );
		$url       = $term instanceof WP_Term ? admin_url( 'edit.php?tbt_collection=' . rawurlencode( $term->slug ) ) : '';

		return sprintf( '<a href="%1$s">%2$d / %3$d</a>', esc_url( $url ), $published, $total );
	}

	if ( 'tbtcol_course' === $column ) {
		/**
		 * HTML for the Course cell of a collection (TBT Access fills it).
		 *
		 * @param string $html    Cell HTML ('' when nothing to show).
		 * @param int    $term_id Collection term ID.
		 */
		$html = (string) apply_filters( 'tbtcol_course_column', '', (int) $term_id );

		return '' !== $html ? wp_kses_post( $html ) : '—';
	}

	return $content;
}
add_filter( 'manage_tbt_collection_custom_column', 'tbtcol_list_cell', 10, 3 );

/* -------------------------------------------------------------------------
 * Posts list filter and [tbtcol_count] (unchanged from 0.2.0)
 * ---------------------------------------------------------------------- */

/**
 * Add an "All collections" dropdown to the Posts list.
 *
 * The select is named after the taxonomy's query var and submits slugs, so
 * core turns `?tbt_collection={slug}` into the tax query on its own. The
 * "All collections" option submits 0, which WP_Query treats as empty and
 * ignores.
 *
 * @param string $post_type The post type of the list being shown.
 */
function tbtcol_admin_filter( $post_type ) {
	if ( 'post' !== $post_type ) {
		return;
	}

	$selected = isset( $_GET['tbt_collection'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter.
		? sanitize_title( wp_unslash( $_GET['tbt_collection'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		: '';

	wp_dropdown_categories(
		array(
			'taxonomy'        => 'tbt_collection',
			'name'            => 'tbt_collection',
			'value_field'     => 'slug',
			'show_option_all' => __( 'All collections', 'tbt-collections' ),
			'hide_empty'      => false,
			'selected'        => $selected,
		)
	);
}
add_action( 'restrict_manage_posts', 'tbtcol_admin_filter' );

/**
 * [tbtcol_count] — number of published lessons in a collection.
 *
 * On a collection archive it counts the collection being viewed, so one
 * Theme Builder template works for every collection. `slug="..."` counts a
 * specific collection anywhere else. Outputs just the number.
 *
 * @param array|string $atts Shortcode attributes.
 * @return string
 */
function tbtcol_count_shortcode( $atts ) {
	$atts = shortcode_atts( array( 'slug' => '' ), $atts, 'tbtcol_count' );

	$term = '' !== $atts['slug']
		? get_term_by( 'slug', sanitize_title( $atts['slug'] ), 'tbt_collection' )
		: get_queried_object();

	if ( ! $term instanceof WP_Term || 'tbt_collection' !== $term->taxonomy ) {
		return '0';
	}

	return (string) (int) $term->count;
}
add_shortcode( 'tbtcol_count', 'tbtcol_count_shortcode' );

/* -------------------------------------------------------------------------
 * Activation
 * ---------------------------------------------------------------------- */

/**
 * Activation: register the taxonomy, then flush rewrite rules so
 * /collection/{slug}/ resolves straight away. (0.3.0: no seeded collection.)
 */
function tbtcol_activate() {
	tbtcol_register_taxonomy();
	flush_rewrite_rules();
}
register_activation_hook( __FILE__, 'tbtcol_activate' );

/**
 * Deactivation: flush rewrite rules only. Collections, their lesson
 * assignments and their order are data and are kept — there is deliberately
 * no uninstall.php.
 */
function tbtcol_deactivate() {
	flush_rewrite_rules();
}
register_deactivation_hook( __FILE__, 'tbtcol_deactivate' );
