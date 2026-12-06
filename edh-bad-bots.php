<?php
/**
 * Plugin Name: EDH Bad Bots
 * Plugin URI: https://github.com/EncodeDotHost/edh-bad-bots
 * Description: This plugin is used to block bots that don't honor the robots.txt file from the site.
 * Version: 1.7.5
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Tested up to: 7.0
 * Author: EncodeDotHost
 * Author URI: https://encode.host
 * Contributor: EncodeDotHost, nbwpuk
 * License: GPL v2 or later
 * Text Domain: edh-bad-bots
 *
 * @package edh-bad-bots
 * @author EncodeDotHost
 * @contributor nbwpuk
 * @version 1.7.5
 * @link https://github.com/EncodeDotHost/edh-bad-bots
 * @license GPL v3 or later
 */
declare(strict_types=1);

if(!defined('ABSPATH')) exit;

/**
 * Define plugin constants.
 * This helps in making paths and URLs consistent and easily manageable.
 */
define( 'EDHBB_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'EDHBB_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'EDHBB_VERSION', '1.7.5' );

/**
 * Include core plugin files.
 * These files contain the main logic and classes for the plugin.
 * Ensure the order of inclusion if there are dependencies (e.g., database before blocker).
 */
require_once EDHBB_PLUGIN_DIR . 'includes/class-edhbb-database.php';
require_once EDHBB_PLUGIN_DIR . 'includes/class-edhbb-dnslookup.php';
require_once EDHBB_PLUGIN_DIR . 'includes/class-edhbb-blocker.php';
require_once EDHBB_PLUGIN_DIR . 'includes/class-edhbb-admin.php';

/**
 * Register plugin activation and deactivation hooks.
 * These functions are called when the plugin is activated or deactivated.
 */
register_activation_hook( __FILE__, 'edhbb_activate_plugin' );
register_deactivation_hook( __FILE__, 'edhbb_deactivate_plugin' );

/**
 * Register the cron action handlers.
 */
add_action( 'edhbb_update_hostnames_cron', 'edhbb_update_missing_hostnames' );
add_action( 'edhbb_check_robots_txt_cron', 'edhbb_check_robots_txt' );

/**
 * Activation callback function.
 * Creates database tables and schedules the hostname resolution cron job.
 */
function edhbb_activate_plugin() {
    $edh_database = new EDHBB_Database();
    $edh_database->create_tables();

    // Schedule the hourly hostname resolution cron job once on activation.
    if ( ! wp_next_scheduled( 'edhbb_update_hostnames_cron' ) ) {
        wp_schedule_event( time(), 'hourly', 'edhbb_update_hostnames_cron' );
    }

    // Schedule the daily robots.txt validation cron job once on activation.
    if ( ! wp_next_scheduled( 'edhbb_check_robots_txt_cron' ) ) {
        wp_schedule_event( time(), 'daily', 'edhbb_check_robots_txt_cron' );
    }
}

/**
 * Deactivation callback function.
 * Clears the cron job and removes .htaccess rules to leave the site clean.
 */
function edhbb_deactivate_plugin() {
    wp_clear_scheduled_hook( 'edhbb_update_hostnames_cron' );
    wp_clear_scheduled_hook( 'edhbb_check_robots_txt_cron' );
    delete_option( 'edhbb_robots_txt_warning' );

    // Remove .htaccess block rules on deactivation, as advertised in the readme.
    $edh_database = new EDHBB_Database();
    $edh_database->remove_htaccess_block_rules( true );
}

/**
 * Initialize all core plugin classes.
 * This function ensures that all parts of the plugin are loaded and ready to go.
 */
function edhbb_init_plugin() {
    $edh_database = new EDHBB_Database();
    $edh_blocker = new EDHBB_Blocker( $edh_database ); // Pass database instance to blocker

    // Only load the admin class when inside the dashboard or handling admin-post/ajax
    // requests — saves memory on every regular frontend page load.
    if ( is_admin() ) {
        $edh_admin = new EDHBB_Admin( $edh_database );
    }
}
add_action( 'plugins_loaded', 'edhbb_init_plugin' );

