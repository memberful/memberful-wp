<?php
/**
 * Tests for the Sign-in Test page and its admin actions.
 *
 * @package Memberful
 */

/**
 * Class Tests_Sign_In_Test_Admin
 */
class Tests_Sign_In_Test_Admin extends WP_UnitTestCase {

  /**
   * $_POST and $_REQUEST before the test, restored in tear_down().
   *
   * @var array
   */
  private $original_globals;

  /**
   * Connect the site, sign in an admin, and make wp_die() throw as it does in an ajax request.
   */
  public function set_up() {
    parent::set_up();

    $this->original_globals = array( $_POST, $_REQUEST ); // phpcs:ignore WordPress.Security.NonceVerification -- Saved to restore after the test.

    update_option( 'memberful_client_id', 'client-id' );
    update_option( 'memberful_client_secret', 'client-secret' );

    wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

    add_filter( 'wp_doing_ajax', '__return_true' );
    add_filter( 'wp_die_ajax_handler', array( $this, 'die_handler' ) );
  }

  /**
   * Leave no request state behind for the next test.
   */
  public function tear_down() {
    list( $_POST, $_REQUEST ) = $this->original_globals;

    remove_filter( 'wp_doing_ajax', '__return_true' );
    remove_filter( 'wp_die_ajax_handler', array( $this, 'die_handler' ) );

    parent::tear_down();
  }

