(function($) {
    // Clear failed/cancelled backup log entries via AJAX
    $('#bksh-clear-failed-btn').on('click', function() {
        if (!confirm('Delete all failed/cancelled log entries? This cannot be undone.')) return;
        var btn = $(this).prop('disabled', true).text('Clearing…');
        $.post(bksh.ajax_url, {
            action: 'bksh_clear_backup_log',
            nonce:  bksh.nonce,
            scope:  'failed',
        }).done(function(resp) {
            if (resp.success) {
                // Remove deleted rows from the visible table immediately
                $('tr[data-status="failed"], tr[data-status="cancelled"]').fadeOut(300, function() { $(this).remove(); });
                // Show a brief inline notice
                var notice = $('<div class="bksh-alert bksh-alert-success" style="margin:12px 16px"><span>✓</span><span>' + (resp.data.message || 'Cleared.') + '</span></div>');
                $('.bksh-card-body').first().before(notice);
                setTimeout(function() { notice.fadeOut(400, function() { $(this).remove(); }); }, 4000);
            } else {
                alert('Error: ' + (resp.data && resp.data.message ? resp.data.message : 'Unknown error'));
            }
        }).fail(function() {
            alert('Request failed. Please reload and try again.');
        }).always(function() {
            btn.prop('disabled', false).text('🗑 Clear failed');
        });
    });
})(jQuery);
