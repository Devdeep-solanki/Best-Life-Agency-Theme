<?php
/**
 * REX API Webhook Handler
 * 
 * Handles incoming webhooks from REX for instant listing updates
 * 
 * @package BestLifeAgency
 */

if (!defined('ABSPATH')) {
    exit;
}

class Rex_Webhook {
    
    private $sync;
    private $namespace = 'rex/v1';
    private $route = '/webhook';
    
    public function __construct() {
        $this->sync = new Rex_Sync();
        add_action('rest_api_init', array($this, 'register_webhook_endpoint'));
    }
    
    /**
     * Register webhook REST API endpoint
     */
    public function register_webhook_endpoint() {
        
        $result = register_rest_route($this->namespace, $this->route, array(
            'methods' => 'POST',
            'callback' => array($this, 'handle_webhook'),
            'permission_callback' => '__return_true', // Allow all requests
        ));
        
        if (!$result) {
            $this->log_error('Failed to register webhook endpoint');
        }
    }
    
    /**
     * Verify webhook request authenticity
     * 
     * @param WP_REST_Request $request
     * @return bool
     */
    public function verify_webhook_request($request) {
        return true;
    }
    
    /**
     * Handle incoming webhook from REX
     * 
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function handle_webhook($request) {
        $body = $request->get_json_params();
        $headers = $request->get_headers();
        
        $this->log_info('=== WEBHOOK RECEIVED ===');
        $this->log_info('Body: ' . json_encode($body));
        $this->log_info('Headers: ' . json_encode($headers));
        $this->log_info('Raw Body: ' . $request->get_body());
        
        $event_type = isset($body['event_type']) ? $body['event_type'] : 
                     (isset($body['event']) ? $body['event'] : 
                     (isset($body['action']) ? $body['action'] : ''));
        
        $entity_type = isset($body['entity_type']) ? $body['entity_type'] : 
                      (isset($body['type']) ? $body['type'] : 'listing');
        
        $entity_id = isset($body['entity_id']) ? $body['entity_id'] : 
                    (isset($body['id']) ? $body['id'] : 
                    (isset($body['listing_id']) ? $body['listing_id'] : null));
        
        $this->log_info('Parsed - Event: ' . $event_type . ', Type: ' . $entity_type . ', ID: ' . $entity_id);
        
        if (!$entity_id) {
            $this->log_error('Webhook missing entity ID');
            return new WP_REST_Response(array(
                'status' => 'error',
                'message' => 'Missing entity ID'
            ), 400);
        }
        
        if ($entity_type !== 'listing') {
            $this->log_info('Ignoring non-listing event: ' . $entity_type);
            return new WP_REST_Response(array(
                'status' => 'ignored',
                'message' => 'Event type not handled'
            ), 200);
        }
        
        switch ($event_type) {
            case 'created':
            case 'create':
            case 'listing.created':
            case 'updated':
            case 'update':
            case 'listing.updated':
                $result = $this->handle_listing_update($entity_id);
                break;
                
            case 'deleted':
            case 'delete':
            case 'listing.deleted':
                $result = $this->handle_listing_deletion($entity_id);
                break;
                
            default:
                $this->log_info('Unhandled webhook event type: ' . $event_type);
                return new WP_REST_Response(array(
                    'status' => 'ignored',
                    'message' => 'Event type not handled: ' . $event_type
                ), 200);
        }
        
        if (is_wp_error($result)) {
            $this->log_error('Webhook processing failed: ' . $result->get_error_message());
            return new WP_REST_Response(array(
                'status' => 'error',
                'message' => $result->get_error_message()
            ), 500);
        }
        
        $this->log_info('=== WEBHOOK PROCESSED SUCCESSFULLY ===');
        return new WP_REST_Response($result, 200);
    }
    
    /**
     * Handle listing update webhook
     * 
     * @param int $listing_id REX listing ID
     * @return array|WP_Error
     */
    private function handle_listing_update($listing_id) {
        $listing_data = $this->fetch_listing_by_id($listing_id);
        
        if (is_wp_error($listing_data)) {
            return $listing_data;
        }
        
        $is_sold = isset($listing_data['system_listing_state']) && 
                   $listing_data['system_listing_state'] === 'sold';
        
        $listing_data['_listing_type'] = $is_sold ? 'sold' : 'for_sale';
        
        $result = $this->sync->sync_single_listing($listing_data);
        
        if (is_wp_error($result)) {
            return $result;
        }
        
        return array(
            'status' => 'success',
            'action' => $result,
            'listing_id' => $listing_id,
            'message' => 'Listing ' . $result . ' successfully'
        );
    }
    
