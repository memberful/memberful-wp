<?php
/**
 * The Sign-in Test page.
 *
 * @package Memberful
 *
 * @var string $test_username The test user's username.
 * @var array  $cache_pages   The pages the cache check loads, see Memberful_Wp_Cache_Check::pages().
 */

?>
<div class="wrap">
  <?php memberful_wp_render( 'option_tabs', array( 'active' => 'sign_in_test' ) ); ?>
  <div class="postbox memberful-postbox memberful-sign-in-test">
    <h2>Sign-in test</h2>
    <p>Some hosting services and plugins stop members from signing in to WordPress, or keep showing them pages saved for signed-out visitors. This test checks for both. If it finds a problem, it tells you how to fix it.</p>
    <div class="notice notice-info inline">
      <p>The test signs in a test user named <code><?php echo esc_html( $test_username ); ?></code>, which it adds to your site with no role. Security plugins may log these test sign-ins.</p>
    </div>
    <p><button type="button" id="memberful-sign-in-test-run" class="button button-primary">Run test</button></p>
    <div id="memberful-sign-in-test-error" class="notice notice-error inline" hidden><p></p></div>
    <div id="memberful-sign-in-test-results" class="memberful-sign-in-test__results" hidden>
      <h3>Results</h3>
      <div id="memberful-sign-in-test-sign-in"></div>
      <div id="memberful-sign-in-test-cache"></div>
    </div>
    <template id="memberful-sign-in-test-running">
      <?php echo Memberful_Wp_Sign_In_Test_Admin::render_sign_in_result( array( 'kind' => 'running' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The partial escapes its output. ?>
    </template>
    <template id="memberful-sign-in-test-cache-waiting">
      <?php echo Memberful_Wp_Sign_In_Test_Admin::render_cache_result( array( 'kind' => 'waiting' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The partial escapes its output. ?>
    </template>
    <template id="memberful-sign-in-test-cache-running">
      <?php
      $cache_running = array(
        'kind'  => 'running',
        'pages' => $cache_pages,
      );
      echo Memberful_Wp_Sign_In_Test_Admin::render_cache_result( $cache_running ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The partial escapes its output.
      ?>
    </template>
  </div>
</div>
