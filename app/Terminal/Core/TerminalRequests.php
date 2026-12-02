<?php

namespace App\Terminal\Core;

//security
defined('ABSPATH') or die('No script kiddies please!');

use WpOrg\Requests\Requests;

/**
 * Terminal Africa API request wrapper
 *
 * Every request to the Terminal Africa API goes through this class so it always carries
 * the `x-terminal-source` and `x-terminal-wp-version` headers, and so the plugin can react
 * when Terminal says this plugin version is out of date:
 *
 * - "Update soon": the response has an `X-Terminal-Plugin-Update-Required` header
 *   (and maybe `Sunset`). The request still works; we show a dismissible admin notice.
 * - "Blocked": HTTP 403 with `data.code = plugin_update_required`. We show a persistent
 *   admin notice with the API message. Callers fail the way they already do; nothing retries.
 *
 * @package App\Terminal\Core
 * @since 1.14.0
 */
class TerminalRequests
{
    /**
     * Option holding the last update status reported by the API
     * @var string
     */
    const STATUS_OPTION = 'terminal_africa_plugin_update_status';

    /**
     * User meta holding the minimum version whose "update soon" notice the user dismissed
     * @var string
     */
    const DISMISS_META = 'terminal_africa_dismissed_update_notice';

    /**
     * Error code the API sends when this plugin version is blocked
     * @var string
     */
    const BLOCKED_CODE = 'plugin_update_required';

    /**
     * The plugin version, exactly as in the plugin header's `Version:` line
     * @return string
     */
    public static function version()
    {
        return defined('TERMINAL_AFRICA_PLUGIN_VERSION') ? TERMINAL_AFRICA_PLUGIN_VERSION : '';
    }

    /**
     * Headers every Terminal Africa API request must carry
     * @return array
     */
    public static function headers()
    {
        return [
            'x-terminal-source' => 'wordpress',
            'x-terminal-wp-version' => self::version(),
        ];
    }

    /**
     * Merge the Terminal headers into a header list
     * @param array $headers
     * @return array
     */
    public static function with_headers($headers = [])
    {
        return array_merge((array) $headers, self::headers());
    }

    /**
     * GET request
     * @return \WpOrg\Requests\Response
     */
    public static function get($url, $headers = [], $options = [])
    {
        return self::request($url, $headers, null, Requests::GET, $options);
    }

    /**
     * POST request
     * @return \WpOrg\Requests\Response
     */
    public static function post($url, $headers = [], $data = [], $options = [])
    {
        return self::request($url, $headers, $data, Requests::POST, $options);
    }

    /**
     * PUT request
     * @return \WpOrg\Requests\Response
     */
    public static function put($url, $headers = [], $data = [], $options = [])
    {
        return self::request($url, $headers, $data, Requests::PUT, $options);
    }

    /**
     * PATCH request
     * @return \WpOrg\Requests\Response
     */
    public static function patch($url, $headers = [], $data = [], $options = [])
    {
        return self::request($url, $headers, $data, Requests::PATCH, $options);
    }

    /**
     * DELETE request
     * @return \WpOrg\Requests\Response
     */
    public static function delete($url, $headers = [], $options = [])
    {
        return self::request($url, $headers, null, Requests::DELETE, $options);
    }

    /**
     * Send a request with the Terminal headers and inspect the response
     * @return \WpOrg\Requests\Response
     */
    public static function request($url, $headers = [], $data = [], $type = Requests::GET, $options = [])
    {
        $response = Requests::request($url, self::with_headers($headers), $data, $type, $options);

        self::inspect(
            $response->status_code,
            isset($response->headers['x-terminal-plugin-update-required']) ? $response->headers['x-terminal-plugin-update-required'] : '',
            isset($response->headers['sunset']) ? $response->headers['sunset'] : '',
            $response->body
        );

        return $response;
    }

