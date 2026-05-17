<?php

/**
 * REX Integration Loader
 * 
 * Main loader file for REX Software CRM integration
 * 
 * @package BestLifeAgency
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

// Load REX integration classes
require_once __DIR__ . '/class-rex-auth.php';
require_once __DIR__ . '/class-rex-sync.php';
require_once __DIR__ . '/class-rex-webhook.php';
require_once __DIR__ . '/class-rex-leads.php';
require_once __DIR__ . '/class-rex-admin.php';

/**
 * Initialize REX Integration
 */
class Rex_Integration
{

    /**
     * Singleton instance
     */
    private static $instance = null;

    /**
     * Sync handler
     */
    public $sync;

    /**
     * Webhook handler
     */
    public $webhook;

    /**
     * Leads handler
     */
    public $leads;

    /**
     * Auth handler
     */
    public $auth;

    /**
     * Admin handler
     */
    public $admin;

    /**
     * Get singleton instance
     */
    public static function get_instance()
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor
     */
    private function __construct()
    {
        // Initialize handlers
        $this->auth = new Rex_Auth();
        $this->sync = new Rex_Sync();
        $this->webhook = new Rex_Webhook();
        $this->leads = new Rex_Leads();
        $this->admin = new Rex_Admin($this->sync);

        // Set up cron jobs for periodic sync
        add_action('rex_sync_cron', array($this, 'run_scheduled_sync'));

        // Set up manual background sync hook
        add_action('rex_manual_sync_background', array($this, 'run_background_sync'));

        // Schedule cron if not already scheduled
        if (!wp_next_scheduled('rex_sync_cron')) {
            wp_schedule_event(time(), 'hourly', 'rex_sync_cron');
        }

        // Add admin menu
        add_action('admin_menu', array($this, 'add_admin_menu'));

        // Add AJAX handlers for manual sync
        add_action('wp_ajax_rex_manual_sync', array($this, 'handle_manual_sync'));
        add_action('wp_ajax_rex_stop_sync', array($this, 'handle_stop_sync'));
    }

    /**
     * Run scheduled sync
     */
    public function run_scheduled_sync()
    {
        $result = $this->sync->sync_listings();

        if (is_wp_error($result)) {
            error_log('[REX Integration] Scheduled sync failed: ' . $result->get_error_message());
        } else {
            error_log('[REX Integration] Scheduled sync completed: ' . json_encode($result));
        }
    }

    /**
     * Run background sync (triggered manually)
     */
    public function run_background_sync()
    {
        $result = $this->sync->sync_listings();

        if (is_wp_error($result)) {
            error_log('[REX Integration] Manual background sync failed: ' . $result->get_error_message());
        } else {
            error_log('[REX Integration] Manual background sync completed: ' . json_encode($result));
        }
    }

    /**
     * Handle manual sync via AJAX
     */
    public function handle_manual_sync()
    {
        // Check permissions
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions');
            return;
        }

        // Check nonce
        check_ajax_referer('rex_manual_sync', 'nonce');

        // Check if sync is already running
        $progress = $this->sync->get_sync_progress();
        if ($progress['status'] === 'running') {
            wp_send_json_error('Sync is already in progress');
            return;
        }

        // Schedule immediate background sync
        wp_schedule_single_event(time(), 'rex_manual_sync_background');

