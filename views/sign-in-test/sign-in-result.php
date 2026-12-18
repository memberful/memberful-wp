<?php
/**
 * The sign-in check's result, or its running state.
 *
 * @package Memberful
 *
 * @var array $result The sign-in check's result, or array( 'kind' => 'running' ).
 */

$kind          = $result['kind'];
$check_status  = Memberful_Wp_Sign_In_Check::status( $kind );
$notice_class  = array(
  'running'        => 'notice-info',
  'passed'         => 'notice-success',
  'failed'         => 'notice-error',
  'couldnt_finish' => '',
);
$answer        = isset( $result['answer'] ) ? $result['answer'] : null;
$record        = isset( $result['record'] ) ? $result['record'] : array();
$support_link  = '<a href="mailto:info@memberful.com">Memberful support</a>';
$endpoint_code = '<code>memberful_endpoint</code>';

$removed_list = function ( $names ) {
  if ( empty( $names ) ) {
    return 'None';
  }

  $codes = array();

  foreach ( $names as $name ) {
    $codes[] = '<code>' . esc_html( Memberful_Wp_Sign_In_Check::cookie_name_for_display( $name, '' ) ) . '</code>';
  }

  return implode( ', ', $codes );
};
?>
<div class="<?php echo esc_attr( trim( 'notice inline memberful-sign-in-result ' . $notice_class[ $check_status ] ) ); ?>">
  <p class="memberful-sign-in-result__heading">
    <strong>Sign-in check</strong>
    <span class="memberful-sign-in-result__status memberful-sign-in-result__status--<?php echo esc_attr( $check_status ); ?>"><?php echo esc_html( Memberful_Wp_Sign_In_Check::status_label( $check_status ) ); ?></span>
  </p>

  <?php if ( 'running' === $kind ) : ?>
    <p>Memberful is signing in the test user on your site.</p>

  <?php elseif ( 'passed' === $kind ) : ?>
    <p>Memberful signed in the test user, and every cookie a sign-in needs got through in both directions.</p>

  <?php elseif ( in_array( $kind, array( 'host_removes_cookies', 'host_removes_request', 'host_removes_both' ), true ) ) : ?>
    <?php if ( 'host_removes_request' === $kind ) : ?>
      <p>Members whose email matches an existing WordPress account get an error when they sign in. Your hosting service removes cookies on your site's sign-in URLs before WordPress can read them.</p>
    <?php else : ?>
      <p>Members can't sign in. Your hosting service, or a plugin on your site, removes cookies on your site's sign-in URLs.</p>
    <?php endif; ?>
    <table class="memberful-sign-in-result__removed">
      <tr>
        <th scope="row">Removed from the response</th>
        <td><?php echo $removed_list( $result['removed_from_response'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each name is escaped. ?></td>
      </tr>
      <tr>
        <th scope="row">Removed from the request</th>
        <td><?php echo $removed_list( $result['removed_from_request'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each name is escaped. ?></td>
      </tr>
    </table>
    <p>Ask your hosting service to let all cookies through, in both directions, on URLs that contain <?php echo $endpoint_code; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup. ?>.</p>
    <p>If your hosting service can't help, contact <?php echo $support_link; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup. ?> and include the technical details below.</p>

  <?php elseif ( 'rejected_by_site' === $kind || 'rejected_by_site_no_reason' === $kind ) : ?>
    <?php if ( empty( $record['cookies_set'] ) ) : ?>
      <p>Members can't sign in. Something on your site stopped the sign-in, so WordPress set no sign-in cookies. This is usually a plugin that adds a captcha, such as Cloudflare Turnstile, to WordPress sign-ins.</p>
    <?php else : ?>
      <p>Members may not be able to sign in. Something on your site ended the sign-in after WordPress set its sign-in cookies, so the sign-in didn't finish.</p>
    <?php endif; ?>
    <?php if ( 'rejected_by_site' === $kind ) : ?>
      <?php $reason = '' !== (string) $record['error_message'] ? $record['error_message'] : $record['error_code']; ?>
      <p>WordPress gave this reason: <?php echo esc_html( $reason ); ?></p>
    <?php else : ?>
      <p>Whatever stopped it gave no reason.</p>
    <?php endif; ?>
    <p class="description">Because the sign-in was stopped, the test couldn't check whether your hosting service lets sign-in cookies through.</p>
    <p><strong>What to do</strong></p>
    <ol>
      <?php if ( 'rejected_by_site' === $kind ) : ?>
        <li>Find the plugin that adds a captcha or another check to WordPress sign-ins. The reason above often names it.</li>
      <?php else : ?>
        <li>Find the plugin that adds a captcha or another check to WordPress sign-ins.</li>
      <?php endif; ?>
      <li>Set it to check only the WordPress login form, or deactivate it.</li>
      <li>Run the test again.</li>
    </ol>
    <p>If you can't find the cause, contact <?php echo $support_link; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup. ?> and include the technical details below.</p>

  <?php elseif ( 'couldnt_finish' === $kind ) : ?>
    <?php
    $response_status = null === $answer['response'] ? '' : $answer['response']['status'];
    $challenge       = Memberful_Wp_Sign_In_Check::is_challenge( $answer ) ? ' with a challenge page' : '';
    ?>
    <p>Memberful's request didn't reach the Memberful plugin on your site, so the sign-in check couldn't run. It got a <?php echo esc_html( $response_status ); ?> response<?php echo esc_html( $challenge ); ?>. This doesn't mean members can't sign in. To run this check, your site has to let requests from Memberful through to URLs that contain <?php echo $endpoint_code; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup. ?>.</p>

  <?php elseif ( 'couldnt_finish_redirect' === $kind ) : ?>
    <?php list( $redirect_from, $redirect_to ) = Memberful_Wp_Sign_In_Check::redirect_addresses( $answer ); ?>
    <p>Your site redirected Memberful's request from <?php echo esc_html( $redirect_from ); ?> to <?php echo esc_html( $redirect_to ); ?>, so the sign-in check couldn't run. Members may still be able to sign in, because their browsers follow the redirect, but the test couldn't confirm it.</p>
    <p>The address Memberful has for your site is out of date. To fix it, reconnect the plugin on the Memberful tab, then run the test again.</p>

  <?php elseif ( 'cant_run_rate_limited' === $kind ) : ?>
    <?php $wait = null === $answer['retry_after'] ? 30 : max( 1, $answer['retry_after'] ); ?>
    <p>You ran this test a moment ago, so Memberful didn't run it again and your site wasn't tested. Wait <?php echo esc_html( 1 === $wait ? '1 second' : $wait . ' seconds' ); ?>, then run the test again.</p>

  <?php elseif ( 'cant_run_not_connected' === $kind ) : ?>
    <p>This site isn't connected to Memberful correctly, so Memberful refused to run the test and your site wasn't tested. Reconnect the plugin on the Memberful tab, then run the test again.</p>

  <?php elseif ( 'cant_run_unreachable' === $kind ) : ?>
    <?php
    $home        = wp_parse_url( home_url() );
    $site_origin = $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
    ?>
    <p>Memberful couldn't connect to <?php echo esc_html( $site_origin ); ?>, so your site wasn't tested. The site has to be reachable from the internet. A site on your own computer, or one behind a password or a private network, can't be tested.</p>

  <?php elseif ( 'cant_run_slow' === $kind ) : ?>
    <p>Your site took more than 15 seconds to answer Memberful, so the check stopped and your site wasn't tested. Run the test again. If it keeps happening, your site may be too slow for members to sign in reliably.</p>

  <?php elseif ( 'cant_run_no_answer' === $kind ) : ?>
    <p>Your browser couldn't reach Memberful, so the check didn't run and your site wasn't tested. Run the test again. If it keeps happening, contact <?php echo $support_link; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup. ?> and include the technical details below.</p>

  <?php else : ?>
    <p>The sign-in check couldn't run, so your site wasn't tested. Run the test again in a few minutes. If it keeps happening, contact <?php echo $support_link; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup. ?> and include the technical details below.</p>
  <?php endif; ?>

  <?php if ( Memberful_Wp_Sign_In_Check::has_technical_details( $kind ) ) : ?>
    <details class="memberful-sign-in-result__details">
      <summary>Technical details</summary>
      <pre><?php echo esc_html( Memberful_Wp_Sign_In_Check::technical_details( $result ) ); ?></pre>
    </details>
  <?php endif; ?>
</div>
