<?php
/**
 * REX Admin Interface
 * 
 * Handles admin pages, AJAX endpoints, and progress display
 */

if (!defined('ABSPATH')) {
    exit;
}

class Rex_Admin {
    
    /**
     * Rex_Sync instance
     */
    private $sync;
    
    /**
     * Constructor
     */
    public function __construct($sync) {
        $this->sync = $sync;
        
        // AJAX endpoint for progress updates
        add_action('wp_ajax_rex_sync_progress', array($this, 'ajax_get_progress'));
    }
    
    /**
     * AJAX endpoint to get sync progress
     */
    public function ajax_get_progress() {
        check_ajax_referer('rex_sync_progress', 'nonce');
        
        $progress = $this->sync->get_sync_progress();
        wp_send_json_success($progress);
    }
}
