<?php
/**
 * Tests for the cache check's verdict and its Technical details.
 *
 * @package Memberful
 */

/**
 * Class Tests_Cache_Check
 */
class Tests_Cache_Check extends WP_UnitTestCase {

  /**
   * A load as report_from_browser() keeps it.
   *
   * @param string $marker  'yes', 'no', or 'missing'.
   * @param array  $headers List of array( name, value ).
   * @param int    $status  HTTP status.
   * @return array
   */
  private function load( $marker, $headers = array(), $status = 200 ) {
    return array(
      'status'       => $status,
      'headers'      => $headers,
      'marker'       => $marker,
      'from_browser' => false,
      'error'        => '',
    );
  }

  /**
   * A load that came from the browser's own cache.
   *
   * @param string $marker  'yes', 'no', or 'missing'.
   * @param array  $headers List of array( name, value ).
   * @return array
   */
  private function browser_load( $marker, $headers = array() ) {
    return array_merge( $this->load( $marker, $headers ), array( 'from_browser' => true ) );
  }

  /**
   * A load that got no response, only the browser's error.
   *
   * @return array
   */
  private function failed_load() {
    return array_merge( $this->load( 'missing', array(), 0 ), array( 'error' => 'TypeError: Failed to fetch' ) );
  }

  /**
   * A page as report_from_browser() keeps it.
   *
   * @param array  $signed_out The signed-out load.
   * @param array  $signed_in  The signed-in load.
   * @param string $page       'home' or 'newest_post'.
   * @return array
   */
  private function page( $signed_out, $signed_in, $page = 'home' ) {
    return array(
      'page'       => $page,
      'url'        => 'home' === $page ? 'https://example.com/' : 'https://example.com/members-update/',
      'signed_out' => $signed_out,
      'signed_in'  => $signed_in,
    );
  }

  /**
   * A report of loaded pages.
   *
   * @param array $pages Pages.
   * @return array
   */
  private function report( $pages ) {
    return array(
      'precheck'     => null,
      'admin_origin' => '',
      'pages_origin' => '',
      'pages'        => $pages,
    );
  }

  /**
   * The pages are the home page and the newest published post.
   */
  public function test_pages_are_the_home_page_and_the_newest_post() {
    self::factory()->post->create( array( 'post_date' => '2026-01-01 00:00:00' ) );
    $newest = self::factory()->post->create( array( 'post_date' => '2026-06-01 00:00:00' ) );
    self::factory()->post->create( array( 'post_status' => 'draft' ) );
    self::factory()->post->create( array( 'post_type' => 'page' ) );

    $this->assertSame(
      array(
        array(
          'page' => 'home',
          'url'  => home_url( '/' ),
        ),
        array(
          'page' => 'newest_post',
          'url'  => get_permalink( $newest ),
        ),
      ),
      Memberful_Wp_Cache_Check::pages()
    );
  }

  /**
   * With no published posts, only the home page.
   */
  public function test_pages_without_posts_are_the_home_page() {
    self::factory()->post->create( array( 'post_type' => 'page' ) );
    self::factory()->post->create( array( 'post_status' => 'draft' ) );

    $this->assertSame(
      array(
        array(
          'page' => 'home',
          'url'  => home_url( '/' ),
        ),
      ),
      Memberful_Wp_Cache_Check::pages()
    );
  }

  /**
   * A pre-check keeps the two addresses as origins, and ignores any pages.
   */
  public function test_report_of_a_precheck() {
    $pages  = wp_json_encode( array( $this->page( $this->load( 'no' ), $this->load( 'yes' ) ) ) );
    $report = Memberful_Wp_Cache_Check::report_from_browser( 'address', 'HTTPS://admin.example.com:8443/wp-admin/', 'javascript:alert(1)', $pages );

    $this->assertSame( 'address', $report['precheck'] );
    $this->assertSame( 'https://admin.example.com:8443', $report['admin_origin'] );
    $this->assertSame( '', $report['pages_origin'] );
    $this->assertSame( array(), $report['pages'] );

    $this->assertSame( '', Memberful_Wp_Cache_Check::report_from_browser( 'address', 'ftp://admin.example.com', null, null )['admin_origin'] );
    $this->assertSame( 'cookie', Memberful_Wp_Cache_Check::report_from_browser( 'cookie', null, null, null )['precheck'] );
    $this->assertNull( Memberful_Wp_Cache_Check::report_from_browser( 'other', null, null, null )['precheck'] );
  }

