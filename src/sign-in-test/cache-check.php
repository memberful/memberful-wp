<?php
/**
 * The Sign-in Test's cache check: the pages it loads, the verdict, and its Technical details.
 *
 * @package Memberful
 */

/**
 * Decides the cache check's verdict from what the admin's browser saw.
 *
 * The browser loads each page signed out and then signed in, and reports each load's status,
 * response headers, signed-in marker, and whether it came from the browser's own cache. Or it reports that it didn't load them, because
 * wp-admin is on another address than the pages, or because it has no front-end sign-in
 * cookie. The report reaches the plugin through the browser, so report_from_browser() keeps
 * only the fields it lists, each capped in size. A result is:
 *
 *     array(
 *       'kind'         => The verdict's reason, one of self::KINDS.
 *       'page'         => The page the verdict was found on, 'home' or 'newest_post', or ''.
 *       'pages'        => Each page the browser loaded, see report_from_browser().
 *       'admin_origin' => The address wp-admin is on, for 'couldnt_finish_address'; otherwise ''.
 *       'pages_origin' => The address the pages are on, for 'couldnt_finish_address'; otherwise ''.
 *       'what'         => What went wrong, for 'couldnt_finish_other'; otherwise ''.
 *     )
 */
class Memberful_Wp_Cache_Check {

  /**
   * Every reason a cache check can end with.
   */
  const KINDS = array(
    'passed',
    'failed',
    'failed_leak',
    'failed_browser',
    'couldnt_finish',
    'couldnt_finish_address',
    'couldnt_finish_cookie',
    'couldnt_finish_browser',
    'couldnt_finish_other',
  );

  /**
   * How bad each page's reason is, worst first: a signed-in page reaching a signed-out
   * visitor, then a signed-out page reaching a signed-in one, then the browser failure, then
   * a page the test couldn't judge, then passed.
   */
  const RANKS = array(
    'failed_leak'            => 0,
    'failed'                 => 1,
    'failed_browser'         => 2,
    'couldnt_finish'         => 3,
    'couldnt_finish_browser' => 3,
    'couldnt_finish_other'   => 3,
    'passed'                 => 4,
  );

  /**
   * Reasons whose Technical details would only repeat the result's message, and the waiting
   * and running states, which have none yet.
   */
  const KINDS_WITHOUT_DETAILS = array(
    'waiting',
    'running',
    'couldnt_finish_address',
    'couldnt_finish_cookie',
  );

  /**
   * The pages the check loads, by label, with how the result names them.
   */
  const PAGE_NAMES = array(
    'home'        => 'home page',
    'newest_post' => 'newest post',
  );

  const LOADS = array(
    'signed_out' => 'Signed out',
    'signed_in'  => 'Signed in',
  );

  const MARKERS = array( 'yes', 'no', 'missing' );

  /**
   * The plugin ignores a report of the pages larger than this, in bytes. A real one is a few
   * kilobytes.
   */
  const MAX_PAGES_BYTES = 262144;

  const MAX_HEADERS = 100;

  /**
   * The pages the check loads: the home page, and the newest published post when there is one.
   *
   * @return array List of array( 'page' => 'home' or 'newest_post', 'url' => string ).
   */
  public static function pages() {
    $pages = array(
      array(
        'page' => 'home',
        'url'  => home_url( '/' ),
      ),
    );

    $newest_post = get_posts(
      array(
        'numberposts' => 1,
        'post_type'   => 'post',
        'post_status' => 'publish',
        'orderby'     => 'date',
        'order'       => 'DESC',
      )
    );

    if ( ! empty( $newest_post ) ) {
      $pages[] = array(
        'page' => 'newest_post',
        'url'  => get_permalink( $newest_post[0] ),
      );
    }

    return $pages;
  }

