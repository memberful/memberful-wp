<?php
/**
 * The Sign-in Test's sign-in check: Memberful's answer, the verdict, and its Technical details.
 *
 * @package Memberful
 */

/**
 * Decides the sign-in check's verdict from Memberful's answer and the plugin's record.
 *
 * Memberful's answer reaches the plugin through the admin's browser, so answer_from_browser()
 * keeps only the fields it lists, each capped in size. A result is:
 *
 *     array(
 *       'kind'                  => The verdict's reason, one of self::KINDS.
 *       'answer'                => What the browser got from Memberful, see answer_from_browser().
 *       'record'                => The run's record of Memberful's request, see Memberful_Wp_Sign_In_Test.
 *       'denial'                => 'used' or 'expired' when the plugin turned Memberful's request away, or null.
 *       'what'                  => What went wrong, for 'cant_run_other'; otherwise ''.
 *       'removed_from_response' => Sign-in cookies WordPress set that Memberful didn't receive.
 *       'removed_from_request'  => The sign-in-start cookie, when it didn't reach WordPress with its value.
 *     )
 */
class Memberful_Wp_Sign_In_Check {

  /**
   * Every reason a sign-in check can end with.
   */
  const KINDS = array(
    'passed',
    'host_removes_cookies',
    'host_removes_request',
    'host_removes_both',
    'rejected_by_site',
    'rejected_by_site_no_reason',
    'couldnt_finish',
    'couldnt_finish_redirect',
    'cant_run_rate_limited',
    'cant_run_not_connected',
    'cant_run_unreachable',
    'cant_run_slow',
    'cant_run_no_answer',
    'cant_run_other',
  );

  /**
   * Memberful's error codes and the reasons they lead to.
   */
  const ERROR_KINDS = array(
    'rate_limited'  => 'cant_run_rate_limited',
    'not_connected' => 'cant_run_not_connected',
    'connection'    => 'cant_run_unreachable',
    'timeout'       => 'cant_run_slow',
  );

  /**
   * Reasons whose Technical details would only repeat the result's message, and the running
   * state, which has none yet.
   */
  const KINDS_WITHOUT_DETAILS = array(
    'running',
    'cant_run_rate_limited',
    'cant_run_not_connected',
    'cant_run_slow',
  );

  const REDIRECT_STATUSES = array( 301, 302, 303, 307, 308 );

  /**
   * How much of the start of a page is kept, in characters.
   */
  const BODY_START_LENGTH = 2000;

  /**
   * The largest answer from Memberful the plugin reads, in bytes. A real answer is a few kilobytes.
   */
  const MAX_BODY_BYTES = 65536;

  const MAX_HEADERS = 100;

  /**
   * The answer the browser got from Memberful, keeping only the fields the plugin knows.
   *
   * @param int|null    $status        HTTP status of Memberful's answer, or null when there was none.
   * @param string|null $body          Body of Memberful's answer.
   * @param string|null $browser_error The browser's error when it got no answer.
   * @return array(
   *   'browser_error' => string|null,
   *   'status'        => int|null, Memberful's HTTP status.
   *   'error'         => string|null, Memberful's error code.
   *   'message'       => string|null, Memberful's error message.
   *   'retry_after'   => int|null, seconds, with 'rate_limited'.
   *   'request'       => array( 'sent_at', 'method', 'url', 'headers' ) or null: what Memberful sent.
   *   'response'      => array( 'http_version', 'status', 'duration', 'headers', 'body_start' ) or null:
   *                      what the site answered. Headers are lists of array( name, value ).
   * )
   */
  public static function answer_from_browser( $status, $body, $browser_error ) {
    $answer = array(
      'browser_error' => null,
      'status'        => null,
      'error'         => null,
      'message'       => null,
      'retry_after'   => null,
      'request'       => null,
      'response'      => null,
    );

    if ( null !== $browser_error ) {
      $answer['browser_error'] = self::text( $browser_error, 500 );
      return $answer;
    }

    $answer['status'] = null === $status ? null : (int) $status;

    $data = is_string( $body ) && strlen( $body ) <= self::MAX_BODY_BYTES ? json_decode( $body, true ) : null;

    if ( ! is_array( $data ) ) {
      return $answer;
    }

    if ( isset( $data['error'] ) && is_scalar( $data['error'] ) ) {
      $answer['error'] = self::text( $data['error'], 100 );
    }

    if ( isset( $data['message'] ) && is_scalar( $data['message'] ) ) {
      $answer['message'] = self::text( $data['message'], 500 );
    }

    if ( isset( $data['retry_after'] ) && is_numeric( $data['retry_after'] ) ) {
      $answer['retry_after'] = max( 0, min( 3600, (int) $data['retry_after'] ) );
    }

    if ( isset( $data['request'] ) && is_array( $data['request'] ) ) {
      $request = $data['request'];

      $answer['request'] = array(
        'sent_at' => self::text( self::field( $request, 'sent_at' ), 40 ),
        'method'  => self::text( self::field( $request, 'method' ), 10 ),
        'url'     => self::text( self::field( $request, 'url' ), 2000 ),
        'headers' => self::headers( isset( $request['headers'] ) ? $request['headers'] : null ),
      );
    }

    if ( isset( $data['response'] ) && is_array( $data['response'] ) && isset( $data['response']['status'] ) && is_numeric( $data['response']['status'] ) ) {
      $response = $data['response'];

      $answer['response'] = array(
        'http_version' => self::text( self::field( $response, 'http_version' ), 10 ),
        'status'       => (int) $response['status'],
        'duration'     => isset( $response['duration'] ) && is_numeric( $response['duration'] ) ? (float) $response['duration'] : 0.0,
        'headers'      => self::headers( isset( $response['headers'] ) ? $response['headers'] : null ),
        'body_start'   => self::text( self::field( $response, 'body_start' ), self::BODY_START_LENGTH, false ),
      );
    }

    return $answer;
  }

