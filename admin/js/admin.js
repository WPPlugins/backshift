/* BackShift — Admin JS */
(function ($) {
  'use strict';

  const AX = bksh.ajax_url;
  const N  = bksh.nonce;

  var cancelFlag    = false;  // set true to abort chunk loop
  var activeBackupId = null;

  /* ── AJAX ────────────────────────────────────────────── */
  function request(action, data, ok, err) {
    $.ajax({
      url: AX, type: 'POST',
      data: $.extend({ action: 'bksh_' + action, nonce: N }, data),
      success: function (r) {
        if (r && r.success) { ok(r.data); }
        else {
          var msg = r && r.data && r.data.message ? r.data.message : 'Unknown error.';
          var log = r && r.data && r.data.log ? r.data.log : [];
          if (err) err(msg, log, r && r.data ? r.data : {}); else toast(msg, 'error');
        }
      },
      error: function (xhr) {
        var msg = 'Request failed (' + xhr.status + ')';
        if (err) err(msg, [], {}); else toast(msg, 'error');
      }
    });
  }

  /* ── TOAST ───────────────────────────────────────────── */
  function toast(msg, type) {
    type = type || 'info';
    var icons = { success: '✓', error: '✕', info: 'ℹ' };
    if (!$('#bksh-toast-container').length) {
      var _themeNow = ($('.bksh-wrap').attr('data-bktheme') || 'dark');
      $('body').append('<div id="bksh-toast-container" class="bksh-toast-container" data-bktheme="' + _themeNow + '"></div>');
    }
    var $t = $('<div class="bksh-toast ' + type + '"><span class="bksh-toast-icon">' + (icons[type]||'•') + '</span><span class="bksh-toast-msg">' + msg + '</span></div>');
    $('#bksh-toast-container').append($t);
    setTimeout(function(){ $t.fadeOut(300, function(){ $t.remove(); }); }, 5000);
  }

  /* ── LOG RENDERER ────────────────────────────────────────
     Parses each log line and applies rich colour-coding:
       [HH:MM:SS]  timestamp  → accent colour, monospace
       + file (size)          → add-file line, teal
       ERROR / FAIL           → red
       WARN                   → amber
       OK / complete / done   → green
       sizes (MB, GB, KB)     → highlighted inline
       file counts (n files)  → highlighted inline
  ──────────────────────────────────────────────────────── */
  function esc(s){ return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }

  function renderLogLine(raw) {
    var s = String(raw || '');

    // Determine line type
    var isError  = /error|fail|failed/i.test(s);
    var isWarn   = /warn|warning|skip/i.test(s);
    var isOk     = /\bok\b|\bcomplete|\bdone\b|\bsuccess|\bgenerated\b|\bfinalised?\b|\bfinalizing\b/i.test(s);
    var isAdd    = /^\s*\+\s/.test(s);         // lines starting with "+"
    var isArchive= /archive:/i.test(s);

    // Colour palette (matches CSS vars but hardcoded for JS safety)
    var C = {
      ts:      'color:#00d4ff;font-weight:600',          // timestamp
      err:     'color:#f87171',
      warn:    'color:#fbbf24',
      ok:      'color:#34d399',
      add:     'color:#34d399',
      archive: 'color:#a78bfa',
      muted:   'color:#8b97b5',
      size:    'color:#fbbf24;font-weight:600',
      count:   'color:#60a5fa;font-weight:600',
      fname:   'color:#e8edf8;font-weight:500',
      dot:     'color:#4a5470',
    };
    // Light-theme overrides injected via CSS class on the log element
    var lineStyle = isError ? C.err : isWarn ? C.warn : isOk ? C.ok : isAdd ? C.add : isArchive ? C.archive : C.muted;

    // 1. Escape HTML
    var safe = esc(s);

    // 2. Highlight [HH:MM:SS] timestamp
    safe = safe.replace(/(\[\d{2}:\d{2}:\d{2}\])/g,
      '<span style="' + C.ts + ';letter-spacing:.03em">$1</span>');

    // 3. Highlight file sizes like "1 GB", "42.3 MB", "343 B", "36 KB"
    safe = safe.replace(/(\d[\d,]*\.?\d*)\s*(GB|MB|KB|B)\b/g,
      '<span style="' + C.size + '">$1 $2</span>');

    // 4. Highlight file/entry counts like "42130 files", "42130 entries"
    safe = safe.replace(/(\d[\d,]+)\s+(files?|entries|records?)/gi,
      '<span style="' + C.count + '">$1</span> <span style="color:#8b97b5">$2</span>');

    // 5. Highlight filenames (word.ext patterns)
    safe = safe.replace(/\b([\w\-]+\.(sql|zip|php|json|tar|gz|log|bksh))\b/gi,
      '<span style="' + C.fname + '">$1</span>');

    // 6. "+" prefix on add-file lines
    if (isAdd) {
      safe = safe.replace(/^(\s*\+\s*)/, '<span style="color:#34d399;font-weight:700">$1</span>');
    }

    return '<div class="log-line" style="' + lineStyle + ';padding:1px 0;line-height:1.8">' + safe + '</div>';
  }

  function showLog(lines, $el) {
    var $log = $el || $('#bksh-log');
    if (!$log.length) return;
    $log.show().html((lines||[]).map(renderLogLine).join(''));
    $log.scrollTop($log[0].scrollHeight);
  }

  function appendLog(lines) {
    var $log = $('#bksh-log');
    if (!$log.length || !lines || !lines.length) return;
    $log.show();
    (lines||[]).forEach(function(l){ $log.append(renderLogLine(l)); });
    // Trim to last 200 lines (was 30 — too aggressive, logs were disappearing)
    var $divs = $log.children('.log-line');
    if ($divs.length > 200) $divs.slice(0, $divs.length - 200).remove();
    $log.scrollTop($log[0].scrollHeight);
  }
  function fmtSize(b){ b=parseInt(b,10)||0; if(!b) return '0 B'; var k=1024,u=['B','KB','MB','GB'],i=Math.floor(Math.log(b)/Math.log(k)); return (b/Math.pow(k,i)).toFixed(1)+' '+u[i]; }

  function setProgress(pct, msg) {
    $('#bksh-progress-fill').css('width', pct + '%');
    $('#bksh-progress-pct').text(pct + '%');
    if (msg) $('#bksh-progress-msg').text(msg);
  }

  /* ══════════════════════════════════════════════════════
     CHUNKED BACKUP
  ══════════════════════════════════════════════════════ */
  $(document).on('click', '#bksh-start-backup', function(){
    var type    = $('#bksh-backup-type').val()    || 'full';
    var storage = $('#bksh-backup-storage').val() || 'local';
    var label   = $('#bksh-backup-label').val()   || '';
    var excUpl  = $('#bksh-exclude-uploads').is(':checked') ? 1 : 0;
    var $self   = $(this);

    bkshConfirm('Start Backup', 'Start ' + type + ' backup now?', 'Start', 'bksh-btn-primary', function() {
      try { sessionStorage.removeItem('bksh_last_backup'); } catch(e) {}
      cancelFlag = false;
      activeBackupId = null;
      var $btn = $self.addClass('loading').prop('disabled', true).find('.bksh-btn-text').text('Starting…').end();
      $('#bksh-cancel-backup').show();
      $('#bksh-progress-wrap').show();
      setProgress(2, 'Initialising…');
      $('#bksh-log').show().html('<div>Starting backup…</div>');

      var initData = { type: type, storage: storage, label: label, exclude_uploads: excUpl };

      request('backup_init', initData,
        function(data){
          activeBackupId = data.backup_id;
          showLog(data.log);
          if (cancelFlag) { doCancelCleanup($btn); return; }
          if (data.phase === 'finalise') {
            setProgress(90, 'Finalising…');
            doFinalise(data.backup_id, $btn);
          } else {
            setProgress(5, data.message || 'Archiving…');
            doChunk(data.backup_id, $btn);
          }
        },
        function(msg, log, rawData){
          showLog(log);
          if (rawData && rawData.limit_reached) {
            // Hide progress UI — nothing was actually started
            $('#bksh-cancel-backup').hide();
            $('#bksh-progress-wrap').hide();
            // Show the limit message clearly in the Log panel
            $('#bksh-log').show().html('');
            appendLog(['ERROR ' + msg]);
          }
          toast(msg, 'error');
          resetBtn($btn);
        }
      );
    });
  });

  var chunkInFlight  = false;  // prevent concurrent chunk requests
  var observeTimer   = null;   // setInterval handle for status polling
  var observeLogSeen = 0;      // number of log lines already shown during observe
  var pageHidden     = false;  // true while this tab is in the background

  // When the user switches away from the tab, mark the page as hidden so that
  // chunk XHR aborts are silently swallowed instead of showing "Network error".
  // The background runner keeps the backup alive; observeBackup() reconnects
  // automatically when the user returns.
  document.addEventListener('visibilitychange', function() {
    pageHidden = document.hidden;
  });

  /**
   * observeBackup — watch a running backup WITHOUT sending chunk requests.
   *
   * Called when:
   *  a) page loads with bksh.running_backup_id (user returned mid-backup)
   *  b) doChunk / doFinalise gets a network error and surrenders to the runner
   *
   * Polls get_status every 3 s, tails the log, updates the progress bar,
   * and cleans up when the backup finishes or fails.
   */
  function observeBackup(backupId) {
    // Guard: don't start two observers
    if (observeTimer) return;

    var $btn = $('#bksh-start-backup');
    $btn.addClass('loading').prop('disabled', true)
        .find('.bksh-btn-text').text('Backup running…');
    $('#bksh-cancel-backup').show();
    $('#bksh-progress-wrap').show();
    setProgress(5, 'Backup running in background…');
    $('#bksh-log').show().html('');
    activeBackupId = backupId;
    observeLogSeen = 0;

    function tick() {
      // 1. Tail the log
      $.post(AX, { action: 'bksh_get_backup_log', nonce: N, backup_id: backupId },
        function(r) {
          if (!r || !r.success) return;
          var lines = (r.data.log || '').split('\n').filter(Boolean);
          if (lines.length > observeLogSeen) {
            var newLines = lines.slice(observeLogSeen);
            observeLogSeen = lines.length;
            appendLog(newLines);
            // Estimate progress from log line ratio (rough but visible)
            var pct = Math.min(90, Math.round(5 + (observeLogSeen / Math.max(observeLogSeen + 20, 100)) * 85));
            setProgress(pct, 'Backup running…');
          }
        }
      );

      // 2. Poll status
      $.post(AX, { action: 'bksh_get_status', nonce: N, backup_id: backupId },
        function(r) {
          if (!r || !r.success) return;
          var d = r.data;
          if (d.status === 'completed') {
            clearInterval(observeTimer); observeTimer = null;
            setProgress(100, 'Complete!');
            toast('✓ Backup complete — ' + fmtSize(d.size), 'success');
            resetBtn($btn);
          } else if (d.status === 'failed' || d.status === 'cancelled') {
            clearInterval(observeTimer); observeTimer = null;
            setProgress(0, d.status === 'cancelled' ? 'Cancelled.' : 'Backup failed.');
            toast('Backup ' + d.status + '.', d.status === 'cancelled' ? 'info' : 'error');
            resetBtn($btn);
          }
          // still running/finalising → keep polling
        }
      );
    }

    tick(); // immediate first tick
    observeTimer = setInterval(tick, 3000);
  }

  function doChunk(backupId, $btn, retries){
    if (cancelFlag) { doCancelCleanup($btn); return; }
    if (chunkInFlight) return;  // already running, skip
    chunkInFlight = true;
    retries = retries || 0;

    $.ajax({
      url: AX, type: 'POST', timeout: 120000,
      data: { action: 'bksh_backup_chunk', nonce: N, backup_id: backupId },
      success: function(r) {
        chunkInFlight = false;
        if (!r || !r.success) {
          var msg = r && r.data && r.data.message ? r.data.message : 'Unknown error.';
          if (msg.toLowerCase().indexOf('cancel') >= 0) { doCancelCleanup($btn); return; }
          if (retries < 3) {
            appendLog(['[retry ' + (retries+1) + '] ' + msg]);
            setTimeout(function(){ doChunk(backupId, $btn, retries+1); }, 2000);
          } else {
            toast('Chunk failed after 3 retries: ' + msg, 'error');
            resetBtn($btn);
          }
          return;
        }
        var data = r.data;
        appendLog(data.log);
        if (cancelFlag) { doCancelCleanup($btn); return; }
        var pct = data.total > 0
          ? Math.min(5 + Math.round((data.offset / data.total) * 85), 90)
          : 50;
        setProgress(pct, 'Files: ' + (data.offset||0).toLocaleString() + ' / ' + (data.total||0).toLocaleString() + ' (' + pct + '%)');
        if (data.phase === 'finalise') { doFinalise(backupId, $btn); }
        else { doChunk(backupId, $btn, 0); }  // call directly, no setTimeout
      },
      error: function(xhr, status) {
        chunkInFlight = false;
        if (cancelFlag) { doCancelCleanup($btn); return; }
        // If the user switched tabs the browser aborts the XHR (status 0).
        // Silently switch to observe mode — no alarming toast needed.
        if (pageHidden || xhr.status === 0) {
          observeBackup(backupId);
          return;
        }
        var msg = status === 'timeout' ? 'Request timed out' : 'Network error (' + (xhr.status || 0) + ')';
        if (retries < 3) {
          appendLog(['[retry ' + (retries+1) + '] ' + msg + ' — retrying…']);
          setTimeout(function(){ doChunk(backupId, $btn, retries+1); }, 3000);
        } else {
          // After 3 retries the browser can't reach the server, but the
          // background runner is already continuing server-side.
          // Switch to observe mode: poll status + log every 3 s instead of
          // sending chunk requests. No resetBtn — the backup is still running.
          chunkInFlight = false;
          observeBackup(backupId);
        }
      }
    });
  }

  function doFinalise(backupId, $btn){
    // Disable (not hide) cancel during finalise — cancelling mid-pack causes corruption
    $('#bksh-cancel-backup').prop('disabled', true).text('Finalising…');
    setProgress(92, 'Packing archive…');
    request('backup_finalise', { backup_id: backupId },
      function(data){
        showLog(data.log);
        setProgress(100, 'Complete!');
        toast('\u2713 Backup complete \u2014 ' + fmtSize(data.size), 'success');
        if (data.pruned) {
          setTimeout(function(){
            toast('\u2139 Free version: oldest ' + data.pruned + ' backup(s) automatically removed. Max 5 kept.', 'info');
          }, 1500);
        }
        // resetBtn hides the Cancel button and clears all running state.
        // Must be called BEFORE we touch #bksh-progress-wrap so the Close
        // button is appended to a stable element.
        resetBtn($btn);
        // Show a Close button instead of auto-reloading.
        // Auto-reload was the root cause of this bug: the page reloaded before
        // the DB status had fully committed, so bksh.running_backup_id was still
        // set, observeBackup() fired, and the Cancel button re-appeared at 100%.
        var $pw = $('#bksh-progress-wrap');
        if (!$pw.find('.bksh-close-log').length) {
          $pw.append('<div style="margin-top:10px;text-align:right"><button class="bksh-btn bksh-btn-secondary bksh-btn-sm bksh-close-log">\u2715 Close</button></div>');
          $pw.find('.bksh-close-log').on('click', function() {
            $pw.fadeOut(300, function(){ location.reload(); });
          });
        }
        // Silently refresh the stats counters so totals update without a reload
        request('get_status', {},
          function(d){ if(d.totals){$('#bksh-stat-total').text(d.totals.total||0);$('#bksh-stat-size').text(fmtSize(d.totals.total_size||0));} },
          function(){}
        );
        // Auto-close after 60s if the user ignores the panel
        setTimeout(function() { $pw.fadeOut(600, function(){ location.reload(); }); }, 60000);
      },
      function(msg, log){
        // If the tab was hidden when finalise completed, the XHR was aborted.
        // Switch to observe mode — it will pick up the completed status on the next poll.
        if (pageHidden) { observeBackup(backupId); return; }
        showLog(log); toast('Finalise error: '+msg,'error'); resetBtn($btn);
      }
    );
  }

  function resetBtn($btn){
    if (observeTimer) { clearInterval(observeTimer); observeTimer = null; }
    $btn.removeClass('loading').prop('disabled',false).find('.bksh-btn-text').text('Run Backup Now');
    $('#bksh-cancel-backup').hide().prop('disabled',false).text('✕ Cancel').css('background','');
    cancelFlag = false;
    chunkInFlight = false;
    activeBackupId = null;
    observeLogSeen = 0;
  }

  function doCancelCleanup($btn){
    var bid = activeBackupId;
    cancelFlag = false;
    activeBackupId = null;
    resetBtn($btn);
    // Also restore the cancel button itself in case it was set to "Cancelling…"
    $('#bksh-cancel-backup').prop('disabled', false).text('✕ Cancel').hide();
    setProgress(0, 'Cancelled');
    $('#bksh-progress-fill').css('background','var(--shift-danger)');
    if (bid) {
      request('backup_cancel', { backup_id: bid }, function(){ toast('Backup cancelled.', 'info'); }, function(){});
    } else {
      toast('Backup cancelled.', 'info');
    }
    showLog([]);
    // Reset progress bar colour after 2s
    setTimeout(function(){ $('#bksh-progress-fill').css('background',''); $('#bksh-progress-wrap').hide(); }, 3000);
  }

  /* ── LOCAL STORAGE PATH ─────────────────────────────── */
  $(document).on('click', '#bksh-test-path', function(){
    var path = $('#bksh-backup-path').val().trim();
    var $res = $('#bksh-path-test-result').show().html('<div style="color:var(--shift-muted)">Testing path...</div>');
    request('test_backup_path', { path: path },
      function(d) {
        var cls = d.in_web_root ? 'bksh-alert-warning' : 'bksh-alert-success';
        $res.html('<div class="bksh-alert ' + cls + '"><span>' + (d.in_web_root ? '!' : '✓') + '</span><span>' + esc(d.message) + '<br><small>Disk free: ' + esc(d.disk_free) + '</small></span></div>');
      },
      function(msg) { $('#bksh-path-test-result').show().html('<div class="bksh-alert bksh-alert-error"><span>✗</span><span>' + esc(msg) + '</span></div>'); }
    );
  });

  $(document).on('click', '#bksh-local-storage-form [type=submit]', function(e){
    e.preventDefault();
    var path = $('#bksh-backup-path').val().trim();
    var $btn = $(this).addClass('loading').prop('disabled', true);
    request('save_backup_path', { path: path },
      function(d) {
        toast(d.message, 'success');
        $btn.removeClass('loading').prop('disabled', false);
        setTimeout(function(){ location.reload(); }, 1500);
      },
      function(msg) { toast(msg, 'error'); $btn.removeClass('loading').prop('disabled', false); }
    );
  });

  /* ══════════════════════════════════════════════════════
     MISC — Delete, Restore, Storage, Settings, Upload
  ══════════════════════════════════════════════════════ */

  /* ── BACKUP LOG VIEWER ──────────────────────────────── */
  var logRefreshTimer = null;

  $(document).on('click', '.bksh-view-log', function(){
    clearInterval(logRefreshTimer);
    var bid   = $(this).data('backup-id');
    var label = $(this).data('label') || bid;
    $('#bksh-log-viewer-label').text(label);
    $('#bksh-log-viewer-content').html('<div style="color:#6b7493;padding:20px">Loading log…</div>');
    $('#bksh-log-viewer-meta').text('');
    var _t2 = ($('.bksh-wrap').attr('data-bktheme') || 'dark'); $('#bksh-log-viewer-modal').attr('data-bktheme', _t2).addClass('open');
    loadBackupLog(bid, $(this).closest('tr').find('.badge-running').length > 0);
  });

  function loadBackupLog(bid, isRunning) {
    request('get_backup_log', { backup_id: bid },
      function(data) {
        var lines = (data.log || '').split('\n').filter(Boolean);
        var html  = lines.map(renderLogLine).join('');
        var $log  = $('#bksh-log-viewer-content');
        $log.html(html || '<div style="color:#4a5470;padding:20px">Log is empty.</div>');
        $('#bksh-log-viewer-meta').text(lines.length + ' lines' + (isRunning ? ' — live' : ''));
        $log.scrollTop($log[0].scrollHeight);
        if (isRunning) {
          logRefreshTimer = setInterval(function(){ loadBackupLog(bid, true); }, 3000);
        }
      },
      function(msg) {
        $('#bksh-log-viewer-content').html('<div style="color:#f87171;padding:20px">⚠ ' + esc(msg) + '</div>');
      }
    );
  }

  $(document).on('click', '#bksh-log-viewer-modal .bksh-modal-close, #bksh-log-viewer-modal', function(e){
    if (e.target === this || $(this).hasClass('bksh-modal-close')) {
      clearInterval(logRefreshTimer);
    }
  });

  /* ── CANCEL BACKUP ─────────────────────────────────── */
  $(document).on('click', '.bksh-reload-link', function(){
    try { sessionStorage.removeItem('bksh_last_backup'); } catch(e) {}
  });

  $(document).on('click', '#bksh-cancel-backup', function(){
    var $cancelSelf = $(this);
    bkshConfirm('Cancel Backup', 'Cancel the running backup? Partial files will be cleaned up.', 'Cancel Backup', function() {
      var $cancelBtn = $cancelSelf.prop('disabled', true).text('Cancelling…');
      cancelFlag = true;
      if (activeBackupId) {
        $.post(AX, { action: 'bksh_backup_cancel', nonce: N, backup_id: activeBackupId },
          function(r) {
            var msg = (r && r.data && r.data.message) ? r.data.message : 'Cancelled.';
            setTimeout(function(){
              if (cancelFlag) {
                cancelFlag = false;
                activeBackupId = null;
                setProgress(0, 'Cancelled');
                $('#bksh-progress-fill').css('background','var(--shift-danger)');
                $cancelBtn.prop('disabled', false).text('✕ Cancel').hide();
                toast(msg, 'info');
                resetBtn($('#bksh-start-backup'));
                setTimeout(function(){
                  $('#bksh-progress-fill').css('background','');
                  $('#bksh-progress-wrap').hide();
                }, 3000);
              }
            }, 500);
          }
        );
      }
    });
  });

  $(document).on('click', '.bksh-delete-backup', function(){
    var $row = $(this).closest('tr'), id = $(this).data('id');
    bkshConfirm('Delete Backup', 'Delete this backup permanently?', 'Delete', function() {
      request('delete_backup', {id:id},
        function(){ $row.fadeOut(300,function(){$row.remove();}); toast('Backup deleted.','success'); }, null);
    });
  });

  $(document).on('click', '#bksh-do-restore, .bksh-restore-backup', function(){
    var $restoreSelf = $(this);
    // The Restore page has the same IDs in the card and in the modal: read from the one that was clicked.
    var $scope = $restoreSelf.closest('#bksh-restore-modal, #bksh-restore-options-card');
    if (!$scope.length) $scope = $(document);
    bkshConfirm('Restore Backup', 'Restore this backup? Your site will be overwritten!', 'Restore', function() {
      var $btn = $restoreSelf.addClass('loading').prop('disabled',true);
      var $cancel = $('#bksh-restore-cancel-btn').prop('disabled', true);

    // Show progress bar + log in modal
    var $fill = $('#bksh-restore-progress-fill').css('background','');
    var $pct  = $('#bksh-restore-progress-pct');
    var $msg  = $('#bksh-restore-progress-msg');
    var $log  = $('#bksh-log').show().html('');
    $('#bksh-restore-progress-wrap').show();

    function setProgress(p, m) {
      $fill.css('width', p + '%');
      $pct.text(p + '%');
      if (m) { $msg.text(m); $log.html(renderLogLine(m)); }
    }

    var steps = [
      { pct:  5, msg: 'Extracting archive…',   delay:     0 },
      { pct: 30, msg: 'Restoring database…',    delay:  2500 },
      { pct: 70, msg: 'Restoring files…',       delay:  6000 },
      { pct: 90, msg: 'Finalising restore…',    delay: 12000 },
      { pct: 95, msg: 'Almost done…',           delay: 20000 },
    ];
    var timers = [];
    steps.forEach(function(s){
      timers.push(setTimeout(function(){ setProgress(s.pct, s.msg); }, s.delay));
    });

    $.ajax({
      url: AX, type: 'POST', timeout: 600000,
      data: {
        action: 'bksh_restore_backup', nonce: N,
        id:            $restoreSelf.data('id') || $scope.find('#bksh-restore-id').val() || '',
        file_path:     $scope.find('#bksh-restore-filepath').val() || '',
        new_url:       '',
        new_prefix:    '',
        restore_db:    $scope.find('#bksh-restore-db').is(':checked') ? 1 : 0,
        restore_files: $scope.find('#bksh-restore-files').is(':checked') ? 1 : 0,
      },
      success: function(r) {
        timers.forEach(clearTimeout);
        $btn.removeClass('loading').prop('disabled', false);
        $cancel.prop('disabled', false);
        if (r && r.success) {
          setProgress(100, 'Restore completed successfully.');
          $fill.css('background', 'var(--shift-success)');
          showLog(r.data.log);
          toast('Restore complete.', 'success');
          // Restore done — swap Cancel → Close, hide Start Restore
          $cancel.html('<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:14px;height:14px;flex-shrink:0" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg> Close').prop('disabled', false);
          $('#bksh-do-restore').hide();
        } else {
          var msg = r && r.data && r.data.message ? r.data.message : 'Unknown error.';
          var log = r && r.data && r.data.log ? r.data.log : [];
          $msg.text('Restore failed.');
          $fill.css('background', 'var(--shift-danger)');
          showLog(log);
          toast(msg, 'error');
        }
      },
      error: function(xhr, status) {
        timers.forEach(clearTimeout);
        $btn.removeClass('loading').prop('disabled', false);
        $cancel.prop('disabled', false);
        var msg = status === 'timeout' ? 'Request timed out — the restore may still be running. Check your site.' : 'Request failed (HTTP ' + xhr.status + ')';
        $msg.text('Request failed.');
        $fill.css('background', 'var(--shift-danger)');
        showLog([msg]);
        toast(msg, 'error');
      }
    });
    }); // end bkshConfirm
  });

  $(document).on('click', '.bksh-test-storage', function(){
    var $btn=$(this).addClass('loading').prop('disabled',true);
    request('test_storage',{storage:$(this).data('storage')},
      function(d){ toast(d.message,'success'); $btn.removeClass('loading').prop('disabled',false); },
      function(m){ toast(m,'error'); $btn.removeClass('loading').prop('disabled',false); }
    );
  });

  $(document).on('submit', '.bksh-settings-form', function(e){
    e.preventDefault();
    var group=$(this).data('group'), data={};
    $(this).serializeArray().forEach(function(f){ data[f.name]=f.value; });
    request('save_settings',{group:group,data:data}, function(){ toast('Settings saved!','success'); setTimeout(function(){ location.reload(); }, 800); }, null);
  });

  $(document).on('click', '.bksh-provider-card', function(){
    $('.bksh-provider-card').removeClass('active'); $(this).addClass('active');
    $('.bksh-storage-panel').hide(); $('#bksh-panel-'+$(this).data('provider')).show();
  });

  /* Modals */
  $(document).on('click','.bksh-modal-open',function(){
    var t=$(this).data('modal'), $m=$('#'+t);
    if($(this).data('id'))   $m.find('#bksh-restore-id').val($(this).data('id'));
    if($(this).data('path')) $m.find('#bksh-restore-filepath').val($(this).data('path'));
    
    // Reset progress + log state on each open
    $m.find('#bksh-restore-progress-wrap').hide();
    $m.find('#bksh-restore-progress-fill').css({ width: '0%', background: '' });
    $m.find('#bksh-restore-progress-pct').text('0%');
    $m.find('#bksh-restore-progress-msg').text('Starting…');
    $m.find('#bksh-log').hide().html('');
    $m.find('#bksh-restore-cancel-btn').prop('disabled', false).html('<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:14px;height:14px;flex-shrink:0;transition:transform 0.22s ease" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg> Close');
    $m.find('#bksh-do-restore').removeClass('loading').prop('disabled', false).show();

    // Inherit theme so modal renders in correct light/dark mode
    var _theme = ($('.bksh-wrap').attr('data-bktheme') || 'dark');
    $m.attr('data-bktheme', _theme);
    $m.addClass('open');
  });
  $(document).on('click','.bksh-modal-close',function(){ $(this).closest('.bksh-modal-overlay').removeClass('open'); });
  $(document).on('click','.bksh-modal-overlay',function(e){ if(e.target===this) $(this).removeClass('open'); });
  $(document).on('keydown',function(e){ if(e.key==='Escape') $('.bksh-modal-overlay').removeClass('open'); });

  /* Upload dropzone — backups page only (restore page has its own chunked handler below) */
  var _currentPage = new URLSearchParams(location.search).get('page') || '';
  var $dz=$('#bksh-dropzone');
  if($dz.length && _currentPage !== 'bksh-restore'){
    $dz.on('dragover',function(e){e.preventDefault();$dz.addClass('drag-over');});
    $dz.on('dragleave',function(){$dz.removeClass('drag-over');});
    $dz.on('drop',function(e){e.preventDefault();$dz.removeClass('drag-over');var f=e.originalEvent.dataTransfer.files[0];if(f)uploadFile(f);});
    $dz.on('click',function(){$('#bksh-file-input').click();});
    $(document).on('change','#bksh-file-input',function(){if(this.files[0])uploadFile(this.files[0]);});
  }
  function uploadFile(file){
    var fd=new FormData();
    fd.append('action','bksh_upload_backup'); fd.append('nonce',N); fd.append('backup_file',file);
    toast('Uploading…','info');
    $.ajax({url:AX,method:'POST',data:fd,processData:false,contentType:false,
      success:function(r){
        if(r.success){toast('Uploaded: '+file.name,'success');$('#bksh-restore-filepath').val(r.data.file_path);$('#bksh-upload-restore-card').show();}
        else toast((r.data&&r.data.message)||'Upload failed.','error');
      }
    });
  }

  /* ── Delete All Backups ── */
  window.bkshDeleteAllBackups = function() {
    bkshConfirm(
      'Delete ALL backups?',
      'This will permanently remove all backup files from disk and the database. This cannot be undone.',
      'Delete All',
      function() {
        toast('Deleting all backups…', 'info');
        request('delete_all_backups', {},
          function(d) {
            toast(d.message || 'All backups deleted.', 'success');
            setTimeout(function(){ location.reload(); }, 1500);
          },
          function(msg) { toast(msg, 'error'); }
        );
      }
    );
  };

  /* ── Reset Settings ── */
  window.bkshResetSettings = function() {
    bkshConfirm(
      'Reset all settings?',
      'All plugin settings will be restored to their defaults. This cannot be undone.',
      'Reset',
      function() {
        toast('Resetting settings…', 'info');
        request('reset_settings', {},
          function(d) {
            toast(d.message || 'Settings reset.', 'success');
            setTimeout(function(){ location.reload(); }, 1500);
          },
          function(msg) { toast(msg, 'error'); }
        );
      }
    );
  };

  /* ── Confirm Modal ── */
  function bkshConfirm(title, body, confirmLabel, btnClass, onConfirm) {
    if (typeof btnClass === 'function') { onConfirm = btnClass; btnClass = 'bksh-btn-danger'; }
    var theme = ($('.bksh-wrap').attr('data-bktheme') || 'dark');
    var $overlay = $('<div class="bksh-modal-overlay" style="display:flex;" data-bktheme="' + theme + '"></div>');
    var $modal = $([
      '<div class="bksh-modal" style="max-width:420px;width:100%">',
        '<div class="bksh-modal-header"><span class="bksh-modal-title">' + title + '</span></div>',
        '<div class="bksh-modal-body"><p style="margin:0;color:var(--shift-text2);font-size:14px;">' + body + '</p></div>',
        '<div class="bksh-modal-footer" style="display:flex;gap:8px;justify-content:flex-end;padding:16px 20px;">',
          '<button class="bksh-btn bksh-btn-secondary bksh-confirm-cancel">Cancel</button>',
          '<button class="bksh-btn ' + btnClass + ' bksh-confirm-ok">' + confirmLabel + '</button>',
        '</div>',
      '</div>'
    ].join(''));
    $overlay.append($modal);
    $('body').append($overlay);
    $overlay.on('click', '.bksh-confirm-cancel, .bksh-modal-overlay', function(e) {
      if (e.target === $overlay[0] || $(e.target).hasClass('bksh-confirm-cancel')) {
        $overlay.remove();
      }
    });
    $overlay.on('click', '.bksh-confirm-ok', function() {
      $overlay.remove();
      onConfirm();
    });
  }

  /* Init */
  $(function(){
    /* toast container created by header.php before applyTheme runs */
    var page=new URLSearchParams(location.search).get('page')||'';

    /* ── Observe a backup that is already running server-side ──────────────
       If the user navigated away during a backup and comes back, the
       background runner is already doing the work.  We must NOT send new
       chunk requests — that would race with the runner.
       Instead we just poll get_status + tail the log file every 3 s so the
       UI stays live, and we wait for status to become 'completed' / 'failed'.
    ─────────────────────────────────────────────────────────────────────── */
    if (bksh.running_backup_id) {
      observeBackup(bksh.running_backup_id);
    }
    $('.bksh-nav a').each(function(){
      var h=$(this).attr('href')||'';
      var m=new URLSearchParams(h.split('?')[1]||'').get('page')||'';
      if(m&&m===page) $(this).addClass('active');
    });

    if(page==='backshift'){
      setInterval(function(){
        request('get_status',{},
          function(d){ if(d.totals){$('#bksh-stat-total').text(d.totals.total||0);$('#bksh-stat-size').text(fmtSize(d.totals.total_size||0));} },
          function(){}
        );
      }, 30000);

      // sessionStorage reload-restore removed — backup complete state is now
      // shown in-place via the dismiss button; no reload race possible.
    }

    /* ══════════════════════════════════════════════════════
       CUSTOM SELECT — replaces native <select class="bksh-select">
       Panel is appended to <body> with position:fixed so it
       escapes every overflow:hidden ancestor (cards, quick-start).
    ══════════════════════════════════════════════════════ */

    var $openCsel = null;   // currently open custom select wrapper

    function bkshPositionPanel($wrap, $panel) {
      var rect = $wrap[0].getBoundingClientRect();
      var viewH = window.innerHeight;
      var panH  = Math.min(260, $panel.find('.bksh-csel__option').length * 38 + 2);
      var below = rect.bottom + 4 + panH;
      var top, openUp;
      if (below > viewH && rect.top - panH - 4 > 0) {
        // Not enough room below — open upward
        top    = rect.top - panH - 4 + window.scrollY;
        openUp = true;
      } else {
        top    = rect.bottom + 4 + window.scrollY;
        openUp = false;
      }
      $panel.css({
        position:  'absolute',
        top:       top + 'px',
        left:      (rect.left + window.scrollX) + 'px',
        width:     rect.width + 'px',
        zIndex:    999999,
        maxHeight: Math.min(260, openUp ? rect.top - 8 : viewH - rect.bottom - 8) + 'px',
      });
    }

    function bkshCloseAll() {
      if ($openCsel) {
        $openCsel.removeClass('bksh-csel--open');
        $openCsel.find('.bksh-csel__trigger').attr('aria-expanded','false');
        $openCsel = null;
      }
      // Remove all floating panels from body
      $('body > .bksh-csel__panel').remove();
    }

    function bkshBuildSelect($native) {
      if ($native.data('bksh-csel')) return;
      $native.data('bksh-csel', true);

      var isAuto = /width\s*:\s*auto/.test($native.attr('style') || '');

      // Re-use a pre-rendered wrapper if present, otherwise build one
      var preId  = $native.attr('id') || '';
      var $existing = preId ? $('[data-bksh-csel-prerender="' + preId.replace('bksh-backup-', 'backup-') + '"]') : $();
      var $wrap, $trigger;
      if ($existing.length) {
        $wrap    = $existing;
        $trigger = $wrap.find('.bksh-csel__trigger');
      } else {
        $wrap  = $('<div class="bksh-csel' + (isAuto ? ' bksh-csel--auto' : '') + '"></div>');
        var ew = $native[0].style.width;
        if (ew && ew !== 'auto') $wrap.css('width', ew);
        $trigger = $(
          '<div class="bksh-csel__trigger" tabindex="0" role="combobox" aria-haspopup="listbox" aria-expanded="false">' +
            '<span class="bksh-csel__label"></span>' +
            '<svg class="bksh-csel__arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>' +
          '</div>'
        );
        $wrap.append($trigger);
        $native.before($wrap);
      }
      $native.hide();

      // Panel lives on <body> so overflow:hidden parents never clip it
      var $panel = $('<div class="bksh-csel__panel" role="listbox"></div>');
      if ($native.data('csel-wide')) $panel.attr('data-csel-wide', '1');

      // Populate options from native select
      $native.find('option').each(function () {
        var $opt  = $(this);
        var $item = $(
          '<div class="bksh-csel__option' + ($opt.prop('disabled') ? ' bksh-csel__option--disabled' : '') + '" ' +
            'role="option" data-value="' + $('<div>').text($opt.val()).html() + '">' +
            $('<div>').text($opt.text()).html() +
          '</div>'
        );
        $panel.append($item);
      });

      // Only insert into DOM if not already pre-rendered there
      if (!$existing.length) {
        $wrap.append($trigger);
        $native.before($wrap);
      }
      // Capture the selected text before hiding, as some browsers return
      // empty for option:selected queries on hidden selects.
      var _initialTxt = $native.find('option:selected').first().text() || $native.find('option:first').text();
      var _initialVal = $native.val();
      $native.hide();

      function syncDisplay() {
        var val = $native.val() || _initialVal;
        var txt = $native.find('option[value="' + val + '"]').first().text() || $native.find('option:selected').first().text() || _initialTxt;
        $trigger.find('.bksh-csel__label').text(txt);
        $panel.find('.bksh-csel__option').each(function () {
          $(this).toggleClass('bksh-csel__option--selected', String($(this).data('value')) === String(val));
        });
        var firstVal = $native.find('option:first').val();
        $wrap.toggleClass('bksh-csel--active', val !== '' && val !== firstVal);
      }
      syncDisplay();

      function openPanel() {
        bkshCloseAll();
        $openCsel = $wrap;
        $wrap.addClass('bksh-csel--open');
        $trigger.attr('aria-expanded','true');
        // Copy current theme onto the panel so CSS variables resolve correctly
        // even though the panel lives on <body> outside .bksh-wrap
        var theme = $('.bksh-wrap').attr('data-bktheme') || 'dark';
        $panel.attr('data-bktheme', theme);
        $('body').append($panel);
        bkshPositionPanel($wrap, $panel);
      }
      function closePanel() {
        $wrap.removeClass('bksh-csel--open');
        $trigger.attr('aria-expanded','false');
        $panel.detach();  // remove from body without destroying it
        if ($openCsel && $openCsel[0] === $wrap[0]) $openCsel = null;
      }

      $trigger.on('click', function (e) {
        e.stopPropagation();
        if ($wrap.hasClass('bksh-csel--open')) closePanel(); else openPanel();
      });

      $trigger.on('keydown', function (e) {
        if (e.key === ' ' || e.key === 'Enter') { e.preventDefault(); if ($wrap.hasClass('bksh-csel--open')) closePanel(); else openPanel(); }
        if (e.key === 'Escape') closePanel();
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
          e.preventDefault();
          if (!$wrap.hasClass('bksh-csel--open')) { openPanel(); return; }
          var $opts = $panel.find('.bksh-csel__option:not(.bksh-csel__option--disabled)');
          var idx   = $opts.index($opts.filter('.bksh-csel__option--selected'));
          idx = e.key === 'ArrowDown' ? Math.min(idx+1,$opts.length-1) : Math.max(idx-1,0);
          $opts.eq(idx).trigger('click');
        }
      });

      $panel.on('click', '.bksh-csel__option:not(.bksh-csel__option--disabled)', function () {
        var val = String($(this).data('value'));
        $native.val(val).trigger('change');
        syncDisplay();
        closePanel();
        $trigger.focus();
      });

      // Re-position on scroll/resize in case the trigger moved
      $(window).on('scroll.csel resize.csel', function () {
        if ($wrap.hasClass('bksh-csel--open')) bkshPositionPanel($wrap, $panel);
      });

      $native.on('change.csel', syncDisplay);
    }

    // Convert all selects on page load
    $('select.bksh-select').each(function () { bkshBuildSelect($(this)); });

    // Close on outside click
    $(document).on('click.csel', function (e) {
      if (!$(e.target).closest('.bksh-csel, .bksh-csel__panel').length) bkshCloseAll();
    });

    // Escape key
    $(document).on('keydown.csel', function (e) {
      if (e.key === 'Escape') bkshCloseAll();
    });

    /* ══════════════════════════════════════════════════════
       DRAG & DROP IMPORT — chunked upload, no size limit.
       Splits the file into 5 MB slices client-side and
       POSTs each slice individually.  Works regardless of
       PHP upload_max_filesize / post_max_size settings.
    ══════════════════════════════════════════════════════ */
    (function () {
      var CHUNK_SIZE = 5 * 1024 * 1024;   // 5 MB per chunk
      var $zone      = $('#bksh-dropzone');
      var $input     = $('#bksh-file-input');
      if ( ! $zone.length ) return;

      /* ── Drag events ── */
      $zone.on('dragover dragenter', function (e) {
        e.preventDefault(); e.stopPropagation();
        $zone.addClass('drag-over');
      });
      $zone.on('dragleave dragend drop', function (e) {
        e.preventDefault(); e.stopPropagation();
        $zone.removeClass('drag-over');
      });
      $zone.on('drop', function (e) {
        var file = e.originalEvent.dataTransfer.files[0];
        if (file) handleFile(file);
      });

      /* ── Click to browse ── */
      $zone.on('click', function (e) {
        if (!$(e.target).hasClass('bksh-import-browse') && !$(e.target).closest('.bksh-import-browse').length) {
          if ($zone.hasClass('uploading')) return;
        }
        $input.trigger('click');
      });
      $zone.find('.bksh-import-browse').on('click', function (e) {
        e.stopPropagation();
        $input.trigger('click');
      });
      $input.on('change', function () {
        if (this.files[0]) handleFile(this.files[0]);
        this.value = ''; // reset so same file can be re-selected
      });

      /* ── Change / reset button ── */
      $('#bksh-upload-change').on('click', function () {
        resetUpload();
        $input.trigger('click');
      });

      /* ── Upload a file ── */
      function handleFile(file) {
        var ext = file.name.split('.').pop().toLowerCase();
        if (['zip', 'bksh'].indexOf(ext) === -1) {
          showError('Invalid file type. Please drop a .zip or .zip file.');
          return;
        }

        var uploadId    = 'imp-' + Date.now() + '-' + Math.random().toString(36).substr(2, 6);
        var totalChunks = Math.max(1, Math.ceil(file.size / CHUNK_SIZE));
        var uploaded    = 0;
        var startTime   = Date.now();
        var cancelled   = false;

        // Update UI
        $zone.addClass('uploading');
        $('#bksh-upload-progress').show();
        $('#bksh-upload-ready').hide();
        $('#bksh-upload-error').hide();
        $('#bksh-restore-options-card').hide();
        $('#bksh-up-filename').text(file.name);
        setProgress(0, 0, file.size, startTime);

        function uploadChunk(i) {
          if (cancelled) return;
          var start = i * CHUNK_SIZE;
          var slice = file.slice(start, start + CHUNK_SIZE);

          var fd = new FormData();
          fd.append('action',       'bksh_upload_chunk');
          fd.append('nonce',        N);
          fd.append('upload_id',    uploadId);
          fd.append('chunk_index',  i);
          fd.append('total_chunks', totalChunks);
          fd.append('filename',     file.name);
          fd.append('chunk',        slice, 'chunk');

          $.ajax({
            url:         AX,
            type:        'POST',
            data:        fd,
            contentType: false,
            processData: false,
            xhr: function () {
              var x = new XMLHttpRequest();
              x.upload.addEventListener('progress', function (e) {
                if (!e.lengthComputable) return;
                var done = uploaded + e.loaded;
                setProgress(done, i * CHUNK_SIZE, file.size, startTime);
              });
              return x;
            },
            success: function (r) {
              if (!r.success) { showError(r.data.message || 'Chunk upload failed.'); return; }
              uploaded = (i + 1) * CHUNK_SIZE;
              setProgress(Math.min(uploaded, file.size), Math.min(uploaded, file.size), file.size, startTime);

              if (i + 1 < totalChunks) {
                uploadChunk(i + 1);
              } else {
                assemble(uploadId, totalChunks, file.name, file.size);
              }
            },
            error: function (x, s, e) {
              showError('Network error on chunk ' + i + ': ' + e);
            },
          });
        }

        uploadChunk(0);
      }

      function assemble(uploadId, totalChunks, filename, fileSize) {
        $('#bksh-up-pct').text('Assembling…');
        $('#bksh-up-speed').text('');
        $('#bksh-up-eta').text('Please wait…');

        $.post(AX, {
          action:       'bksh_upload_assemble',
          nonce:        N,
          upload_id:    uploadId,
          total_chunks: totalChunks,
          filename:     filename,
        }, function (r) {
          $zone.removeClass('uploading');
          if (!r.success) { showError(r.data.message || 'Assembly failed.'); return; }

          // Success — `file_path` is the stored file name (no server path);
          // the restore handler looks it up in the backup directory.
          var uploadedFilename = r.data.file_path;
          $('#bksh-restore-options-card #bksh-restore-id').val(''); // forget any earlier selected backup
          $('#bksh-upload-progress').hide();
          $('#bksh-upload-ready').show();
          $('#bksh-upload-ready-name').text(filename);
          $('#bksh-upload-ready-size').text(fmtSize(fileSize));

          // Reveal restore options
          $('#bksh-restore-filepath').val(uploadedFilename);
          $('#bksh-restore-options-file').text(filename + ' — ' + fmtSize(fileSize));
          $('#bksh-restore-options-card').show();
          $('html, body').animate({ scrollTop: $('#bksh-restore-options-card').offset().top - 80 }, 400);
        });
      }

      function setProgress(done, chunkStart, total, startTime) {
        var pct = total > 0 ? Math.min(100, Math.round(done / total * 100)) : 0;
        $('#bksh-up-fill').css('width', pct + '%');
        $('#bksh-up-pct').text(pct + '%');

        var elapsed = (Date.now() - startTime) / 1000;
        if (elapsed > 0.5 && done > 0) {
          var bps  = done / elapsed;
          var rem  = total - done;
          var eta  = rem / bps;
          $('#bksh-up-speed').text(fmtSize(bps) + '/s');
          $('#bksh-up-eta').text(eta < 5 ? 'almost done…' : Math.ceil(eta) + 's remaining');
        }
      }

      function showError(msg) {
        $zone.removeClass('uploading');
        $('#bksh-upload-progress').hide();
        $('#bksh-upload-error').show();
        $('#bksh-upload-error-msg').text(msg);
      }

      function resetUpload() {
        $zone.removeClass('uploading drag-over');
        $('#bksh-upload-progress').hide();
        $('#bksh-upload-ready').hide();
        $('#bksh-upload-error').hide();
        $('#bksh-restore-options-card').hide();
        $('#bksh-up-fill').css('width', '0%');
        $('#bksh-up-pct').text('0%');
        $('#bksh-restore-filepath').val('');
      }

    })();

  /* ── Template chip clicks — pre-fill backup controls ── */
  $(document).on('click', '.bksh-tpl-chip', function(){
    $('.bksh-tpl-chip').removeClass('active');
    $(this).addClass('active');

    var opts = {};
    try { opts = JSON.parse($(this).data('opts') || '{}'); } catch(e) {}

    // Set type selector
    if (opts.type) {
      var $typeWrap = $('#bksh-backup-type').closest('.bksh-csel');
      if ($typeWrap.length) {
        var $opt = $typeWrap.find('.bksh-csel__option[data-value="'+opts.type+'"]');
        if ($opt.length) $opt.trigger('click');
      } else {
        $('#bksh-backup-type').val(opts.type).trigger('change');
      }
    }

    // Set label
    if (opts.label !== undefined) {
      $('#bksh-backup-label').val(opts.label);
    }

    // Set exclude uploads toggle
    if (opts.exclude_uploads !== undefined) {
      $('#bksh-exclude-uploads').prop('checked', !!opts.exclude_uploads);
    }

  });

  });

}(jQuery));