  /**
   * What the browser reported, keeping only the fields the plugin knows.
   *
   * @param string|null $precheck     'address' or 'cookie' when the browser didn't load the pages.
   * @param string|null $admin_origin The address wp-admin is on, with 'address'.
   * @param string|null $pages_origin The address the pages are on, with 'address'.
   * @param string|null $pages        The loads, as JSON: a list of { page, url, signed_out,
   *                                  signed_in }, each load { status, headers, marker, from_browser,
   *                                  error }.
   * @return array(
   *   'precheck'     => 'address', 'cookie', or null.
   *   'admin_origin' => string, or '' when it isn't an address.
   *   'pages_origin' => string, or '' when it isn't an address.
   *   'pages'        => list of array(
   *     'page'       => 'home' or 'newest_post',
   *     'url'        => string,
   *     'signed_out' => array( 'status' => int, 0 for none; 'headers' => list of array( lowercase
   *                     name, value ), Set-Cookie cut to the name; 'marker' => 'yes', 'no', or
   *                     'missing'; 'from_browser' => bool, whether the page came from the
   *                     browser's own cache; 'error' => the browser's error when the load
   *                     failed, or '' ),
   *     'signed_in'  => The same.
   *   ),
   * )
   */
  public static function report_from_browser( $precheck, $admin_origin, $pages_origin, $pages ) {
    $report = array(
      'precheck'     => null,
      'admin_origin' => '',
      'pages_origin' => '',
      'pages'        => array(),
    );

    if ( 'address' === $precheck || 'cookie' === $precheck ) {
      $report['precheck']     = $precheck;
      $report['admin_origin'] = self::origin( $admin_origin );
      $report['pages_origin'] = self::origin( $pages_origin );

      return $report;
    }

    $data = is_string( $pages ) && strlen( $pages ) <= self::MAX_PAGES_BYTES ? json_decode( $pages, true ) : null;

    if ( ! is_array( $data ) ) {
      return $report;
    }

    $seen = array();

    foreach ( $data as $page ) {
      if ( ! is_array( $page ) || ! isset( $page['page'] ) || ! isset( self::PAGE_NAMES[ $page['page'] ] ) || isset( $seen[ $page['page'] ] ) ) {
        continue;
      }

      $seen[ $page['page'] ] = true;

      $kept = array(
        'page' => $page['page'],
        'url'  => self::text( self::field( $page, 'url' ), 2000 ),
      );

      foreach ( array_keys( self::LOADS ) as $load ) {
        $kept[ $load ] = self::load( isset( $page[ $load ] ) ? $page[ $load ] : null );
      }

      $report['pages'][] = $kept;
    }

    return $report;
  }

  /**
   * The cache check's result.
   *
   * The two reasons the browser didn't load the pages come first: a different address, then
   * a missing sign-in cookie. Otherwise each page gets a verdict, first match wins, and the
   * result is the worst one across pages.
   *
   * @param array $report What the browser reported, from report_from_browser().
   * @return array The result, as the class docblock describes it.
   */
  public static function decide( $report ) {
    $result          = self::result();
    $result['pages'] = $report['pages'];

    if ( 'address' === $report['precheck'] ) {
      $result['pages']        = array();
      $result['kind']         = 'couldnt_finish_address';
      $result['admin_origin'] = '' === $report['admin_origin'] ? self::origin( admin_url() ) : $report['admin_origin'];
      $result['pages_origin'] = '' === $report['pages_origin'] ? self::origin( home_url( '/' ) ) : $report['pages_origin'];

      return $result;
    }

    if ( 'cookie' === $report['precheck'] ) {
      $result['pages'] = array();
      $result['kind']  = 'couldnt_finish_cookie';

      return $result;
    }

    if ( empty( $report['pages'] ) ) {
      $result['kind'] = 'couldnt_finish_other';
      $result['what'] = "The browser's report of the pages it loaded couldn't be read";

      return $result;
    }

    foreach ( $report['pages'] as $page ) {
      $kind = self::page_kind( $page );

      if ( '' === $result['kind'] || self::RANKS[ $kind ] < self::RANKS[ $result['kind'] ] ) {
        $result['kind'] = $kind;
        $result['page'] = $page['page'];
        $result['what'] = 'couldnt_finish_other' === $kind ? "Your browser couldn't load the " . self::page_name( $page['page'] ) : '';
      }
    }

    return $result;
  }

