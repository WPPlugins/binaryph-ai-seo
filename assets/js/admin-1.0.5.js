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
        var delay = 5000; // 5 seconds delay between requests to the AI provider

        function processRow(index) {
            if (index >= rows.length) {
                alert('Finished fetching keywords for all selected items.');
                return;
            }

            var $row = $(rows[index]);
            var $checkbox = $row.find('input[type="checkbox"]');
            var $suggestedKeywordSpan = $row.find('.suggested-keyword');
            var existingSuggestion = $suggestedKeywordSpan.text().trim();
            
            // Skip if not checked, OR if a valid keyword is already fetched on the screen
            if (!$checkbox.is(':checked') || (existingSuggestion !== '' && existingSuggestion !== 'Error' && existingSuggestion !== 'AJAX Error' && existingSuggestion !== 'Fetching...')) {
                 setTimeout(function() {
                    processRow(index + 1);
                }, 100); // Short delay for skipped items
                return;
            }

            var postId = $checkbox.val();
            
            // Add a visual indicator (Loading Spinner + Text) that processing has started
            $suggestedKeywordSpan.html('<span class="binaryph-ai-spinner"></span>Fetching...');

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
        // Extract sync action from the form's action input
        var syncAction = $form.find('input[name="action"]').val();
        var ajaxAction = 'binaryph_ai_seo_' + syncAction;
        
        var $submitButton = $form.find('input[type="submit"]');
        $submitButton.val('Applying...').prop('disabled', true);

        // Add loading icon next to the Apply button
        if ($form.find('.binaryph-apply-spinner').length === 0) {
            $submitButton.after('<span class="binaryph-ai-spinner binaryph-apply-spinner"></span>');
        } else {
            $form.find('.binaryph-apply-spinner').show();
        }

        // Gather the ALREADY FETCHED keywords from the table
        var keywordsData = {};
        var hasItemsToSync = false;
        
        $form.find('tbody tr').each(function() {
            var $checkbox = $(this).find('input[type="checkbox"]');
            if ($checkbox.is(':checked')) {
                var postId = $checkbox.val();
                var keyword = $(this).find('.suggested-keyword').text().trim();
                var existingKeyword = $(this).find('td:nth-child(4)').text().trim();
                
                // Use fetched keyword if available, otherwise fallback to the existing keyword
                var finalKeyword = (keyword && keyword !== 'Fetching...' && keyword !== 'AJAX Error' && keyword !== 'Error') ? keyword : existingKeyword;

                if (finalKeyword) {
                    keywordsData[postId] = finalKeyword;
                    hasItemsToSync = true;
                }
            }
        });

        // Prevent submission if no valid keywords exist
        if (!hasItemsToSync) {
            alert('No valid keywords found. Please either fetch a new keyword or ensure an existing keyword is present before applying.');
            $submitButton.val('Apply').prop('disabled', false);
            $form.find('.binaryph-apply-spinner').hide();
            return;
        }

        // Build the payload to send to WordPress
        var payload = {
            action: ajaxAction,
            keywords: keywordsData
        };
        
        // Append the correct nonce securely
        var nonceName = syncAction + '_nonce';
        payload[nonceName] = $form.find('input[name="' + nonceName + '"]').val();

        $.ajax({
            url: binaryphAiSeo.ajax_url,
            method: 'POST',
            data: payload,
            success: function(response) {
                if (response.success) {
                    alert(response.data);
                    location.reload(); // Reload the page to see changes
                } else {
                    alert('Error syncing items: ' + (response.data || 'Unknown error'));
                    $submitButton.val('Apply').prop('disabled', false);
                    $form.find('.binaryph-apply-spinner').hide();
                }
            },
            error: function() {
                 alert('An unexpected error occurred during sync.');
                 $submitButton.val('Apply').prop('disabled', false);
                 $form.find('.binaryph-apply-spinner').hide();
            }
        });
    });
});