/**
 * Run database migrations on every page load after a plugin update.
 * The activation hook does not fire on automatic updates, so this version-based
 * check ensures migrations (e.g. new columns) are applied regardless of how the
 * plugin was updated.
 */
function edhbb_check_db_version() {
    $current_db_version = get_option( 'edhbb_db_version', '1.0.0' );
    if ( version_compare( $current_db_version, EDHBB_VERSION, '<' ) ) {
        $edh_database = new EDHBB_Database();
        $edh_database->create_tables(); // Runs dbDelta and migration logic
        update_option( 'edhbb_db_version', EDHBB_VERSION );
    }
}
add_action( 'plugins_loaded', 'edhbb_check_db_version' );

/**
 * Background cron function to update missing hostnames.
 * This runs periodically to resolve hostnames for blocked IPs that don't have them.
 */
function edhbb_update_missing_hostnames() {
    $edh_database = new EDHBB_Database();

    // Get IPs without hostnames (limit to 5 per run to avoid timeouts)
    $ips_without_hostnames = $edh_database->get_blocked_ips_without_hostnames( 25 );

    if ( empty( $ips_without_hostnames ) ) {
        return; // Nothing to do
    }

    foreach ( $ips_without_hostnames as $ip_address ) {
        $hostname = EDHBB_DNSLookup::get_hostname_for_blocked_ip( $ip_address );

        // FCrDNS verification in the background: if the resolved hostname belongs to a
        // verified legitimate crawler, automatically remove it from the blocklist and
        // whitelist it so it is never blocked again. This avoids synchronous DNS on
        // frontend trap hits while still protecting legitimate crawlers.
        if ( EDHBB_Blocker::is_verified_legitimate_crawler( $ip_address, $hostname ) ) {
            $edh_database->remove_blocked_bot( $ip_address );
            $edh_database->add_whitelisted_ip( $ip_address );
            if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Only logs when WP_DEBUG_LOG is enabled
                error_log( '[EDH Bad Bots] Auto-whitelisted verified crawler: ' . $ip_address . ' (' . $hostname . ')' );
            }
            usleep( 100000 ); // 100ms delay
            continue;
        }

        // Update the database with the resolved hostname
        $edh_database->update_blocked_bot_hostname( $ip_address, $hostname );

        if ( ! empty( $hostname ) && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Only logs when WP_DEBUG_LOG is enabled
            error_log( '[EDH Bad Bots] Background hostname resolution: ' . $ip_address . ' -> ' . $hostname );
        }

        usleep( 100000 ); // 100ms delay
    }
}

/**
 * Daily cron: check that the trap URL Disallow exists in a physical robots.txt file.
 * If WordPress is serving robots.txt dynamically (no physical file), our filter always
 * adds the Disallow, so no check is needed. Only a physical file can omit it.
 */
function edhbb_check_robots_txt() {
    // Only relevant when the site is publicly indexed.
    if ( '1' !== get_option( 'blog_public' ) ) {
        delete_option( 'edhbb_robots_txt_warning' );
        return;
    }

    $robots_path = ABSPATH . 'robots.txt';

    // No physical file — WordPress generates robots.txt via our filter. Always safe.
    if ( ! file_exists( $robots_path ) ) {
        delete_option( 'edhbb_robots_txt_warning' );
        return;
    }

    $site_url_parts = wp_parse_url( site_url() );
    $hash = wp_hash( 'site-' . $site_url_parts['host'] . '-disallow-rule-' . $site_url_parts['scheme'] );

    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
    $content = @file_get_contents( $robots_path );

    if ( false !== $content && strpos( $content, $hash ) !== false ) {
        delete_option( 'edhbb_robots_txt_warning' );
    } else {
        update_option( 'edhbb_robots_txt_warning', '1', false );
    }
}

/**
 * Add Disallow for site hash url to robots.txt.
 * This filter modifies the content of the site's robots.txt file.
 */