  /**
   * One page's verdict, first match wins.
   *
   * @param array $page A page from report_from_browser().
   * @return string 'failed_leak', 'couldnt_finish_other', 'couldnt_finish',
   *                'couldnt_finish_browser', 'failed_browser', 'failed', or 'passed'.
   */
  public static function page_kind( $page ) {
    $signed_out = $page['signed_out'];
    $signed_in  = $page['signed_in'];

    // The signed-out load is enough to show a leak, whatever happened to the signed-in one.
    if ( 'yes' === $signed_out['marker'] && ! $signed_out['from_browser'] ) {
      return 'failed_leak';
    }

    // Nothing came back to check for the tag, as with a network error or a redirect to
    // another origin.
    foreach ( array_keys( self::LOADS ) as $load ) {
      if ( 0 === $page[ $load ]['status'] && '' !== $page[ $load ]['error'] ) {
        return 'couldnt_finish_other';
      }
    }

    if ( 'missing' === $signed_out['marker'] || 'missing' === $signed_in['marker'] ) {
      return 'couldnt_finish';
    }

    // The browser saved this signed-in page on an earlier visit or run. The server may have
    // sent it to a signed-in visit, which is fine, or to a signed-out one, which is a leak.
    // The test can't tell which.
    if ( 'yes' === $signed_out['marker'] ) {
      return 'couldnt_finish_browser';
    }

    // The signed-in load got the browser's copy of the signed-out page, so it doesn't show what
    // the server's cache sends signed-in visitors. It's a failure only when the headers let a
    // member's browser reuse that copy too. Safari reuses it for this load even when the page
    // has Vary: Cookie, but not when a member opens the page after signing in.
    if ( 'no' === $signed_in['marker'] && $signed_in['from_browser'] ) {
      return self::browser_may_reuse( $signed_out['headers'], true ) ? 'failed_browser' : 'couldnt_finish_browser';
    }

    if ( 'no' === $signed_in['marker'] ) {
      return 'failed';
    }

    // Both loads got the right version, but a member's browser may reuse the signed-out one
    // after they sign in.
    if ( self::browser_may_reuse( $signed_out['headers'] ) ) {
      return 'failed_browser';
    }

    return 'passed';
  }

  /**
   * Whether the signed-in load of the result's page came from the browser's own cache.
   *
   * @param array $result The cache check's result.
   * @return bool
   */
  public static function signed_in_load_from_browser( $result ) {
    foreach ( $result['pages'] as $page ) {
      if ( $page['page'] === $result['page'] ) {
        return $page['signed_in']['from_browser'];
      }
    }

    return false;
  }

