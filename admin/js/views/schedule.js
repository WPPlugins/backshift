function bkshToggleSchedule(id, active) {
  jQuery.post(bksh.ajax_url, {
    action: 'bksh_toggle_schedule',
    nonce:  bksh.nonce,
    id:     id,
    active: active ? 1 : 0
  });
}

function bkshDeleteSchedule(id, btn) {
  if (!confirm('Delete this schedule?')) return;

  jQuery.post(bksh.ajax_url, {
    action: 'bksh_delete_schedule',
    nonce:  bksh.nonce,
    id:     id
  }, function(res) {
    if (res.success) {
      jQuery(btn).closest('.bksh-schedule-item')
        .fadeOut(300, function() { jQuery(this).remove(); location.reload(); });
    } else {
      alert(res.data ? res.data.message : 'Delete failed.');
    }
  });
}

jQuery('#bksh-schedule-form').on('submit', function(e) {
  e.preventDefault();

  var $btn = jQuery(this).find('[type=submit]');
  var originalText = $btn.html();
  $btn.prop('disabled', true).text('Saving…');

  var formData = {};
  jQuery(this).serializeArray().forEach(function(field) {
    formData[field.name] = field.value;
  });

  jQuery.post(
    bksh.ajax_url,
    Object.assign({
      action: 'bksh_save_schedule',
      nonce:  bksh.nonce
    }, formData),
    function(res) {
      if (res.success) {
        window.location.reload();
      } else {
        alert(res.data ? res.data.message : 'Failed to create schedule.');
        $btn.prop('disabled', false).html(originalText);
      }
    }
  ).fail(function() {
    alert('Request failed. Check your connection.');
    $btn.prop('disabled', false).html(originalText);
  });
});
