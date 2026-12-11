<?php
/**
 * Tests for saving per-post and per-term marketing content from a request.
 *
 * @package Memberful
 */

/**
 * Class Tests_Marketing_Content_Save
 */
class Tests_Marketing_Content_Save extends WP_UnitTestCase {

  /**
   * Marketing content with the markup that WordPress 7.2's wp_kses() corrupts
   * when given slashed data: double-quoted attributes, an https link, and a
   * mailto link. It also has a literal backslash, which the save would strip
   * if the content weren't slashed again after kses.
   */
  const CONTENT = '<p class="tnc">Join <a href="https://example.com/">here</a> or <a href="mailto:hello@example.com">email us</a>. C:\\path</p>';

  /**
   * The request data the suite runs with, restored after each test.
   *
   * @var array
   */
  private $original_post;

  /**
   * Make an administrator the current user, and keep the suite's request data
   * to restore.
   */
  public function set_up() {
    parent::set_up();

    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Remembered as-is so the suite gets it back untouched.
    $this->original_post = $_POST;

    wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
  }

  /**
   * Restore the suite's request data.
   */
  public function tear_down() {
    $_POST = $this->original_post;

    parent::tear_down();
  }

  /**
   * Quoted attributes, link protocols, and backslashes survive sanitizing.
   */
  public function test_sanitized_input_keeps_attributes_protocols_and_backslashes() {
    $sanitized = memberful_wp_sanitize_marketing_content_input( wp_slash( self::CONTENT ) );

    $this->assertSame( self::CONTENT, wp_unslash( $sanitized ) );
  }

  /**
   * Sanitizing still removes event handlers and scripts.
   */
  public function test_sanitized_input_still_removes_disallowed_markup() {
    $sanitized = memberful_wp_sanitize_marketing_content_input( wp_slash( '<p onclick="alert(1)">Hi</p><script>alert(1)</script>' ) );

    $this->assertStringNotContainsString( 'onclick', wp_unslash( $sanitized ) );
    $this->assertStringNotContainsString( '<script', wp_unslash( $sanitized ) );
  }

  /**
   * Saving the post metabox stores the marketing content as submitted.
   */
  public function test_saving_a_post_stores_the_content_unchanged() {
    $post_id = self::factory()->post->create();

    $this->submit_post_metabox( $post_id, self::CONTENT );

    $this->assertSame( self::CONTENT, memberful_post_marketing_content( $post_id ) );
  }

  /**
   * Saving the post again with the stored content leaves it unchanged.
   */
  public function test_saving_a_post_again_does_not_change_the_stored_content() {
    $post_id = self::factory()->post->create();

    $this->submit_post_metabox( $post_id, self::CONTENT );
    $this->submit_post_metabox( $post_id, memberful_post_marketing_content( $post_id ) );

    $this->assertSame( self::CONTENT, memberful_post_marketing_content( $post_id ) );
  }

  /**
   * Saving the term metabox stores the marketing content as submitted.
   */
  public function test_saving_a_term_stores_the_content_unchanged() {
    $term_id = self::factory()->category->create();

    $_POST = wp_slash(
      array(
        'memberful_nonce'             => wp_create_nonce( $this->metabox_nonce_action() ),
        'memberful_marketing_content' => self::CONTENT,
      )
    );

    memberful_wp_save_term_metadata( $term_id );

    $this->assertSame( self::CONTENT, memberful_term_marketing_content( $term_id ) );
  }

  /**
   * Submit the post metabox with the slashes WordPress adds to request data.
   *
   * @param int    $post_id           The post being saved.
   * @param string $marketing_content The marketing content field's value.
   */
  private function submit_post_metabox( $post_id, $marketing_content ) {
    $_POST = wp_slash(
      array(
        'memberful_nonce'             => wp_create_nonce( $this->metabox_nonce_action() ),
        'post_type'                   => 'post',
        'memberful_marketing_content' => $marketing_content,
      )
    );

    memberful_wp_save_postdata( $post_id );
  }

  /**
   * The nonce action the post and term metaboxes and their save handlers share.
   *
   * @return string
   */
  private function metabox_nonce_action() {
    return plugin_basename( MEMBERFUL_DIR . '/src/metabox.php' );
  }
}
