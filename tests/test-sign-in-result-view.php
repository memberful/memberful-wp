<?php
/**
 * Tests for the sign-in check's result partial.
 *
 * @package Memberful
 */

/**
 * Class Tests_Sign_In_Result_View
 */
class Tests_Sign_In_Result_View extends WP_UnitTestCase {

  const TEST_CODE = 'memberful-sign-in-test-0123456789abcdef0123456789abcdef';

  /**
   * A run for TEST_CODE.
   *
   * @param array $record  The plugin's record.
   * @param array $denials Requests the plugin turned away.
   * @return array
   */
  private function run_with( $record = array(), $denials = array() ) {
    return array(
      'test_code_hash'  => Memberful_Wp_Sign_In_Test::hash_test_code( self::TEST_CODE ),
      'started_at'      => time(),
      'used'            => ! empty( $record ),
      'record'          => $record,
      'denials'         => $denials,
      'sign_in_verdict' => null,
    );
  }

  /**
   * The record of a request that arrived.
   *
   * @param string $sign_in              'succeeded', 'stopped', or 'started'.
   * @param string $sign_in_start_cookie 'matched', 'missing', or 'mismatched'.
   * @return array
   */
  private function record( $sign_in = 'succeeded', $sign_in_start_cookie = 'matched' ) {
    $record = array(
      'arrived_at'           => time(),
      'sign_in_start_cookie' => $sign_in_start_cookie,
      'user_login'           => 'memberful-sign-in-test',
      'sign_in'              => $sign_in,
      'cookies_set'          => 'succeeded' === $sign_in ? array( AUTH_COOKIE, LOGGED_IN_COOKIE ) : array(),
    );

    if ( 'stopped' === $sign_in ) {
      $record['error_code']    = 'cf_turnstile_error';
      $record['error_message'] = 'Please verify that you are human.';
    }

    return $record;
  }

  /**
   * Memberful's answer with the site's response.
   *
   * @param int   $status  The site's status.
   * @param array $headers The site's headers.
   * @param array $request Fields of Memberful's request to change.
   * @return array
   */
  private function site_answer( $status = 302, $headers = null, $request = array() ) {
    $data = array(
      'request'  => array_merge(
        array(
          'sent_at' => '2026-11-16T14:32:05Z',
          'method'  => 'GET',
          'url'     => 'https://example.com/?code=[hidden]&memberful_endpoint=auth&state=[hidden]',
          'headers' => array( array( 'user-agent', 'Memberful (webhooks)' ) ),
        ),
        $request
      ),
      'response' => array(
        'http_version' => '2',
        'status'       => $status,
        'duration'     => 0.41,
        'headers'      => null === $headers ? array(
          array( 'location', 'https://example.com/' ),
          array( 'set-cookie', AUTH_COOKIE ),
          array( 'set-cookie', LOGGED_IN_COOKIE ),
        ) : $headers,
        'body_start'   => '<title>Just a moment...</title>',
      ),
    );

    return Memberful_Wp_Sign_In_Check::answer_from_browser( 200, wp_json_encode( $data ), null );
  }

  /**
   * Memberful's error answer.
   *
   * @param int   $status HTTP status.
   * @param array $data   JSON body.
   * @return array
   */
  private function error_answer( $status, $data ) {
    return Memberful_Wp_Sign_In_Check::answer_from_browser( $status, wp_json_encode( $data ), null );
  }

  /**
   * The partial's HTML for a result.
   *
   * @param array $result The sign-in check's result.
   * @return string
   */
  private function render( $result ) {
    return Memberful_Wp_Sign_In_Test_Admin::render_sign_in_result( $result );
  }

  /**
   * A result decided from this run and answer, rendered, with its expected reason checked.
   *
   * @param string $kind   Expected reason.
   * @param array  $run    Test run.
   * @param array  $answer Memberful's answer.
   * @return string
   */
  private function render_decided( $kind, $run, $answer ) {
    $result = Memberful_Wp_Sign_In_Check::decide( $run, $answer );

    $this->assertSame( $kind, $result['kind'] );

    return $this->render( $result );
  }

