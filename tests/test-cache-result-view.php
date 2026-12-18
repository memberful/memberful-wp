<?php
/**
 * Tests for the cache check's result partial.
 *
 * @package Memberful
 */

/**
 * Class Tests_Cache_Result_View
 */
class Tests_Cache_Result_View extends WP_UnitTestCase {

  /**
   * A load as the browser reports it.
   *
   * @param string $marker  'yes', 'no', or 'missing'.
   * @param array  $headers List of array( name, value ).
   * @return array
   */
  private function load( $marker, $headers = array() ) {
    return array(
      'status'  => 200,
      'headers' => $headers,
      'marker'  => $marker,
    );
  }

  /**
   * The result for these loads, checking its reason.
   *
   * @param string $kind  Expected reason.
   * @param array  $pages Page label => array( signed-out load, signed-in load ).
   * @return array
   */
  private function decided( $kind, $pages ) {
    $reported = array();

    foreach ( $pages as $page => $loads ) {
      $reported[] = array(
        'page'       => $page,
        'url'        => 'home' === $page ? 'https://example.com/' : 'https://example.com/members-update/',
        'signed_out' => $loads[0],
        'signed_in'  => $loads[1],
      );
    }

    $result = Memberful_Wp_Cache_Check::decide( Memberful_Wp_Cache_Check::report_from_browser( null, null, null, wp_json_encode( $reported ) ) );

    $this->assertSame( $kind, $result['kind'] );

    return $result;
  }

  /**
   * The rendered partial.
   *
   * @param array $result The cache check's result.
   * @return string
   */
  private function render( $result ) {
    return Memberful_Wp_Sign_In_Test_Admin::render_cache_result( $result );
  }

