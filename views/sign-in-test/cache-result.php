<?php
/**
 * The cache check's result, or its waiting or running state.
 *
 * @package Memberful
 *
 * @var array $result The cache check's result, or array( 'kind' => 'waiting' or 'running',
 *                    'pages' => the pages it loads ).
 */

$kind         = $result['kind'];
$check_status = Memberful_Wp_Cache_Check::status( $kind );
$notice_class = array(
  'waiting'        => '',
  'running'        => 'notice-info',
  'passed'         => 'notice-success',
  'failed'         => 'notice-error',
  'couldnt_finish' => '',
);
$cache_pages  = isset( $result['pages'] ) ? $result['pages'] : array();
$page_name    = empty( $result['page'] ) ? '' : Memberful_Wp_Cache_Check::page_name( $result['page'] );
$support_link = '<a href="mailto:info@memberful.com">Memberful support</a>';
$cookie_code  = '<code>' . esc_html( Memberful_Wp_Sign_In_Check::cookie_name_for_display( LOGGED_IN_COOKIE, '' ) ) . '</code>';
?>
<div class="<?php echo esc_attr( trim( 'notice inline memberful-sign-in-result memberful-cache-result ' . $notice_class[ $check_status ] ) ); ?>">
  <p class="memberful-sign-in-result__heading">
    <strong>Cache check</strong>
    <span class="memberful-sign-in-result__status memberful-sign-in-result__status--<?php echo esc_attr( $check_status ); ?>"><?php echo esc_html( Memberful_Wp_Cache_Check::status_label( $check_status ) ); ?></span>
  </p>

  <?php if ( 'waiting' === $kind ) : ?>
    <p>Starts when the sign-in check finishes.</p>

  <?php elseif ( 'running' === $kind ) : ?>
    <p>Your browser is loading your <?php echo esc_html( Memberful_Wp_Cache_Check::page_names( $cache_pages ) ); ?>, signed out and then signed in.</p>

  <?php elseif ( 'passed' === $kind ) : ?>
    <p>Signed in, you got the signed-in version of your <?php echo esc_html( Memberful_Wp_Cache_Check::page_names( $cache_pages ) ); ?>. Signed out, you got the signed-out version.</p>

  <?php elseif ( 'failed' === $kind || 'failed_leak' === $kind ) : ?>
    <?php if ( 'failed' === $kind ) : ?>
      <p>Members see signed-out pages after they sign in. You're signed in, but for your <?php echo esc_html( $page_name ); ?> the cache sent you the copy it saved for signed-out visitors.</p>
    <?php else : ?>
      <p>Signed-out visitors can see pages saved for signed-in visitors. Signed out, you got a signed-in copy of your <?php echo esc_html( $page_name ); ?>, which can show members-only content or a signed-in visitor's name.</p>
    <?php endif; ?>
    <p>Ask your hosting service to bypass the cache for any request with a cookie whose name starts with <?php echo $cookie_code; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above. ?>.</p>
    <p>If your hosting service can't help, contact <?php echo $support_link; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup. ?> and include the technical details below.</p>

  <?php elseif ( 'failed_browser' === $kind ) : ?>
    <p>Members may keep seeing signed-out pages after they sign in. Browsers can keep a copy of the signed-out version of your <?php echo esc_html( $page_name ); ?>, so a member who saw it signed out gets that copy again after signing in, until it expires or they refresh.</p>
    <p class="description"><?php echo Memberful_Wp_Cache_Check::signed_in_load_from_browser( $result ) ? "When the test loaded this page signed in, your browser used a saved copy, so the test couldn't check your hosting service's cache for it. " : ''; ?>After this is fixed, clear your browser's cache, then run the test again.</p>
    <p>Ask your hosting service to set the <code>Cache-Control</code> header on your pages so browsers check with the server before reusing a saved page.</p>
    <p>If your hosting service can't help, contact <?php echo $support_link; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup. ?> and include the technical details below.</p>

  <?php elseif ( 'couldnt_finish' === $kind ) : ?>
    <p>The test can't tell which copy of your <?php echo esc_html( $page_name ); ?> you got. The page came back without the tag the Memberful plugin adds to every page, so the cache may be serving a copy saved before this version of the plugin was installed.</p>
    <p><strong>What to do</strong></p>
    <ol>
      <li>Clear your site's cache and your browser's cache.</li>
      <li>Run the test again.</li>
    </ol>
    <p>If the test still can't finish, contact <?php echo $support_link; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup. ?> and include the technical details below.</p>

  <?php elseif ( 'couldnt_finish_address' === $kind ) : ?>
    <p>You're in wp-admin on <?php echo esc_html( $result['admin_origin'] ); ?>, and your site's pages are on <?php echo esc_html( $result['pages_origin'] ); ?>. Your browser can't load pages across addresses, so the cache check didn't run. If wp-admin also opens on <?php echo esc_html( $result['pages_origin'] ); ?>, run the test from there.</p>

  <?php elseif ( 'couldnt_finish_cookie' === $kind ) : ?>
    <p>Your browser is signed in to wp-admin but not to your site's pages, so the test can't load them signed in and the cache check didn't run. Sign out of WordPress, sign in again, then run the test again. If it keeps happening, contact <?php echo $support_link; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup. ?>.</p>

  <?php elseif ( 'couldnt_finish_browser' === $kind ) : ?>
    <p>Your browser used its saved copy of your <?php echo esc_html( $page_name ); ?>, so the test can't tell which version your site would send. Run the test again in another browser.</p>
    <p>If the test still can't finish, contact <?php echo $support_link; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup. ?> and include the technical details below.</p>

  <?php else : ?>
    <p>The cache check couldn't finish, so your site's cache wasn't tested. Run the test again. If it keeps happening, contact <?php echo $support_link; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup. ?> and include the technical details below.</p>
  <?php endif; ?>

  <?php if ( Memberful_Wp_Cache_Check::has_technical_details( $kind ) ) : ?>
    <details class="memberful-sign-in-result__details">
      <summary>Technical details</summary>
      <pre><?php echo esc_html( Memberful_Wp_Cache_Check::technical_details( $result ) ); ?></pre>
    </details>
  <?php endif; ?>
</div>
