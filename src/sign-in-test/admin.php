<?php
/**
 * The Sign-in Test page and its admin actions.
 *
 * @package Memberful
 */

/**
 * Renders the Sign-in Test page and handles the admin-ajax actions its script calls.
 */
class Memberful_Wp_Sign_In_Test_Admin {
  const START_ACTION          = 'memberful_sign_in_test_start';
  const REPORT_SIGN_IN_ACTION = 'memberful_sign_in_test_report_sign_in';
  const REPORT_CACHE_ACTION   = 'memberful_sign_in_test_report_cache';
  const NONCE_KEY             = 'memberful_sign_in_test';

  /**
   * Registers the admin-ajax actions.
   */
  public static function register() {
    add_action( 'wp_ajax_' . self::START_ACTION, array( __CLASS__, 'start' ) );
    add_action( 'wp_ajax_' . self::REPORT_SIGN_IN_ACTION, array( __CLASS__, 'report_sign_in' ) );
    add_action( 'wp_ajax_' . self::REPORT_CACHE_ACTION, array( __CLASS__, 'report_cache' ) );
  }

  /**
   * Starts a test run and returns what the browser sends to Memberful.
   */
  public static function start() {
    self::check_request();

    $start = Memberful_Wp_Sign_In_Test::start_run();

    if ( is_wp_error( $start ) ) {
      wp_send_json_error( array( 'message' => "The test couldn't start: " . wp_strip_all_tags( $start->get_error_message() ) ), 500 );
    }

    wp_send_json_success( $start );
  }

  /**
   * Takes Memberful's answer, or the browser's error when it got none, and returns the
   * sign-in check's result as HTML.
   */
  public static function report_sign_in() {
    self::check_request();

    // phpcs:disable WordPress.Security.NonceVerification.Missing -- check_request() checked the nonce.
    $test_code = isset( $_POST['test_code'] ) ? sanitize_text_field( wp_unslash( $_POST['test_code'] ) ) : '';

    if ( isset( $_POST['browser_error'] ) ) {
      $answer = Memberful_Wp_Sign_In_Check::answer_from_browser( null, null, sanitize_text_field( wp_unslash( $_POST['browser_error'] ) ) );
    } else {
      $status = isset( $_POST['memberful_status'] ) ? absint( wp_unslash( $_POST['memberful_status'] ) ) : null;
      $body   = isset( $_POST['memberful_body'] ) ? wp_unslash( $_POST['memberful_body'] ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON, decoded and capped field by field.
      $answer = Memberful_Wp_Sign_In_Check::answer_from_browser( $status, $body, null );
    }
    // phpcs:enable WordPress.Security.NonceVerification.Missing

    $result = Memberful_Wp_Sign_In_Test::report_sign_in( $test_code, $answer );

    wp_send_json_success( array( 'html' => self::render_sign_in_result( $result ) ) );
  }

  /**
   * Takes what the admin's browser saw when it loaded the pages, or why it didn't load them,
   * finishes the run, and returns the cache check's result as HTML.
   */
  public static function report_cache() {
    self::check_request();

    // phpcs:disable WordPress.Security.NonceVerification.Missing -- check_request() checked the nonce.
    $test_code    = isset( $_POST['test_code'] ) ? sanitize_text_field( wp_unslash( $_POST['test_code'] ) ) : '';
    $precheck     = isset( $_POST['precheck'] ) ? sanitize_key( wp_unslash( $_POST['precheck'] ) ) : null;
    $admin_origin = isset( $_POST['admin_origin'] ) ? sanitize_text_field( wp_unslash( $_POST['admin_origin'] ) ) : null;
    $pages_origin = isset( $_POST['pages_origin'] ) ? sanitize_text_field( wp_unslash( $_POST['pages_origin'] ) ) : null;
    $pages        = isset( $_POST['pages'] ) ? wp_unslash( $_POST['pages'] ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON, decoded and capped field by field.
    // phpcs:enable WordPress.Security.NonceVerification.Missing

    $report = Memberful_Wp_Cache_Check::report_from_browser( $precheck, $admin_origin, $pages_origin, $pages );
    $result = Memberful_Wp_Sign_In_Test::report_cache( $test_code, $report );

    wp_send_json_success( array( 'html' => self::render_cache_result( $result ) ) );
  }

  /**
   * Renders the Sign-in Test page.
   */
  public static function render_page() {
    $test_user = Memberful_Wp_Sign_In_Test::test_user();

    memberful_wp_render(
      'sign-in-test',
      array(
        'test_username' => $test_user ? $test_user->user_login : Memberful_Wp_Sign_In_Test::USERNAME,
        'cache_pages'   => Memberful_Wp_Cache_Check::pages(),
      )
    );
  }

  /**
   * The sign-in check's result as HTML.
   *
   * @param array $result The sign-in check's result, or array( 'kind' => 'running' ).
   * @return string
   */
  public static function render_sign_in_result( $result ) {
    ob_start();
    memberful_wp_render( 'sign-in-test/sign-in-result', array( 'result' => $result ) );

    return ob_get_clean();
  }

  /**
   * The cache check's result as HTML.
   *
   * @param array $result The cache check's result, or array( 'kind' => 'waiting' or 'running',
   *                      'pages' => the pages it loads ).
   * @return string
   */
  public static function render_cache_result( $result ) {
    ob_start();
    memberful_wp_render( 'sign-in-test/cache-result', array( 'result' => $result ) );

    return ob_get_clean();
  }

  /**
   * What the page's script needs.
   *
   * @return array
   */
  public static function script_args() {
    return array(
      'ajaxUrl' => admin_url( 'admin-ajax.php' ),
      'nonce'   => wp_create_nonce( self::NONCE_KEY ),
      'actions' => array(
        'start'        => self::START_ACTION,
        'reportSignIn' => self::REPORT_SIGN_IN_ACTION,
        'reportCache'  => self::REPORT_CACHE_ACTION,
      ),
      'cache'   => array(
        'pages'           => Memberful_Wp_Cache_Check::pages(),
        'marker'          => Memberful_Wp_Sign_In_Test::SIGNED_IN_MARKER,
        // JavaScript can't read the sign-in cookie, since WordPress sets it HttpOnly.
        'hasSignInCookie' => isset( $_COOKIE[ LOGGED_IN_COOKIE ] ),
      ),
      'labels'  => array(
        'running' => 'Running test…',
        'again'   => 'Run test again',
        'failed'  => "The test couldn't finish. Reload the page, then run the test again.",
      ),
    );
  }

  /**
   * Stops the request unless it carries the page's nonce and comes from an admin.
   */
  private static function check_request() {
    check_ajax_referer( self::NONCE_KEY, 'nonce' );

    if ( ! current_user_can( 'manage_options' ) ) {
      wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
    }
  }
}

Memberful_Wp_Sign_In_Test_Admin::register();
