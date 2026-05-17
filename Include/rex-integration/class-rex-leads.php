<?php
/**
 * REX Lead Integration Handler
 * 
 * Handles sending website enquiries to REX CRM
 * Creates contacts and leads from form submissions
 * 
 * @package BestLifeAgency
 */

if (!defined('ABSPATH')) {
    exit;
}

class Rex_Leads {
    
    private $auth;

    public function __construct() {
        $this->auth = new Rex_Auth();
        
        add_action('gform_after_submission_3', array($this, 'handle_gravity_form_submission'), 10, 2);
    }
    
    /**
     * Send lead to REX CRM
     * Searches for existing contact first, creates/updates contact, then creates lead
     * 
     * @param array $lead_data Lead information
     * @return array|WP_Error Response or error
     */
    public function send_lead_to_rex($lead_data) {
        $this->log_info('Sending lead to REX: ' . json_encode($lead_data));
        
        $required_fields = array('email', 'first_name', 'last_name');
        foreach ($required_fields as $field) {
            if (empty($lead_data[$field])) {
                return new WP_Error(
                    'rex_lead_missing_field',
                    'Missing required field: ' . $field
                );
            }
        }
        
        $existing_contact = $this->search_contact_by_email($lead_data['email']);
        
        if (is_wp_error($existing_contact)) {
            $this->log_error('Contact search failed: ' . $existing_contact->get_error_message());
            $existing_contact = null;
        }
        
        if ($existing_contact && isset($existing_contact['id'])) {
            $contact_id = $existing_contact['id'];
        } else {
            $contact_result = $this->create_contact($lead_data);
            
            if (is_wp_error($contact_result)) {
                return $contact_result;
            }
            
            $contact_id = $contact_result['contact_id'];
        }

        $lead_result = $this->create_lead($contact_id, $lead_data);
        
        if (is_wp_error($lead_result)) {
            $this->log_error('Failed to create lead: ' . $lead_result->get_error_message());
        }
        
        $this->log_success('Lead sent to REX successfully - Contact ID: ' . $contact_id);
        
        return array(
            'status' => 'success',
            'contact_id' => $contact_id,
            'lead_id' => isset($lead_result['lead_id']) ? $lead_result['lead_id'] : null
        );
    }
    
    /**
     * Create contact in REX using proper API structure
     * 
     * @param array $lead_data Lead information
     * @return array|WP_Error
     */
    private function create_contact($lead_data) {
        $endpoint = '/v1/rex/contacts/create';

        $contact_data = array(
            'data' => array(
                'type' => 'person',
                'marketing_enquiry_source' => 'Internet',
                'related' => array(
                    'contact_names' => array(
                        array(
                            'name_first' => $lead_data['first_name'],
                            'name_last' => $lead_data['last_name'],
                            'system_search_key' => $lead_data['first_name'] . ' ' . $lead_data['last_name']
                        )
                    ),
                    'contact_emails' => array(
                        array(
                            'email_address' => $lead_data['email'],
                            'email_desc' => 'work',
                            'email_primary' => true
                        )
                    )
                )
            )
        );

        if (!empty($lead_data['phone'])) {
            $contact_data['data']['related']['contact_phones'] = array(
                array(
                    'phone_number' => $lead_data['phone'],
                    'phone_type' => 'home',
                    'phone_primary' => true,
                    'phone_primary_sms' => true
                )
            );
        }
        
        // Add tags to identify as website lead
        $contact_data['data']['related']['contact_tags'] = array(
            array('tag' => 'Website Lead')
        );
        
        $args = array(
            'method' => 'POST',
            'body' => json_encode($contact_data),
        );
        
        $response = $this->auth->make_request($endpoint, $args);
        
        if (is_wp_error($response)) {
            $this->log_error('Contact creation failed: ' . $response->get_error_message());
            return $response;
        }
        
        // Extract contact ID from response
        $contact_id = null;
        if (isset($response['result']['id'])) {
            $contact_id = $response['result']['id'];
        } elseif (isset($response['id'])) {
            $contact_id = $response['id'];
        }
        
        if (!$contact_id) {
            $this->log_error('No contact ID in response: ' . json_encode($response));
            return new WP_Error('rex_no_contact_id', 'Contact created but no ID returned');
        }
        
        $this->log_info('Contact created successfully - ID: ' . $contact_id);
        
        return array(
            'contact_id' => $contact_id,
        );
    }
    
