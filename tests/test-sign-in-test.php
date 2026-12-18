<?php
/**
 * Tests for starting a Sign-in Test run and keeping its test user.
 *
 * @package Memberful
 */

/**
 * Class Tests_Sign_In_Test
 */
class Tests_Sign_In_Test extends WP_UnitTestCase {

  const CLIENT_ID     = 'client-id';
  const CLIENT_SECRET = 'client-secret';

  /**
   * Connect the site.
   */
  public function set_up() {
    parent::set_up();

    update_option( 'memberful_client_id', self::CLIENT_ID );
    update_option( 'memberful_client_secret', self::CLIENT_SECRET );
  }

  /**
   * A test code is the prefix and 32 lowercase hex characters, and never repeats.
   */
  public function test_generates_a_test_code_with_the_prefix_and_32_hex_characters() {
    $test_code = Memberful_Wp_Sign_In_Test::generate_test_code();

    $this->assertMatchesRegularExpression( '/\Amemberful-sign-in-test-[0-9a-f]{32}\z/', $test_code );
    $this->assertNotSame( $test_code, Memberful_Wp_Sign_In_Test::generate_test_code() );
  }

  /**
   * Only codes with the prefix are test codes.
   */
  public function test_recognizes_test_codes_by_their_prefix() {
    $this->assertTrue( Memberful_Wp_Sign_In_Test::is_test_code( 'memberful-sign-in-test-0123456789abcdef0123456789abcdef' ) );
    $this->assertTrue( Memberful_Wp_Sign_In_Test::is_test_code( 'memberful-sign-in-test-' ) );
    $this->assertFalse( Memberful_Wp_Sign_In_Test::is_test_code( 'Ab3dEf6hJk9mNp2qRs5tUv8w' ) );
    $this->assertFalse( Memberful_Wp_Sign_In_Test::is_test_code( 'x-memberful-sign-in-test-0123' ) );
    $this->assertFalse( Memberful_Wp_Sign_In_Test::is_test_code( array( 'memberful-sign-in-test-0123' ) ) );
    $this->assertFalse( Memberful_Wp_Sign_In_Test::is_test_code( null ) );
  }

  /**
   * The signature is a hex HMAC-SHA256 of "client_id|test_code" keyed with the client secret.
   */
  public function test_signs_the_client_id_and_test_code_with_the_client_secret() {
    $test_code = 'memberful-sign-in-test-0123456789abcdef0123456789abcdef';

    $this->assertSame(
      hash_hmac( 'sha256', 'client-id|' . $test_code, 'client-secret' ),
      Memberful_Wp_Sign_In_Test::signature( self::CLIENT_ID, $test_code )
    );
  }

  /**
   * Starting a run returns what the browser sends to Memberful, and where.
   */
  public function test_start_run_returns_what_the_browser_sends_to_memberful() {
    $start = Memberful_Wp_Sign_In_Test::start_run();

    $this->assertSame( self::CLIENT_ID, $start['client_id'] );
    $this->assertTrue( Memberful_Wp_Sign_In_Test::is_test_code( $start['test_code'] ) );
    $this->assertSame( Memberful_Wp_Sign_In_Test::signature( self::CLIENT_ID, $start['test_code'] ), $start['signature'] );
    $this->assertSame( MEMBERFUL_APPS_HOST . '/wordpress/sign_in_test', $start['endpoint'] );
  }

  /**
   * The run keeps a hash of the test code, never the code, in an option that isn't autoloaded.
   */
  public function test_start_run_saves_a_run_with_the_test_code_hash() {
    $start = Memberful_Wp_Sign_In_Test::start_run();
    $run   = Memberful_Wp_Sign_In_Test::run();

    $this->assertSame( hash( 'sha256', $start['test_code'] ), $run['test_code_hash'] );
    $this->assertEqualsWithDelta( time(), $run['started_at'], 5 );
    $this->assertFalse( $run['used'] );
    $this->assertSame( array(), $run['record'] );
    $this->assertSame( array(), $run['denials'] );
    $this->assertNull( $run['sign_in_verdict'] );
    $this->assertStringNotContainsString( $start['test_code'], maybe_serialize( $run ) );
    $this->assertFalse( wp_load_alloptions()[ Memberful_Wp_Sign_In_Test::RUN_OPTION ] ?? false );
  }

  /**
   * The first run adds a test user with no role at a reserved address.
   */
  public function test_start_run_creates_the_test_user() {
    Memberful_Wp_Sign_In_Test::start_run();

    $user = Memberful_Wp_Sign_In_Test::test_user();

    $this->assertInstanceOf( WP_User::class, $user );
    $this->assertSame( 'memberful-sign-in-test', $user->user_login );
    $this->assertSame( 'Memberful sign-in test', $user->display_name );
    $this->assertSame( 'memberful-sign-in-test@sign-in-test.invalid', $user->user_email );
    $this->assertSame( array(), $user->roles );
    $this->assertNull( Memberful_User_Mapping_Repository::find_by_wp_user_id( $user->ID ) );
    $this->assertFalse( wp_load_alloptions()[ Memberful_Wp_Sign_In_Test::USER_ID_OPTION ] ?? false );
  }

  /**
   * Later runs reuse the same test user.
   */
  public function test_reuses_the_test_user() {
    $user_id = Memberful_Wp_Sign_In_Test::ensure_test_user();

    $this->assertSame( $user_id, Memberful_Wp_Sign_In_Test::ensure_test_user() );
    $this->assertFalse( username_exists( 'memberful-sign-in-test-2' ) );
  }

  /**
   * When the test user was deleted, the next run adds it again.
   */
  public function test_recreates_the_test_user_after_it_was_deleted() {
    require_once ABSPATH . 'wp-admin/includes/user.php';

    $user_id = Memberful_Wp_Sign_In_Test::ensure_test_user();
    self::delete_user( $user_id );

    $new_user_id = Memberful_Wp_Sign_In_Test::ensure_test_user();

    $this->assertNotSame( $user_id, $new_user_id );
    $this->assertSame( 'memberful-sign-in-test', get_user_by( 'id', $new_user_id )->user_login );
    $this->assertSame( $new_user_id, (int) get_option( Memberful_Wp_Sign_In_Test::USER_ID_OPTION ) );
  }

  /**
   * A user someone else made with the username is never used: the test picks another.
   */
  public function test_picks_another_username_when_the_username_is_taken() {
    $someone_else = self::factory()->user->create( array( 'user_login' => 'memberful-sign-in-test' ) );
    self::factory()->user->create( array( 'user_login' => 'memberful-sign-in-test-2' ) );

    $user_id = Memberful_Wp_Sign_In_Test::ensure_test_user();
    $user    = get_user_by( 'id', $user_id );

    $this->assertNotSame( $someone_else, $user_id );
    $this->assertSame( 'memberful-sign-in-test-3', $user->user_login );
    $this->assertSame( 'memberful-sign-in-test-3@sign-in-test.invalid', $user->user_email );
    $this->assertSame( $user_id, Memberful_Wp_Sign_In_Test::ensure_test_user() );
  }
}
