<?php
/**
 * Tests for the sign-in URL when Memberful requests it with a test code.
 *
 * @package Memberful
 */

/**
 * Class Tests_Sign_In_Test_Endpoint
 */
class Tests_Sign_In_Test_Endpoint extends WP_UnitTestCase {

  /**
   * A state in the format the plugin issues: 32 hex characters.
   */
  const STATE = '5f0b8c1e9d2a4b6c8e0f1a3b5c7d9e1f';

  /**
   * The test code of the run started in set_up().
   *
   * @var string
   */
  private $test_code;

  /**
   * Where the endpoint redirected, as array( location, status ), or null.
   *
   * @var array|null
   */
  private $redirect;

  /**
   * The last HTTP status the endpoint set, or null.
   *
   * @var int|null
   */
  private $status;

  /**
   * HTTP requests the plugin tried to make.
   *
   * @var array
   */
  private $http_requests;

  /**
   * $_GET, $_COOKIE, and $_SERVER before the test, restored in tear_down().
   *
   * @var array
   */
  private $original_globals;

  /**
   * Start a run, and set up Memberful's GET request carrying its test code.
   */
  public function set_up() {
    parent::set_up();

    $this->original_globals = array( $_GET, $_COOKIE, $_SERVER ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Saved to restore after the test.

    update_option( 'memberful_client_id', 'client-id' );
    update_option( 'memberful_client_secret', 'client-secret' );

    $this->test_code = Memberful_Wp_Sign_In_Test::start_run()['test_code'];

    $this->redirect      = null;
    $this->status        = null;
    $this->http_requests = array();

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $this->request_with( $this->test_code );
    $_COOKIE[ Memberful_Oauth_State::COOKIE_KEY ] = self::STATE;

    add_filter( 'wp_redirect', array( $this, 'capture_redirect' ), 10, 2 );
    add_filter( 'status_header', array( $this, 'capture_status' ), 10, 2 );
    add_filter( 'pre_http_request', array( $this, 'capture_http_request' ), 10, 3 );
  }

  /**
   * Leave no request state behind for the next test.
   */
  public function tear_down() {
    list( $_GET, $_COOKIE, $_SERVER ) = $this->original_globals;

    parent::tear_down();
  }

  /**
   * Records a redirect and stops wp_redirect() from sending headers.
   *
   * @param string $location Redirect location.
   * @param int    $status   Redirect status.
   * @return false
   */
  public function capture_redirect( $location, $status ) {
    $this->redirect = array( $location, $status );

    return false;
  }

  /**
   * Records the HTTP status.
   *
   * @param string $header Status header.
   * @param int    $code   Status code.
   * @return string
   */
  public function capture_status( $header, $code ) {
    $this->status = $code;

    return $header;
  }

  /**
   * Records an HTTP request and stops it.
   *
   * @param false|array $response Short-circuit response.
   * @param array       $args     Request arguments.
   * @param string      $url      Request URL.
   * @return WP_Error
   */
  public function capture_http_request( $response, $args, $url ) {
    $this->http_requests[] = $url;

    return new WP_Error( 'http_request_blocked', 'Tests make no HTTP requests.' );
  }

  /**
   * Set up Memberful's request to the sign-in URL with this code.
   *
   * @param string $code Value of `code`.
   */
  private function request_with( $code ) {
    $_GET = array(
      'memberful_endpoint' => 'auth',
      'code'               => $code,
      'state'              => self::STATE,
    );
  }

  /**
   * Run the endpoint as the dispatcher would, and return what it printed.
   *
   * @return string
   */
  private function process() {
    $endpoint = memberful_wp_endpoint_for_request();

    $this->assertInstanceOf( Memberful_Wp_Endpoint_Sign_In_Test::class, $endpoint );
    $this->assertTrue( $endpoint->verify_request() );

    ob_start();
    $endpoint->process();

    return ob_get_clean();
  }

  /**
   * Run what PHP runs when the request ends.
   */
  private function shutdown() {
    // Flushing every output buffer at shutdown would close PHPUnit's own.
    remove_action( 'shutdown', 'wp_ob_end_flush_all', 1 );
    do_action( 'shutdown' );
  }

  /**
   * The current run's record of Memberful's request.
   *
   * @return array
   */
  private function record() {
    return Memberful_Wp_Sign_In_Test::run()['record'];
  }

  /**
   * Counts of the hooks that set or clear sign-in cookies, or log out.
   *
   * @return array
   */
  private function cookie_hook_counts() {
    return array(
      'set_auth_cookie'      => did_action( 'set_auth_cookie' ),
      'set_logged_in_cookie' => did_action( 'set_logged_in_cookie' ),
      'clear_auth_cookie'    => did_action( 'clear_auth_cookie' ),
      'wp_logout'            => did_action( 'wp_logout' ),
    );
  }

  /**
   * A test code goes to this endpoint, and a real code to the real sign-in.
   */
  public function test_dispatches_only_codes_with_the_test_code_prefix_here() {
    $this->assertInstanceOf( Memberful_Wp_Endpoint_Sign_In_Test::class, memberful_wp_endpoint_for_request() );

    $this->request_with( 'Ab3dEf6hJk9mNp2qRs5tUv8w' );
    $this->assertInstanceOf( Memberful_Wp_Endpoint_Auth::class, memberful_wp_endpoint_for_request() );

    unset( $_GET['code'] );
    $this->assertInstanceOf( Memberful_Wp_Endpoint_Auth::class, memberful_wp_endpoint_for_request() );
  }

  /**
   * With no run at all, a test code still never reaches the real sign-in: no
   * Memberful_Authenticator, no token exchange, no sign-in.
   */
  public function test_a_test_code_never_reaches_the_real_sign_in_even_with_no_run() {
    delete_option( Memberful_Wp_Sign_In_Test::RUN_OPTION );
    $before = $this->cookie_hook_counts();

    $this->process();

    $this->assertSame( 403, $this->status );
    $this->assertSame( array(), $this->http_requests );
    $this->assertSame( $before, $this->cookie_hook_counts() );
    $this->assertFalse( get_option( Memberful_Wp_Sign_In_Test::RUN_OPTION ) );

    foreach ( $GLOBALS['wp_filter']['authenticate']->callbacks as $callbacks ) {
      foreach ( $callbacks as $callback ) {
        $this->assertFalse( is_array( $callback['function'] ) && $callback['function'][0] instanceof Memberful_Authenticator );
      }
    }
  }

  /**
   * A test code no run matches gets a 403 and no cookies, and the run records the denial
   * with the hash of the code it carried, so it doesn't count against that run's own code.
   */
  public function test_denies_a_test_code_no_run_matches() {
    $other_code = Memberful_Wp_Sign_In_Test::generate_test_code();
    $this->request_with( $other_code );
    $before = $this->cookie_hook_counts();

    $body = $this->process();
    $run  = Memberful_Wp_Sign_In_Test::run();

    $this->assertSame( 403, $this->status );
    $this->assertSame( "This test code isn't valid.", $body );
    $this->assertNull( $this->redirect );
    $this->assertSame( $before, $this->cookie_hook_counts() );
    $this->assertFalse( $run['used'] );
    $this->assertSame( array(), $run['record'] );
    $this->assertCount( 1, $run['denials'] );
    $this->assertSame( hash( 'sha256', $other_code ), $run['denials'][0]['test_code_hash'] );
    $this->assertSame( 'no_matching_run', $run['denials'][0]['reason'] );
    $this->assertEqualsWithDelta( time(), $run['denials'][0]['at'], 5 );
  }

  /**
   * A test code works once: a replay gets a 403 and no cookies, and the denial is recorded
   * without touching the record of the first request.
   */
  public function test_denies_a_used_test_code() {
    $this->process();
    $record = $this->record();
    $before = $this->cookie_hook_counts();

    $this->redirect = null;
    $this->process();
    $run = Memberful_Wp_Sign_In_Test::run();

    $this->assertSame( 403, $this->status );
    $this->assertNull( $this->redirect );
    $this->assertSame( $before, $this->cookie_hook_counts() );
    $this->assertSame( $record, $run['record'] );
    $this->assertSame( 'used', $run['denials'][0]['reason'] );
    $this->assertSame( hash( 'sha256', $this->test_code ), $run['denials'][0]['test_code_hash'] );
  }

  /**
   * A test code is valid for 5 minutes by the plugin's clock.
   */
  public function test_denies_an_expired_test_code() {
    $run               = Memberful_Wp_Sign_In_Test::run();
    $run['started_at'] = time() - 301;
    Memberful_Wp_Sign_In_Test::save_run( $run );
    $before = $this->cookie_hook_counts();

    $this->process();
    $run = Memberful_Wp_Sign_In_Test::run();

    $this->assertSame( 403, $this->status );
    $this->assertSame( $before, $this->cookie_hook_counts() );
    $this->assertFalse( $run['used'] );
    $this->assertSame( array(), $run['record'] );
    $this->assertSame( 'expired', $run['denials'][0]['reason'] );
  }

  /**
   * Captures the run as it's saved when sign-in starts.
   *
   * @return array|null The run as seen from an `authenticate` filter after priority 10.
   */
  private function run_during_sign_in() {
    $seen    = null;
    $capture = function ( $user ) use ( &$seen ) {
      $seen = Memberful_Wp_Sign_In_Test::run();

      return $user;
    };

    add_filter( 'authenticate', $capture, 15 );
    $this->process();
    remove_filter( 'authenticate', $capture, 15 );

    return $seen;
  }

  /**
   * The arrival, and a sign-in-start cookie that came with the value in `state`, are saved
   * before anyone is signed in.
   */
  public function test_records_the_arrival_and_a_matching_sign_in_start_cookie_before_signing_in() {
    $run = $this->run_during_sign_in();

    $this->assertTrue( $run['used'] );
    $this->assertEqualsWithDelta( time(), $run['record']['arrived_at'], 5 );
    $this->assertSame( 'matched', $run['record']['sign_in_start_cookie'] );
    $this->assertSame( 'memberful-sign-in-test', $run['record']['user_login'] );
    $this->assertSame( 'started', $run['record']['sign_in'] );
    $this->assertSame( array(), $run['record']['cookies_set'] );
  }

  /**
   * A sign-in-start cookie that didn't arrive is recorded as missing.
   */
  public function test_records_a_missing_sign_in_start_cookie_before_signing_in() {
    unset( $_COOKIE[ Memberful_Oauth_State::COOKIE_KEY ] );

    $run = $this->run_during_sign_in();

    $this->assertSame( 'missing', $run['record']['sign_in_start_cookie'] );
    $this->assertSame( 'started', $run['record']['sign_in'] );
  }

  /**
   * A sign-in-start cookie with a value other than `state` is recorded as mismatched.
   */
  public function test_records_a_mismatched_sign_in_start_cookie_before_signing_in() {
    $_COOKIE[ Memberful_Oauth_State::COOKIE_KEY ] = 'a0000000000000000000000000000000';

    $run = $this->run_during_sign_in();

    $this->assertSame( 'mismatched', $run['record']['sign_in_start_cookie'] );
    $this->assertSame( 'started', $run['record']['sign_in'] );
  }

  /**
   * When something ends the request during sign-in, the record stays at "started".
   */
  public function test_record_stays_started_when_something_ends_the_request() {
    $end_request = function () {
      throw new RuntimeException( 'Request ended' );
    };
    add_filter( 'authenticate', $end_request, 15 );

    try {
      $this->process();
      $this->fail( 'The request should have ended.' );
    } catch ( RuntimeException $e ) {
      ob_end_clean();
    }

    remove_filter( 'authenticate', $end_request, 15 );

    $this->assertSame( 'started', $this->record()['sign_in'] );
  }

  /**
   * A plugin that stops the sign-in after priority 10, like a captcha plugin, leaves its
   * error in the record, and the response is the same redirect a sign-in gets.
   */
  public function test_records_a_wp_error_from_a_later_authenticate_filter() {
    $captcha = function () {
      return new WP_Error( 'cf_turnstile_error', '<strong>Error:</strong> Please verify that you are human.' );
    };
    add_filter( 'authenticate', $captcha, 15 );
    $before = $this->cookie_hook_counts();

    $this->process();

    remove_filter( 'authenticate', $captcha, 15 );
    $record = $this->record();

    $this->assertSame( 'stopped', $record['sign_in'] );
    $this->assertSame( 'cf_turnstile_error', $record['error_code'] );
    $this->assertSame( 'Please verify that you are human.', $record['error_message'] );
    $this->assertSame( array(), $record['cookies_set'] );
    $this->assertSame( array( home_url( '/' ), 302 ), $this->redirect );
    $this->assertSame( $before, $this->cookie_hook_counts() );
  }

  /**
   * The error's label comes off in either of WordPress's formats, translated or not, and
   * other markup at the start stays as text.
   */
  public function test_records_the_error_message_without_its_label() {
    $messages = array(
      '<strong>Error</strong>: Too many failed attempts.' => 'Too many failed attempts.',
      '<strong>Fehler:</strong>   Bitte bestätigen.'      => 'Bitte bestätigen.',
      '<strong>Note</strong> the captcha failed.'         => 'Note the captcha failed.',
    );

    foreach ( $messages as $message => $expected ) {
      $this->request_with( Memberful_Wp_Sign_In_Test::start_run()['test_code'] );

      $error = function () use ( $message ) {
        return new WP_Error( 'blocked', $message );
      };
      add_filter( 'authenticate', $error, 15 );
      $this->process();
      remove_filter( 'authenticate', $error, 15 );

      $this->assertSame( $expected, $this->record()['error_message'] );
    }
  }

  /**
   * A sign-in that succeeds records the sign-in cookies WordPress set, by the names in
   * its constants, and redirects to the home page.
   */
  public function test_records_the_sign_in_cookies_wordpress_set() {
    $this->process();
    $record = $this->record();

    $this->assertSame( 'succeeded', $record['sign_in'] );
    $this->assertSame( array( AUTH_COOKIE, LOGGED_IN_COOKIE ), $record['cookies_set'] );
    $this->assertSame( array( home_url( '/' ), 302 ), $this->redirect );
    $this->assertSame( array(), $this->http_requests );
  }

  /**
   * The sign-in passes `remember` as a member's sign-in does, so WordPress sets the same
   * long-lived cookies: they expire at a set time instead of with the browser session.
   */
  public function test_signs_in_with_remember_me_like_a_member() {
    $expires        = array();
    $capture_expire = function ( $cookie, $expire ) use ( &$expires ) {
      $expires[] = $expire;
    };
    add_action( 'set_auth_cookie', $capture_expire, 10, 2 );

    $this->process();

    remove_action( 'set_auth_cookie', $capture_expire, 10 );

    $this->assertCount( 1, $expires );
    $this->assertGreaterThan( time(), $expires[0] );
  }

  /**
   * The test user's session ends in the same request that signs it in.
   */
  public function test_leaves_the_test_user_with_no_sessions() {
    $user_id = Memberful_Wp_Sign_In_Test::test_user()->ID;
    WP_Session_Tokens::get_instance( $user_id )->create( time() + HOUR_IN_SECONDS );

    $this->process();
    $this->shutdown();

    $this->assertSame( array(), WP_Session_Tokens::get_instance( $user_id )->get_all() );
  }

  /**
   * When something ends the request after WordPress created the session, like a `wp_login`
   * handler that redirects and exits, the session still ends at shutdown.
   */
  public function test_ends_the_test_user_session_at_shutdown_when_something_ends_the_request() {
    $user_id     = Memberful_Wp_Sign_In_Test::test_user()->ID;
    $end_request = function () {
      throw new RuntimeException( 'Request ended' );
    };
    add_action( 'wp_login', $end_request );

    try {
      $this->process();
      $this->fail( 'The request should have ended.' );
    } catch ( RuntimeException $e ) {
      ob_end_clean();
    }

    $this->assertNotEmpty( WP_Session_Tokens::get_instance( $user_id )->get_all() );

    $this->shutdown();

    $this->assertSame( array(), WP_Session_Tokens::get_instance( $user_id )->get_all() );
  }

  /**
   * When something ends the request after WordPress set the sign-in cookies, like a `wp_login`
   * handler that exits, the record still names the cookies.
   */
  public function test_records_the_sign_in_cookies_when_something_ends_the_request_afterwards() {
    $end_request = function () {
      throw new RuntimeException( 'Request ended' );
    };
    add_action( 'wp_login', $end_request );

    try {
      $this->process();
      $this->fail( 'The request should have ended.' );
    } catch ( RuntimeException $e ) {
      ob_end_clean();
    }

    remove_action( 'wp_login', $end_request );
    $record = $this->record();

    $this->assertSame( 'started', $record['sign_in'] );
    $this->assertSame( array( AUTH_COOKIE, LOGGED_IN_COOKIE ), $record['cookies_set'] );
  }
}
