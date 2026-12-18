<?php
/**
 * Tests for the signed-in marker the cache check reads.
 *
 * @package Memberful
 */

/**
 * Class Tests_Signed_In_Marker
 */
class Tests_Signed_In_Marker extends WP_UnitTestCase {

  /**
   * What wp_head prints.
   *
   * @return string
   */
  private function head() {
    ob_start();
    do_action( 'wp_head' );

    return ob_get_clean();
  }

  /**
   * Leave the screen as the next test expects it.
   */
  public function tear_down() {
    set_current_screen( 'front' );

    parent::tear_down();
  }

  /**
   * Pages for signed-out visitors say no.
   */
  public function test_says_no_to_signed_out_visitors() {
    $head = $this->head();

    $this->assertStringContainsString( '<meta name="memberful-signed-in" content="no">' . "\n", $head );
    $this->assertSame( 1, substr_count( $head, 'memberful-signed-in' ) );
  }

  /**
   * Pages for signed-in visitors say yes, and nothing about who.
   */
  public function test_says_yes_to_signed_in_visitors() {
    $user_id = self::factory()->user->create( array( 'user_login' => 'marker-member' ) );
    wp_set_current_user( $user_id );

    $head = $this->head();

    $this->assertStringContainsString( '<meta name="memberful-signed-in" content="yes">' . "\n", $head );
    $this->assertStringNotContainsString( 'marker-member', $head );
    $this->assertStringNotContainsString( '"' . $user_id . '"', $head );
  }

  /**
   * Pages in wp-admin don't get it, even when something there fires wp_head.
   */
  public function test_not_printed_in_wp_admin() {
    wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
    set_current_screen( 'dashboard' );

    ob_start();
    Memberful_Wp_Sign_In_Test::print_signed_in_marker();

    $this->assertSame( '', ob_get_clean() );
  }
}
