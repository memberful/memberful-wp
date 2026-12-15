<?php
/**
 * The Sign-in Test: the test run, its test code, and the test user.
 *
 * @package Memberful
 */

/**
 * Starts test runs and keeps the test user the test signs in.
 *
 * The run is stored in one option, replaced by the next run:
 *
 *     array(
 *       'test_code_hash'  => SHA-256 hex of the test code; the code itself is never stored.
 *       'started_at'      => Unix time the run started.
 *       'used'            => Whether a request with the test code got past the checks.
 *       'record'          => The plugin's record of Memberful's request, empty until it arrives:
 *         'arrived_at'           => Unix time the request arrived.
 *         'sign_in_start_cookie' => 'matched', 'missing', or 'mismatched' against `state`.
 *         'user_login'           => The test user's username.
 *         'sign_in'              => 'started', then 'succeeded' or 'stopped'. Stays 'started'
 *                                   when something ends the request.
 *         'error_code'           => The WP_Error's code, when 'stopped'.
 *         'error_message'        => The WP_Error's message as plain text, when 'stopped'.
 *         'cookies_set'          => Names of the sign-in cookies WordPress set.
 *       'denials'         => Requests that were turned away, newest last, each array(
 *                              'test_code_hash' => SHA-256 hex of the code they carried,
 *                              'reason'         => 'no_matching_run', 'used', or 'expired',
 *                              'at'             => Unix time ).
 *       'sign_in_verdict' => null until the sign-in verdict is decided, then the sign-in check's
 *                            result (see Memberful_Wp_Sign_In_Check), kept for later reports.
 *     )
 *
 * The last result is stored in another option, replaced by the next finished run, for the
 * debug output. A run finishes when the cache check's report arrives:
 *
 *     array(
 *       'ran_at'  => Unix time the result was saved.
 *       'sign_in' => The sign-in check's result.
 *       'cache'   => The cache check's result (see Memberful_Wp_Cache_Check).
 *     )
 */
class Memberful_Wp_Sign_In_Test {
  const TEST_CODE_PREFIX   = 'memberful-sign-in-test-';
  const RUN_OPTION         = 'memberful_sign_in_test_run';
  const LAST_RESULT_OPTION = 'memberful_sign_in_test_last_result';
  const USER_ID_OPTION     = 'memberful_sign_in_test_user_id';
  const USERNAME           = 'memberful-sign-in-test';
  const DISPLAY_NAME       = 'Memberful sign-in test';
  const EMAIL_DOMAIN       = 'sign-in-test.invalid';
  const SIGNED_IN_MARKER   = 'memberful-signed-in';

  /**
   * How long a test code is valid, in seconds.
   */
  const TEST_CODE_LIFETIME = 300;

  /**
   * How many denials a run keeps, so requests from strangers can't grow the option without limit.
   */
  const MAX_DENIALS = 10;

  /**
   * Starts a test run, replacing any earlier run.
   *
   * @return array|WP_Error client_id, test_code, and signature, which the browser sends to Memberful,
   *                        and endpoint, the Memberful URL it sends them to. A WP_Error when the
   *                        test user can't be created.
   */
  public static function start_run() {
    $user_id = self::ensure_test_user();

    if ( is_wp_error( $user_id ) ) {
      return $user_id;
    }

    $client_id = (string) get_option( 'memberful_client_id' );
    $test_code = self::generate_test_code();

    self::save_run(
      array(
        'test_code_hash'  => self::hash_test_code( $test_code ),
        'started_at'      => time(),
        'used'            => false,
        'record'          => array(),
        'denials'         => array(),
        'sign_in_verdict' => null,
      )
    );

    return array(
      'client_id' => $client_id,
      'test_code' => $test_code,
      'signature' => self::signature( $client_id, $test_code ),
      'endpoint'  => self::memberful_endpoint_url(),
    );
  }

  /**
   * Whether a sign-in code is a test code, so the real sign-in never sees it.
   *
   * @param mixed $code The `code` of the sign-in URL.
   * @return bool
   */
  public static function is_test_code( $code ) {
    return is_string( $code ) && strpos( $code, self::TEST_CODE_PREFIX ) === 0;
  }

  /**
   * A new test code, made the way Memberful_Oauth_State::issue() makes a state.
   *
   * @return string
   */
  public static function generate_test_code() {
    return self::TEST_CODE_PREFIX . bin2hex( random_bytes( 16 ) );
  }

  /**
   * SHA-256 hex of a test code, which is all the run keeps of it.
   *
   * @param string $test_code Test code.
   * @return string
   */
  public static function hash_test_code( $test_code ) {
    return hash( 'sha256', $test_code );
  }

