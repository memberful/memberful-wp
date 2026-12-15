<?php
/**
 * Tests for the Sign-in Test's sign-in check: Memberful's answer, the verdict, and Technical details.
 *
 * @package Memberful
 */

/**
 * Class Tests_Sign_In_Check
 */
class Tests_Sign_In_Check extends WP_UnitTestCase {

  const TEST_CODE = 'memberful-sign-in-test-0123456789abcdef0123456789abcdef';

  /**
   * A run for TEST_CODE.
   *
   * @param array $record  The plugin's record of Memberful's request.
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
   * The record of a request that arrived and signed in the test user.
   *
   * @param string $sign_in_start_cookie 'matched', 'missing', or 'mismatched'.
   * @return array
   */
  private function succeeded_record( $sign_in_start_cookie = 'matched' ) {
    return array(
      'arrived_at'           => time(),
      'sign_in_start_cookie' => $sign_in_start_cookie,
      'user_login'           => 'memberful-sign-in-test',
      'sign_in'              => 'succeeded',
      'cookies_set'          => array( AUTH_COOKIE, LOGGED_IN_COOKIE ),
    );
  }

  /**
   * A denial of a request with this test code.
   *
   * @param string $reason    'no_matching_run', 'used', or 'expired'.
   * @param string $test_code Test code the request carried.
   * @return array
   */
  private function denial( $reason, $test_code = self::TEST_CODE ) {
    return array(
      'test_code_hash' => Memberful_Wp_Sign_In_Test::hash_test_code( $test_code ),
      'reason'         => $reason,
      'at'             => time(),
    );
  }

  /**
   * Memberful's 200 answer when it got the site's answer, as the browser posts it.
   *
   * @param array $response Fields of the site's response to change.
   * @return array
   */
  private function site_answer( $response = array() ) {
    $data = array(
      'request'  => array(
        'sent_at' => '2026-11-16T14:32:05Z',
        'method'  => 'GET',
        'url'     => 'https://example.com/?code=[hidden]&memberful_endpoint=auth&state=[hidden]',
        'headers' => array(
          array( 'cookie', 'wordpress_memberful_oauth_state' ),
          array( 'user-agent', 'Memberful (webhooks)' ),
        ),
      ),
      'response' => array_merge(
        array(
          'http_version' => '2',
          'status'       => 302,
          'duration'     => 0.41,
          'headers'      => array(
            array( 'date', 'Mon, 16 Nov 2026 14:32:05 GMT' ),
            array( 'location', 'https://example.com/' ),
            array( 'set-cookie', AUTH_COOKIE ),
            array( 'set-cookie', LOGGED_IN_COOKIE ),
          ),
          'body_start'   => '',
        ),
        $response
      ),
    );

    return Memberful_Wp_Sign_In_Check::answer_from_browser( 200, wp_json_encode( $data ), null );
  }

  /**
   * An answer from Memberful, as the browser posts it.
   *
   * @param int    $status HTTP status.
   * @param string $body   Response body.
   * @return array
   */
  private function memberful_answer( $status, $body ) {
    return Memberful_Wp_Sign_In_Check::answer_from_browser( $status, $body, null );
  }

  /**
   * The browser got no answer from Memberful.
   */
  public function test_no_answer_from_memberful_comes_first() {
    $answer = Memberful_Wp_Sign_In_Check::answer_from_browser( null, null, 'TypeError: Failed to fetch' );
    $result = Memberful_Wp_Sign_In_Check::decide( $this->run_with( $this->succeeded_record() ), $answer );

    $this->assertSame( 'cant_run_no_answer', $result['kind'] );
    $this->assertSame( 'Browser error: TypeError: Failed to fetch', Memberful_Wp_Sign_In_Check::technical_details( $result ) );
  }

  /**
   * The verdict, and the cookies that went missing in each direction.
   *
   * @dataProvider verdict_cases
   *
   * @param string $kind          Expected reason.
   * @param array  $run           Test run.
   * @param array  $answer        Memberful's answer.
   * @param array  $from_response Cookies removed from the response.
   * @param array  $from_request  Cookies removed from the request.
   */
  public function test_verdict( $kind, $run, $answer, $from_response = array(), $from_request = array() ) {
    $result = Memberful_Wp_Sign_In_Check::decide( $run, $answer );

    $this->assertSame( $kind, $result['kind'] );
    $this->assertSame( $from_response, $result['removed_from_response'] );
    $this->assertSame( $from_request, $result['removed_from_request'] );
  }