    /**
     * Add the Terminal headers to wp_remote_* arguments
     * @param array $args
     * @return array
     */
    public static function wp_args($args = [])
    {
        $args['headers'] = self::with_headers(isset($args['headers']) ? $args['headers'] : []);
        return $args;
    }

    /**
     * Inspect a wp_remote_* response
     * @param array|\WP_Error $response
     * @return void
     */
    public static function inspect_wp_response($response)
    {
        if (is_wp_error($response)) {
            return;
        }

        self::inspect(
            wp_remote_retrieve_response_code($response),
            wp_remote_retrieve_header($response, 'x-terminal-plugin-update-required'),
            wp_remote_retrieve_header($response, 'sunset'),
            wp_remote_retrieve_body($response)
        );
    }

    /**
     * Whether a response body is the "plugin update required" block
     * @param string|object $body raw JSON body or decoded body
     * @return bool
     */
    public static function is_blocked_body($body)
    {
        if (is_string($body)) {
            $body = json_decode($body);
        }

        return is_object($body)
            && isset($body->data)
            && is_object($body->data)
            && isset($body->data->code)
            && $body->data->code === self::BLOCKED_CODE;
    }

    /**
     * Whether a Requests response is the "plugin update required" block
     * @param \WpOrg\Requests\Response $response
     * @return bool
     */
    public static function is_blocked_response($response)
    {
        return is_object($response)
            && isset($response->status_code)
            && (int) $response->status_code === 403
            && self::is_blocked_body($response->body);
    }

    /**
     * Message shown to shoppers when the API refuses requests from this plugin version.
     * The raw API message is meant for the merchant, not the shopper.
     * @return string
     */
    public static function shopper_message()
    {
        return __('Shipping rates are not available right now. Please try again later or contact the store.', 'terminal-africa');
    }

    /**
     * Record what the API said about this plugin version
     * @param int $status_code
     * @param string $min_version value of X-Terminal-Plugin-Update-Required
     * @param string $sunset value of Sunset
     * @param string $body
     * @return void
     */
    public static function inspect($status_code, $min_version, $sunset, $body)
    {
        try {
            $status_code = (int) $status_code;

            //blocked
            if ($status_code === 403) {
                $decoded = json_decode((string) $body);
                if (self::is_blocked_body($decoded)) {
                    self::save_status([
                        'state' => 'blocked',
                        'min_version' => self::clean_version(isset($decoded->data->min_version) ? $decoded->data->min_version : ''),
                        'sunset' => '',
                        'message' => isset($decoded->message) ? sanitize_text_field($decoded->message) : '',
                    ]);
                }
                return;
            }

            //update soon
            if (!empty($min_version)) {
                self::save_status([
                    'state' => 'warning',
                    'min_version' => self::clean_version($min_version),
                    'sunset' => sanitize_text_field((string) $sunset),
                    'message' => '',
                ]);
                return;
            }

            //up to date: a successful response without the header
            if ($status_code >= 200 && $status_code < 300) {
                self::clear_status();
            }
        } catch (\Exception $e) {
            //never break a request because of this
            error_log('Terminal Africa: ' . $e->getMessage());
        }
    }

    /**
     * Current update status, or null if the plugin is up to date
     * @return array|null
     */
    public static function get_status()
    {
        $status = get_option(self::STATUS_OPTION);
        if (!is_array($status) || empty($status['state'])) {
            return null;
        }

        //the stored minimum is already met (e.g. the plugin was just updated)
        if (!empty($status['min_version']) && version_compare(self::version(), $status['min_version'], '>=')) {
            self::clear_status();
            return null;
        }

        return $status;
    }

    /**
     * Save the status only when it changed, to avoid a DB write on every request
     * @param array $status
     * @return void
     */
    protected static function save_status($status)
    {
        if (get_option(self::STATUS_OPTION) !== $status) {
            update_option(self::STATUS_OPTION, $status);
        }
    }

    /**
     * Clear the stored status
     * @return void
     */
    protected static function clear_status()
    {
        if (get_option(self::STATUS_OPTION) !== false) {
            delete_option(self::STATUS_OPTION);
        }
    }

