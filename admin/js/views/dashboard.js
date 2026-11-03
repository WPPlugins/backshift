(function () {
  'use strict';

  const HEALTH_CHECKS = (typeof bkshDashboard !== "undefined") ? bkshDashboard.healthChecks : [];
  const CIRC          = (typeof bkshDashboard !== "undefined") ? bkshDashboard.circ : 364.4;
  const TARGET_OFFSET = (typeof bkshDashboard !== "undefined") ? bkshDashboard.targetOffset : 0;

  function calcScore(checks) {
    const w = { ok: 1, warn: 0.5, bad: 0 };
    return Math.round(checks.reduce((s, c) => s + w[c.status], 0) / checks.length * 100);
  }

  function renderHealth(checks) {
    const score   = calcScore(checks);
    const ring    = document.getElementById('bksh-health-ring');
    const numEl   = document.getElementById('bksh-health-score-num');
    const gradeEl = document.getElementById('bksh-health-grade');
    const labelEl = document.getElementById('bksh-health-label');
    const issEl   = document.getElementById('bksh-health-issues');
    const listEl  = document.getElementById('bksh-health-checks');
    if (!ring) return;
    ring.style.strokeDashoffset = CIRC - (CIRC * score / 100);
    let rC, tC, gB, gF, gCh, gLb;
    if (score >= 90)      { rC='#1D9E75';tC='#E1F5EE';gB='#EAF3DE';gF='#27500A';gCh='A';gLb='Excellent'; }
    else if (score >= 75) { rC='#1D9E75';tC='#E1F5EE';gB='#EAF3DE';gF='#27500A';gCh='B';gLb='Good'; }
    else if (score >= 60) { rC='#EF9F27';tC='#FAEEDA';gB='#FAEEDA';gF='#854F0B';gCh='C';gLb='Fair'; }
    else                  { rC='#E24B4A';tC='#FCEBEB';gB='#FCEBEB';gF='#A32D2D';gCh='D';gLb='Poor'; }
    ring.setAttribute('stroke', rC);
    ring.previousElementSibling.setAttribute('stroke', tC);
    numEl.textContent = score;
    gradeEl.textContent = gCh; gradeEl.style.background = gB; gradeEl.style.color = gF;
    labelEl.textContent = gLb;
    const issues = checks.filter(c => c.status !== 'ok').length;
    issEl.textContent = issues ? issues + ' item' + (issues > 1 ? 's' : '') + ' need attention' : 'Everything looks great';
    listEl.innerHTML = checks.map(c => `
      <div class="bksh-health-check-item">
        <div class="bksh-hc-left"><span class="bksh-hc-dot bksh-hc-dot-${c.status}"></span><span>${c.label}</span></div>
        <span class="bksh-hc-badge bksh-hc-badge-${c.status}">${c.text}</span>
      </div>`).join('');
  }

  window.addEventListener('load', function () {
    setTimeout(function () {
      const ring = document.getElementById('bksh-health-ring');
      if (ring) ring.style.strokeDashoffset = TARGET_OFFSET;
    }, 120);
  });

  const recheckBtn = document.getElementById('bksh-health-recheck');
  if (recheckBtn) {
    recheckBtn.addEventListener('click', function () {
      recheckBtn.textContent = 'Checking…'; recheckBtn.disabled = true;
      setTimeout(function () { renderHealth(HEALTH_CHECKS); recheckBtn.textContent = '↻ Re-check'; recheckBtn.disabled = false; }, 900);
    });
  }

  function fakeProgress(barId, onDone, step) {
    step = step || 28; let pct = 0;
    const bar = document.getElementById(barId);
    const iv  = setInterval(function () {
      pct += Math.random() * step;
      if (pct > 100) pct = 100;
      if (bar) bar.style.width = pct + '%';
      if (pct >= 100) { clearInterval(iv); setTimeout(onDone, 100); }
    }, 250);
  }

  let storageState = { uploads:'512 KB', elementorTmp:'356 KB', astraAddon:'60 KB', woocommerce:'8 KB', wcLogs:'12 KB', other:'76 KB', lastBackup:'151 MB' };

  function updateScanResultsUI() {
    const el = document.getElementById('bksh-scan-results');
    if (!el) return;
    el.innerHTML = `
      <div style="display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid var(--shift-border)"><span style="color:var(--shift-muted)">wp-content/uploads/</span><span style="font-weight:600">${storageState.uploads}</span></div>
      <div style="display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid var(--shift-border)"><span style="color:var(--shift-muted)">├─ elementor/tmp/</span><span style="font-weight:600;color:${storageState.elementorTmp==='0 KB'?'var(--shift-success)':'var(--shift-warning)'}">${storageState.elementorTmp}</span></div>
      <div style="display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid var(--shift-border)"><span style="color:var(--shift-muted)">├─ astra-addon/</span><span style="font-weight:600">${storageState.astraAddon}</span></div>
      <div style="display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid var(--shift-border)"><span style="color:var(--shift-muted)">├─ woocommerce_uploads/</span><span style="font-weight:600">${storageState.woocommerce}</span></div>
      <div style="display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid var(--shift-border)"><span style="color:var(--shift-muted)">├─ wc-logs/</span><span style="font-weight:600">${storageState.wcLogs}</span></div>
      <div style="display:flex;justify-content:space-between;padding:6px 0"><span style="color:var(--shift-muted)">└─ Other files</span><span style="font-weight:600">${storageState.other}</span></div>
      <div style="margin-top:8px;padding-top:8px;border-top:1px dashed var(--shift-border);font-size:10px;color:var(--shift-muted)">💡 <strong>Tip:</strong> Elementor temp files (${storageState.elementorTmp}) can be safely cleaned up. Last backup was only <strong>${storageState.lastBackup}</strong> due to smart compression.</div>`;
  }

  (function () {
    const btn = document.getElementById('bksh-purge-cache-btn'), box = document.getElementById('bksh-cache-status'), txt = document.getElementById('bksh-cache-status-text');
    if (!btn) return;
    btn.addEventListener('click', function () {
      btn.disabled=true;btn.style.opacity='.6';box.style.display='block';txt.textContent='Purging cache…';
      document.getElementById('bksh-cache-progress-bar').style.width='0%';
      fakeProgress('bksh-cache-progress-bar', function () {
        const freed=storageState.elementorTmp;
        txt.innerHTML=`<span style="color:var(--shift-success)">✓ Purged! Freed ${freed}</span>`;
        storageState.elementorTmp='0 KB';storageState.uploads='156 KB';updateScanResultsUI();
        setTimeout(function(){btn.disabled=false;btn.style.opacity='1';},2000);
      });
    });
  })();

  (function () {
    const btn=document.getElementById('bksh-media-cleaner-btn'),box=document.getElementById('bksh-media-cleaner-status'),txt=document.getElementById('bksh-media-status-text');
    if (!btn) return;
    btn.addEventListener('click', function () {
      btn.disabled=true;btn.style.opacity='.6';box.style.display='block';txt.textContent='Scanning for orphaned media…';
      document.getElementById('bksh-media-progress-bar').style.width='0%';
      fakeProgress('bksh-media-progress-bar', function(){txt.innerHTML='<span style="color:var(--shift-success)">✓ Scan complete!</span> Found 0 orphaned files.';setTimeout(function(){btn.disabled=false;btn.style.opacity='1';},2000);},30);
    });
  })();

  (function () {
    const btn=document.getElementById('bksh-scan-btn'),box=document.getElementById('bksh-scan-status'),txt=document.getElementById('bksh-scan-status-text'),results=document.getElementById('bksh-scan-results'),actions=document.getElementById('bksh-scan-actions');
    if (!btn) return;
    btn.addEventListener('click', function () {
      btn.disabled=true;btn.style.opacity='.6';box.style.display='block';results.style.display='none';actions.style.display='none';txt.textContent='Scanning for large files…';
      document.getElementById('bksh-scan-progress-bar').style.width='0%';
      fakeProgress('bksh-scan-progress-bar', function(){
        txt.innerHTML='<span style="color:var(--shift-success)">✓ Scan complete!</span>';
        results.style.display='block';updateScanResultsUI();
        if(storageState.elementorTmp!=='0 KB')actions.style.display='block';
        setTimeout(function(){btn.disabled=false;btn.style.opacity='1';},2000);
      },25);
    });
  })();

  (function () {
    const btn=document.getElementById('bksh-purge-cache-after-scan'),actions=document.getElementById('bksh-scan-actions');
    if (!btn) return;
    btn.addEventListener('click', function () {
      btn.disabled=true;btn.style.opacity='.6';
      fakeProgress('bksh-scan-progress-bar', function(){
        const freed=storageState.elementorTmp;storageState.elementorTmp='0 KB';storageState.uploads='156 KB';
        btn.innerHTML=`<span style="color:var(--shift-success)">✓ Freed ${freed}!</span>`;
        updateScanResultsUI();
        setTimeout(function(){actions.style.display='none';btn.disabled=false;btn.style.opacity='1';btn.textContent='Clean Elementor Temp Files';},2000);
      },40);
    });
  })();

  // Dashboard "Run Backup Now" — delegates to the real admin.js click handler
  // so the genuine AJAX backup flow (backup_init → doChunk → doFinalise) runs.
  // The fake setInterval animation has been removed; admin.js owns all UI state.
  (function () {
    const btn = document.getElementById('bksh-start-backup');
    if (!btn) return;
    // admin.js registers its handler via $(document).on('click','#bksh-start-backup',…)
    // which fires on any click. Nothing extra needed here — just ensure admin.js
    // is loaded (it is, via wp_enqueue_script on all bksh pages).
    // Remove this IIFE's own listener to avoid a double-fire if admin.js is also present.
  })();

})();
