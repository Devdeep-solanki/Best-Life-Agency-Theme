<?php

/**
 * REX API Sync Handler
 * 
 * Handles synchronization of listings from REX to WordPress
 * 
 * @package BestLifeAgency
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

class Rex_Sync
{
    private $auth;
    private $post_type = 'property';
    private $last_sync_key = 'rex_last_sync_time';

    public function __construct()
    {
        $this->auth = new Rex_Auth();
    }

    /**
     * Sync all published listings from REX
     * 
     * @param array $options Sync options
     * @return array|WP_Error Sync results or error
     */
    public function sync_listings($options = array())
    {
        $defaults = array(
            'limit' => 100,
            'offset' => 0,
            'force' => false,
        );

        $options = wp_parse_args($options, $defaults);

        // Clear any previous cancellation flags
        delete_transient('rex_sync_cancel_flag');

        $this->init_sync_progress(0);

        $results = array(
            'total' => 0,
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'errors' => 0,
        );

        $for_sale_results = $this->sync_for_sale_listings($options);

        if (!is_wp_error($for_sale_results)) {
            $results['total'] += $for_sale_results['total'];
            $results['created'] += $for_sale_results['created'];
            $results['updated'] += $for_sale_results['updated'];
            $results['skipped'] += $for_sale_results['skipped'];
            $results['errors'] += $for_sale_results['errors'];
        } else {
            $this->log_error('For Sale sync failed: ' . $for_sale_results->get_error_message());
        }

        $sold_results = $this->sync_sold_listings($options);

        if (!is_wp_error($sold_results)) {
            $results['total'] += $sold_results['total'];
            $results['created'] += $sold_results['created'];
            $results['updated'] += $sold_results['updated'];
            $results['skipped'] += $sold_results['skipped'];
            $results['errors'] += $sold_results['errors'];
        } else {
            $this->log_error('Sold sync failed: ' . $sold_results->get_error_message());
        }

        update_option($this->last_sync_key, current_time('mysql'));
        $this->update_sync_progress(array('status' => 'complete'));

        $this->log_success(sprintf(
            'Sync completed: %d total, %d created, %d updated, %d skipped, %d errors',
            $results['total'],
            $results['created'],
            $results['updated'],
            $results['skipped'],
            $results['errors']
        ));

        return $results;
    }

    /**
     * Sync For Sale listings from published-listings API
     * 
     * @param array $options Sync options
     * @return array|WP_Error Sync results or error
     */
    private function sync_for_sale_listings($options)
    {
        $listings = $this->fetch_for_sale_listings($options);

        if (is_wp_error($listings)) {
            return $listings;
        }

        $results = array(
            'total' => 0,
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'errors' => 0,
        );

        if (isset($listings['result']['rows']) && is_array($listings['result']['rows'])) {
            $results['total'] = count($listings['result']['rows']);

            $current_progress = get_transient('rex_sync_progress');
            if ($current_progress) {
                $current_progress['total_listings'] += $results['total'];
                set_transient('rex_sync_progress', $current_progress, 3600);
            }

            foreach ($listings['result']['rows'] as $listing_data) {
                // Check for user cancellation via flag or status
                $current_progress = get_transient('rex_sync_progress');
                if (get_transient('rex_sync_cancel_flag') || ($current_progress && isset($current_progress['status']) && $current_progress['status'] === 'cancelled')) {
                    $this->clear_sync_progress();
                    return new WP_Error('sync_cancelled', 'Sync was cancelled by user');
                }

                $listing_data['_listing_type'] = 'for_sale';
                $result = $this->sync_single_listing($listing_data);

                if (is_wp_error($result)) {
                    $results['errors']++;
                    $this->log_error('Failed to sync listing: ' . $result->get_error_message());
                } else {
                    $results[$result]++;
                }
            }
        }

        return $results;
    }

    /**
     * Sync Sold listings from listings/search API
     * 
     * @param array $options Sync options
     * @return array|WP_Error Sync results or error
     */
    private function sync_sold_listings($options)
    {
        $results = array(
            'total' => 0,
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'errors' => 0,
        );

        $offset = 0;
        $limit = 100;
        $more_listings = true;

        // Default to fetching only last 12 months of sold listings per user request
        if (!isset($options['min_state_date'])) {
            $options['min_state_date'] = date('Y-m-d', strtotime('-12 months'));
        }

        while ($more_listings) {
            $batch_options = array_merge($options, array(
                'limit' => $limit,
                'offset' => $offset
            ));

            $listings = $this->fetch_sold_listings($batch_options);

            if (is_wp_error($listings)) {
                // If it's the first batch and fails, return error. 
                // If subsequent batch fails, maybe log and return what we have? 
                // For safety, let's return the error if it's critical.
                if ($offset === 0) return $listings;

                $this->log_error('Failed to fetch sold listings batch at offset ' . $offset . ': ' . $listings->get_error_message());
                break;
            }

            if (!isset($listings['result']['rows']) || !is_array($listings['result']['rows']) || empty($listings['result']['rows'])) {
                $more_listings = false;
                break;
            }

            $current_batch_count = count($listings['result']['rows']);
            $total_available_in_rex = isset($listings['result']['total']) ? $listings['result']['total'] : 0;

            // On the first batch, update the Total Listings count in the progress bar
            if ($offset === 0) {
                $current_progress = get_transient('rex_sync_progress');
                if ($current_progress) {
                    // We add the TOTAL available (e.g. 259) to the progress bar total
                    // This creates a smoother progress bar than adding chunk by chunk
                    $current_progress['total_listings'] += $total_available_in_rex;
                    set_transient('rex_sync_progress', $current_progress, 3600);
                }
            }

            // Process Current Batch
            foreach ($listings['result']['rows'] as $listing_data) {
                // Check for user cancellation via flag or status
                $current_progress = get_transient('rex_sync_progress');
                if (get_transient('rex_sync_cancel_flag') || ($current_progress && isset($current_progress['status']) && $current_progress['status'] === 'cancelled')) {
                    $this->clear_sync_progress();
                    return new WP_Error('sync_cancelled', 'Sync was cancelled by user');
                }

                // Client-side filtering: Skip listings older than min_state_date
                if (isset($options['min_state_date']) && !empty($listing_data['state_date'])) {
                    if ($listing_data['state_date'] < $options['min_state_date']) {
                        $results['skipped']++;
                        continue;
                    }
                }

                $listing_data['_listing_type'] = 'sold';
                $result = $this->sync_single_listing($listing_data);

                if (is_wp_error($result)) {
                    $results['errors']++;
                    $this->log_error('Failed to sync listing: ' . $result->get_error_message());
                } else {
                    $results[$result]++;
                }
            }

            $results['total'] += $current_batch_count;

            // Prepare for next batch
            $offset += $limit;

            // Check if we reached the total
            if ($offset >= $total_available_in_rex) {
                $more_listings = false;
            }

            // Safety: if we got fewer rows than limit, we are done
            if ($current_batch_count < $limit) {
                $more_listings = false;
            }
        }

        return $results;
    }

    /**
     * Fetch For Sale listings from published-listings API
     * 
     * @param array $options Query options
     * @return array|WP_Error Listings data or error
     */
    private function fetch_for_sale_listings($options = array())
    {
        $endpoint = '/v1/rex/published-listings/search';

        $criteria = array();
        $criteria[] = array('name' => 'system_listing_state', 'value' => 'current', 'operator' => '=');

        $body = array(
            'criteria' => $criteria,
            'limit' => isset($options['limit']) ? $options['limit'] : 100,
            'offset' => isset($options['offset']) ? $options['offset'] : 0,
            'extra_options' => array(
                'extra_fields' => array(
                    'images',
                    'floorplans',
                    'advert_brochure'
                )
            )
        );

        $args = array(
            'method' => 'POST',
            'body' => json_encode($body),
        );

        return $this->auth->make_request($endpoint, $args);
    }

    /**
     * Fetch Sold listings from listings/search API
     * 
     * @param array $options Query options
     * @return array|WP_Error Listings data or error
     */
    private function fetch_sold_listings($options = array())
    {
        $endpoint = '/v1/rex/listings/search';

        $criteria = array();
        $criteria[] = array('name' => 'system_listing_state', 'value' => 'sold', 'operator' => '=');

        $body = array(
            'criteria' => $criteria,
            'limit' => isset($options['limit']) ? $options['limit'] : 100,
            'offset' => isset($options['offset']) ? $options['offset'] : 0,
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

        $args = array(
            'method' => 'POST',
            'body' => json_encode($body),
        );

        return $this->auth->make_request($endpoint, $args);
    }

    /**
     * Sync a single listing to WordPress
     * 
     * @param array $listing_data Listing data from REX
     * @return string|WP_Error 'created', 'updated', or 'skipped', or error
     */
    public function sync_single_listing($listing_data)
    {
        if (!isset($listing_data['id'])) {
            return new WP_Error('rex_sync_invalid_data', 'Listing data missing ID');
        }

        $rex_id = $listing_data['id'];
        $existing_post = $this->get_listing_by_rex_id($rex_id);

        $post_data = $this->map_listing_to_post($listing_data, $existing_post);

        if ($existing_post) {
            $post_data['ID'] = $existing_post->ID;
            $post_id = wp_update_post($post_data, true);

            if (is_wp_error($post_id)) {
                return $post_id;
            }

            $action = 'updated';
        } else {
            $post_id = wp_insert_post($post_data, true);

            if (is_wp_error($post_id)) {
                return $post_id;
            }
            update_post_meta($post_id, '_rex_listing_id', $rex_id);

            $action = 'created';
        }

        $this->update_listing_meta($post_id, $listing_data);
        $this->update_listing_description($post_id, $listing_data);
        $this->update_listing_images($post_id, $listing_data);
        $this->assign_listing_status_taxonomy($post_id, $listing_data);
        $this->assign_listing_tags($post_id, $listing_data);
        $this->update_agent_details($post_id, $listing_data);

        $current_progress = get_transient('rex_sync_progress');
        if ($current_progress) {
            $title = isset($post_data['post_title']) ? $post_data['post_title'] : 'Listing #' . $rex_id;

            $this->update_sync_progress(array(
                'processed_listings' => $current_progress['processed_listings'] + 1,
                'current_listing_title' => $title
            ));
        }

        return $action;
    }

    /**
     * Get WordPress post by REX listing ID
     * 
     * @param int $rex_id REX listing ID
     * @return WP_Post|null
     */
    private function get_listing_by_rex_id($rex_id)
    {
        $args = array(
            'post_type' => $this->post_type,
            'meta_key' => '_rex_listing_id',
            'meta_value' => $rex_id,
            'posts_per_page' => 1,
            'post_status' => 'any',
        );

        $posts = get_posts($args);

        return !empty($posts) ? $posts[0] : null;
    }

    /**
     * Map REX listing data to WordPress post data
     * 
     * @param array $listing REX listing data
     * @param WP_Post|null $existing_post Existing post if updating
     * @return array Post data array
     */
    private function map_listing_to_post($listing, $existing_post = null)
    {
        $title = $this->build_listing_title($listing);
        $description = isset($listing['description']) ? $listing['description'] : '';
        $post_status = 'publish';
        $listing_state = isset($listing['system_listing_state']) ? $listing['system_listing_state'] : '';

        if (in_array($listing_state, array('sold', 'withdrawn', 'archived'))) {
            $post_status = 'publish';
        }

        $post_data = array(
            'post_title' => $title,
            'post_content' => $description,
            'post_status' => $post_status,
            'post_type' => $this->post_type,
            'post_author' => 1,
        );

        // Use state_date as the post published date if available
        // particularly useful for Sold listings to show chronological history
        if (!empty($listing['state_date'])) {
            $post_date = date('Y-m-d H:i:s', strtotime($listing['state_date'] . ' 12:00:00'));
            $post_data['post_date'] = $post_date;
            $post_data['post_date_gmt'] = get_gmt_from_date($post_date);
        }

        return $post_data;
    }

    /**
     * Build listing title from address data
     * 
     * @param array $listing Listing data
     * @return string
     */
    private function build_listing_title($listing)
    {
        $parts = array();
        $is_sold = isset($listing['_listing_type']) && $listing['_listing_type'] === 'sold';

        if ($is_sold && isset($listing['property'])) {
            $property = $listing['property'];

            if (isset($property['adr_unit_number']) && !empty($property['adr_unit_number'])) {
                $parts[] = $property['adr_unit_number'] . ' /';
            }

            if (isset($property['adr_street_number'])) {
                $parts[] = $property['adr_street_number'];
            }

            if (isset($property['adr_street_name'])) {
                $parts[] = $property['adr_street_name'];
            }

            if (isset($property['adr_suburb_or_town'])) {
                $parts[] = $property['adr_suburb_or_town'];
            }

            if (isset($property['adr_state_or_region'])) {
                $parts[] = $property['adr_state_or_region'];
            }
        } else {
            $address = isset($listing['address']) ? $listing['address'] : array();

            if (isset($address['unit_number']) && !empty($address['unit_number'])) {
                $parts[] = $address['unit_number'] . ' /';
            }

            if (isset($address['street_number'])) {
                $parts[] = $address['street_number'];
            }

            if (isset($address['street_name'])) {
                $parts[] = $address['street_name'];
            }

            if (isset($address['suburb_or_town'])) {
                $parts[] = $address['suburb_or_town'];
            }

            if (isset($address['state_or_region'])) {
                $parts[] = $address['state_or_region'];
            }
        }

        return !empty($parts) ? implode(' ', $parts) : 'REX Listing #' . $listing['id'];
    }

    /**
     * Update listing post meta with REX data
     * 
     * @param int $post_id WordPress post ID
     * @param array $listing REX listing data
     */
    private function update_listing_meta($post_id, $listing)
    {
        update_post_meta($post_id, '_rex_listing_data', json_encode($listing));
        $is_sold = isset($listing['_listing_type']) && $listing['_listing_type'] === 'sold';

        $root_fields = array(
            'property_id' => 'property_id',
            'listing_state' => 'system_listing_state',
            'listing_category' => 'listing_category_id',
            'price_advertise' => 'price_advertise_as',
            'price_match' => $is_sold ? 'state_value_price' : 'price_match_sale',
        );

        foreach ($root_fields as $meta_key => $listing_key) {
            if (isset($listing[$listing_key])) {
                update_post_meta($post_id, 'rex_' . $meta_key, $listing[$listing_key]);
            }
        }

        if ($is_sold && isset($listing['property'])) {
            $property = $listing['property'];
            $address_fields = array(
                'street_number' => 'adr_street_number',
                'street_name' => 'adr_street_name',
                'unit_number' => 'adr_unit_number',
                'suburb' => 'adr_suburb_or_town',
                'state' => 'adr_state_or_region',
                'postcode' => 'adr_postcode',
            );

            foreach ($address_fields as $meta_key => $property_key) {
                if (isset($property[$property_key])) {
                    update_post_meta($post_id, 'rex_' . $meta_key, $property[$property_key]);
                }
            }

            // Merge latitude and longitude into single ACF field
            if (isset($property['adr_latitude']) && isset($property['adr_longitude'])) {
                $latlong = $property['adr_latitude'] . ',' . $property['adr_longitude'];
                update_field('rex_latlong', $latlong, $post_id);
            }
        } elseif (isset($listing['address']) && is_array($listing['address'])) {
            $address_fields = array(
                'street_number' => 'street_number',
                'street_name' => 'street_name',
                'unit_number' => 'unit_number',
                'suburb' => 'suburb_or_town',
                'state' => 'state_or_region',
                'postcode' => 'postcode',
            );

            foreach ($address_fields as $meta_key => $address_key) {
                if (isset($listing['address'][$address_key])) {
                    update_post_meta($post_id, 'rex_' . $meta_key, $listing['address'][$address_key]);
                }
            }

            // Merge latitude and longitude into single ACF field
            if (isset($listing['address']['latitude']) && isset($listing['address']['longitude'])) {
                $latlong = $listing['address']['latitude'] . ',' . $listing['address']['longitude'];
                update_field('rex_latlong', $latlong, $post_id);
            }
        }

        // Handle attribute fields based on listing type
        if ($is_sold && isset($listing['property'])) {
            $property = $listing['property'];
            $attribute_fields = array(
                'bedrooms' => 'attr_bedrooms',
                'bathrooms' => 'attr_bathrooms',
                'car_spaces' => 'attr_total_car_accom',
                'land_area' => 'attr_landarea_m2',
                'building_area' => 'attr_buildarea_m2',
            );

            foreach ($attribute_fields as $meta_key => $property_key) {
                if (isset($property[$property_key])) {
                    update_post_meta($post_id, 'rex_' . $meta_key, $property[$property_key]);
                }
            }
        } elseif (isset($listing['attributes']) && is_array($listing['attributes'])) {
            $attribute_fields = array(
                'bedrooms' => 'bedrooms',
                'bathrooms' => 'bathrooms',
                'car_spaces' => 'total_car_accom',
                'land_area' => 'landarea_m2',
                'building_area' => 'buildarea_m2',
            );

            foreach ($attribute_fields as $meta_key => $attr_key) {
                if (isset($listing['attributes'][$attr_key])) {
                    update_post_meta($post_id, 'rex_' . $meta_key, $listing['attributes'][$attr_key]);
                }
            }
        }

        update_post_meta($post_id, '_rex_last_sync', current_time('mysql'));
    }

    /**
     * Update listing description from advert data
     * Extracts heading and body from advert_brochure (For Sale) or listing_adverts (Sold)
     * 
     * @param int $post_id WordPress post ID
     * @param array $listing REX listing data
     */
    private function update_listing_description($post_id, $listing)
    {
        $heading = '';
        $body = '';
        $is_sold = isset($listing['_listing_type']) && $listing['_listing_type'] === 'sold';

        if ($is_sold && isset($listing['related']['listing_adverts']) && is_array($listing['related']['listing_adverts'])) {
            foreach ($listing['related']['listing_adverts'] as $advert) {
                if (isset($advert['advert_heading']) && isset($advert['advert_body'])) {
                    $heading = sanitize_text_field($advert['advert_heading']);
                    $body = wp_kses_post($advert['advert_body']);
                    break;
                }
            }
        } elseif (!$is_sold && isset($listing['advert_brochure'])) {
            $advert = $listing['advert_brochure'];

            if (isset($advert['heading']) && isset($advert['body'])) {
                $heading = sanitize_text_field($advert['heading']);
                $body = wp_kses_post($advert['body']);
            }
        }

        if (!empty($heading) || !empty($body)) {
            wp_update_post(array(
                'ID' => $post_id,
                'post_excerpt' => $heading,
                'post_content' => $body
            ));
        }
    }

    /**
     * Update listing images
     * Downloads all property images and floorplans to WordPress media library
     * and stores them in ACF Gallery field
     * 
     * @param int $post_id WordPress post ID
     * @param array $listing REX listing data
     */
    private function update_listing_images($post_id, $listing)
    {
        $is_sold = isset($listing['_listing_type']) && $listing['_listing_type'] === 'sold';

        $all_attachment_ids = array();

        $property_images = array();
        if ($is_sold && isset($listing['related']['listing_images'])) {
            $property_images = $listing['related']['listing_images'];
        } elseif (isset($listing['images']) && is_array($listing['images'])) {
            $property_images = $listing['images'];
        }

        $floorplans = array();
        if ($is_sold && isset($listing['related']['listing_floorplans'])) {
            $floorplans = $listing['related']['listing_floorplans'];
        } elseif (isset($listing['floorplans']) && is_array($listing['floorplans'])) {
            $floorplans = $listing['floorplans'];
        }

        if ($is_sold && isset($listing['listing_primary_image']['url'])) {
            $primary_url = $listing['listing_primary_image']['url'];

            $attachment_id = $this->download_and_attach_image($primary_url, $post_id);
            if ($attachment_id && !is_wp_error($attachment_id)) {
                $all_attachment_ids[] = $attachment_id;
                set_post_thumbnail($post_id, $attachment_id);
            }
        }

        // Download property images
        if (!empty($property_images)) {
            foreach ($property_images as $index => $image) {
                $image_url = isset($image['url']) ? $image['url'] : '';

                if (!empty($image_url)) {
                    $attachment_id = $this->download_and_attach_image($image_url, $post_id);

                    if ($attachment_id && !is_wp_error($attachment_id)) {
                        $all_attachment_ids[] = $attachment_id;

                        if (!$is_sold && $index === 0) {
                            set_post_thumbnail($post_id, $attachment_id);
                        }
                    }
                }
            }
        }

        // Download floorplans
        if (!empty($floorplans)) {
            foreach ($floorplans as $index => $floorplan) {
                $floorplan_url = isset($floorplan['url']) ? $floorplan['url'] : '';

                if (!empty($floorplan_url)) {
                    $attachment_id = $this->download_and_attach_image($floorplan_url, $post_id);

                    if ($attachment_id && !is_wp_error($attachment_id)) {
                        $all_attachment_ids[] = $attachment_id;
                    }
                }
            }
        }

        // Store all attachment IDs in ACF Gallery field
        if (!empty($all_attachment_ids)) {
            update_field('rex_gallery', $all_attachment_ids, $post_id);
        }
    }

    /**
     * Download and attach image to post
     * 
     * @param string $image_url Image URL
     * @param int $post_id Post ID to attach to
     * @return int|WP_Error Attachment ID or error
     */
    private function download_and_attach_image($image_url, $post_id)
    {
        if (strpos($image_url, '//') === 0) {
            $image_url = 'https:' . $image_url;
        }

        $existing_attachment = $this->get_attachment_by_url($image_url);

        if ($existing_attachment) {
            return $existing_attachment;
        }

        require_once(ABSPATH . 'wp-admin/includes/media.php');
        require_once(ABSPATH . 'wp-admin/includes/file.php');
        require_once(ABSPATH . 'wp-admin/includes/image.php');

        $tmp = download_url($image_url);

        if (is_wp_error($tmp)) {
            return $tmp;
        }

        $file_array = array(
            'name' => basename($image_url),
            'tmp_name' => $tmp
        );

        $attachment_id = media_handle_sideload($file_array, $post_id);

        if (file_exists($tmp)) {
            @unlink($tmp);
        }

        if (!is_wp_error($attachment_id)) {
            update_post_meta($attachment_id, '_rex_original_url', $image_url);
        }

        return $attachment_id;
    }

    /**
     * Get attachment by original REX URL
     * 
     * @param string $url Image URL
     * @return int|null Attachment ID or null
     */
    private function get_attachment_by_url($url)
    {
        $args = array(
            'post_type' => 'attachment',
            'meta_key' => '_rex_original_url',
            'meta_value' => $url,
            'posts_per_page' => 1,
        );

        $attachments = get_posts($args);

        return !empty($attachments) ? $attachments[0]->ID : null;
    }

    /**
     * Assign listing status taxonomy term
     * 
     * @param int $post_id WordPress post ID
     * @param array $listing REX listing data
     */
    private function assign_listing_status_taxonomy($post_id, $listing)
    {
        if (!taxonomy_exists('listing_status')) {
            return;
        }

        $listing_state = isset($listing['system_listing_state']) ? $listing['system_listing_state'] : '';
        $term_slug = '';

        switch ($listing_state) {
            case 'current':
                $term_slug = 'for-sale';
                break;
            case 'sold':
                $term_slug = 'sold';
                break;
            case 'withdrawn':
            case 'archived':
                break;
        }

        if (!empty($term_slug)) {
            $term = get_term_by('slug', $term_slug, 'listing_status');

            if ($term) {
                wp_set_object_terms($post_id, $term->term_id, 'listing_status', false);
            }
        }
    }

    /**
     * Assign WordPress tags based on listing type
     * 
     * @param int $post_id WordPress post ID
     * @param array $listing REX listing data
     */
    private function assign_listing_tags($post_id, $listing)
    {
        $is_sold = isset($listing['_listing_type']) && $listing['_listing_type'] === 'sold';
        $tag = $is_sold ? 'sold' : 'for-sale';
        wp_set_post_tags($post_id, $tag, false);
    }

    /**
     * Update agent details from listing data
     * 
     * @param int $post_id WordPress post ID
     * @param array $listing REX listing data
     */
    private function update_agent_details($post_id, $listing)
    {
        $agent = isset($listing['listing_agent_1']) ? $listing['listing_agent_1'] : null;

        if (!$agent || !is_array($agent)) {
            return;
        }

        $agent_fields = array(
            'agent_name' => isset($agent['name']) ? $agent['name'] : '',
            'agent_email' => isset($agent['email_address']) ? $agent['email_address'] : '',
            'agent_phone' => isset($agent['phone_direct']) ? $agent['phone_direct'] : '',
            'agent_mobile' => isset($agent['phone_mobile']) ? $agent['phone_mobile'] : '',
            'agent_position' => isset($agent['position']) ? $agent['position'] : '',
        );

        foreach ($agent_fields as $meta_key => $value) {
            if (!empty($value)) {
                update_post_meta($post_id, 'rex_' . $meta_key, $value);
            }
        }

        // Handle agent profile image
        // if (isset($agent['profile_image']['url'])) {
        //     $agent_image_url = 'https:' . $agent['profile_image']['url'];
        //     update_post_meta($post_id, 'rex_agent_image_url', $agent_image_url);
        // }
    }

    /**
     * Clear all cached data
     */
    public function clear_cache()
    {
        delete_option($this->last_sync_key);
        $this->log_success('REX sync cache cleared');
    }

    /**
     * Get last sync time
     * 
     * @return string|null
     */
    public function get_last_sync_time()
    {
        return get_option($this->last_sync_key);
    }

    /**
     * Log info message
     */
    private function log_info($message)
    {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('[REX Sync] ' . $message);
        }
    }

    /**
     * Initialize sync progress tracking
     */
    private function init_sync_progress($total_listings)
    {
        $progress = array(
            'total_listings' => $total_listings,
            'processed_listings' => 0,
            'current_listing_title' => '',
            'total_images' => 0,
            'downloaded_images' => 0,
            'start_time' => time(),
            'status' => 'running'
        );
        set_transient('rex_sync_progress', $progress, 3600); // 1 hour expiry
    }

    /**
     * Update sync progress
     */
    private function update_sync_progress($updates = array())
    {
        $progress = get_transient('rex_sync_progress');
        if ($progress) {
            $progress = array_merge($progress, $updates);
            set_transient('rex_sync_progress', $progress, 3600);
        }
    }

    /**
     * Get current sync progress
     */
    public function get_sync_progress()
    {
        $progress = get_transient('rex_sync_progress');

        if (!$progress) {
            return array(
                'status' => 'idle',
                'total_listings' => 0,
                'processed_listings' => 0,
                'current_listing_title' => '',
                'total_images' => 0,
                'downloaded_images' => 0,
                'percentage' => 0,
                'elapsed_time' => '',
                'estimated_remaining' => ''
            );
        }

        $progress = array_merge(array(
            'total_listings' => 0,
            'processed_listings' => 0,
            'current_listing_title' => '',
            'total_images' => 0,
            'downloaded_images' => 0,
            'start_time' => time(),
            'status' => 'idle',
            'percentage' => 0,
            'elapsed_time' => '',
            'estimated_remaining' => ''
        ), $progress);

        if ($progress['total_listings'] > 0 && $progress['processed_listings'] >= 0) {
            $progress['percentage'] = min(100, round(($progress['processed_listings'] / $progress['total_listings']) * 100));
        } else {
            $progress['percentage'] = 0;
        }

        $elapsed = time() - $progress['start_time'];
        $progress['elapsed_time'] = $this->format_time($elapsed);

        if ($progress['processed_listings'] > 0 && $elapsed > 0 && $progress['total_listings'] > 0) {
            $rate = $progress['processed_listings'] / $elapsed; // listings per second
            $remaining_listings = $progress['total_listings'] - $progress['processed_listings'];

            if ($remaining_listings > 0 && $rate > 0) {
                $estimated_seconds = $remaining_listings / $rate;
                $progress['estimated_remaining'] = $this->format_time($estimated_seconds);
            } else {
                $progress['estimated_remaining'] = 'Almost done';
            }
        } else {
            $progress['estimated_remaining'] = 'Calculating...';
        }

        return $progress;
    }

    /**
     * Clear sync progress
     */
    private function clear_sync_progress()
    {
        delete_transient('rex_sync_progress');
    }

    /**
     * Stop running sync
     */
    public function stop_sync()
    {
        $progress = get_transient('rex_sync_progress');
        if ($progress && $progress['status'] === 'running') {
            $progress['status'] = 'cancelled';
            set_transient('rex_sync_progress', $progress, 3600);
            return true;
        }
        return false;
    }

    /**
     * Format seconds into human-readable time
     */
    private function format_time($seconds)
    {
        if ($seconds < 60) {
            return round($seconds) . ' seconds';
        } elseif ($seconds < 3600) {
            return round($seconds / 60) . ' minutes';
        } else {
            $hours = floor($seconds / 3600);
            $minutes = round(($seconds % 3600) / 60);
            return $hours . 'h ' . $minutes . 'm';
        }
    }

    /**
     * Log error message
     */
    private function log_error($message)
    {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('[REX Sync Error] ' . $message);
        }
    }

    /**
     * Log success message
     */
    private function log_success($message)
    {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('[REX Sync] ' . $message);
        }
    }
}