  /**
   * Runs and answers for each reason that has no test of its own.
   *
   * @return array
   */
  public function verdict_cases() {
    $arrived     = $this->run_with( $this->succeeded_record() );
    $not_arrived = $this->run_with();
    $state       = 'wordpress_memberful_oauth_state';
    $no_cookies  = $this->site_answer( array( 'headers' => array() ) );
    $auth_only   = $this->site_answer( array( 'headers' => array( array( 'set-cookie', AUTH_COOKIE ) ) ) );
    $other_hash  = $this->site_answer( array( 'headers' => array( array( 'set-cookie', AUTH_COOKIE ), array( 'set-cookie', 'wordpress_logged_in_0123456789abcdef' ) ) ) );
    $stranger    = $this->denial( 'no_matching_run', 'memberful-sign-in-test-ffffffffffffffffffffffffffffffff' );

    return array(
      'ran too recently'            => array( 'cant_run_rate_limited', $arrived, $this->memberful_answer( 429, '{"error":"rate_limited","retry_after":12}' ) ),
      'not connected'               => array( 'cant_run_not_connected', $arrived, $this->memberful_answer( 404, '{"error":"not_connected"}' ) ),
      'connection error'            => array( 'cant_run_unreachable', $arrived, $this->memberful_answer( 200, '{"error":"connection","message":"connection refused"}' ) ),
      'timeout'                     => array( 'cant_run_slow', $arrived, $this->memberful_answer( 200, '{"error":"timeout","message":"execution expired"}' ) ),
      '301 before arrival'          => array( 'couldnt_finish_redirect', $not_arrived, $this->site_answer( array( 'status' => 301 ) ) ),
      '302 before arrival'          => array( 'couldnt_finish_redirect', $not_arrived, $this->site_answer( array( 'status' => 302 ) ) ),
      '303 before arrival'          => array( 'couldnt_finish_redirect', $not_arrived, $this->site_answer( array( 'status' => 303 ) ) ),
      '307 before arrival'          => array( 'couldnt_finish_redirect', $not_arrived, $this->site_answer( array( 'status' => 307 ) ) ),
      '308 before arrival'          => array( 'couldnt_finish_redirect', $not_arrived, $this->site_answer( array( 'status' => 308 ) ) ),
      'redirect without a Location' => array( 'couldnt_finish', $not_arrived, $no_cookies ),
      '304 is no redirect'          => array( 'couldnt_finish', $not_arrived, $this->site_answer( array( 'status' => 304 ) ) ),
      "a stranger's denial"         => array( 'couldnt_finish', $this->run_with( array(), array( $stranger ) ), $this->site_answer( array( 'status' => 403 ) ) ),
      'a replay after arrival'      => array( 'passed', $this->run_with( $this->succeeded_record(), array( $this->denial( 'used' ) ) ), $this->site_answer() ),
      'a cookie missing'            => array( 'host_removes_cookies', $arrived, $auth_only, array( LOGGED_IN_COOKIE ) ),
      "another site's cookie hash"  => array( 'host_removes_cookies', $arrived, $other_hash, array( LOGGED_IN_COOKIE ) ),
      'no sign-in-start cookie'     => array( 'host_removes_request', $this->run_with( $this->succeeded_record( 'missing' ) ), $this->site_answer(), array(), array( $state ) ),
      'another value in it'         => array( 'host_removes_request', $this->run_with( $this->succeeded_record( 'mismatched' ) ), $this->site_answer(), array(), array( $state ) ),
      'missing in both directions'  => array( 'host_removes_both', $this->run_with( $this->succeeded_record( 'missing' ) ), $no_cookies, array( AUTH_COOKIE, LOGGED_IN_COOKIE ), array( $state ) ),
    );
  }