  /**
   * When wp-admin is on another address, the check couldn't finish, and the result has both addresses.
   */
  public function test_different_address_couldnt_finish() {
    $report = Memberful_Wp_Cache_Check::report_from_browser( 'address', 'https://admin.example.com', 'https://example.com', null );
    $result = Memberful_Wp_Cache_Check::decide( $report );

    $this->assertSame( 'couldnt_finish_address', $result['kind'] );
    $this->assertSame( 'https://admin.example.com', $result['admin_origin'] );
    $this->assertSame( 'https://example.com', $result['pages_origin'] );
    $this->assertSame( '', Memberful_Wp_Cache_Check::technical_details( $result ) );
  }

  /**
   * No front-end sign-in cookie couldn't finish, without Technical details.
   */
  public function test_no_sign_in_cookie_couldnt_finish() {
    $result = Memberful_Wp_Cache_Check::decide( Memberful_Wp_Cache_Check::report_from_browser( 'cookie', null, null, null ) );

    $this->assertSame( 'couldnt_finish_cookie', $result['kind'] );
    $this->assertSame( '', Memberful_Wp_Cache_Check::technical_details( $result ) );
  }

  /**
   * A report with no pages couldn't finish, and says why.
   */
  public function test_no_pages_couldnt_finish_other() {
    $result = Memberful_Wp_Cache_Check::decide( Memberful_Wp_Cache_Check::report_from_browser( null, null, null, '[]' ) );

    $this->assertSame( 'couldnt_finish_other', $result['kind'] );
    $this->assertSame( "What went wrong: The browser's report of the pages it loaded couldn't be read", Memberful_Wp_Cache_Check::technical_details( $result ) );
  }