  /**
   * Signature Memberful checks before it requests the site, keyed with the OAuth client secret.
   *
   * @param string $client_id OAuth client ID.
   * @param string $test_code Test code.
   * @return string Hex HMAC-SHA256.
   */
  public static function signature( $client_id, $test_code ) {
    return hash_hmac( 'sha256', $client_id . '|' . $test_code, (string) get_option( 'memberful_client_secret' ) );
  }

  /**
   * The Memberful URL the admin's browser posts the test code to.
   *
   * @return string
   */
  public static function memberful_endpoint_url() {
    return MEMBERFUL_APPS_HOST . '/wordpress/sign_in_test';
  }

  /**
   * The current test run.
   *
   * @return array|null null when there's none.
   */
  public static function run() {
    $run = get_option( self::RUN_OPTION );

    return is_array( $run ) ? $run : null;
  }

  /**
   * Whether a test code belongs to the current run, rather than one a later run replaced.
   *
   * @param array|null $run       Test run.
   * @param mixed      $test_code Test code.
   * @return bool
   */
  public static function run_matches( $run, $test_code ) {
    return is_array( $run ) && is_string( $test_code ) && hash_equals( (string) $run['test_code_hash'], self::hash_test_code( $test_code ) );
  }

  /**
   * Whether a run's test code is past its lifetime.
   *
   * @param array $run Test run.
   * @return bool
   */
  public static function run_expired( $run ) {
    return time() > $run['started_at'] + self::TEST_CODE_LIFETIME;
  }

  /**
   * Saves a test run. Not autoloaded, since it's only read during a test.
   *
   * @param array $run Test run.
   */
  public static function save_run( $run ) {
    update_option( self::RUN_OPTION, $run, false );
  }

  /**
   * The sign-in check's result for Memberful's answer, which the browser reports with the
   * test code it sent.
   *
   * The first report for a run decides the verdict and keeps it on the run, and later
   * reports get the same one. The last result is saved when the cache check's report
   * arrives. A report with a test code that a later run replaced, as when two admins run
   * the test at once, gets `cant_run_other`.
   *
   * @param string $test_code Test code the browser sent to Memberful.
   * @param array  $answer    Memberful's answer, from Memberful_Wp_Sign_In_Check::answer_from_browser().
   * @return array The sign-in check's result.
   */
  public static function report_sign_in( $test_code, $answer ) {
    $run = self::run();

    if ( ! self::run_matches( $run, $test_code ) ) {
      return Memberful_Wp_Sign_In_Check::replaced_run_result( $answer );
    }

    if ( null !== $run['sign_in_verdict'] ) {
      return $run['sign_in_verdict'];
    }

    $run['sign_in_verdict'] = Memberful_Wp_Sign_In_Check::decide( $run, $answer );
    self::save_run( $run );

    return $run['sign_in_verdict'];
  }

  /**
   * The cache check's result for what the admin's browser saw, which it reports with the
   * test code of the run, after the sign-in check's result.
   *
   * This finishes the run: the last result is saved with the sign-in verdict the run kept.
   * Nothing is saved for a test code that a later run replaced, for a run with no sign-in
   * verdict yet, or for a run whose sign-in verdict is `cant_run_rate_limited`, so the
   * previous result stays.
   *
   * @param string $test_code Test code of the run.
   * @param array  $report    What the browser reported, from Memberful_Wp_Cache_Check::report_from_browser().
   * @return array The cache check's result.
   */
  public static function report_cache( $test_code, $report ) {
    $run = self::run();

    if ( ! self::run_matches( $run, $test_code ) ) {
      return Memberful_Wp_Cache_Check::replaced_run_result( $report );
    }

    $cache = Memberful_Wp_Cache_Check::decide( $report );

    // "Ran too recently" says nothing about the site, so it doesn't replace a result that does.
    if ( null !== $run['sign_in_verdict'] && 'cant_run_rate_limited' !== $run['sign_in_verdict']['kind'] ) {
      self::save_last_result( $run['sign_in_verdict'], $cache );
    }

    return $cache;
  }

  /**
   * The last finished run's result.
   *
   * @return array|null null when the test hasn't run, or the option holds something else, such
   *                    as a result saved without the cache check's.
   */
  public static function last_result() {
    $result = get_option( self::LAST_RESULT_OPTION );

    if ( ! is_array( $result ) || ! isset( $result['ran_at'], $result['sign_in']['kind'], $result['cache']['kind'] ) ) {
      return null;
    }

    $known = in_array( $result['sign_in']['kind'], Memberful_Wp_Sign_In_Check::KINDS, true )
      && in_array( $result['cache']['kind'], Memberful_Wp_Cache_Check::KINDS, true );

    return $known ? $result : null;
  }