  /**
   * Whether a browser may reuse a response for a later visit without asking the server: it
   * has a lifetime above zero, from `max-age` or, with no `max-age`, a future `Expires`; its
   * Cache-Control has neither `no-cache` nor `no-store`; and its Vary doesn't include Cookie,
   * so a visit with other cookies doesn't get it. With a `Last-Modified` but no
   * `max-age` or `Expires`, browsers guess a lifetime. The guess can be seconds long, so it
   * counts only with `$count_guessed`, for a caller that saw the browser reuse the page.
   *
   * @param array $headers       List of array( lowercase name, value ).
   * @param bool  $count_guessed Whether a `Last-Modified` with no `max-age` or `Expires` counts.
   * @return bool
   */
  public static function browser_may_reuse( $headers, $count_guessed = false ) {
    $directives = array();

    foreach ( self::header_values( $headers, 'cache-control' ) as $value ) {
      foreach ( explode( ',', $value ) as $directive ) {
        $parts = explode( '=', $directive, 2 );
        $name  = strtolower( trim( $parts[0] ) );

        if ( '' !== $name && ! array_key_exists( $name, $directives ) ) {
          $directives[ $name ] = isset( $parts[1] ) ? trim( $parts[1], " \t\"" ) : '';
        }
      }
    }

    if ( array_key_exists( 'no-cache', $directives ) || array_key_exists( 'no-store', $directives ) ) {
      return false;
    }

    foreach ( self::header_values( $headers, 'vary' ) as $value ) {
      foreach ( explode( ',', $value ) as $field ) {
        if ( in_array( strtolower( trim( $field ) ), array( 'cookie', '*' ), true ) ) {
          return false;
        }
      }
    }

    if ( array_key_exists( 'max-age', $directives ) ) {
      return ctype_digit( $directives['max-age'] ) && (int) $directives['max-age'] > 0;
    }

    $expires = self::header_values( $headers, 'expires' );

    if ( empty( $expires ) ) {
      return $count_guessed && ! empty( self::header_values( $headers, 'last-modified' ) );
    }

    $expires_at = self::http_date( $expires[0] );
    $date       = self::header_values( $headers, 'date' );
    $date_at    = empty( $date ) ? false : self::http_date( $date[0] );

    return false !== $expires_at && $expires_at > ( false === $date_at ? time() : $date_at );
  }

  /**
   * The status a reason shows with.
   *
   * @param string $kind A reason, 'waiting', or 'running'.
   * @return string 'waiting', 'running', 'passed', 'failed', or 'couldnt_finish'.
   */
  public static function status( $kind ) {
    if ( in_array( $kind, array( 'waiting', 'running', 'passed' ), true ) ) {
      return $kind;
    }

    return 0 === strpos( $kind, 'couldnt_finish' ) ? 'couldnt_finish' : 'failed';
  }

