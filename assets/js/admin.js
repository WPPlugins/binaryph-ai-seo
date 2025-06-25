jQuery(document).ready(function($) {
    // Select all checkboxes in a table
    $('[id^="select-all-"]').on('change', function() {
        var table = $(this).closest('table');
        table.find('tbody input[type="checkbox"]').prop('checked', this.checked);
    });

    // Fetch keywords for the selected post type
    $('[id^="fetch-keywords-"]').on('click', function(e) {
        e.preventDefault();
        // Extract post type from the button's ID (e.g., 'posts', 'pages', 'products')
        var type = $(this).attr('id').replace('fetch-keywords-', '');
        var $tableBody = $('#' + type + '-table-body');
        var rows = $tableBody.find('tr').toArray();
        var delay = 15000; // 15 seconds delay between requests to the AI provider

        function processRow(index) {
            if (index >= rows.length) {
                alert('Finished fetching keywords for all selected items.');
                return;
            }

            var $row = $(rows[index]);
            var $checkbox = $row.find('input[type="checkbox"]');
            
            // Only process if the checkbox is checked
            if (!$checkbox.is(':checked')) {
                 setTimeout(function() {
                    processRow(index + 1);
                }, 100); // Short delay for unchecked items
                return;
            }

            var postId = $checkbox.val();
            var $suggestedKeywordSpan = $row.find('.suggested-keyword');
            
            // Add a visual indicator that processing has started
            $suggestedKeywordSpan.text('Fetching...');

            $.ajax({
                url: binaryphAiSeo.ajax_url,
                method: 'POST',
                data: {
                    action: 'binaryph_ai_seo_fetch_keyword',
                    post_id: postId,
                    nonce: binaryphAiSeo.nonce
                },
                success: function(response) {
                    if (response.success) {
                        $suggestedKeywordSpan.text(response.data);
                    } else {
                        $suggestedKeywordSpan.text(response.data || 'Error');
                    }
                },
                error: function(jqXHR, textStatus, errorThrown) {
                    console.log('AJAX error for post ID ' + postId + ':', textStatus, errorThrown);
                    $suggestedKeywordSpan.text('AJAX Error');
                },
                complete: function() {
                    // Process the next row after the specified delay
                    setTimeout(function() {
                        processRow(index + 1);
                    }, delay);
                }
            });
        }
        
        // Start processing the first row
        processRow(0);
    });

    // Handle form submission for syncing keywords
    $('[id^="sync-"]').on('submit', function(e) {
        e.preventDefault();
        var $form = $(this);
        // Extract sync action from the form's action input (e.g., 'sync_posts', 'sync_pages', 'sync_products')
        var syncAction = $form.find('input[name="action"]').val();
        var ajaxAction = 'binaryph_ai_seo_' + syncAction;
        
        // Add a visual cue that the form is submitting
        var $submitButton = $form.find('input[type="submit"]');
        $submitButton.val('Applying...').prop('disabled', true);

        $.ajax({
            url: binaryphAiSeo.ajax_url,
            method: 'POST',
            data: $form.serialize() + '&action=' + ajaxAction,
            success: function(response) {
                if (response.success) {
                    alert(response.data);
                    location.reload(); // Reload the page to see changes
                } else {
                    alert('Error syncing items: ' + (response.data || 'Unknown error'));
                    $submitButton.val('Apply').prop('disabled', false);
                }
            },
            error: function() {
                 alert('An unexpected error occurred during sync.');
                 $submitButton.val('Apply').prop('disabled', false);
            }
        });
    });
});