    /**
     * Handle listing deletion webhook
     * 
     * @param int $listing_id REX listing ID
     * @return array|WP_Error
     */
    private function handle_listing_deletion($listing_id) {
        $args = array(
            'post_type' => 'property',
            'meta_key' => '_rex_listing_id',
            'meta_value' => $listing_id,
            'posts_per_page' => 1,
            'post_status' => 'any',
        );
        
        $posts = get_posts($args);
        
        if (empty($posts)) {
            return array(
                'status' => 'not_found',
                'message' => 'Listing not found in WordPress',
            );
        }
        
        wp_trash_post($posts[0]->ID);
        
        return array(
            'status' => 'success',
            'action' => 'deleted',
            'listing_id' => $listing_id,
            'message' => 'Listing moved to trash'
        );
    }
    
    /**
     * Fetch a specific listing by ID from REX
     * 
     * @param int $listing_id REX listing ID
     * @return array|WP_Error
     */
    private function fetch_listing_by_id($listing_id) {
        $auth = new Rex_Auth();
        
        $listing_data = $this->fetch_from_published($listing_id, $auth);
        
        if (!is_wp_error($listing_data) && !empty($listing_data)) {
            return $listing_data;
        }

        $listing_data = $this->fetch_from_sold($listing_id, $auth);
        
        if (!is_wp_error($listing_data) && !empty($listing_data)) {
            return $listing_data;
        }
        
        return new WP_Error(
            'rex_listing_not_found',
            'Listing not found in REX API'
        );
    }
    
    /**
     * Fetch from published listings API
     */
    private function fetch_from_published($listing_id, $auth) {
        $endpoint = '/v1/rex/published-listings/search';
        
        $body = array(
            'criteria' => array(
                array(
                    'name' => 'id',
                    'type' => '=',
                    'value' => $listing_id
                )
            ),
            'limit' => 1,
            'extra_options' => array(
                'extra_fields' => array(
                    'images',
                    'floorplans',
                    'features',
                    'advert_brochure',
                )
            )
        );
        
        $this->log_info('Fetching from published listings with criteria: ' . json_encode($body));
        
        $args = array(
            'method' => 'POST',
            'body' => json_encode($body),
        );
        
        $response = $auth->make_request($endpoint, $args);
        
        if (is_wp_error($response)) {
            $this->log_error('Published listings fetch failed: ' . $response->get_error_message());
            return $response;
        }
        
        if (isset($response['result']['rows']) && !empty($response['result']['rows'])) {
            $this->log_info('Found listing in published listings');
            return $response['result']['rows'][0];
        }
        
        $this->log_info('Listing not found in published listings');
        return null;
    }
    
    /**
     * Fetch from sold listings API
     */
    private function fetch_from_sold($listing_id, $auth) {
        $endpoint = '/v1/rex/listings/search';
        
        $body = array(
            'criteria' => array(
                array(
                    'name' => 'id',
                    'type' => '=',
                    'value' => $listing_id
                )
            ),
            'limit' => 1,
            'extra_options' => array(
                'extra_fields' => array(
                    'related.listing_images',
                    'related.listing_floorplans',
                    'related.listing_adverts',
                    'address_formats',
                    'core_attributes'
                )
            )
        );
        
        $this->log_info('Fetching from sold listings with criteria: ' . json_encode($body));
        
        $args = array(
            'method' => 'POST',
            'body' => json_encode($body),
        );
        
        $response = $auth->make_request($endpoint, $args);
        
        if (is_wp_error($response)) {
            $this->log_error('Sold listings fetch failed: ' . $response->get_error_message());
            return $response;
        }
        
        if (isset($response['result']['rows']) && !empty($response['result']['rows'])) {
            $this->log_info('Found listing in sold listings');
            return $response['result']['rows'][0];
        }
        
        $this->log_info('Listing not found in sold listings');
        return null;
    }
    
    /**
     * Get webhook URL
     * 
     * @return string
     */
    public function get_webhook_url() {
        return rest_url($this->namespace . $this->route);
    }
    
    /**
     * Log info message
     */
    private function log_info($message) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('[REX Webhook] ' . $message);
        }
    }
    
    /**
     * Log error message
     */
    private function log_error($message) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('[REX Webhook Error] ' . $message);
        }
    }
}