add_filter( 'robots_txt', function( $output, $public ) {
    /**
     * If "Search engine visibility" is disabled,
     * strongly tell all robots to go away.
     */
    if ( '0' == $public ) {

        $output = "User-agent: *\nDisallow: /\nDisallow: /*\nDisallow: /*?\n";

    } else {

        /**
         * Get site url and create a unique hash per domain to disallow access to the site.
         */
        $site_url = wp_parse_url( site_url() );
        $hash = wp_hash( 'site-' . $site_url[ 'host' ] . '-disallow-rule-' . $site_url[ 'scheme' ]);

        $path     = ( ! empty( $site_url[ 'path' ] ) ) ? $site_url[ 'path' ] : '';

        /**
         * Add new disallow.
         */
        $output = edhbb_add_trap_rule_to_robots_txt( (string) $output, "Disallow: $path/{$hash}/" );

    }

    return $output;

}, 99, 2 ); // Priority 99, Number of Arguments 2.

/**
 * Adds the trap Disallow rule to robots.txt content.
 *
 * The rule goes into the first existing "User-agent: *" group, directly after its
 * User-agent lines. A second "*" group is not safe: a parser that uses only the first
 * matching group, or that uses blank lines to divide records, does not apply it.
 * If no "*" group exists, a new group is added after a blank line.
 *
 * @param string $output    The existing robots.txt content.
 * @param string $rule_line The full Disallow line for the trap URL.
 * @return string The robots.txt content with the trap rule.
 */
function edhbb_add_trap_rule_to_robots_txt( string $output, string $rule_line ): string {
    $lines      = preg_split( '/\r\n|\r|\n/', $output );
    $line_count = count( $lines );

    for ( $i = 0; $i < $line_count; $i++ ) {
        if ( ! preg_match( '/^\s*user-agent\s*:\s*\*\s*(#.*)?$/i', $lines[ $i ] ) ) {
            continue;
        }

        // Go to the last line of this run of User-agent lines.
        while ( $i + 1 < $line_count && preg_match( '/^\s*user-agent\s*:/i', $lines[ $i + 1 ] ) ) {
            $i++;
        }

        array_splice( $lines, $i + 1, 0, array( $rule_line ) );

        return rtrim( implode( "\n", $lines ) ) . "\n";
    }

    // No "User-agent: *" group exists. Add one, with a blank line before it.
    $output = rtrim( $output );
    if ( '' !== $output ) {
        $output .= "\n\n";
    }

    return $output . "User-agent: *\n" . $rule_line . "\n";
}

/**
 * Add a hidden nofollow link to the site's footer.
 * This link serves as a trap for bad bots that ignore robots.txt.
 * Bots hitting this URL will be identified and potentially blocked.
 */
add_action( 'wp_footer', function() {
    // Check if the site is publicly visible for search engines
    if ( '1' == get_option( 'blog_public' ) ) {
        $site_url = wp_parse_url( site_url() );
        $hash = wp_hash( 'site-' . $site_url[ 'host' ] . '-disallow-rule-' . $site_url[ 'scheme' ]);
        $path = ( ! empty( $site_url[ 'path' ] ) ) ? $site_url[ 'path' ] : '';
        $trap_url = esc_url( home_url( $path . '/' . $hash . '/' ) );

        // Output a visually hidden link with nofollow to act as a bot trap.
        // The link is styled to be invisible to human users but still present in the DOM for bots.
        echo '<div style="position: absolute; left: -9999px; overflow: hidden; height: 1px;">';
        echo '<a href="' . esc_url( $trap_url ) . '" rel="nofollow" tabindex="-1" aria-hidden="true">Sssshhh, secret bot trap!</a>';
        echo '</div>';
    }
});


/**
 * Add a "Settings" link to the plugin action links on the plugins page.
 *
 * @param array $links Array of action links.
 * @return array Modified array of action links.
 */
function edhbb_add_plugin_action_links( $links ) {
    $settings_link = '<a href="' . esc_url( admin_url( 'tools.php?page=edh-bad-bots-settings' ) ) . '">' . __( 'Settings', 'edh-bad-bots' ) . '</a>';
    array_unshift( $links, $settings_link ); // Add the link to the beginning of the array.
    return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'edhbb_add_plugin_action_links' );