  /**
   * Each page's rules in order, first match wins.
   */
  public function test_page_rules_in_order() {
    $reusable  = array( array( 'cache-control', 'public, max-age=3600' ) );
    $wp_engine = array( array( 'cache-control', 'max-age=600, must-revalidate' ), array( 'vary', 'Accept-Encoding,Cookie' ) );
    $modified  = array( array( 'last-modified', 'Mon, 16 Nov 2026 08:00:00 GMT' ) );
    $expired   = array_merge( $modified, array( array( 'expires', '0' ) ) );
    $failed    = $this->failed_load();
    $cases     = array(
      'no response signed out'                => array( $failed, $this->load( 'yes' ), 'couldnt_finish_other' ),
      'no response before browser-reusable'   => array( $this->load( 'no', $reusable ), $failed, 'couldnt_finish_other' ),
      'leak before no response'               => array( $this->load( 'yes', $reusable ), $failed, 'failed_leak' ),
      'no response and no error'              => array( $this->load( 'missing', array(), 0 ), $this->load( 'yes' ), 'couldnt_finish' ),
      'no tag signed out'                     => array( $this->load( 'missing' ), $this->load( 'yes' ), 'couldnt_finish' ),
      'no tag signed in'                      => array( $this->load( 'no' ), $this->load( 'missing' ), 'couldnt_finish' ),
      'no tag before a browser-reusable page' => array( $this->load( 'missing', $reusable ), $this->load( 'no' ), 'couldnt_finish' ),
      'leak before no tag'                    => array( $this->load( 'yes' ), $this->load( 'missing' ), 'failed_leak' ),
      'leak before browser-reusable'          => array( $this->load( 'yes', array( array( 'cache-control', 'max-age=60' ) ) ), $this->load( 'yes' ), 'failed_leak' ),
      'leak before browser-reusable and out'  => array( $this->load( 'yes', $reusable ), $this->load( 'no' ), 'failed_leak' ),
      'signed out before browser-reusable'    => array( $this->load( 'no', $reusable ), $this->load( 'no', $reusable ), 'failed' ),
      'browser-reusable with a good result'   => array( $this->load( 'no', $reusable ), $this->load( 'yes' ), 'failed_browser' ),
      'leak before signed out'                => array( $this->load( 'yes' ), $this->load( 'no' ), 'failed_leak' ),
      'leak'                                  => array( $this->load( 'yes' ), $this->load( 'yes' ), 'failed_leak' ),
      'signed in got signed out'              => array( $this->load( 'no' ), $this->load( 'no' ), 'failed' ),
      'browser copy, reusable'                => array( $this->load( 'no', $reusable ), $this->browser_load( 'no', $reusable ), 'failed_browser' ),
      'browser copy, only Last-Modified'      => array( $this->load( 'no', $modified ), $this->browser_load( 'no', $modified ), 'failed_browser' ),
      'browser copy with Expires: 0'          => array( $this->load( 'no', $expired ), $this->browser_load( 'no', $expired ), 'couldnt_finish_browser' ),
      'browser copy, WP Engine in Safari'     => array( $this->load( 'no', $wp_engine ), $this->browser_load( 'no', $wp_engine ), 'couldnt_finish_browser' ),
      'browser copy of a signed-in page'      => array( $this->browser_load( 'yes', $reusable ), $this->browser_load( 'yes', $reusable ), 'couldnt_finish_browser' ),
      'leak, then a browser copy of it'       => array( $this->load( 'yes', $reusable ), $this->browser_load( 'yes', $reusable ), 'failed_leak' ),
      'browser copy of the right page'        => array( $this->load( 'no', $wp_engine ), $this->browser_load( 'yes', $wp_engine ), 'passed' ),
      'only Last-Modified, from the server'   => array( $this->load( 'no', $modified ), $this->load( 'no', $modified ), 'failed' ),
      'passed'                                => array( $this->load( 'no' ), $this->load( 'yes' ), 'passed' ),
      'only the signed-in load reusable'      => array( $this->load( 'no' ), $this->load( 'yes', $reusable ), 'passed' ),
      'WP Engine'                             => array( $this->load( 'no', $wp_engine ), $this->load( 'yes', $wp_engine ), 'passed' ),
    );

    foreach ( $cases as $name => $case ) {
      $this->assertSame( $case[2], Memberful_Wp_Cache_Check::page_kind( $this->page( $case[0], $case[1] ) ), $name );

      $result = Memberful_Wp_Cache_Check::decide( $this->report( array( $this->page( $case[0], $case[1] ) ) ) );

      $this->assertSame( $case[2], $result['kind'], $name );
      $this->assertSame( 'home', $result['page'], $name );
    }
  }

  /**
   * Whether a browser may reuse a signed-out response after the visitor signs in.
   *
   * @dataProvider browser_may_reuse_cases
   *
   * @param bool   $expected Whether it may.
   * @param string $headers  The response's headers, one per line.
   */
  public function test_browser_may_reuse( $expected, $headers ) {
    $list = array();

    foreach ( array_filter( explode( "\n", $headers ) ) as $header ) {
      $list[] = explode( ': ', $header, 2 );
    }

    $this->assertSame( $expected, Memberful_Wp_Cache_Check::browser_may_reuse( $list ) );
  }