  /**
   * Any other answer from Memberful can't run, and says what Memberful answered.
   */
  public function test_unexpected_answers_from_memberful() {
    $run = $this->run_with( $this->succeeded_record() );

    $site_answer_with_500           = $this->site_answer();
    $site_answer_with_500['status'] = 500;

    $cases = array(
      array( 'Memberful answered with the error teapot (short and stout)', $this->memberful_answer( 200, '{"error":"teapot","message":"short and stout"}' ) ),
      array( 'Memberful answered 500 Internal Server Error', $this->memberful_answer( 500, '<html>Oops</html>' ) ),
      array( 'Memberful answered 500 Internal Server Error', $site_answer_with_500 ),
      array( "Memberful's answer couldn't be read", $this->memberful_answer( 200, 'not json' ) ),
      array( "Memberful's answer couldn't be read", $this->memberful_answer( 200, '{"request":{"url":"https://example.com/"}}' ) ),
    );

    foreach ( $cases as $case ) {
      $result = Memberful_Wp_Sign_In_Check::decide( $run, $case[1] );

      $this->assertSame( 'cant_run_other', $result['kind'] );
      $this->assertSame( 'What went wrong: ' . $case[0], Memberful_Wp_Sign_In_Check::technical_details( $result ) );
    }
  }

  /**
   * A redirect before the request reached the plugin, with both addresses without their query strings.
   */
  public function test_redirect_before_the_request_arrived() {
    $answer = $this->site_answer(
      array(
        'http_version' => '1.1',
        'status'       => 301,
        'headers'      => array( array( 'location', 'https://www.example.com/?code=[hidden]&memberful_endpoint=auth&state=[hidden]#top' ) ),
      )
    );

    $result = Memberful_Wp_Sign_In_Check::decide( $this->run_with(), $answer );

    $this->assertSame( 'couldnt_finish_redirect', $result['kind'] );
    $this->assertSame( array( 'https://example.com/', 'https://www.example.com/' ), Memberful_Wp_Sign_In_Check::redirect_addresses( $answer ) );
  }

  /**
   * Any other answer before the request reached the plugin.
   */
  public function test_no_arrival_with_any_other_answer() {
    $answer = $this->site_answer(
      array(
        'status'     => 403,
        'duration'   => 0.4,
        'headers'    => array( array( 'server', 'cloudflare' ), array( 'cf-mitigated', 'challenge' ) ),
        'body_start' => "<!DOCTYPE html>\n<html>\n  <head><title>Just a moment...</title>",
      )
    );

    $result = Memberful_Wp_Sign_In_Check::decide( $this->run_with(), $answer );

    $this->assertSame( 'couldnt_finish', $result['kind'] );
    $this->assertTrue( Memberful_Wp_Sign_In_Check::is_challenge( $answer ) );
    $this->assertFalse( Memberful_Wp_Sign_In_Check::is_challenge( $this->site_answer( array( 'status' => 403 ) ) ) );

    $this->assertSame(
      "Request from Memberful, 16 Nov 2026 14:32:05 UTC\n" .
      "GET https://example.com/?code=[hidden]&memberful_endpoint=auth&state=[hidden]\n" .
      "cookie: wordpress_memberful_oauth_state\n" .
      "user-agent: Memberful (webhooks)\n" .
      "\n" .
      "Response, 0.40 s\n" .
      "HTTP/2 403\n" .
      "server: cloudflare\n" .
      "cf-mitigated: challenge\n" .
      "Start of page: <!DOCTYPE html> <html> <head><title>Just a moment...</title>\n" .
      "\n" .
      "Plugin's record\n" .
      'Request arrived: no',
      Memberful_Wp_Sign_In_Check::technical_details( $result )
    );
  }

  /**
   * When the plugin turned away the run's own test code and nothing arrived, the check can't run,
   * even when the answer was a redirect.
   */
  public function test_a_denial_without_an_arrival_cant_run() {
    $run    = $this->run_with( array(), array( $this->denial( 'expired' ) ) );
    $answer = $this->site_answer(
      array(
        'status'     => 403,
        'headers'    => array( array( 'location', 'https://example.com/elsewhere' ) ),
        'body_start' => "This test code isn't valid.",
      )
    );

    $result = Memberful_Wp_Sign_In_Check::decide( $run, $answer );

    $this->assertSame( 'cant_run_other', $result['kind'] );
    $this->assertSame( 'expired', $result['denial'] );

    $details = Memberful_Wp_Sign_In_Check::technical_details( $result );

    $this->assertStringStartsWith( "What went wrong: The plugin turned away Memberful's request because its test code had expired\n\nRequest from Memberful", $details );
    $this->assertStringContainsString( "Start of page: This test code isn't valid.\n", $details );
    $this->assertStringEndsWith( "Plugin's record\nRequest arrived: yes, turned away because the test code had expired", $details );

    $redirect = $this->site_answer( array( 'status' => 302 ) );
    $this->assertSame( 'cant_run_other', Memberful_Wp_Sign_In_Check::decide( $run, $redirect )['kind'] );
  }

