jQuery(function($){
  var AX = bksh.ajax_url, N = bksh.nonce;

  // ── Live status polling for running backups ──────────────────────────────
  // Polls every 5 s while any backup row is in 'running' state.
  // get_status will also spawn WP-Cron if the backup appears stalled,
  // so this poll is the mechanism that keeps background backups moving
  // even when the original browser tab is gone.
  var pollTimer = null;

  function pollRunningBackups() {
    var $runningRows = $('tr[data-status="running"]');
    if (!$runningRows.length) {
      clearInterval(pollTimer);
      pollTimer = null;
      return;
    }

    $runningRows.each(function() {
      var backupId = $(this).data('backup-id');
      var $row     = $(this);
      if (!backupId) return;

      $.post(AX, { action: 'bksh_get_status', nonce: N, backup_id: backupId }, function(r) {
        if (!r || !r.success || !r.data) return;
        var newStatus    = r.data.status;
        var lastActivity = r.data.last_activity; // unix timestamp or null

        // Update data attribute
        $row.attr('data-status', newStatus);

        // Update the visible badge
        var $badge = $row.find('.bksh-badge');
        $badge.attr('class', 'bksh-badge badge-' + newStatus).text(newStatus);

        // Show a subtle "waiting for cron" hint if the backup has been idle > 60s
        // (server will have already spawned cron; just inform the user)
        if (newStatus === 'running' && lastActivity) {
          var idleSecs = Math.floor(Date.now() / 1000) - lastActivity;
          if (idleSecs > 90) {
            $badge.attr('title', 'Background process active — waiting for next cron tick…');
          }
        }

        // Backup finished — update size cell and reload after a short delay
        if (newStatus === 'completed' || newStatus === 'failed') {
          if (newStatus === 'completed' && r.data.size) {
            $row.find('td').eq(4).text(formatBytes(r.data.size));
          }
          setTimeout(function() { location.reload(); }, 2000);
        }
      });
    });
  }

  function formatBytes(bytes) {
    bytes = parseInt(bytes, 10) || 0;
    if (!bytes) return '0 B';
    var k = 1024, u = ['B','KB','MB','GB'], i = Math.floor(Math.log(bytes) / Math.log(k));
    return (bytes / Math.pow(k, i)).toFixed(1) + ' ' + u[i];
  }

  // Start polling if there are any running backups on page load.
  // Run immediately (don't wait 5 s) so a backup started on the Dashboard
  // and then viewed here shows up-to-date state right away.
  if ($('tr[data-status="running"]').length) {
    pollRunningBackups();                          // immediate first check
    pollTimer = setInterval(pollRunningBackups, 5000);
  }
});
