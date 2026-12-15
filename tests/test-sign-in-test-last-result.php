<?php
/**
 * Tests for the Sign-in Test's last result, on the page and in the debug output.
 *
 * @package Memberful
 */

/**
 * Class Tests_Sign_In_Test_Last_Result
 */
class Tests_Sign_In_Test_Last_Result extends WP_UnitTestCase {

  /**
   * The test code of the run started in set_up().
   *
   * @var string
   */
  private $test_code;

  /**
   * Connect the site and start a run whose request arrived and signed in the test user.
   */
  public function set_up() {
    parent::set_up();

    update_option( 'memberful_client_id', 'client-id' );
    update_option( 'memberful_client_secret', 'client-secret' );

    $this->test_code = Memberful_Wp_Sign_In_Test::start_run()['test_code'];

    $run           = Memberful_Wp_Sign_In_Test::run();
    $run['used']   = true;
    $run['record'] = array(
      'arrived_at'           => time(),
      'sign_in_start_cookie' => 'matched',
      'user_login'           => 'memberful-sign-in-test',
      'sign_in'              => 'succeeded',
      'cookies_set'          => array( LOGGED_IN_COOKIE ),
    );
    Memberful_Wp_Sign_In_Test::save_run( $run );
  }

  /**
   * Memberful's answer, with the site's Set-Cookie headers.
   *
   * @param array $set_cookies Cookie names.
   * @return array
   */
  private function answer( $set_cookies ) {
    $headers = array( array( 'location', 'https://example.com/' ) );

    foreach ( $set_cookies as $name ) {
      $headers[] = array( 'set-cookie', $name . '=value-secret; path=/' );
    }

    $data = array(
      'request'  => array(
        'sent_at' => '2026-11-16T14:32:05Z',
        'method'  => 'GET',
        'url'     => 'https://example.com/?code=[hidden]&memberful_endpoint=auth&state=[hidden]',
        'headers' => array( array( 'cookie', 'wordpress_memberful_oauth_state' ) ),
      ),
      'response' => array(
        'http_version' => '2',
        'status'       => 302,
        'duration'     => 0.38,
        'headers'      => $headers,
        'body_start'   => '',
      ),
    );

    return Memberful_Wp_Sign_In_Check::answer_from_browser( 200, wp_json_encode( $data ), null );
  }

  /**
   * The browser's report of the cache check's loads.
   *
   * @param string $signed_in_marker What the signed-in load of the home page saw.
   * @return array
   */
  private function cache_report( $signed_in_marker = 'yes' ) {
    $pages = array(
      array(
        'page'       => 'home',
        'url'        => 'https://example.com/',
        'signed_out' => array(
          'status'  => 200,
          'headers' => array( array( 'cache-control', 'max-age=600' ), array( 'vary', 'Cookie' ) ),
          'marker'  => 'no',
        ),
        'signed_in'  => array(
          'status'  => 200,
          'headers' => array( array( 'x-cache', 'HIT' ) ),
          'marker'  => $signed_in_marker,
        ),
      ),
    );

    return Memberful_Wp_Cache_Check::report_from_browser( null, null, null, wp_json_encode( $pages ) );
  }

  /**
   * Report both checks for the run started in set_up(), as the page's script does.
   *
   * @param array  $answer           Memberful's answer.
   * @param string $signed_in_marker What the signed-in load of the home page saw.
   * @return array The cache check's result.
   */
  private function finish_run( $answer, $signed_in_marker = 'yes' ) {
    Memberful_Wp_Sign_In_Test::report_sign_in( $this->test_code, $answer );

    return Memberful_Wp_Sign_In_Test::report_cache( $this->test_code, $this->cache_report( $signed_in_marker ) );
  }

  /**
   * The debug output's System info.
   *
   * @return string
   */
  private function debug_output() {
    $original_get = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Saved to restore after the test.
    $_GET         = array( 'debug_tab' => 'system' );

    ob_start();
    memberful_wp_debug( true );
    $output = ob_get_clean();

    $_GET = $original_get;

    return $output;
  }

  /**
   * The sign-in check's report saves nothing: the run keeps the verdict until the cache
   * check's report arrives.
   */
  public function test_sign_in_report_saves_nothing() {
    $result = Memberful_Wp_Sign_In_Test::report_sign_in( $this->test_code, $this->answer( array( LOGGED_IN_COOKIE ) ) );

    $this->assertSame( 'passed', $result['kind'] );
    $this->assertSame( $result, Memberful_Wp_Sign_In_Test::run()['sign_in_verdict'] );
    $this->assertFalse( get_option( 'memberful_sign_in_test_last_result' ) );
  }