  /**
   * The label for a status.
   *
   * @param string $status From status().
   * @return string
   */
  public static function status_label( $status ) {
    $labels = array(
      'waiting'        => 'Waiting',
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
   * @param string $kind A reason, 'waiting', or 'running'.
   * @return bool
   */
  public static function has_technical_details( $kind ) {
    return ! in_array( $kind, self::KINDS_WITHOUT_DETAILS, true );
  }

  /**
   * How a result names a page, such as "home page".
   *
   * @param string $page 'home' or 'newest_post'.
   * @return string
   */
  public static function page_name( $page ) {
    return self::PAGE_NAMES[ $page ];
  }

  /**
   * How a result names the pages the check loads, such as "home page and newest post".
   *
   * @param array $pages Pages, each with a 'page' label.
   * @return string
   */
  public static function page_names( $pages ) {
    $names = array();

    foreach ( $pages as $page ) {
      $names[] = self::page_name( $page['page'] );
    }

    return empty( $names ) ? self::page_name( 'home' ) : implode( ' and ', $names );
  }

  /**
   * The Technical details text of a result, pasteable as is: for each page its URL, and for
   * each load its status, whether it got the signed-in or signed-out version of the page,
   * whether it came from the browser's own cache, and every response header, with cookies cut to their names.
   *
   * @param array $result The cache check's result.
   * @return string '' for a reason without Technical details.
   */
  public static function technical_details( $result ) {
    if ( ! self::has_technical_details( $result['kind'] ) ) {
      return '';
    }

    $blocks = array();

    if ( 'couldnt_finish_other' === $result['kind'] ) {
      $blocks[] = 'What went wrong: ' . $result['what'];
    }

    foreach ( $result['pages'] as $page ) {
      $lines = array( ucfirst( self::page_name( $page['page'] ) ) . ': ' . $page['url'] );

      foreach ( self::LOADS as $load => $label ) {
        $lines[] = '  ' . $label . ': ' . self::load_summary( $page[ $load ] );

        foreach ( $page[ $load ]['headers'] as $header ) {
          $lines[] = '    ' . $header[0] . ': ' . $header[1];
        }
      }

      $blocks[] = implode( "\n", $lines );
    }

    return implode( "\n\n", $blocks );
  }

  /**
   * The result with no reason decided yet.
   *
   * @return array
   */
  public static function result() {
    return array(
      'kind'         => '',
      'page'         => '',
      'pages'        => array(),
      'admin_origin' => '',
      'pages_origin' => '',
      'what'         => '',
    );
  }

  /**
   * The result for a report whose test code a later run replaced, when two admins run the
   * test at once.
   *
   * @param array $report What the browser reported, from report_from_browser().
   * @return array
   */
  public static function replaced_run_result( $report ) {
    $result          = self::result();
    $result['kind']  = 'couldnt_finish_other';
    $result['pages'] = $report['pages'];
    $result['what']  = 'Another test run started before this one finished';

    return $result;
  }

  /**
   * A load's status and which version of the page it got, for Technical details.
   *
   * @param array $load A load from report_from_browser().
   * @return string
   */
  private static function load_summary( $load ) {
    $got = array(
      'yes'     => 'got the signed-in version',
      'no'      => 'got the signed-out version',
      'missing' => 'no Memberful tag',
    );

    if ( 0 === $load['status'] ) {
      return 'no response' . ( '' === $load['error'] ? '' : ' (' . $load['error'] . ')' );
    }

    return $load['status'] . ', ' . $got[ $load['marker'] ] . ( $load['from_browser'] ? ", from your browser's cache" : '' );
  }

  /**
   * One load from the browser's report.
   *
   * @param mixed $load Load as decoded.
   * @return array
   */
  private static function load( $load ) {
    $load = is_array( $load ) ? $load : array();

    return array(
      'status'       => isset( $load['status'] ) && is_numeric( $load['status'] ) ? max( 0, min( 999, (int) $load['status'] ) ) : 0,
      'headers'      => self::headers( isset( $load['headers'] ) ? $load['headers'] : null ),
      'marker'       => isset( $load['marker'] ) && in_array( $load['marker'], self::MARKERS, true ) ? $load['marker'] : 'missing',
      'from_browser' => isset( $load['from_browser'] ) && true === $load['from_browser'],
      'error'        => self::text( self::field( $load, 'error' ), 500 ),
    );
  }

  /**
   * Response headers from the browser's report, as a list of array( lowercase name, value ),
   * with each Set-Cookie cut to the cookie's name.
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
        $value = trim( explode( '=', explode( ';', $value, 2 )[0], 2 )[0] );
      }

      $kept[] = array( $name, $value );
    }

    return $kept;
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
   * The time an HTTP date stands for. Anything else, such as the `0` or `-1` some servers send
   * in Expires, isn't a date, and strtotime() would read `-1` as a time zone.
   *
   * @param string $value Header value.
   * @return int|false Unix time, or false when it isn't an HTTP date.
   */
  private static function http_date( $value ) {
    foreach ( array( 'D, d M Y H:i:s \G\M\T', 'l, d-M-y H:i:s \G\M\T', 'D M j H:i:s Y' ) as $format ) {
      $date = DateTime::createFromFormat( '!' . $format, trim( preg_replace( '/\s+/', ' ', $value ) ), new DateTimeZone( 'UTC' ) );

      if ( false !== $date ) {
        return $date->getTimestamp();
      }
    }

    return false;
  }

  /**
   * The scheme, host, and port of a URL, or '' when it has none.
   *
   * @param mixed $url URL.
   * @return string
   */
  private static function origin( $url ) {
    $parts = is_string( $url ) ? wp_parse_url( self::text( $url, 2000 ) ) : false;

    if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
      return '';
    }

    return strtolower( $parts['scheme'] ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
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
   * Text from the browser's report, on one line and capped.
   *
   * @param mixed $value  Value.
   * @param int   $length Longest length kept, in characters.
   * @return string
   */
  private static function text( $value, $length ) {
    $text = wp_check_invalid_utf8( (string) $value, true );
    $text = preg_replace( '/[\x00-\x1F\x7F]/', ' ', $text );

    return mb_substr( $text, 0, $length, 'UTF-8' );
  }
}