  /**
   * The sign-in check's result for the current run, first match wins.
   *
   * @param array $run    The test run the answer belongs to.
   * @param array $answer Memberful's answer, from answer_from_browser().
   * @return array The result, as the class docblock describes it.
   */
  public static function decide( $run, $answer ) {
    $record = isset( $run['record'] ) && is_array( $run['record'] ) ? $run['record'] : array();
    $result = self::result( $answer, $record );

    if ( null !== $answer['browser_error'] ) {
      $result['kind'] = 'cant_run_no_answer';
      return $result;
    }

    $error_kind = self::error_kind( $answer );

    if ( null !== $error_kind ) {
      $result['kind'] = $error_kind;
      $result['what'] = 'cant_run_other' === $error_kind ? self::what_memberful_answered( $answer ) : '';
      return $result;
    }

    if ( empty( $record['arrived_at'] ) ) {
      $denial = self::denial( $run );

      if ( null !== $denial ) {
        $result['kind']   = 'cant_run_other';
        $result['denial'] = $denial;
        $result['what']   = 'used' === $denial
          ? "The plugin turned away Memberful's request because its test code was already used"
          : "The plugin turned away Memberful's request because its test code had expired";
      } elseif ( null !== self::redirect_addresses( $answer ) ) {
        $result['kind'] = 'couldnt_finish_redirect';
      } else {
        $result['kind'] = 'couldnt_finish';
      }

      return $result;
    }

    if ( 'stopped' === $record['sign_in'] ) {
      $result['kind'] = 'rejected_by_site';
      return $result;
    }

    if ( 'succeeded' !== $record['sign_in'] ) {
      $result['kind'] = 'rejected_by_site_no_reason';
      return $result;
    }

    $received    = self::header_values( $answer['response']['headers'], 'set-cookie' );
    $cookies_set = isset( $record['cookies_set'] ) ? array_unique( (array) $record['cookies_set'] ) : array();

    $result['removed_from_response'] = array_values( array_diff( $cookies_set, $received ) );
    $result['removed_from_request']  = 'matched' === $record['sign_in_start_cookie'] ? array() : array( Memberful_Oauth_State::COOKIE_KEY );

    if ( $result['removed_from_response'] && $result['removed_from_request'] ) {
      $result['kind'] = 'host_removes_both';
    } elseif ( $result['removed_from_response'] ) {
      $result['kind'] = 'host_removes_cookies';
    } elseif ( $result['removed_from_request'] ) {
      $result['kind'] = 'host_removes_request';
    } else {
      $result['kind'] = 'passed';
    }

    return $result;
  }

  /**
   * The result for a report whose test code a later run replaced, as when two admins run the
   * test at once.
   *
   * @param array $answer Memberful's answer, from answer_from_browser().
   * @return array
   */
  public static function replaced_run_result( $answer ) {
    $result         = self::result( $answer, array() );
    $result['kind'] = 'cant_run_other';
    $result['what'] = 'Another test run started before this one finished';

    return $result;
  }

