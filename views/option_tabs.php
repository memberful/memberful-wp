<?php
$links = array(
  array(
    'id'    => 'settings',
    'title' => __('Memberful'),
    'url'   => memberful_wp_plugin_settings_url()
  ),
  array(
    'id'    => 'bulk_protect',
    'title' => __('Bulk restrict access tool'),
    'url'   => memberful_wp_plugin_bulk_protect_url()
  ),
  array(
    'id'    => 'global_marketing',
    'title' => __('Global Paywall'),
    'url'   => memberful_wp_plugin_global_marketing_url()
  ),
  array(
    'id'    => 'metering',
    'title' => __( 'Metering', 'memberful' ),
    'url'   => memberful_wp_plugin_metering_url()
  ),
  array(
    'id'    => 'ad_provider_settings',
    'title' => __('Hide ads'),
    'url'   => memberful_wp_plugin_ad_provider_settings_url()
  ),
  array(
    'id'    => 'advanced_settings',
    'title' => __('Advanced Role Mapping'),
    'url'   => memberful_wp_plugin_advanced_settings_url()
  ),
  array(
    'id'    => 'private_user_feed_settings',
    'title' => __('Private RSS Feeds'),
    'url'   => memberful_wp_plugin_private_user_feed_settings_url()
  ),
  array(
    'id'    => 'sign_in_test',
    'title' => __( 'Sign-in Test', 'memberful' ),
    'url'   => memberful_wp_plugin_sign_in_test_url(),
  ),
);
if ( is_plugin_active( 'bbpress/bbpress.php' ) ) {
  $links[] = array(
    'id'  => 'protect_bbpress',
    'title' => __('bbPress Forums'),
    'url'   => memberful_wp_plugin_protect_bbpress_url()
  );
}
?>
<h2 class="nav-tab-wrapper">
<?php foreach($links as $link): ?>
  <a href="<?php echo esc_url($link['url']); ?>" id="nav_tab_<?php echo esc_attr($link['id']); ?>" class="nav-tab <?php echo $link['id'] === $active ? esc_attr('nav-tab-active') : '' ?>"><?php echo esc_html($link['title']); ?></a>
<?php endforeach; ?>
</h2>