  /**
   * Responses a browser may or may not reuse.
   *
   * @return array
   */
  public function browser_may_reuse_cases() {
    $future = gmdate( 'D, d M Y H:i:s', time() + 3600 ) . ' GMT';
    $past   = gmdate( 'D, d M Y H:i:s', time() - 3600 ) . ' GMT';

    return array(
      'max-age'                       => array( true, 'cache-control: public, max-age=3600' ),
      'max-age of a second'           => array( true, 'cache-control: max-age=1' ),
      'quoted uppercase max-age'      => array( true, 'cache-control: private, MAX-AGE="60"' ),
      'max-age of zero'               => array( false, 'cache-control: public, max-age=0, must-revalidate' ),
      'negative max-age'              => array( false, 'cache-control: max-age=-5' ),
      'invalid max-age'               => array( false, 'cache-control: max-age=60s' ),
      's-maxage'                      => array( false, 'cache-control: public, s-maxage=3600' ),
      's-maxage with max-age of zero' => array( false, 'cache-control: public, s-maxage=3600, max-age=0' ),
      'no-cache'                      => array( false, 'cache-control: no-cache' ),
      'no-cache with max-age'         => array( false, 'cache-control: no-cache, max-age=3600' ),
      'no-store with max-age'         => array( false, 'cache-control: max-age=3600, No-Store' ),
      'no-cache in a second header'   => array( false, "cache-control: max-age=3600\ncache-control: no-cache" ),
      'Vary: Cookie'                  => array( false, "cache-control: max-age=3600\nvary: Cookie" ),
      'cookie in a Vary list'         => array( false, "cache-control: max-age=3600\nvary: Accept-Encoding, cookie" ),
      'Vary: *'                       => array( false, "cache-control: max-age=3600\nvary: *" ),
      'Vary on Cookie-Consent'        => array( true, "cache-control: max-age=3600\nvary: Accept-Encoding, Cookie-Consent" ),
      'Cookie in a second Vary'       => array( false, "cache-control: max-age=3600\nvary: Accept-Encoding\nvary: Cookie" ),
      'WP Engine'                     => array( false, "cache-control: max-age=600, must-revalidate\nvary: Accept-Encoding,Cookie" ),
      'future Expires'                => array( true, "expires: $future" ),
      'past Expires'                  => array( false, "expires: $past" ),
      'Expires of 0'                  => array( false, 'expires: 0' ),
      'Expires of -1'                 => array( false, 'expires: -1' ),
      'future RFC 850 Expires'        => array( true, 'expires: ' . gmdate( 'l, d-M-y H:i:s', time() + 3600 ) . ' GMT' ),
      'future asctime Expires'        => array( true, 'expires: ' . gmdate( 'D M j H:i:s Y', time() + 3600 ) ),
      'Expires after Date'            => array( true, "date: Mon, 16 Nov 2026 14:00:00 GMT\nexpires: Mon, 16 Nov 2026 15:00:00 GMT" ),
      'Expires equal to Date'         => array( false, "date: Mon, 16 Nov 2026 14:00:00 GMT\nexpires: Mon, 16 Nov 2026 14:00:00 GMT" ),
      'max-age=0, future Expires'     => array( false, "cache-control: max-age=0\nexpires: $future" ),
      'max-age, past Expires'         => array( true, "cache-control: max-age=60\nexpires: $past" ),
      'no-store, future Expires'      => array( false, "cache-control: no-store\nexpires: $future" ),
      'Vary: Cookie, future Expires'  => array( false, "vary: Cookie\nexpires: $future" ),
      'Last-Modified alone'           => array( false, 'last-modified: Mon, 16 Nov 2026 08:00:00 GMT' ),
      'no lifetime'                   => array( false, 'cache-control: public' ),
      'no caching headers'            => array( false, '' ),
    );
  }