  /**
   * The status a reason shows with.
   *
   * @param string $kind A reason, or 'running'.
   * @return string 'running', 'passed', 'failed', or 'couldnt_finish'.
   */
  public static function status( $kind ) {
    if ( 'running' === $kind || 'passed' === $kind ) {
      return $kind;
    }

    if ( 0 === strpos( $kind, 'cant_run_' ) || 0 === strpos( $kind, 'couldnt_finish' ) ) {
      return 'couldnt_finish';
    }

    return 'failed';
  }

  /**
   * The label for a status.
   *
   * @param string $status From status().
   * @return string
   */
  public static function status_label( $status ) {
    $labels = array(
      'running'        => 'Running',
      'passed'         => 'Passed',
      'failed'         => 'Failed',
      'couldnt_finish' => "Couldn't finish",
    );

    return $labels[ $status ];
  }

  /**
   * Whether a reason's result has a Technical details section.
   *
   * @param string $kind A reason, or 'running'.
   * @return bool
   */
  public static function has_technical_details( $kind ) {
    return ! in_array( $kind, self::KINDS_WITHOUT_DETAILS, true );
  }

  /**
   * The Technical details text of a result, pasteable as is.
   *
   * @param array $result The sign-in check's result.
   * @return string '' for a reason without Technical details.
   */
  public static function technical_details( $result ) {
    $answer = $result['answer'];

    if ( ! self::has_technical_details( $result['kind'] ) ) {
      return '';
    }

    if ( 'cant_run_unreachable' === $result['kind'] ) {
      $message = (string) $answer['message'];

      return "Memberful's answer: couldn't connect" . ( '' === $message ? '' : ' (' . $message . ')' );
    }

    if ( 'cant_run_no_answer' === $result['kind'] ) {
      return 'Browser error: ' . $answer['browser_error'];
    }

    if ( 'cant_run_other' === $result['kind'] ) {
      $what = 'What went wrong: ' . $result['what'];

      return null === $result['denial'] ? $what : $what . "\n\n" . self::exchange_details( $result );
    }

    return self::exchange_details( $result );
  }

  /**
   * The address Memberful requested and the one the site redirected it to, both without
   * their query strings, when the site answered with a redirect.
   *
   * @param array $answer Memberful's answer.
   * @return array|null array( from, to ), or null when the answer isn't a redirect.
   */
  public static function redirect_addresses( $answer ) {
    if ( null === $answer['response'] || ! in_array( $answer['response']['status'], self::REDIRECT_STATUSES, true ) ) {
      return null;
    }

    $location = self::header_values( $answer['response']['headers'], 'location' );

    if ( empty( $location ) || '' === $location[0] ) {
      return null;
    }

    $from = null === $answer['request'] ? '' : $answer['request']['url'];

    return array( self::without_query( $from ), self::without_query( $location[0] ) );
  }

  /**
   * Whether the site answered with Cloudflare's challenge page.
   *
   * @param array $answer Memberful's answer.
   * @return bool
   */
  public static function is_challenge( $answer ) {
    if ( null === $answer['response'] ) {
      return false;
    }

    $values = array_map( 'strtolower', self::header_values( $answer['response']['headers'], 'cf-mitigated' ) );

    return in_array( 'challenge', $values, true );
  }

  /**
   * A cookie's name for showing. Where the name ends in WordPress's COOKIEHASH, the hash
   * is left out, with $replacement in its place.
   *
   * @param string $name        Full cookie name.
   * @param string $replacement What shows in place of the hash.
   * @return string
   */
  public static function cookie_name_for_display( $name, $replacement = '…' ) {
    $hash = defined( 'COOKIEHASH' ) ? (string) COOKIEHASH : '';

    if ( '' === $hash || strlen( $name ) <= strlen( $hash ) || substr( $name, -strlen( $hash ) ) !== $hash ) {
      return $name;
    }

    return substr( $name, 0, -strlen( $hash ) ) . $replacement;
  }

  /**
   * The result with no reason decided yet.
   *
   * @param array $answer Memberful's answer.
   * @param array $record The plugin's record.
   * @return array
   */
  private static function result( $answer, $record ) {
    return array(
      'kind'                  => '',
      'answer'                => $answer,
      'record'                => $record,
      'denial'                => null,
      'what'                  => '',
      'removed_from_response' => array(),
      'removed_from_request'  => array(),
    );
  }