  /**
   * The cache check's report saves the last result once, with both checks' results and when it ran.
   */
  public function test_cache_report_saves_the_last_result() {
    $sign_in = Memberful_Wp_Sign_In_Test::report_sign_in( $this->test_code, $this->answer( array( LOGGED_IN_COOKIE ) ) );
    $cache   = Memberful_Wp_Sign_In_Test::report_cache( $this->test_code, $this->cache_report( 'no' ) );
    $last    = Memberful_Wp_Sign_In_Test::last_result();

    $this->assertSame( 'failed', $cache['kind'] );
    $this->assertSame( array( 'ran_at', 'sign_in', 'cache' ), array_keys( $last ) );
    $this->assertEqualsWithDelta( time(), $last['ran_at'], 5 );
    $this->assertSame( $sign_in, $last['sign_in'] );
    $this->assertSame( $cache, $last['cache'] );
  }

  /**
   * When the admin closes the tab after the sign-in check, the previous result stays.
   */
  public function test_previous_result_stays_when_the_cache_report_never_comes() {
    $this->finish_run( $this->answer( array( LOGGED_IN_COOKIE ) ) );
    $previous = Memberful_Wp_Sign_In_Test::last_result();

    $this->test_code = Memberful_Wp_Sign_In_Test::start_run()['test_code'];
    Memberful_Wp_Sign_In_Test::report_sign_in( $this->test_code, $this->answer( array() ) );

    $this->assertSame( $previous, Memberful_Wp_Sign_In_Test::last_result() );
  }

  /**
   * A run whose sign-in check Memberful didn't run, because the test ran too recently, keeps
   * the previous result. The cache check still decides its verdict.
   */
  public function test_rate_limited_run_keeps_the_previous_result() {
    $this->finish_run( $this->answer( array( LOGGED_IN_COOKIE ) ) );
    $previous = Memberful_Wp_Sign_In_Test::last_result();

    $this->test_code = Memberful_Wp_Sign_In_Test::start_run()['test_code'];
    $cache           = $this->finish_run( Memberful_Wp_Sign_In_Check::answer_from_browser( 429, '{"error":"rate_limited","retry_after":30}', null ), 'no' );

    $this->assertSame( 'cant_run_rate_limited', Memberful_Wp_Sign_In_Test::run()['sign_in_verdict']['kind'] );
    $this->assertSame( 'failed', $cache['kind'] );
    $this->assertSame( $previous, Memberful_Wp_Sign_In_Test::last_result() );
  }

  /**
   * Memberful's other can't-run results are saved like the rest.
   */
  public function test_other_cant_run_results_are_saved() {
    $this->finish_run( Memberful_Wp_Sign_In_Check::answer_from_browser( 404, '{"error":"not_connected"}', null ) );

    $last = Memberful_Wp_Sign_In_Test::last_result();

    $this->assertSame( 'cant_run_not_connected', $last['sign_in']['kind'] );
    $this->assertSame( 'passed', $last['cache']['kind'] );
  }

  /**
   * The last result is its own option: not autoloaded, and kept out of the options the
   * debug output prints under "# Config".
   */
  public function test_last_result_option_is_not_autoloaded_or_in_the_config() {
    global $wpdb;

    $this->finish_run( $this->answer( array( LOGGED_IN_COOKIE ) ) );

    $autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'memberful_sign_in_test_last_result' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads the stored autoload flag.

    $this->assertContains( $autoload, array( 'no', 'off' ) );
    $this->assertArrayNotHasKey( 'memberful_sign_in_test_last_result', memberful_wp_all_options() );
  }