  /**
   * A WordPress error stops the sign-in, ahead of any missing cookies.
   */
  public function test_a_wordpress_error_is_rejected_by_site() {
    $record = array(
      'arrived_at'           => time(),
      'sign_in_start_cookie' => 'missing',
      'user_login'           => 'memberful-sign-in-test',
      'sign_in'              => 'stopped',
      'error_code'           => 'cf_turnstile_error',
      'error_message'        => 'Please verify that you are human.',
      'cookies_set'          => array(),
    );

    $answer = $this->site_answer( array( 'headers' => array( array( 'location', 'https://example.com/' ) ) ) );
    $result = Memberful_Wp_Sign_In_Check::decide( $this->run_with( $record ), $answer );

    $this->assertSame( 'rejected_by_site', $result['kind'] );

    $details = Memberful_Wp_Sign_In_Check::technical_details( $result );

    $this->assertStringEndsWith(
      "Plugin's record\n" .
      "Request arrived: yes\n" .
      "Sign-in-start cookie arrived: no\n" .
      "Sign-in: stopped\n" .
      "WordPress error: cf_turnstile_error: Please verify that you are human.\n" .
      'Cookies set: none',
      $details
    );
    $this->assertStringNotContainsString( 'Start of page', $details );
  }

  /**
   * When something ended the request, the record stayed at "started", and the details show the page.
   */
  public function test_a_record_left_started_is_rejected_by_site_with_no_reason() {
    $record = array(
      'arrived_at'           => time(),
      'sign_in_start_cookie' => 'matched',
      'user_login'           => 'memberful-sign-in-test',
      'sign_in'              => 'started',
      'cookies_set'          => array(),
    );

    $answer = $this->site_answer(
      array(
        'status'     => 403,
        'headers'    => array(),
        'body_start' => '<title>Access denied</title>',
      )
    );
    $result = Memberful_Wp_Sign_In_Check::decide( $this->run_with( $record ), $answer );

    $this->assertSame( 'rejected_by_site_no_reason', $result['kind'] );

    $details = Memberful_Wp_Sign_In_Check::technical_details( $result );

    $this->assertStringContainsString( "Start of page: <title>Access denied</title>\n", $details );
    $this->assertStringContainsString( "Sign-in: started, no outcome recorded\nCookies set: none", $details );
  }

  /**
   * Every cookie a sign-in needs got through in both directions.
   */
  public function test_passed() {
    $result = Memberful_Wp_Sign_In_Check::decide( $this->run_with( $this->succeeded_record() ), $this->site_answer() );

    $this->assertSame( 'passed', $result['kind'] );
    $this->assertSame( array(), $result['removed_from_response'] );
    $this->assertSame( array(), $result['removed_from_request'] );

    $auth      = Memberful_Wp_Sign_In_Check::cookie_name_for_display( AUTH_COOKIE );
    $logged_in = Memberful_Wp_Sign_In_Check::cookie_name_for_display( LOGGED_IN_COOKIE );

    $this->assertSame(
      "Request from Memberful, 16 Nov 2026 14:32:05 UTC\n" .
      "GET https://example.com/?code=[hidden]&memberful_endpoint=auth&state=[hidden]\n" .
      "cookie: wordpress_memberful_oauth_state\n" .
      "user-agent: Memberful (webhooks)\n" .
      "\n" .
      "Response, 0.41 s\n" .
      "HTTP/2 302\n" .
      "date: Mon, 16 Nov 2026 14:32:05 GMT\n" .
      "location: https://example.com/\n" .
      "set-cookie: $auth\n" .
      "set-cookie: $logged_in\n" .
      "\n" .
      "Plugin's record\n" .
      "Request arrived: yes\n" .
      "Sign-in-start cookie arrived: yes\n" .
      "Sign-in: succeeded for memberful-sign-in-test, session ended\n" .
      "Cookies set: $auth, $logged_in",
      Memberful_Wp_Sign_In_Check::technical_details( $result )
    );
  }