  /**
   * Assert the HTML has a Technical details section, or doesn't.
   *
   * @param bool   $expected Whether it should.
   * @param string $html     Rendered result.
   */
  private function assert_technical_details( $expected, $html ) {
    if ( $expected ) {
      $this->assertStringContainsString( '<summary>Technical details</summary>', $html );
    } else {
      $this->assertStringNotContainsString( 'Technical details', $html );
    }
  }

  /**
   * Assert the HTML offers Memberful support.
   *
   * @param string $html Rendered result.
   */
  private function assert_offers_support( $html ) {
    $this->assertStringContainsString( '<a href="mailto:info@memberful.com">Memberful support</a> and include the technical details below.', $html );
  }

  /**
   * The host removes WordPress's sign-in cookies from the response.
   */
  public function test_host_removes_cookies() {
    $html = $this->render_decided( 'host_removes_cookies', $this->run_with( $this->record() ), $this->site_answer( 302, array() ) );

    $this->assertStringContainsString( 'notice-error', $html );
    $this->assertStringContainsString( '>Failed</span>', $html );
    $this->assertStringContainsString( "Members can't sign in. Your hosting service, or a plugin on your site, removes cookies on your site's sign-in URLs.", $html );
    $this->assertMatchesRegularExpression( '#Removed from the response</th>\s*<td><code>wordpress_</code>, <code>wordpress_logged_in_</code></td>#', $html );
    $this->assertMatchesRegularExpression( '#Removed from the request</th>\s*<td>None</td>#', $html );
    $this->assertStringContainsString( 'Ask your hosting service to let all cookies through, in both directions, on URLs that contain <code>memberful_endpoint</code>.', $html );
    $this->assertStringContainsString( "If your hosting service can't help, contact", $html );
    $this->assert_offers_support( $html );
    $this->assert_technical_details( true, $html );
  }

  /**
   * Something on the site stopped the sign-in with a reason.
   */
  public function test_rejected_by_site() {
    $html = $this->render_decided( 'rejected_by_site', $this->run_with( $this->record( 'stopped' ) ), $this->site_answer() );

    $this->assertStringContainsString( '>Failed</span>', $html );
    $this->assertStringContainsString( "Members can't sign in. Something on your site stopped the sign-in, so WordPress set no sign-in cookies.", $html );
    $this->assertStringContainsString( 'WordPress gave this reason: Please verify that you are human.', $html );
    $this->assertStringContainsString( "Because the sign-in was stopped, the test couldn't check whether your hosting service lets sign-in cookies through.", $html );
    $this->assertStringContainsString( 'The reason above often names it.', $html );
    $this->assertStringContainsString( '<li>Run the test again.</li>', $html );
    $this->assertStringContainsString( "If you can't find the cause, contact", $html );
    $this->assert_offers_support( $html );
    $this->assert_technical_details( true, $html );
  }

  /**
   * When something ended the sign-in after WordPress set the sign-in cookies, the result says
   * so, and doesn't say it set none or blame a captcha plugin.
   */
  public function test_rejected_by_site_after_wordpress_set_cookies() {
    $started                = $this->record( 'started' );
    $started['cookies_set'] = array( LOGGED_IN_COOKIE );
    $stopped                = $this->record( 'stopped' );
    $stopped['cookies_set'] = array( LOGGED_IN_COOKIE );

    $results = array(
      'rejected_by_site_no_reason' => $started,
      'rejected_by_site'           => $stopped,
    );

    foreach ( $results as $kind => $record ) {
      $html = $this->render_decided( $kind, $this->run_with( $record ), $this->site_answer( 403, array() ) );

      $this->assertStringContainsString( "<p>Members may not be able to sign in. Something on your site ended the sign-in after WordPress set its sign-in cookies, so the sign-in didn't finish.</p>", html_entity_decode( $html, ENT_QUOTES ), $kind );
      $this->assertStringNotContainsString( 'WordPress set no sign-in cookies', $html, $kind );
      $this->assertStringNotContainsString( 'This is usually a plugin that adds a captcha', $html, $kind );
      $this->assertStringContainsString( '<li>Set it to check only the WordPress login form, or deactivate it.</li>', $html, $kind );
    }
  }

