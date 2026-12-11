<?php

define( 'MEMBERFUL_MARKETING_META_KEY', 'memberful_marketing_content' );

// Get marketing content for the frontend
function memberful_marketing_content( $post_id ) {
  $user_id = get_current_user_id();
  $restricted_posts = memberful_wp_post_ids_disallowed_by_post_acl( $user_id );

  if ( isset( $restricted_posts[$post_id] )) {
    $marketing_content = memberful_post_marketing_content( $post_id );
  } else {
    $term = memberful_first_term_restricting_post( $user_id, $post_id );
    $marketing_content = memberful_term_marketing_content( $term );
  }

  $embed = new WP_Embed();
  $marketing_content = $embed->autoembed( $marketing_content );

  return apply_filters( 'memberful_marketing_content', $marketing_content );
}

function memberful_post_marketing_content( $post_id ) {
  return get_post_meta( $post_id, MEMBERFUL_MARKETING_META_KEY, TRUE );
}

function memberful_term_marketing_content( $term_id ) {
  return get_term_meta( $term_id, MEMBERFUL_MARKETING_META_KEY, TRUE );
}

/**
 * Sanitizes marketing content submitted in a request, ready to save.
 *
 * The request value is unslashed first because wp_kses() expects unslashed
 * data, and as of WordPress 7.2 it no longer strips the slash before a double
 * quote. The result is slashed again because update_post_meta() and
 * update_term_meta() unslash what they save.
 *
 * @param string $content The slashed request value.
 * @return string The sanitized content, slashed.
 */
function memberful_wp_sanitize_marketing_content_input( $content ) {
  return wp_slash( trim( memberful_wp_kses_post( wp_unslash( $content ) ) ) );
}

function memberful_wp_update_post_marketing_content( $post_id, $content ) {
  update_post_meta( $post_id, MEMBERFUL_MARKETING_META_KEY, $content );
}

function memberful_wp_update_term_marketing_content( $term_id, $content ) {
  update_term_meta( $term_id, MEMBERFUL_MARKETING_META_KEY, $content );
}

function memberful_wp_marketing_content_explanation() {
  return apply_filters( 'memberful_marketing_content_explanation' , '' );
}