  /**
   * Technical details tell a sign-in-start cookie with another value from a missing one.
   */
  public function test_technical_details_of_a_mismatched_sign_in_start_cookie() {
    $result = Memberful_Wp_Sign_In_Check::decide( $this->run_with( $this->succeeded_record( 'mismatched' ) ), $this->site_answer() );

    $this->assertStringContainsString( "Sign-in-start cookie arrived: yes, with a different value\n", Memberful_Wp_Sign_In_Check::technical_details( $result ) );
  }

  /**
   * An answer for a run that a second admin's run replaced.
   */
  public function test_replaced_run_cant_run() {
    $result = Memberful_Wp_Sign_In_Check::replaced_run_result( $this->site_answer() );

    $this->assertSame( 'cant_run_other', $result['kind'] );
    $this->assertSame( 'What went wrong: Another test run started before this one finished', Memberful_Wp_Sign_In_Check::technical_details( $result ) );
  }

  /**
   * WordPress's cookie hash shows as an ellipsis, or not at all.
   */
  public function test_cookie_names_for_display_leave_out_the_hash() {
    $this->assertSame( 'wordpress_logged_in_…', Memberful_Wp_Sign_In_Check::cookie_name_for_display( 'wordpress_logged_in_' . COOKIEHASH ) );
    $this->assertSame( 'wordpress_logged_in_', Memberful_Wp_Sign_In_Check::cookie_name_for_display( 'wordpress_logged_in_' . COOKIEHASH, '' ) );
    $this->assertSame( 'wordpress_memberful_oauth_state', Memberful_Wp_Sign_In_Check::cookie_name_for_display( 'wordpress_memberful_oauth_state' ) );
    $this->assertSame( 'session_0123', Memberful_Wp_Sign_In_Check::cookie_name_for_display( 'session_0123' ) );
  }

  /**
   * Technical details never show a cookie's value, the test code, or `state`, even when
   * Memberful's answer carried them.
   */
  public function test_technical_details_hold_no_secrets() {
    $state = 'a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6';
    $data  = array(
      'request'  => array(
        'sent_at' => '2026-11-16T14:32:05Z',
        'method'  => 'GET',
        'url'     => 'https://example.com/?code=' . self::TEST_CODE . '&memberful_endpoint=auth&state=' . $state,
        'headers' => array( array( 'cookie', 'wordpress_memberful_oauth_state=' . $state ) ),
      ),
      'response' => array(
        'http_version' => '1.1',
        'status'       => 403,
        'duration'     => 0.2,
        'headers'      => array(
          array( 'location', 'https://example.com/?memberful_endpoint=auth&amp;code=' . self::TEST_CODE . '&amp;state=' . $state ),
          array( 'set-cookie', LOGGED_IN_COOKIE . '=cookie-value-secret; path=/; HttpOnly' ),
          array( 'set-cookie', '__cf_bm=another-cookie-value-secret; path=/' ),
        ),
        'body_start'   => '<a href="/?memberful_endpoint=auth&code=' . self::TEST_CODE . '&state=' . $state . '">Blocked ' . self::TEST_CODE . '</a>',
      ),
    );

    $answer  = Memberful_Wp_Sign_In_Check::answer_from_browser( 200, wp_json_encode( $data ), null );
    $result  = Memberful_Wp_Sign_In_Check::decide( $this->run_with(), $answer );
    $details = Memberful_Wp_Sign_In_Check::technical_details( $result );

    $this->assertSame( 'couldnt_finish', $result['kind'] );
    $this->assertStringNotContainsString( self::TEST_CODE, $details );
    $this->assertStringNotContainsString( $state, $details );
    $this->assertStringNotContainsString( 'secret', $details );
    $this->assertStringNotContainsString( 'secret', wp_json_encode( $answer ) );
    $this->assertStringContainsString( "cookie: wordpress_memberful_oauth_state\n", $details );
    $this->assertStringContainsString( "set-cookie: wordpress_logged_in_…\nset-cookie: __cf_bm\n", $details );
    $this->assertStringContainsString( 'code=[hidden]', $details );
  }
}
