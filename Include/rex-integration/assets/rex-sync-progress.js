/**
 * REX Sync Progress Polling
 * 
 * Polls the server every 2 seconds to update sync progress display
 */

(function($) {
    'use strict';
    
    // Poll every 2 seconds
    var pollInterval = 2000;
    var pollTimer;
    
    function updateProgressDisplay(progress) {
        if (!progress || progress.status === 'idle') {
            return;
        }
        
        // Update progress bar
        var percentage = progress.percentage || 0;
        $('.rex-progress-bar').css('width', percentage + '%');
        
        // Update progress text
        $('#rex-progress-text').text(percentage + '% (' + progress.processed_listings + '/' + progress.total_listings + ' listings)');
        
        // Update current listing
        if (progress.current_listing_title) {
            $('#rex-current-listing').text(progress.current_listing_title);
        }
        
        // Update images
        if (progress.total_images > 0) {
            $('#rex-images').text(progress.downloaded_images + '/' + progress.total_images);
        }
        
        // Update time info
        if (progress.elapsed_time) {
            $('#rex-elapsed').text(progress.elapsed_time);
        }
        
        if (progress.estimated_remaining) {
            $('#rex-remaining').text(progress.estimated_remaining);
        } else {
            $('#rex-remaining').text('Calculating...');
        }
        
        // Check if sync is complete
        if (progress.status === 'complete') {
            clearInterval(pollTimer);
            $('#rex-status').text('Complete!');
            $('#rex-remaining').text('Done');
            
            // Reload page after 2 seconds to show success message
            setTimeout(function() {
                window.location.href = window.location.href.split('?')[0] + '?post_type=property&page=property-sync-settings&synced=true';
            }, 2000);
        }
    }
    
    function pollProgress() {
        $.ajax({
            url: rexSync.ajaxurl,
            type: 'POST',
            data: {
                action: 'rex_sync_progress',
                nonce: rexSync.nonce
            },
            success: function(response) {
                if (response.success && response.data) {
                    updateProgressDisplay(response.data);
                }
            },
            error: function() {
                console.log('Failed to fetch sync progress');
            }
        });
    }
    
    // Start polling when page loads
    $(document).ready(function() {
        if ($('#rex-sync-progress').length > 0) {
            // Poll immediately
            pollProgress();
            
            // Then poll every 2 seconds
            pollTimer = setInterval(pollProgress, pollInterval);
        }
    });
    
})(jQuery);