  /**
   * Saves the last result, replacing the previous one. Not autoloaded, since only the debug
   * output reads it.
   *
   * @param array $sign_in The sign-in check's result.
   * @param array $cache   The cache check's result.
   */
  public static function save_last_result( $sign_in, $cache ) {
    update_option(
      self::LAST_RESULT_OPTION,
      array(
        'ran_at'  => time(),
        'sign_in' => $sign_in,
        'cache'   => $cache,
      ),
      false
    );
  }

  /**
   * The last result as text for the debug output: when it ran, and each check's status,
   * reason, and Technical details.
   *
   * @param array|null $last_result From last_result().
   * @return string
   */
  public static function last_result_text( $last_result ) {
    if ( null === $last_result ) {
      return 'Last run: never';
    }

    $sign_in = $last_result['sign_in'];
    $cache   = $last_result['cache'];
    $lines   = array(
      'Last run: ' . gmdate( 'j M Y H:i:s', $last_result['ran_at'] ) . ' UTC',
      'Sign-in check: ' . Memberful_Wp_Sign_In_Check::status_label( Memberful_Wp_Sign_In_Check::status( $sign_in['kind'] ) ) . ' (' . $sign_in['kind'] . ')',
    );
    $details = Memberful_Wp_Sign_In_Check::technical_details( $sign_in );

    if ( '' !== $details ) {
      $lines[] = '';
      $lines[] = $details;
    }

    $lines[] = '';
    $lines[] = 'Cache check: ' . Memberful_Wp_Cache_Check::status_label( Memberful_Wp_Cache_Check::status( $cache['kind'] ) ) . ' (' . $cache['kind'] . ')';
    $details = Memberful_Wp_Cache_Check::technical_details( $cache );

    if ( '' !== $details ) {
      $lines[] = '';
      $lines[] = $details;
    }

    return implode( "\n", $lines );
  }

  /**
   * Adds a denial to the current run, if there is one.
   *
   * @param string $test_code Test code the denied request carried.
   * @param string $reason    'no_matching_run', 'used', or 'expired'.
   */
  public static function record_denial( $test_code, $reason ) {
    $run = self::run();

    if ( null === $run ) {
      return;
    }

    $run['denials'][] = array(
      'test_code_hash' => self::hash_test_code( $test_code ),
      'reason'         => $reason,
      'at'             => time(),
    );
    $run['denials']   = array_slice( $run['denials'], -self::MAX_DENIALS );

    self::save_run( $run );
  }

  /**
   * The test user, created when the plugin hasn't created one or it was deleted.
   *
   * The plugin knows its test user only by the ID it stored, so a user someone else
   * created with the same username is never used.
   *
   * @return int|WP_Error The test user's ID.
   */
  public static function ensure_test_user() {
    $user = self::test_user();

    if ( $user ) {
      return $user->ID;
    }

    $username = self::USERNAME;
    $suffix   = 1;

    while ( username_exists( $username ) ) {
      ++$suffix;
      $username = self::USERNAME . '-' . $suffix;
    }

    $user_id = wp_insert_user(
      array(
        'user_login'   => $username,
        'user_pass'    => wp_generate_password( 64, true, true ),
        'user_email'   => $username . '@' . self::EMAIL_DOMAIN,
        'display_name' => self::DISPLAY_NAME,
        'role'         => '',
      )
    );

    if ( is_wp_error( $user_id ) ) {
      return $user_id;
    }

    update_option( self::USER_ID_OPTION, $user_id, false );

    return $user_id;
  }

  /**
   * Prints the signed-in marker, which says whether WordPress saw a signed-in visitor and
   * nothing about who. The cache check reads it to tell a page WordPress built for this
   * visitor from a copy a cache saved for someone else. It's in the page and not a header,
   * because file-based page caches keep the HTML but drop headers.
   */
  public static function print_signed_in_marker() {
    if ( is_admin() ) {
      return;
    }

    printf(
      '<meta name="%1$s" content="%2$s">' . "\n",
      esc_attr( self::SIGNED_IN_MARKER ),
      is_user_logged_in() ? 'yes' : 'no'
    );
  }

  /**
   * The test user the plugin created.
   *
   * @return WP_User|false false when it hasn't created one or it was deleted.
   */
  public static function test_user() {
    $user_id = (int) get_option( self::USER_ID_OPTION );

    return $user_id ? get_user_by( 'id', $user_id ) : false;
  }
}

add_action( 'wp_head', array( 'Memberful_Wp_Sign_In_Test', 'print_signed_in_marker' ) );