  /**
   * The wp_die() handler for ajax requests.
   *
   * @return callable
   */
  public function die_handler() {
    return function ( $message ) {
      throw new WPDieException( is_scalar( $message ) ? (string) $message : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caught by the test.
    };
  }

  /**
   * Call an admin action with these POST fields, slashed as WordPress slashes them.
   *
   * @param string $method Memberful_Wp_Sign_In_Test_Admin method.
   * @param array  $fields POST fields.
   * @return array array( 'json' => decoded JSON or null, 'died' => wp_die() message or null ).
   */
  private function call( $method, $fields ) {
    $_POST    = wp_slash( $fields );
    $_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The request under test.
    $died     = null;

    ob_start();

    try {
      call_user_func( array( 'Memberful_Wp_Sign_In_Test_Admin', $method ) );
    } catch ( WPDieException $e ) {
      $died = $e->getMessage();
    }

    return array(
      'json' => json_decode( ob_get_clean(), true ),
      'died' => $died,
    );
  }

  /**
   * POST fields with the page's nonce.
   *
   * @param array $fields Other fields.
   * @return array
   */
  private function with_nonce( $fields = array() ) {
    return array_merge( array( 'nonce' => wp_create_nonce( Memberful_Wp_Sign_In_Test_Admin::NONCE_KEY ) ), $fields );
  }

  /**
   * Memberful's 200 answer for a passed sign-in check.
   *
   * @return string JSON.
   */
  private function passing_body() {
    return wp_json_encode(
      array(
        'request'  => array(
          'sent_at' => '2026-11-16T14:32:05Z',
          'method'  => 'GET',
          'url'     => 'https://example.com/?code=[hidden]&memberful_endpoint=auth&state=[hidden]',
          'headers' => array( array( 'cookie', 'wordpress_memberful_oauth_state' ) ),
        ),
        'response' => array(
          'http_version' => '2',
          'status'       => 302,
          'duration'     => 0.41,
          'headers'      => array(
            array( 'location', 'https://example.com/' ),
            array( 'set-cookie', LOGGED_IN_COOKIE ),
          ),
          'body_start'   => '',
        ),
      )
    );
  }

  /**
   * Record that Memberful's request arrived and signed in the test user.
   */
  private function record_successful_sign_in() {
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
   * Start returns what the browser sends to Memberful.
   */
  public function test_start_returns_what_the_browser_sends_to_memberful() {
    $response = $this->call( 'start', $this->with_nonce() );

    $this->assertTrue( $response['json']['success'] );

    $data = $response['json']['data'];

    $this->assertSame( array( 'client_id', 'test_code', 'signature', 'endpoint' ), array_keys( $data ) );
    $this->assertSame( 'client-id', $data['client_id'] );
    $this->assertSame( MEMBERFUL_APPS_HOST . '/wordpress/sign_in_test', $data['endpoint'] );
    $this->assertTrue( Memberful_Wp_Sign_In_Test::run_matches( Memberful_Wp_Sign_In_Test::run(), $data['test_code'] ) );
  }

  /**
   * The actions need the page's nonce.
   */
  public function test_actions_need_the_nonce() {
    $test_code = Memberful_Wp_Sign_In_Test::start_run()['test_code'];
    $run       = Memberful_Wp_Sign_In_Test::run();

    foreach ( array( 'start', 'report_sign_in', 'report_cache' ) as $method ) {
      $response = $this->call(
        $method,
        array(
          'nonce'     => 'wrong',
          'test_code' => $test_code,
          'precheck'  => 'cookie',
        )
      );

      $this->assertSame( '-1', $response['died'], $method );
      $this->assertNull( $response['json'], $method );
    }

    $this->assertSame( $run, Memberful_Wp_Sign_In_Test::run() );
    $this->assertFalse( get_option( 'memberful_sign_in_test_last_result' ) );
  }

  /**
   * The actions need an admin.
   */
  public function test_actions_need_manage_options() {
    $test_code = Memberful_Wp_Sign_In_Test::start_run()['test_code'];
    $this->record_successful_sign_in();
    Memberful_Wp_Sign_In_Test::report_sign_in( $test_code, Memberful_Wp_Sign_In_Check::answer_from_browser( 200, $this->passing_body(), null ) );
    $run = Memberful_Wp_Sign_In_Test::run();

    wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

    foreach ( array( 'start', 'report_sign_in', 'report_cache' ) as $method ) {
      $response = $this->call(
        $method,
        $this->with_nonce(
          array(
            'test_code' => $test_code,
            'precheck'  => 'cookie',
          )
        )
      );

      $this->assertFalse( $response['json']['success'], $method );
      $this->assertSame( 'forbidden', $response['json']['data']['message'], $method );
    }

    $this->assertSame( $run, Memberful_Wp_Sign_In_Test::run() );
    $this->assertFalse( get_option( 'memberful_sign_in_test_last_result' ) );
  }

  /**
   * When the test user can't be created, start says why.
   */
  public function test_start_says_why_the_test_user_couldnt_be_created() {
    self::factory()->user->create(
      array(
        'user_login' => 'someone',
        'user_email' => 'memberful-sign-in-test@sign-in-test.invalid',
      )
    );

    $response = $this->call( 'start', $this->with_nonce() );

    $this->assertFalse( $response['json']['success'] );
    $this->assertStringStartsWith( "The test couldn't start: ", $response['json']['data']['message'] );
    $this->assertNull( Memberful_Wp_Sign_In_Test::run() );
  }

  /**
   * The report-sign-in action decides the verdict, keeps it on the run, and returns the result's HTML.
   */
  public function test_report_sign_in_returns_the_result() {
    $test_code = Memberful_Wp_Sign_In_Test::start_run()['test_code'];
    $this->record_successful_sign_in();

    $response = $this->call(
      'report_sign_in',
      $this->with_nonce(
        array(
          'test_code'        => $test_code,
          'memberful_status' => '200',
          'memberful_body'   => $this->passing_body(),
        )
      )
    );

    $this->assertTrue( $response['json']['success'] );
    $this->assertSame( array( 'html' ), array_keys( $response['json']['data'] ) );
    $this->assertStringContainsString( 'every cookie a sign-in needs got through in both directions', $response['json']['data']['html'] );
    $this->assertSame( 'passed', Memberful_Wp_Sign_In_Test::run()['sign_in_verdict']['kind'] );
    $this->assertFalse( get_option( 'memberful_sign_in_test_last_result' ) );
  }

  /**
   * A later report for the same run gets the verdict the first one decided.
   */
  public function test_a_later_report_returns_the_stored_verdict() {
    $test_code = Memberful_Wp_Sign_In_Test::start_run()['test_code'];
    $this->record_successful_sign_in();

    $first = Memberful_Wp_Sign_In_Test::report_sign_in( $test_code, Memberful_Wp_Sign_In_Check::answer_from_browser( 200, $this->passing_body(), null ) );
    $later = Memberful_Wp_Sign_In_Test::report_sign_in( $test_code, Memberful_Wp_Sign_In_Check::answer_from_browser( null, null, 'TypeError: Failed to fetch' ) );

    $this->assertSame( 'passed', $first['kind'] );
    $this->assertSame( $first, $later );
  }

  /**
   * A report for a run that a later run replaced can't run, and leaves the current run alone.
   */
  public function test_a_report_for_a_replaced_run_cant_run() {
    $replaced = Memberful_Wp_Sign_In_Test::start_run()['test_code'];
    Memberful_Wp_Sign_In_Test::start_run();

    $response = $this->call(
      'report_sign_in',
      $this->with_nonce(
        array(
          'test_code'        => $replaced,
          'memberful_status' => '200',
          'memberful_body'   => $this->passing_body(),
        )
      )
    );

    $this->assertStringContainsString( "The sign-in check couldn't run", $response['json']['data']['html'] );
    $this->assertStringContainsString( 'Another test run started before this one finished', $response['json']['data']['html'] );
    $this->assertNull( Memberful_Wp_Sign_In_Test::run()['sign_in_verdict'] );
  }

  /**
   * The browser's error, trimmed and capped, when it got no answer from Memberful.
   */
  public function test_report_sign_in_takes_the_browser_error() {
    $test_code = Memberful_Wp_Sign_In_Test::start_run()['test_code'];

    $response = $this->call(
      'report_sign_in',
      $this->with_nonce(
        array(
          'test_code'     => '  ' . $test_code . "\n",
          'browser_error' => "  TypeError: Failed to fetch\n" . str_repeat( 'x', 1000 ),
        )
      )
    );

    $result = Memberful_Wp_Sign_In_Test::run()['sign_in_verdict'];

    $this->assertSame( 'cant_run_no_answer', $result['kind'] );
    $this->assertStringStartsWith( 'TypeError: Failed to fetch x', $result['answer']['browser_error'] );
    $this->assertSame( 500, strlen( $result['answer']['browser_error'] ) );
    $this->assertStringContainsString( "Your browser couldn't reach Memberful", $response['json']['data']['html'] );
  }

  /**
   * Memberful's answer keeps its JSON intact through WordPress's slashing.
   */
  public function test_report_sign_in_reads_memberful_errors() {
    $test_code = Memberful_Wp_Sign_In_Test::start_run()['test_code'];

    $response = $this->call(
      'report_sign_in',
      $this->with_nonce(
        array(
          'test_code'        => $test_code,
          'memberful_status' => '429',
          'memberful_body'   => '{"error":"rate_limited","retry_after":12}',
        )
      )
    );

    $this->assertSame( 'cant_run_rate_limited', Memberful_Wp_Sign_In_Test::run()['sign_in_verdict']['kind'] );
    $this->assertStringContainsString( 'Wait 12 seconds, then run the test again.', $response['json']['data']['html'] );
  }

  /**
   * The cache loads as the page's script posts them.
   *
   * @param string $signed_in_marker What the signed-in load saw.
   * @return string JSON.
   */
  private function cache_pages( $signed_in_marker = 'yes' ) {
    return wp_json_encode(
      array(
        array(
          'page'       => 'home',
          'url'        => 'https://example.com/',
          'signed_out' => array(
            'status'  => 200,
            'headers' => array( array( 'cache-control', 'max-age=600, must-revalidate' ), array( 'vary', 'Accept-Encoding, Cookie' ) ),
            'marker'  => 'no',
          ),
          'signed_in'  => array(
            'status'  => 200,
            'headers' => array( array( 'x-cache', 'MISS' ) ),
            'marker'  => $signed_in_marker,
          ),
        ),
      )
    );
  }

  /**
   * Report-cache decides the cache check's verdict, saves the last result with the run's
   * sign-in verdict, and returns the result's HTML.
   */
  public function test_report_cache_returns_the_result_and_saves_the_last_result() {
    $test_code = Memberful_Wp_Sign_In_Test::start_run()['test_code'];
    $this->record_successful_sign_in();
    $this->call(
      'report_sign_in',
      $this->with_nonce(
        array(
          'test_code'        => $test_code,
          'memberful_status' => '200',
          'memberful_body'   => $this->passing_body(),
        )
      )
    );

    $this->assertFalse( get_option( 'memberful_sign_in_test_last_result' ) );

    $response = $this->call(
      'report_cache',
      $this->with_nonce(
        array(
          'test_code' => $test_code,
          'pages'     => $this->cache_pages( 'no' ),
        )
      )
    );

    $last = Memberful_Wp_Sign_In_Test::last_result();

    $this->assertTrue( $response['json']['success'] );
    $this->assertSame( 'passed', $last['sign_in']['kind'] );
    $this->assertSame( Memberful_Wp_Sign_In_Test::run()['sign_in_verdict'], $last['sign_in'] );
    $this->assertSame( 'failed', $last['cache']['kind'] );
    $this->assertSame( Memberful_Wp_Sign_In_Test_Admin::render_cache_result( $last['cache'] ), $response['json']['data']['html'] );
    $this->assertStringContainsString( 'for your home page the cache sent you the copy it saved for signed-out visitors', html_entity_decode( $response['json']['data']['html'], ENT_QUOTES ) );
    $this->assertArrayNotHasKey( 'last_run', $response['json']['data'] );
  }

  /**
   * Report-cache takes the pre-check outcome when the browser didn't load the pages.
   */
  public function test_report_cache_takes_the_precheck() {
    $test_code = Memberful_Wp_Sign_In_Test::start_run()['test_code'];
    Memberful_Wp_Sign_In_Test::report_sign_in( $test_code, Memberful_Wp_Sign_In_Check::answer_from_browser( null, null, 'TypeError: Failed to fetch' ) );

    $response = $this->call(
      'report_cache',
      $this->with_nonce(
        array(
          'test_code'    => $test_code,
          'precheck'     => 'address',
          'admin_origin' => 'https://admin.example.com',
          'pages_origin' => 'https://example.com',
          'pages'        => $this->cache_pages(),
        )
      )
    );

    $this->assertSame( 'couldnt_finish_address', Memberful_Wp_Sign_In_Test::last_result()['cache']['kind'] );
    $this->assertStringContainsString( 'in wp-admin on https://admin.example.com, and your site', $response['json']['data']['html'] );

    $this->call(
      'report_cache',
      $this->with_nonce(
        array(
          'test_code' => $test_code,
          'precheck'  => 'cookie',
        )
      )
    );

    $this->assertSame( 'couldnt_finish_cookie', Memberful_Wp_Sign_In_Test::last_result()['cache']['kind'] );
  }

  /**
   * A cache report for a run that a later run replaced couldn't finish, saves nothing, and
   * leaves the current run alone.
   */
  public function test_report_cache_for_a_replaced_run() {
    $replaced = Memberful_Wp_Sign_In_Test::start_run()['test_code'];
    Memberful_Wp_Sign_In_Test::report_sign_in( $replaced, Memberful_Wp_Sign_In_Check::answer_from_browser( null, null, 'TypeError: Failed to fetch' ) );
    Memberful_Wp_Sign_In_Test::start_run();
    $current = Memberful_Wp_Sign_In_Test::run();

    $response = $this->call(
      'report_cache',
      $this->with_nonce(
        array(
          'test_code' => $replaced,
          'pages'     => $this->cache_pages(),
        )
      )
    );

    $this->assertTrue( $response['json']['success'] );
    $this->assertStringContainsString( "The cache check couldn't finish", html_entity_decode( $response['json']['data']['html'], ENT_QUOTES ) );
    $this->assertStringContainsString( 'What went wrong: Another test run started before this one finished', $response['json']['data']['html'] );
    $this->assertFalse( get_option( 'memberful_sign_in_test_last_result' ) );
    $this->assertSame( $current, Memberful_Wp_Sign_In_Test::run() );
  }

  /**
   * The script gets the third action, the pages to load, the marker, and whether the admin's
   * browser sent the front-end sign-in cookie.
   */
  public function test_script_args_for_the_cache_check() {
    $post = self::factory()->post->create();

    unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
    $without = Memberful_Wp_Sign_In_Test_Admin::script_args();

    $_COOKIE[ LOGGED_IN_COOKIE ] = 'value';
    $with                        = Memberful_Wp_Sign_In_Test_Admin::script_args();
    unset( $_COOKIE[ LOGGED_IN_COOKIE ] );

    $this->assertSame( 'memberful_sign_in_test_report_cache', $with['actions']['reportCache'] );
    $this->assertSame( 'memberful-signed-in', $with['cache']['marker'] );
    $this->assertSame(
      array(
        array(
          'page' => 'home',
          'url'  => home_url( '/' ),
        ),
        array(
          'page' => 'newest_post',
          'url'  => get_permalink( $post ),
        ),
      ),
      $with['cache']['pages']
    );
    $this->assertTrue( $with['cache']['hasSignInCookie'] );
    $this->assertFalse( $without['cache']['hasSignInCookie'] );
  }

  /**
   * The page has the intro, the notice naming the test user, the Run button, and the running state.
   */
  public function test_renders_the_page() {
    require_once ABSPATH . 'wp-admin/includes/plugin.php';

    ob_start();
    Memberful_Wp_Sign_In_Test_Admin::render_page();
    $html = ob_get_clean();

    $this->assertStringContainsString( '<h2>Sign-in test</h2>', $html );
    $this->assertStringContainsString( 'This test checks for both. If it finds a problem, it tells you how to fix it.', $html );
    $this->assertStringContainsString( 'The test signs in a test user named <code>memberful-sign-in-test</code>, which it adds to your site with no role.', $html );
    $this->assertStringContainsString( '>Run test</button>', $html );
    $this->assertStringContainsString( 'Memberful is signing in the test user on your site.', $html );
    $this->assertStringContainsString( 'id="nav_tab_sign_in_test" class="nav-tab nav-tab-active">Sign-in Test</a>', $html );
    $this->assertStringContainsString( esc_url( admin_url( 'options-general.php?page=memberful_options&subpage=sign_in_test' ) ), $html );
  }
}