    /**
     * Keep only a numeric version (MAJOR.MINOR[.PATCH])
     * @param string $version
     * @return string
     */
    protected static function clean_version($version)
    {
        $version = trim((string) $version);
        return preg_match('/^\d+\.\d+(\.\d+)?$/', $version) ? $version : '';
    }

    /**
     * Register the admin notice hooks
     * @return void
     */
    public static function register_hooks()
    {
        add_action('admin_notices', [self::class, 'admin_notice']);
        add_action('admin_init', [self::class, 'handle_dismiss']);
    }

    /**
     * Whether the current user should see the notice
     * @return bool
     */
    protected static function user_can_see_notice()
    {
        return current_user_can('manage_woocommerce') || current_user_can('manage_options');
    }

    /**
     * Show the update notice in WP admin (never on the storefront)
     * @return void
     */
    public static function admin_notice()
    {
        if (!self::user_can_see_notice()) {
            return;
        }

        $status = self::get_status();
        if (!$status) {
            return;
        }

        $update_link = '';
        if (current_user_can('update_plugins')) {
            $update_link = ' <a href="' . esc_url(admin_url('plugins.php?s=terminal-africa')) . '">' . esc_html__('Update now', 'terminal-africa') . '</a>';
        }

        if ($status['state'] === 'blocked') {
            $message = !empty($status['message'])
                ? $status['message']
                : __('Your Terminal Africa WordPress plugin is out of date. Update it to keep using Terminal Africa.', 'terminal-africa');

            echo '<div class="notice notice-error"><p><strong>Terminal Africa:</strong> ' . esc_html($message) . $update_link . '</p></div>';
            return;
        }

        //warning: dismissible per minimum version, so a new minimum shows again
        if (get_user_meta(get_current_user_id(), self::DISMISS_META, true) === self::dismiss_key($status)) {
            return;
        }

        if (!empty($status['min_version'])) {
            /* translators: %s: minimum plugin version */
            $message = sprintf(__('Please update the Terminal Africa plugin to version %s or newer.', 'terminal-africa'), $status['min_version']);
        } else {
            $message = __('Please update the Terminal Africa plugin to the latest version.', 'terminal-africa');
        }

        $sunset = !empty($status['sunset']) ? strtotime($status['sunset']) : false;
        if ($sunset) {
            /* translators: %s: date */
            $message .= ' ' . sprintf(__('Older versions may stop working from %s.', 'terminal-africa'), date_i18n(get_option('date_format'), $sunset));
        }

        $dismiss_url = wp_nonce_url(
            add_query_arg('terminal_africa_dismiss_update_notice', '1'),
            'terminal_africa_dismiss_update_notice'
        );

        echo '<div class="notice notice-warning"><p><strong>Terminal Africa:</strong> ' . esc_html($message) . $update_link
            . ' | <a href="' . esc_url($dismiss_url) . '">' . esc_html__('Dismiss', 'terminal-africa') . '</a></p></div>';
    }

    /**
     * Value stored when a user dismisses the "update soon" notice
     * @param array $status
     * @return string
     */
    protected static function dismiss_key($status)
    {
        return !empty($status['min_version']) ? $status['min_version'] : 'unknown';
    }

    /**
     * Dismiss the "update soon" notice for the current user
     * @return void
     */
    public static function handle_dismiss()
    {
        if (empty($_GET['terminal_africa_dismiss_update_notice'])) {
            return;
        }

        if (!self::user_can_see_notice() || !isset($_GET['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'terminal_africa_dismiss_update_notice')) {
            return;
        }

        $status = self::get_status();
        if ($status && $status['state'] === 'warning') {
            update_user_meta(get_current_user_id(), self::DISMISS_META, self::dismiss_key($status));
        }

        wp_safe_redirect(remove_query_arg(['terminal_africa_dismiss_update_notice', '_wpnonce']));
        exit;
    }
}