  /**
   * The reason for an answer that isn't the site's answer, or null when it is.
   *
   * @param array $answer Memberful's answer.
   * @return string|null
   */
  private static function error_kind( $answer ) {
    if ( null !== $answer['error'] ) {
      return isset( self::ERROR_KINDS[ $answer['error'] ] ) ? self::ERROR_KINDS[ $answer['error'] ] : 'cant_run_other';
    }

    if ( 200 !== $answer['status'] || null === $answer['request'] || null === $answer['response'] ) {
      return 'cant_run_other';
    }

    return null;
  }

  /**
   * What went wrong, for an answer the plugin has no reason for.
   *
   * @param array $answer Memberful's answer.
   * @return string
   */
  private static function what_memberful_answered( $answer ) {
    if ( null !== $answer['error'] ) {
      $message = (string) $answer['message'];

      return 'Memberful answered with the error ' . $answer['error'] . ( '' === $message ? '' : ' (' . $message . ')' );
    }

    if ( null !== $answer['status'] && 200 !== $answer['status'] ) {
      return trim( 'Memberful answered ' . $answer['status'] . ' ' . get_status_header_desc( $answer['status'] ) );
    }

    return "Memberful's answer couldn't be read";
  }

  /**
   * Why the plugin turned away a request with the run's own test code, if it did. Denials of
   * other test codes, such as a stranger's, don't count.
   *
   * @param array $run Test run.
   * @return string|null 'used', 'expired', or null.
   */
  private static function denial( $run ) {
    $denials = isset( $run['denials'] ) ? (array) $run['denials'] : array();

    foreach ( array_reverse( $denials ) as $denial ) {
      if ( isset( $denial['test_code_hash'] ) && hash_equals( (string) $run['test_code_hash'], (string) $denial['test_code_hash'] ) ) {
        return 'used' === $denial['reason'] ? 'used' : 'expired';
      }
    }

    return null;
  }

  /**
   * The request Memberful sent, the site's answer, and the plugin's record.
   *
   * @param array $result The sign-in check's result.
   * @return string
   */
  private static function exchange_details( $result ) {
    $answer  = $result['answer'];
    $request = $answer['request'];
    $lines   = array();

    if ( null !== $request ) {
      $sent_at = strtotime( $request['sent_at'] );
      $lines[] = 'Request from Memberful, ' . ( false === $sent_at ? $request['sent_at'] : gmdate( 'j M Y H:i:s', $sent_at ) . ' UTC' );
      $lines[] = trim( $request['method'] . ' ' . $request['url'] );

      foreach ( $request['headers'] as $header ) {
        $lines[] = self::header_line( $header );
      }

      $lines[] = '';
    }

    if ( null !== $answer['response'] ) {
      $response = $answer['response'];
      $lines[]  = sprintf( 'Response, %.2f s', $response['duration'] );
      $lines[]  = trim( 'HTTP/' . $response['http_version'] . ' ' . $response['status'] );

      foreach ( $response['headers'] as $header ) {
        $lines[] = self::header_line( $header );
      }

      if ( ! self::record_has_outcome( $result['record'] ) ) {
        $lines[] = 'Start of page: ' . trim( preg_replace( '/\s+/', ' ', $response['body_start'] ) );
      }

      $lines[] = '';
    }

    $lines[] = "Plugin's record";

    foreach ( self::record_lines( $result ) as $line ) {
      $lines[] = $line;
    }

    return implode( "\n", $lines );
  }

  /**
   * Whether the plugin has an outcome to report: the request arrived and the sign-in
   * ended with one.
   *
   * @param array $record The plugin's record.
   * @return bool
   */
  private static function record_has_outcome( $record ) {
    return ! empty( $record['arrived_at'] ) && isset( $record['sign_in'] ) && 'started' !== $record['sign_in'];
  }

  /**
   * The plugin's record, one line each.
   *
   * @param array $result The sign-in check's result.
   * @return array
   */
  private static function record_lines( $result ) {
    $record = $result['record'];

    if ( empty( $record['arrived_at'] ) ) {
      if ( 'used' === $result['denial'] ) {
        return array( 'Request arrived: yes, turned away because the test code was already used' );
      }

      if ( 'expired' === $result['denial'] ) {
        return array( 'Request arrived: yes, turned away because the test code had expired' );
      }

      return array( 'Request arrived: no' );
    }

    $cookie_arrived = array(
      'matched'    => 'yes',
      'missing'    => 'no',
      'mismatched' => 'yes, with a different value',
    );

    $lines = array(
      'Request arrived: yes',
      'Sign-in-start cookie arrived: ' . $cookie_arrived[ $record['sign_in_start_cookie'] ],
    );

    if ( 'succeeded' === $record['sign_in'] ) {
      $lines[] = 'Sign-in: succeeded for ' . $record['user_login'] . ', session ended';
    } elseif ( 'stopped' === $record['sign_in'] ) {
      $lines[] = 'Sign-in: stopped';
      $lines[] = 'WordPress error: ' . $record['error_code'] . ': ' . $record['error_message'];
    } else {
      $lines[] = 'Sign-in: started, no outcome recorded';
    }

    $cookies = array_map( array( __CLASS__, 'cookie_name_for_display' ), (array) $record['cookies_set'] );
    $lines[] = 'Cookies set: ' . ( $cookies ? implode( ', ', $cookies ) : 'none' );

    return $lines;
  }

