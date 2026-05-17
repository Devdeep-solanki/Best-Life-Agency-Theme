<?php
/**
 * REX API Authentication Handler
 * 
 * Manages authentication with REX Software API using token-based auth
 * 
 * @package BestLifeAgency
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

class Rex_Auth {

    private $api_base_url;
    private $token_cache_key = 'rex_api_token';
    private $token_expiry_key = 'rex_api_token_expiry';
    private $token_validity = 82800; // 23 hours in seconds
    
    public function __construct() {
        $this->api_base_url = defined('REX_API_BASE_URL') ? REX_API_BASE_URL : 'https://api.rexsoftware.com';
    }
    
    /**
     * Get valid authentication token
     * 
     * @return string|WP_Error Token string or error
     */
    public function get_token() {
        $cached_token = get_transient($this->token_cache_key);
        
        if ($cached_token && $this->is_token_valid()) {
            return $cached_token;
        }
        
        return $this->login();
    }
    
    /**
     * Check if cached token is still valid
     * 
     * @return bool
     */
    private function is_token_valid() {
        $expiry = get_transient($this->token_expiry_key);
        if (!$expiry) {
            return false;
        }
        
        return time() < $expiry;
    }
    
    /**
     * Login to REX API and get authentication token
     * 
     * @return string|WP_Error Token string or error
     */
    private function login() {
        if (!defined('REX_API_EMAIL') || !defined('REX_API_PASSWORD')) {
            return new WP_Error(
                'rex_auth_missing_credentials',
                'REX API credentials not defined. Please add REX_API_EMAIL and REX_API_PASSWORD to wp-config.php'
            );
        }
        
        $login_url = $this->api_base_url . '/v1/rex/Authentication/login';
        
        $body = array(
            'email' => REX_API_EMAIL,
            'password' => REX_API_PASSWORD
        );
        
        $response = wp_remote_post($login_url, array(
            'headers' => array(
                'Content-Type' => 'application/json',
            ),
            'body' => json_encode($body),
            'timeout' => 30,
        ));
        
        if (is_wp_error($response)) {
            $this->log_error('Login request failed: ' . $response->get_error_message());
            return $response;
        }
        
        $response_code = wp_remote_retrieve_response_code($response);
        $response_body = wp_remote_retrieve_body($response);
        
        if ($response_code !== 200) {
            $error_message = 'Login failed with status code: ' . $response_code;
            $this->log_error($error_message . ' - Response: ' . $response_body);
            return new WP_Error('rex_auth_login_failed', $error_message);
        }
        
        $data = json_decode($response_body, true);

        if (!isset($data['result']) || empty($data['result'])) {
            $this->log_error('Login response missing token: ' . $response_body);
            return new WP_Error('rex_auth_invalid_response', 'Login response missing token');
        }
        
        $token = $data['result'];
        
        // Cache the token
        set_transient($this->token_cache_key, $token, $this->token_validity);
        set_transient($this->token_expiry_key, time() + $this->token_validity, $this->token_validity);
        
        $this->log_success('Successfully authenticated with REX API');
        
        return $token;
    }
    
    /**
     * Make an authenticated API request
     * 
     * @param string $endpoint API endpoint (e.g., '/v1/rex/published-listings/read')
     * @param array $args Request arguments
     * @return array|WP_Error Response data or error
     */
    public function make_request($endpoint, $args = array()) {
        $token = $this->get_token();
        
        if (is_wp_error($token)) {
            return $token;
        }
        
        $url = $this->api_base_url . $endpoint;
        
        $default_args = array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json',
            ),
            'timeout' => 60,
        );
        
        $args = wp_parse_args($args, $default_args);
        
        $method = isset($args['method']) ? strtoupper($args['method']) : 'POST';
        
        if ($method === 'POST') {
            $response = wp_remote_post($url, $args);
        } else {
            $response = wp_remote_get($url, $args);
        }
        
        if (is_wp_error($response)) {
            $this->log_error('API request failed: ' . $response->get_error_message());
            return $response;
        }
        
        $response_code = wp_remote_retrieve_response_code($response);
        $response_body = wp_remote_retrieve_body($response);
        
        if ($response_code !== 200) {
            $error_message = 'API request failed with status code: ' . $response_code;
            $this->log_error($error_message . ' - Endpoint: ' . $endpoint . ' - Response: ' . $response_body);
            return new WP_Error('rex_api_request_failed', $error_message);
        }
        
        $data = json_decode($response_body, true);
        
        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->log_error('Invalid JSON response: ' . $response_body);
            return new WP_Error('rex_api_invalid_json', 'Invalid JSON response from API');
        }
        
        return $data;
    }
    
    /**
     * Clear cached authentication token
     */
    public function clear_token() {
        delete_transient($this->token_cache_key);
        delete_transient($this->token_expiry_key);
        $this->log_success('REX API token cache cleared');
    }
    
    /**
     * Log error message
     * 
     * @param string $message
     */
    private function log_error($message) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('[REX Auth Error] ' . $message);
        }
    }
    
    /**
     * Log success message
     * 
     * @param string $message
     */
    private function log_success($message) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('[REX Auth] ' . $message);
        }
    }
}