  /**
   * A report for a run that a second admin's run replaced keeps the previous result.
   */
  public function test_replaced_run_keeps_the_previous_result() {
    $this->finish_run( $this->answer( array( LOGGED_IN_COOKIE ) ) );
    $previous = Memberful_Wp_Sign_In_Test::last_result();

    $current = Memberful_Wp_Sign_In_Test::start_run()['test_code'];
    Memberful_Wp_Sign_In_Test::report_sign_in( $current, $this->answer( array() ) );

    $sign_in = Memberful_Wp_Sign_In_Test::report_sign_in( $this->test_code, $this->answer( array() ) );
    $cache   = Memberful_Wp_Sign_In_Test::report_cache( $this->test_code, $this->cache_report( 'no' ) );

    $this->assertSame( 'cant_run_other', $sign_in['kind'] );
    $this->assertSame( 'couldnt_finish_other', $cache['kind'] );
    $this->assertSame( 'Another test run started before this one finished', $cache['what'] );
    $this->assertSame( 'home', $cache['pages'][0]['page'] );
    $this->assertSame( $previous, Memberful_Wp_Sign_In_Test::last_result() );
  }

  /**
   * Something else in the option, such as an older shape, counts as no last result.
   */
  public function test_ignores_a_last_result_of_another_shape() {
    $shapes = array(
      'unknown fields'            => array(
        'ran_at'  => time(),
        'sign_in' => array( 'verdict' => 'couldnt_finish' ),
        'cache'   => array( 'kind' => 'passed' ),
      ),
      'unknown sign-in reason'    => array(
        'ran_at'  => time(),
        'sign_in' => array( 'kind' => 'failed_site' ),
        'cache'   => array( 'kind' => 'passed' ),
      ),
      'sign-in check only'        => array(
        'ran_at'  => time(),
        'sign_in' => array( 'kind' => 'passed' ),
      ),
      'unknown cache reason'      => array(
        'ran_at'  => time(),
        'sign_in' => array( 'kind' => 'passed' ),
        'cache'   => array( 'kind' => 'failed_cache' ),
      ),
      'cache result not an array' => array(
        'ran_at'  => time(),
        'sign_in' => array( 'kind' => 'passed' ),
        'cache'   => 'passed',
      ),
    );

    foreach ( $shapes as $name => $shape ) {
      update_option( 'memberful_sign_in_test_last_result', $shape );

      $this->assertNull( Memberful_Wp_Sign_In_Test::last_result(), $name );
    }
  }

  /**
   * The debug output has a section with the result, when it ran, and its Technical details.
   */
  public function test_debug_output_shows_the_last_result() {
    $this->finish_run( $this->answer( array() ), 'no' );
    $last = Memberful_Wp_Sign_In_Test::last_result();

    $output = $this->debug_output();

    $this->assertStringContainsString( "# Sign-in Test\nLast run: " . gmdate( 'j M Y H:i:s', $last['ran_at'] ) . " UTC\nSign-in check: Failed (host_removes_cookies)\n\nRequest from Memberful, 16 Nov 2026 14:32:05 UTC\n", $output );
    $this->assertStringContainsString( esc_html( Memberful_Wp_Sign_In_Check::technical_details( $last['sign_in'] ) ), $output );
    $this->assertStringContainsString( "Cookies set: wordpress_logged_in_…\n\nCache check: Failed (failed)\n\nHome page: https://example.com/\n  Signed out: 200, got the signed-out version\n", $output );
    $this->assertStringContainsString( esc_html( Memberful_Wp_Cache_Check::technical_details( $last['cache'] ) ), $output );
    $this->assertStringContainsString( "  Signed in: 200, got the signed-out version\n    x-cache: HIT\n\n# ACL", $output );
    $this->assertStringNotContainsString( 'memberful_sign_in_test_last_result', $output );
    $this->assertStringNotContainsString( $this->test_code, $output );
    $this->assertStringNotContainsString( 'value-secret', $output );
  }

  /**
   * Before the first run, the debug output says so.
   */
  public function test_debug_output_before_the_first_run() {
    $this->assertStringContainsString( "# Sign-in Test\nLast run: never\n", $this->debug_output() );
  }

  /**
   * A result without Technical details shows its status and reason only.
   */
  public function test_debug_output_for_results_without_technical_details() {
    $answer = Memberful_Wp_Sign_In_Check::answer_from_browser( 404, '{"error":"not_connected"}', null );
    Memberful_Wp_Sign_In_Test::report_sign_in( $this->test_code, $answer );
    Memberful_Wp_Sign_In_Test::report_cache( $this->test_code, Memberful_Wp_Cache_Check::report_from_browser( 'cookie', null, null, null ) );

    $this->assertStringContainsString( "Sign-in check: Couldn't finish (cant_run_not_connected)\n\nCache check: Couldn't finish (couldnt_finish_cookie)\n\n# ACL", html_entity_decode( $this->debug_output(), ENT_QUOTES ) );
  }
}