  /**
   * The rendered partial's text, with whitespace between tags collapsed and entities decoded.
   *
   * @param array $result The cache check's result.
   * @return string
   */
  private function text( $result ) {
    return html_entity_decode( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $this->render( $result ) ) ), ENT_QUOTES );
  }

  /**
   * Assert the HTML has a Technical details section with the result's text, or none.
   *
   * @param array|null $result The result whose details it should show, or null for none.
   * @param string     $html   Rendered result.
   */
  private function assert_technical_details( $result, $html ) {
    if ( null === $result ) {
      $this->assertStringNotContainsString( 'Technical details', $html );
    } else {
      $this->assertStringContainsString( '<summary>Technical details</summary>', $html );
      $this->assertStringContainsString( '<pre>' . esc_html( Memberful_Wp_Cache_Check::technical_details( $result ) ) . '</pre>', $html );
    }
  }

  /**
   * Assert the HTML offers Memberful support with the technical details.
   *
   * @param string $html Rendered result.
   */
  private function assert_offers_support( $html ) {
    $this->assertStringContainsString( '<a href="mailto:info@memberful.com">Memberful support</a> and include the technical details below.', $html );
  }

  /**
   * Assert the status tag shows this label with this notice color.
   *
   * @param string $label        Status label.
   * @param string $notice_class Notice class, or '' for the plain notice.
   * @param string $html         Rendered result.
   */
  private function assert_status( $label, $notice_class, $html ) {
    $this->assertStringContainsString( '<strong>Cache check</strong>', $html );
    $this->assertMatchesRegularExpression( '#memberful-sign-in-result__status--[a-z_]+">' . preg_quote( esc_html( $label ), '#' ) . '</span>#', $html );

    if ( '' === $notice_class ) {
      $this->assertStringNotContainsString( 'notice-', $html );
    } else {
      $this->assertStringContainsString( ' ' . $notice_class . '"', $html );
    }
  }

  /**
   * Running, naming the pages it loads.
   */
  public function test_running() {
    $both = array(
      'kind'  => 'running',
      'pages' => array( array( 'page' => 'home' ), array( 'page' => 'newest_post' ) ),
    );
    $home = array(
      'kind'  => 'running',
      'pages' => array( array( 'page' => 'home' ) ),
    );

    $html = $this->render( $both );

    $this->assert_status( 'Running', 'notice-info', $html );
    $this->assertStringContainsString( '<p>Your browser is loading your home page and newest post, signed out and then signed in.</p>', $html );
    $this->assert_technical_details( null, $html );
    $this->assertStringContainsString( '<p>Your browser is loading your home page, signed out and then signed in.</p>', $this->render( $home ) );
  }

  /**
   * The signed-in load got the signed-out copy, naming the page.
   */
  public function test_failed() {
    $result = $this->decided(
      'failed',
      array(
        'home'        => array( $this->load( 'no' ), $this->load( 'yes' ) ),
        'newest_post' => array( $this->load( 'no' ), $this->load( 'no' ) ),
      )
    );
    $html   = $this->render( $result );
    $text   = $this->text( $result );

    $this->assert_status( 'Failed', 'notice-error', $html );
    $this->assertStringContainsString( "Members see signed-out pages after they sign in. You're signed in, but for your newest post the cache sent you the copy it saved for signed-out visitors.", $text );
    $this->assertStringContainsString( '<p>Ask your hosting service to bypass the cache for any request with a cookie whose name starts with <code>wordpress_logged_in_</code>.</p>', $html );
    $this->assertStringContainsString( "If your hosting service can't help, contact", $text );
    $this->assert_offers_support( $html );
    $this->assert_technical_details( $result, $html );
    $this->assertStringNotContainsString( 'Signed-out visitors can see', $text );
  }

  /**
   * The signed-out load got a signed-in copy, naming the page.
   */
  public function test_failed_leak() {
    $result = $this->decided(
      'failed_leak',
      array(
        'home'        => array( $this->load( 'no' ), $this->load( 'yes' ) ),
        'newest_post' => array( $this->load( 'yes' ), $this->load( 'yes' ) ),
      )
    );
    $html   = $this->render( $result );
    $text   = $this->text( $result );

    $this->assert_status( 'Failed', 'notice-error', $html );
    $this->assertStringContainsString( "Signed-out visitors can see pages saved for signed-in visitors. Signed out, you got a signed-in copy of your newest post, which can show members-only content or a signed-in visitor's name.", $text );
    $this->assertStringContainsString( 'starts with <code>wordpress_logged_in_</code>.</p>', $html );
    $this->assert_offers_support( $html );
    $this->assert_technical_details( $result, $html );
    $this->assertStringNotContainsString( 'Members see signed-out pages', $text );
  }

  /**
   * Browsers may keep the signed-out page, naming the page.
   */
  public function test_failed_browser() {
    $reusable = array( array( 'cache-control', 'public, max-age=3600' ) );
    $result   = $this->decided(
      'failed_browser',
      array(
        'home'        => array( $this->load( 'no' ), $this->load( 'yes' ) ),
        'newest_post' => array( $this->load( 'no', $reusable ), array_merge( $this->load( 'no', $reusable ), array( 'from_browser' => true ) ) ),
      )
    );
    $html     = $this->render( $result );
    $text     = $this->text( $result );

    $this->assert_status( 'Failed', 'notice-error', $html );
    $this->assertStringContainsString( 'Members may keep seeing signed-out pages after they sign in. Browsers can keep a copy of the signed-out version of your newest post, so a member who saw it signed out gets that copy again after signing in, until it expires or they refresh.', $text );
    $this->assertStringContainsString( "<p class=\"description\">When the test loaded this page signed in, your browser used a saved copy, so the test couldn't check your hosting service's cache for it. After this is fixed, clear your browser's cache, then run the test again.</p>", $html );
    $this->assertStringContainsString( '<p>Ask your hosting service to set the <code>Cache-Control</code> header on your pages so browsers check with the server before reusing a saved page.</p>', $html );
    $this->assert_offers_support( $html );
    $this->assert_technical_details( $result, $html );
    $this->assertStringContainsString( 'cache-control: public, max-age=3600', $html );

    $from_server = $this->decided( 'failed_browser', array( 'home' => array( $this->load( 'no', $reusable ), $this->load( 'yes' ) ) ) );

    $this->assertStringContainsString( "<p class=\"description\">After this is fixed, clear your browser's cache, then run the test again.</p>", $this->render( $from_server ) );
  }

  /**
   * The browser reused a signed-out page that a member's browser wouldn't reuse after they sign in.
   */
  public function test_couldnt_finish_browser() {
    $headers = array( array( 'cache-control', 'max-age=600, must-revalidate' ), array( 'vary', 'Accept-Encoding,Cookie' ) );
    $result  = $this->decided( 'couldnt_finish_browser', array( 'home' => array( $this->load( 'no', $headers ), array_merge( $this->load( 'no', $headers ), array( 'from_browser' => true ) ) ) ) );
    $html    = $this->render( $result );

    $this->assert_status( "Couldn't finish", '', $html );
    $this->assertStringContainsString( "Your browser used its saved copy of your home page, so the test can't tell which version your site would send. Run the test again in another browser.", $this->text( $result ) );
    $this->assert_offers_support( $html );
    $this->assert_technical_details( $result, $html );
  }

  /**
   * When wp-admin is on another address, the result has both addresses and no Technical details.
   */
  public function test_couldnt_finish_address() {
    $result = Memberful_Wp_Cache_Check::decide( Memberful_Wp_Cache_Check::report_from_browser( 'address', 'https://admin.example.com', 'https://example.com', null ) );
    $html   = $this->render( $result );

    $this->assert_status( "Couldn't finish", '', $html );
    $this->assertStringContainsString( "You're in wp-admin on https://admin.example.com, and your site's pages are on https://example.com. Your browser can't load pages across addresses, so the cache check didn't run. If wp-admin also opens on https://example.com, run the test from there.", $this->text( $result ) );
    $this->assert_technical_details( null, $html );
  }

  /**
   * The cookie name in the advice is the one WordPress uses, without the site's hash.
   */
  public function test_names_the_sign_in_cookie_without_its_hash() {
    $result = $this->decided( 'failed', array( 'home' => array( $this->load( 'no' ), $this->load( 'no' ) ) ) );

    $this->assertStringNotContainsString( COOKIEHASH, $this->render( $result ) );
  }

  /**
   * What the browser reported is escaped.
   */
  public function test_escapes_what_it_shows() {
    $result = $this->decided( 'passed', array( 'home' => array( $this->load( 'no', array( array( 'x-evil', '<img src=x onerror=alert(1)>' ) ) ), $this->load( 'yes' ) ) ) );

    $result['pages'][0]['url'] = 'https://example.com/<script>alert(1)</script>';

    $html = $this->render( $result );

    $this->assertStringNotContainsString( '<script>', $html );
    $this->assertStringNotContainsString( '<img', $html );

    $address = Memberful_Wp_Cache_Check::decide( Memberful_Wp_Cache_Check::report_from_browser( 'address', 'https://a.example.com', 'https://b.example.com', null ) );

    $address['admin_origin'] = '<b>admin</b>';

    $this->assertStringNotContainsString( '<b>', $this->render( $address ) );
  }
}