  /**
   * The request never reached the plugin, with a Cloudflare challenge or another answer.
   */
  public function test_couldnt_finish() {
    $challenge = $this->render_decided( 'couldnt_finish', $this->run_with(), $this->site_answer( 403, array( array( 'cf-mitigated', 'challenge' ) ) ) );

    $this->assertStringContainsString( '>Couldn&#039;t finish</span>', $challenge );
    $this->assertStringContainsString( "Memberful's request didn't reach the Memberful plugin on your site, so the sign-in check couldn't run. It got a 403 response with a challenge page. This doesn't mean members can't sign in. To run this check, your site has to let requests from Memberful through to URLs that contain <code>memberful_endpoint</code>.", $challenge );
    $this->assertStringNotContainsString( 'mailto:', $challenge );
    $this->assert_technical_details( true, $challenge );

    $error_page = $this->render_decided( 'couldnt_finish', $this->run_with(), $this->site_answer( 500, array() ) );

    $this->assertStringContainsString( 'It got a 500 response. ', $error_page );
  }

  /**
   * The site redirected Memberful's request.
   */
  public function test_couldnt_finish_redirect() {
    $answer = $this->site_answer(
      301,
      array( array( 'location', 'https://example.com/?code=[hidden]&memberful_endpoint=auth&state=[hidden]' ) ),
      array( 'url' => 'http://example.com/?code=[hidden]&memberful_endpoint=auth&state=[hidden]' )
    );
    $html   = $this->render_decided( 'couldnt_finish_redirect', $this->run_with(), $answer );

    $this->assertStringContainsString( "Your site redirected Memberful's request from http://example.com/ to https://example.com/, so the sign-in check couldn't run.", $html );
    $this->assertStringContainsString( 'The address Memberful has for your site is out of date. To fix it, reconnect the plugin on the Memberful tab, then run the test again.', $html );
    $this->assert_technical_details( true, $html );
  }

  /**
   * Ran too recently, waiting as long as Memberful says.
   */
  public function test_cant_run_rate_limited() {
    $html = $this->render_decided(
      'cant_run_rate_limited',
      $this->run_with(),
      $this->error_answer(
        429,
        array(
          'error'       => 'rate_limited',
          'retry_after' => 30,
        )
      )
    );

    $this->assertStringContainsString( '>Couldn&#039;t finish</span>', $html );
    $this->assertStringContainsString( "You ran this test a moment ago, so Memberful didn't run it again and your site wasn't tested. Wait 30 seconds, then run the test again.", $html );
    $this->assert_technical_details( false, $html );

    $one = $this->render_decided(
      'cant_run_rate_limited',
      $this->run_with(),
      $this->error_answer(
        429,
        array(
          'error'       => 'rate_limited',
          'retry_after' => 1,
        )
      )
    );

    $this->assertStringContainsString( 'Wait 1 second, then', $one );
  }

  /**
   * Memberful couldn't connect to the site.
   */
  public function test_cant_run_unreachable() {
    $html = $this->render_decided(
      'cant_run_unreachable',
      $this->run_with(),
      $this->error_answer(
        200,
        array(
          'error'   => 'connection',
          'message' => 'connection refused',
        )
      )
    );

    $this->assertStringContainsString( "Memberful couldn't connect to " . untrailingslashit( home_url() ) . ", so your site wasn't tested. The site has to be reachable from the internet.", $html );
    $this->assert_technical_details( true, $html );
    $this->assertStringContainsString( 'Memberful&#039;s answer: couldn&#039;t connect (connection refused)', $html );
  }

  /**
   * Text from Memberful's answer and the record is escaped.
   */
  public function test_escapes_what_it_shows() {
    $record                  = $this->record( 'stopped' );
    $record['error_message'] = '<script>alert(1)</script>';

    $html = $this->render_decided( 'rejected_by_site', $this->run_with( $record ), $this->site_answer( 302, array( array( 'x-evil', '<img src=x onerror=alert(1)>' ) ) ) );

    $this->assertStringNotContainsString( '<script>', $html );
    $this->assertStringNotContainsString( '<img', $html );
  }
}