  /**
   * Across pages the worst verdict shows, with the page it was found on.
   */
  public function test_worst_verdict_across_pages() {
    $reusable = array( array( 'cache-control', 'max-age=3600' ) );
    $loads    = array(
      'passed'         => array( $this->load( 'no' ), $this->load( 'yes' ) ),
      'couldnt_finish' => array( $this->load( 'missing' ), $this->load( 'missing' ) ),
      'failed_browser' => array( $this->load( 'no', $reusable ), $this->load( 'yes' ) ),
      'failed_leak'    => array( $this->load( 'yes' ), $this->load( 'yes' ) ),
      'failed'         => array( $this->load( 'no' ), $this->load( 'no' ) ),
      'couldnt_load'   => array( $this->failed_load(), $this->failed_load() ),
      'browser_copy'   => array( $this->load( 'no' ), $this->browser_load( 'no' ) ),
    );
    $cases    = array(
      array( 'passed', 'passed', 'passed', 'home' ),
      array( 'passed', 'couldnt_finish', 'couldnt_finish', 'newest_post' ),
      array( 'couldnt_finish', 'failed_browser', 'failed_browser', 'newest_post' ),
      array( 'failed_browser', 'couldnt_finish', 'failed_browser', 'home' ),
      array( 'failed_browser', 'failed', 'failed', 'newest_post' ),
      array( 'failed_leak', 'failed_browser', 'failed_leak', 'home' ),
      array( 'couldnt_finish', 'failed_leak', 'failed_leak', 'newest_post' ),
      array( 'failed', 'failed_leak', 'failed_leak', 'newest_post' ),
      array( 'failed_leak', 'failed', 'failed_leak', 'home' ),
      array( 'failed_browser', 'failed_leak', 'failed_leak', 'newest_post' ),
      array( 'failed', 'failed', 'failed', 'home' ),
      array( 'couldnt_load', 'failed', 'failed', 'newest_post' ),
      array( 'couldnt_load', 'failed_browser', 'failed_browser', 'newest_post' ),
      array( 'couldnt_load', 'couldnt_finish', 'couldnt_finish_other', 'home' ),
      array( 'couldnt_finish', 'couldnt_load', 'couldnt_finish', 'home' ),
      array( 'passed', 'couldnt_load', 'couldnt_finish_other', 'newest_post' ),
      array( 'passed', 'browser_copy', 'couldnt_finish_browser', 'newest_post' ),
      array( 'browser_copy', 'failed', 'failed', 'newest_post' ),
    );

    $what = array(
      'home'        => "Your browser couldn't load the home page",
      'newest_post' => "Your browser couldn't load the newest post",
    );

    foreach ( $cases as $case ) {
      list( $home, $newest_post, $kind, $page ) = $case;

      $result = Memberful_Wp_Cache_Check::decide(
        $this->report(
          array(
            $this->page( $loads[ $home ][0], $loads[ $home ][1], 'home' ),
            $this->page( $loads[ $newest_post ][0], $loads[ $newest_post ][1], 'newest_post' ),
          )
        )
      );

      $this->assertSame( $kind, $result['kind'], $home . ' + ' . $newest_post );
      $this->assertSame( $page, $result['page'], $home . ' + ' . $newest_post );
      $this->assertSame( 'couldnt_finish_other' === $kind ? $what[ $page ] : '', $result['what'], $home . ' + ' . $newest_post );
      $this->assertCount( 2, $result['pages'] );
    }
  }

  /**
   * Technical details: what went wrong when there's a reason, each page and its URL, then
   * each load's status and which version of the page it got, or the browser's error when nothing came back,
   * and every response header.
   */
  public function test_technical_details() {
    $pages = array(
      array(
        'page'       => 'home',
        'url'        => 'https://example.com/',
        'signed_out' => array(
          'status'  => 200,
          'headers' => array( array( 'date', 'Mon, 16 Nov 2026 14:32:08 GMT' ), array( 'cache-control', 'public, max-age=0, must-revalidate' ) ),
          'marker'  => 'no',
        ),
        'signed_in'  => array(
          'status'       => 200,
          'headers'      => array( array( 'Set-Cookie', 'wordpress_test_cookie=value-secret; path=/' ), array( 'x-cache', 'BYPASS' ) ),
          'marker'       => 'yes',
          'from_browser' => true,
        ),
      ),
      array(
        'page'       => 'newest_post',
        'url'        => 'https://example.com/members-update/',
        'signed_out' => array(
          'status' => 0,
          'error'  => 'TypeError: Failed to fetch',
        ),
        'signed_in'  => array(
          'status'  => 404,
          'headers' => array( array( 'cf-cache-status', 'HIT' ) ),
          'marker'  => 'missing',
        ),
      ),
    );

    $result = Memberful_Wp_Cache_Check::decide( Memberful_Wp_Cache_Check::report_from_browser( null, null, null, wp_json_encode( $pages ) ) );

    $this->assertSame(
      "What went wrong: Your browser couldn't load the newest post\n" .
      "\n" .
      "Home page: https://example.com/\n" .
      "  Signed out: 200, got the signed-out version\n" .
      "    date: Mon, 16 Nov 2026 14:32:08 GMT\n" .
      "    cache-control: public, max-age=0, must-revalidate\n" .
      "  Signed in: 200, got the signed-in version, from your browser's cache\n" .
      "    set-cookie: wordpress_test_cookie\n" .
      "    x-cache: BYPASS\n" .
      "\n" .
      "Newest post: https://example.com/members-update/\n" .
      "  Signed out: no response (TypeError: Failed to fetch)\n" .
      "  Signed in: 404, no Memberful tag\n" .
      '    cf-cache-status: HIT',
      Memberful_Wp_Cache_Check::technical_details( $result )
    );
  }
}