  /**
   * A header as one line, with WordPress's cookie hash shown as an ellipsis.
   *
   * @param array $header array( name, value ).
   * @return string
   */
  private static function header_line( $header ) {
    list( $name, $value ) = $header;

    if ( 'set-cookie' === $name || 'cookie' === $name ) {
      $value = implode( '; ', array_map( array( __CLASS__, 'cookie_name_for_display' ), explode( '; ', $value ) ) );
    }

    return $name . ': ' . $value;
  }

  /**
   * Every value of a header, in the order received.
   *
   * @param array  $headers List of array( name, value ).
   * @param string $name    Lowercase header name.
   * @return array
   */
  private static function header_values( $headers, $name ) {
    $values = array();

    foreach ( $headers as $header ) {
      if ( $header[0] === $name ) {
        $values[] = $header[1];
      }
    }

    return $values;
  }

  /**
   * Headers from Memberful's answer, as a list of array( lowercase name, value ). Cookies are
   * cut to their names, and the test code and `state` are hidden, in case Memberful didn't.
   *
   * @param mixed $headers Headers as decoded.
   * @return array
   */
  private static function headers( $headers ) {
    $kept = array();

    if ( ! is_array( $headers ) ) {
      return $kept;
    }

    foreach ( array_slice( $headers, 0, self::MAX_HEADERS ) as $header ) {
      if ( ! is_array( $header ) || ! isset( $header[0], $header[1] ) || ! is_scalar( $header[0] ) || ! is_scalar( $header[1] ) ) {
        continue;
      }

      $name  = strtolower( self::text( $header[0], 100 ) );
      $value = self::text( $header[1], 1000 );

      if ( 'set-cookie' === $name ) {
        $value = self::cookie_names( $value, 1 );
      } elseif ( 'cookie' === $name ) {
        $value = self::cookie_names( $value );
      }

      $kept[] = array( $name, $value );
    }

    return $kept;
  }

  /**
   * The names in a Cookie or Set-Cookie value, without their values.
   *
   * @param string $value Header value.
   * @param int    $limit How many cookies the value holds; Set-Cookie holds one.
   * @return string
   */
  private static function cookie_names( $value, $limit = PHP_INT_MAX ) {
    $names = array();

    foreach ( array_slice( explode( ';', $value ), 0, $limit ) as $cookie ) {
      $name = trim( explode( '=', $cookie, 2 )[0] );

      if ( '' !== $name ) {
        $names[] = $name;
      }
    }

    return implode( '; ', $names );
  }

  /**
   * A field of a decoded array as a string.
   *
   * @param array  $data Decoded array.
   * @param string $key  Field.
   * @return string
   */
  private static function field( $data, $key ) {
    return isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ? (string) $data[ $key ] : '';
  }

  /**
   * Text from Memberful's answer, capped, with the test code and `state` hidden.
   *
   * @param mixed $value      Value.
   * @param int   $length     Longest length kept, in characters.
   * @param bool  $single_line Whether line breaks and other control characters become spaces.
   * @return string
   */
  private static function text( $value, $length, $single_line = true ) {
    $text = wp_check_invalid_utf8( (string) $value, true );

    if ( $single_line ) {
      $text = preg_replace( '/[\x00-\x1F\x7F]/', ' ', $text );
    }

    $text = preg_replace( '/' . preg_quote( Memberful_Wp_Sign_In_Test::TEST_CODE_PREFIX, '/' ) . '[0-9a-f]{32}/', '[hidden]', $text );
    $text = preg_replace( '/([?&;](?:amp;)?(?:code|state)=)[^&\s"\'<>#]+/i', '$1[hidden]', $text );

    return mb_substr( $text, 0, $length, 'UTF-8' );
  }

  /**
   * A URL without its query string or fragment.
   *
   * @param string $url URL.
   * @return string
   */
  private static function without_query( $url ) {
    return preg_replace( '/[?#].*$/s', '', $url );
  }
}