        // Return success immediately
        wp_send_json_success(array(
            'message' => 'Sync started in background',
            'status' => 'started'
        ));
    }

    /**
     * Handle stop sync via AJAX
     */
    public function handle_stop_sync()
    {
        // Check permissions
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions');
            return;
        }

        // Check nonce
        check_ajax_referer('rex_stop_sync', 'nonce');

        // Stop the sync
        $stopped = $this->sync->stop_sync();

        if ($stopped) {
            wp_send_json_success(array(
                'message' => 'Sync stopped successfully'
            ));
        } else {
            wp_send_json_error('No sync is currently running');
        }
    }

    /**
     * Add admin menu
     */
    public function add_admin_menu()
    {
        add_submenu_page(
            'edit.php?post_type=property',
            'Property Sync Settings',
            'Property Sync Settings',
            'manage_options',
            'property-sync-settings',
            array($this, 'render_settings_page')
        );
    }

    /**
     * Render settings page
     */
    public function render_settings_page()
    {
?>
        <div class="wrap">
            <h1>REX Integration Settings</h1>

            <div class="card">
                <h2>Sync Status</h2>
                <?php
                $last_sync = $this->sync->get_last_sync_time();
                $progress = $this->sync->get_sync_progress();

                if ($last_sync) {
                    echo '<p><strong>Last sync:</strong> ' . esc_html($last_sync) . '</p>';
                } else {
                    echo '<p>No sync performed yet.</p>';
                }
                ?>

                <?php if ($progress['status'] === 'running'): ?>
                    <div id="rex-sync-progress" class="rex-progress-container">
                        <div class="rex-progress-bar-wrapper">
                            <div class="rex-progress-bar" style="width: <?php echo esc_attr($progress['percentage'] ?? 0); ?>%"></div>
                        </div>
                        <div class="rex-progress-info">
                            <p><strong>Status:</strong> <span id="rex-status">Syncing...</span></p>
                            <p><strong>Progress:</strong> <span id="rex-progress-text">0%</span></p>
                            <p><strong>Current Listing:</strong> <span id="rex-current-listing">-</span></p>
                            <p><strong>Images:</strong> <span id="rex-images">0/0</span></p>
                            <p><strong>Time Elapsed:</strong> <span id="rex-elapsed">-</span></p>
                            <p><strong>Est. Remaining:</strong> <span id="rex-remaining">Calculating...</span></p>
                        </div>
                        <p style="margin-top: 15px;">
                            <button type="button" class="button button-secondary" id="rex-stop-sync">
                                Stop Sync
                            </button>
                            <span class="spinner" id="stop-spinner" style="float: none; margin: 0 10px;"></span>
                            <span id="rex-stop-message"></span>
                        </p>
                    </div>
                <?php else: ?>
                    <p>
                        <button type="button" class="button button-primary" id="rex-manual-sync">
                            Sync Now
                        </button>
                        <span class="spinner" style="float: none; margin: 0 10px;"></span>
                        <span id="rex-sync-message"></span>
                    </p>
                <?php endif; ?>
            </div>

            <div class="card">
                <h2>Webhook Configuration</h2>
                <p>Configure this webhook URL in your REX dashboard (Settings → Webhooks):</p>
                <p>
                    <code><?php echo esc_html($this->webhook->get_webhook_url()); ?></code>
                    <button type="button" class="button" onclick="navigator.clipboard.writeText('<?php echo esc_js($this->webhook->get_webhook_url()); ?>')">
                        Copy
                    </button>
                </p>
                <p><strong>Events to enable:</strong></p>
                <ul>
                    <li>Listing Created</li>
                    <li>Listing Updated</li>
                    <li>Listing Deleted (optional)</li>
                </ul>
                <?php if (defined('REX_WEBHOOK_SECRET')) : ?>
                    <p><strong>Webhook Secret:</strong> Configured ✓</p>
                <?php else : ?>
                    <p><strong>Webhook Secret:</strong> Not configured (recommended for security)</p>
                    <p>Add <code>define('REX_WEBHOOK_SECRET', 'your-secret-key');</code> to wp-config.php</p>
                <?php endif; ?>
            </div>

            <div class="card">
                <h2>API Configuration</h2>
                <table class="form-table">
                    <tr>
                        <th>API Email:</th>
                        <td><?php echo defined('REX_API_EMAIL') ? '✓ Configured' : '✗ Not configured'; ?></td>
                    </tr>
                    <tr>
                        <th>API Password:</th>
                        <td><?php echo defined('REX_API_PASSWORD') ? '✓ Configured' : '✗ Not configured'; ?></td>
                    </tr>
                    <tr>
                        <th>API Base URL:</th>
                        <td><?php echo defined('REX_API_BASE_URL') ? esc_html(REX_API_BASE_URL) : 'https://api.rexsoftware.com (default)'; ?></td>
                    </tr>
                </table>
            </div>
        </div>

        <style>
            .rex-progress-container {
                margin: 20px 0;
                padding: 20px;
                background: #f0f0f1;
                border-radius: 4px;
            }

            .rex-progress-bar-wrapper {
                width: 100%;
                height: 30px;
                background: #fff;
                border-radius: 4px;
                overflow: hidden;
                margin-bottom: 15px;
                box-shadow: inset 0 1px 2px rgba(0, 0, 0, 0.1);
            }

            .rex-progress-bar {
                height: 100%;
                background: linear-gradient(90deg, #2271b1 0%, #135e96 100%);
                transition: width 0.3s ease;
            }

            .rex-progress-info p {
                margin: 8px 0;
                font-size: 14px;
            }

            .rex-progress-info strong {
                display: inline-block;
                width: 150px;
            }
        </style>

        <script>
            jQuery(document).ready(function($) {
                var pollTimer;

                // Function to poll progress
                function pollProgress() {
                    $.ajax({
                        url: ajaxurl,
                        type: 'POST',
                        data: {
                            action: 'rex_sync_progress',
                            nonce: '<?php echo wp_create_nonce('rex_sync_progress'); ?>'
                        },
                        success: function(response) {
                            if (response.success && response.data) {
                                updateProgressDisplay(response.data);
                            }
                        }
                    });
                }

                // Function to update progress display
                function updateProgressDisplay(progress) {
                    if (!progress || progress.status === 'idle') {
                        return;
                    }

                    var percentage = progress.percentage || 0;
                    $('.rex-progress-bar').css('width', percentage + '%');
                    $('#rex-progress-text').text(percentage + '% (' + progress.processed_listings + '/' + progress.total_listings + ' listings)');

                    if (progress.current_listing_title) {
                        $('#rex-current-listing').text(progress.current_listing_title);
                    }

                    if (progress.total_images > 0) {
                        $('#rex-images').text(progress.downloaded_images + '/' + progress.total_images);
                    }

                    if (progress.elapsed_time) {
                        $('#rex-elapsed').text(progress.elapsed_time);
                    }

                    if (progress.estimated_remaining) {
                        $('#rex-remaining').text(progress.estimated_remaining);
                    }

                    if (progress.status === 'complete') {
                        clearInterval(pollTimer);
                        $('#rex-status').text('Complete!');
                        setTimeout(function() {
                            location.reload();
                        }, 2000);
                    }

                    if (progress.status === 'cancelled') {
                        clearInterval(pollTimer);
                        $('#rex-status').text('Cancelled');
                        $('#rex-remaining').text('-');
                        setTimeout(function() {
                            location.reload(); // Reload to clear the progress bar UI
                        }, 2000);
                    }
                }

                // Start polling if progress container exists
                if ($('#rex-sync-progress').length > 0) {
                    pollProgress();
                    pollTimer = setInterval(pollProgress, 2000);
                }

                // Handle manual sync button
                $('#rex-manual-sync').on('click', function() {
                    var $button = $(this);
                    var $spinner = $button.next('.spinner');
                    var $message = $('#rex-sync-message');

                    $button.prop('disabled', true);
                    $spinner.addClass('is-active');
                    $message.text('Starting sync...');

                    $.ajax({
                        url: ajaxurl,
                        type: 'POST',
                        data: {
                            action: 'rex_manual_sync',
                            nonce: '<?php echo wp_create_nonce('rex_manual_sync'); ?>'
                        },
                        success: function(response) {
                            if (response.success) {
                                $message.html('<span style="color: green;">✓ Sync started! Reloading to show progress...</span>');
                                setTimeout(function() {
                                    location.reload();
                                }, 1000);
                            } else {
                                $message.html('<span style="color: red;">✗ ' + response.data + '</span>');
                                $button.prop('disabled', false);
                                $spinner.removeClass('is-active');
                            }
                        },
                        error: function() {
                            $message.html('<span style="color: red;">✗ Network error</span>');
                            $button.prop('disabled', false);
                            $spinner.removeClass('is-active');
                        }
                    });
                });

                // Handle stop sync button
                $('#rex-stop-sync').on('click', function() {
                    if (!confirm('Are you sure you want to stop the sync?')) {
                        return;
                    }

                    var $button = $(this);
                    var $spinner = $('#stop-spinner');
                    var $message = $('#rex-stop-message');

                    $button.prop('disabled', true);
                    $spinner.addClass('is-active');
                    $message.text('Stopping...');

                    $.ajax({
                        url: ajaxurl,
                        type: 'POST',
                        data: {
                            action: 'rex_stop_sync',
                            nonce: '<?php echo wp_create_nonce('rex_stop_sync'); ?>'
                        },
                        success: function(response) {
                            if (response.success) {
                                clearInterval(pollTimer);
                                $('#rex-status').text('Stopped');
                                $message.html('<span style="color: orange;">⚠ Sync stopped by user</span>');
                                setTimeout(function() {
                                    location.reload();
                                }, 2000);
                            } else {
                                $message.html('<span style="color: red;">✗ ' + response.data + '</span>');
                                $button.prop('disabled', false);
                            }
                        },
                        error: function() {
                            $message.html('<span style="color: red;">✗ Network error</span>');
                            $button.prop('disabled', false);
                        },
                        complete: function() {
                            $spinner.removeClass('is-active');
                        }
                    });
                });
            });
        </script>
<?php
    }

    /**
     * Clear all caches
     */
    public function clear_all_caches()
    {
        $this->auth->clear_token();
        $this->sync->clear_cache();
    }
}

// Initialize the integration
Rex_Integration::get_instance();

/**
 * Helper function to get REX integration instance
 * 
 * @return Rex_Integration
 */
function rex_integration()
{
    return Rex_Integration::get_instance();
}