    /**
     * Search for contact by email using REX API
     * Only email is used for matching; if any contact with that email exists,
     * the first one is returned and reused.
     * 
     * @param string $email Email address
     * @return array|null|WP_Error Contact data or null if not found
     */
    private function search_contact_by_email($email) {
        $endpoint = '/v1/rex/contacts/find-possible-duplicates';

        $search_data = array(
            'email' => $email,
        );
        
        $args = array(
            'method' => 'POST',
            'body' => json_encode($search_data),
        );
        
        $response = $this->auth->make_request($endpoint, $args);
        
        if (is_wp_error($response)) {
            return $response;
        }

        $rows = array();

        if (isset($response['result']['rows']) && is_array($response['result']['rows'])) {
            $rows = $response['result']['rows'];
        } elseif (isset($response['result']) && is_array($response['result'])) {
            $rows = $response['result'];
        }

        if (!empty($rows)) {
            $contact = $rows[0];
            if (isset($contact['id'])) {
                $this->log_info('Found existing contact with email: ' . $email . ' - ID: ' . $contact['id']);
                return $contact;
            }
        }

        return null;
    }
    
    /**
     * Create lead in REX
     * 
     * @param int $contact_id REX contact ID
     * @param array $lead_data Lead information
     * @return array|WP_Error
     */
    private function create_lead($contact_id, $lead_data) {
        $endpoint = '/v1/rex/leads/create';
        
        $lead_payload = array(
            'data' => array(
                'contact' => array(
                    'id' => $contact_id
                ),
                'note' => isset($lead_data['message']) ? $lead_data['message'] : 'Website enquiry',
                'lead_type' => array(
                    'id' => 'listing_enquiry'
                ),
                'lead_source' => array(
                    'id' => 136770
                )
            )
        );
        
        if (isset($lead_data['property_id'])) {
            $lead_payload['data']['property'] = array(
                'id' => $lead_data['property_id']
            );
        }
        
        if (isset($lead_data['listing_id'])) {
            $lead_payload['data']['listing'] = array(
                'id' => $lead_data['listing_id']
            );
        }
        
        $args = array(
            'method' => 'POST',
            'body' => json_encode($lead_payload),
        );
        
        $response = $this->auth->make_request($endpoint, $args);
        
        if (is_wp_error($response)) {
            $this->log_error('Lead creation failed: ' . $response->get_error_message());
            return $response;
        }
        
        $lead_id = null;
        if (isset($response['result']['id'])) {
            $lead_id = $response['result']['id'];
        } elseif (isset($response['id'])) {
            $lead_id = $response['id'];
        }
        
        $this->log_info('Lead created successfully - ID: ' . $lead_id);
        
        return array(
            'lead_id' => $lead_id,
        );
    }
    
    /**
     * Handle Gravity Forms submission
     * 
     * @param array $entry Form entry
     * @param array $form Form configuration
     */
    public function handle_gravity_form_submission($entry, $form) {
        $this->log_info('Processing Gravity Form submission - Form ID: ' . $form['id']);
        
        $lead_data = array(
            'first_name' => isset($entry['1']) ? sanitize_text_field($entry['1']) : '',
            'last_name' => isset($entry['5']) ? sanitize_text_field($entry['5']) : '',
            'phone' => isset($entry['6']) ? sanitize_text_field($entry['6']) : '',
            'email' => isset($entry['7']) ? sanitize_email($entry['7']) : '',
            'message' => isset($entry['8']) ? sanitize_textarea_field($entry['8']) : '',
        );
        
        if (isset($entry['property_id']) && !empty($entry['property_id'])) {
            $lead_data['property_id'] = intval($entry['property_id']);
        }
        
        $result = $this->send_lead_to_rex($lead_data);
        
        if (is_wp_error($result)) {
            $this->log_error('Failed to send Gravity Form lead to REX: ' . $result->get_error_message());
        } else {
            $this->log_success('Gravity Form lead sent successfully - Contact ID: ' . $result['contact_id']);
        }
    }
    
    /**
     * Log info message
     */
    private function log_info($message) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('[REX Leads] ' . $message);
        }
    }
    
    /**
     * Log error message
     */
    private function log_error($message) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('[REX Leads Error] ' . $message);
        }
    }
    
    /**
     * Log success message
     */
    private function log_success($message) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('[REX Leads Success] ' . $message);
        }
    }
}
