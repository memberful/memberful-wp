<?php
/**
 * The sign-in URL when Memberful requests it with a test code.
 *
 * @package Memberful
 */

/**
 * Signs in the Sign-in Test's test user the way a member is signed in, and records what happened.
 *
 * The dispatcher picks this endpoint for any request whose `code` has the test code prefix,
 * so the real sign-in never sees a test code.
 */
class Memberful_Wp_Endpoint_Sign_In_Test implements Memberful_Wp_Endpoint {

  /**
   * Checks that the request to this endpoint is acceptable.
   *
   * @return bool
   */
  public function verify_request() {
    return isset( $_SERVER['REQUEST_METHOD'] ) && 'GET' === $_SERVER['REQUEST_METHOD'];
  }

  /**
   * Handles the request. The dispatcher has sent `Cache-Control: private` and exits afterwards.
   *
   * Adds only the headers a member's sign-in adds, so a host that acts on response headers
   * handles this response as it handles a member's.
   */
  public function process() {
    $test_code = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The test code is the credential.
    $run       = Memberful_Wp_Sign_In_Test::run();
    $denial    = $this->denial( $run, $test_code );

    if ( null !== $denial ) {
      Memberful_Wp_Sign_In_Test::record_denial( $test_code, $denial );

      status_header( 403 );
      echo "This test code isn't valid.";
      return;
    }

    $user = Memberful_Wp_Sign_In_Test::test_user();

    // Saved before signing in, so the record survives a plugin that ends the request during sign-in.
    $run['used']   = true;
    $run['record'] = array(
      'arrived_at'           => time(),
      'sign_in_start_cookie' => $this->sign_in_start_cookie(),
      'user_login'           => $user ? $user->user_login : '',
      'sign_in'              => 'started',
      'cookies_set'          => array(),
    );
    Memberful_Wp_Sign_In_Test::save_run( $run );

    if ( $user ) {
      // wp_signon() creates the session before plugins on `wp_login` run, and one of them can end
      // the request. Shutdown runs even then, so the test user is never left with a session.
      add_action(
        'shutdown',
        function () use ( $user ) {
          WP_Session_Tokens::get_instance( $user->ID )->destroy_all();
        }
      );
    }

    $result = $this->sign_in( $user, $run );

    if ( is_wp_error( $result ) ) {
      $run['record']['sign_in']       = 'stopped';
      $run['record']['error_code']    = (string) $result->get_error_code();
      $run['record']['error_message'] = wp_strip_all_tags( self::without_label( $result->get_error_message() ) );
    } else {
      // Ends the session without wp_logout() or wp_clear_auth_cookie(), which would add
      // cookie-deleting headers to the response under test.
      WP_Session_Tokens::get_instance( $result->ID )->destroy_all();

      $run['record']['sign_in'] = 'succeeded';
    }

    Memberful_Wp_Sign_In_Test::save_run( $run );

    // Same redirect either way: the verdict comes from the record, not from the status.
    wp_safe_redirect( home_url( '/' ) );
  }

  /**
   * Why a request with this test code can't sign in, if it can't.
   *
   * @param array|null $run       Current test run.
   * @param string     $test_code Test code from the request.
   * @return string|null 'no_matching_run', 'used', 'expired', or null.
   */
  private function denial( $run, $test_code ) {
    if ( ! Memberful_Wp_Sign_In_Test::run_matches( $run, $test_code ) ) {
      return 'no_matching_run';
    }

    if ( $run['used'] ) {
      return 'used';
    }

    if ( Memberful_Wp_Sign_In_Test::run_expired( $run ) ) {
      return 'expired';
    }

    return null;
  }

  /**
   * Whether the sign-in-start cookie came with the value in `state`, compared the way a
   * real sign-in compares them.
   *
   * @return string 'matched', 'missing', or 'mismatched'.
   */
  private function sign_in_start_cookie() {
    if ( ! isset( $_COOKIE[ Memberful_Oauth_State::COOKIE_KEY ] ) ) {
      return 'missing';
    }

    $state = isset( $_GET['state'] ) ? $_GET['state'] : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Compared, not stored or printed, as the real sign-in does.

    return Memberful_Oauth_State::matches( $state ) ? 'matched' : 'mismatched';
  }

  /**
   * Signs in the test user with the arguments a member's sign-in passes to wp_signon().
   *
   * The test user comes from an `authenticate` filter at priority 10, where
   * Memberful_Authenticator returns the member, so plugins that hook in later treat
   * the test user as they treat a member.
   *
   * Each sign-in cookie WordPress sets is saved in the run's record as it's set, so the record
   * holds the cookies even when a plugin on `wp_login` ends the request afterwards.
   *
   * @param WP_User|false $user Test user.
   * @param array         $run  Test run, whose record receives the names of the sign-in cookies WordPress set.
   * @return WP_User|WP_Error
   */
  private function sign_in( $user, &$run ) {
    $authenticate = function () use ( $user ) {
      return $user ? $user : new WP_Error( 'memberful_sign_in_test_no_test_user', "The Sign-in Test's test user no longer exists." );
    };

    $record_cookie = function ( $cookie, $expire, $expiration, $user_id, $scheme ) use ( &$run ) {
      $name = self::cookie_name( $scheme );

      if ( null !== $name ) {
        $run['record']['cookies_set'][] = $name;
        Memberful_Wp_Sign_In_Test::save_run( $run );
      }
    };

    add_filter( 'authenticate', $authenticate, 10 );
    add_action( 'set_auth_cookie', $record_cookie, 10, 5 );
    add_action( 'set_logged_in_cookie', $record_cookie, 10, 5 );

    $credentials = array(
      'user_login'    => '',
      'user_password' => '',
      'remember'      => true,
    );
    $result      = wp_signon( $credentials, is_ssl() );

    remove_filter( 'authenticate', $authenticate, 10 );
    remove_action( 'set_auth_cookie', $record_cookie, 10 );
    remove_action( 'set_logged_in_cookie', $record_cookie, 10 );

    return $result;
  }

  /**
   * An error message without the label WordPress puts before most of them, such as
   * `<strong>Error:</strong> ` or `<strong>Error</strong>: `, translated.
   *
   * @param string $message Error message.
   * @return string
   */
  private static function without_label( $message ) {
    return preg_replace( '#^\s*<strong>[^<]*(?::\s*</strong>|</strong>\s*:)\s*#i', '', $message );
  }

  /**
   * The cookie WordPress sets for a sign-in cookie scheme. Read from the constants,
   * since wp-config.php can rename the cookies.
   *
   * @param string $scheme 'auth', 'secure_auth', or 'logged_in'.
   * @return string|null
   */
  private static function cookie_name( $scheme ) {
    $names = array(
      'auth'        => AUTH_COOKIE,
      'secure_auth' => SECURE_AUTH_COOKIE,
      'logged_in'   => LOGGED_IN_COOKIE,
    );

    return isset( $names[ $scheme ] ) ? $names[ $scheme ] : null;
  }
}
