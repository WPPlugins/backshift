(function(){
  var STORAGE_KEY = 'bksh_theme';
  var COOKIE_KEY  = 'bksh_theme';
  var wrap  = document.querySelector('.bksh-wrap');
  var btn   = document.getElementById('bksh-theme-btn');
  var label = document.getElementById('bksh-theme-label');
  var sun   = document.getElementById('bksh-icon-sun');
  var moon  = document.getElementById('bksh-icon-moon');

  function setCookie(name, value) {
    var expires = new Date();
    expires.setFullYear(expires.getFullYear() + 1);
    document.cookie = name + '=' + value + '; path=/; expires=' + expires.toUTCString() + '; SameSite=Lax';
  }

  function applyTheme(theme) {
    if (!wrap) return;
    wrap.setAttribute('data-bktheme', theme);
    document.documentElement.setAttribute('data-bktheme', theme);
    // Propagate theme to all fixed/body-level elements that live outside .bksh-wrap
    document.querySelectorAll(
      '.bksh-modal-overlay, #bksh-toast-container, .bksh-csel__panel'
    ).forEach(function(el) {
      el.setAttribute('data-bktheme', theme);
    });
    if (theme === 'light') {
      if (sun)  sun.style.display  = 'none';
      if (moon) moon.style.display = '';
      if (label) label.textContent = 'Dark';
    } else {
      if (sun)  sun.style.display  = '';
      if (moon) moon.style.display = 'none';
      if (label) label.textContent = 'Light';
    }
  }

  var saved = 'dark';
  try { saved = localStorage.getItem(STORAGE_KEY) || 'dark'; } catch(e) {}
  if (!document.getElementById('bksh-toast-container')) {
    var _tc = document.createElement('div');
    _tc.id = 'bksh-toast-container';
    _tc.className = 'bksh-toast-container';
    document.body.appendChild(_tc);
  }
  applyTheme(saved);

  if (btn) {
    btn.addEventListener('click', function() {
      var next = (wrap.getAttribute('data-bktheme') || 'dark') === 'dark' ? 'light' : 'dark';
      applyTheme(next);
      try { localStorage.setItem(STORAGE_KEY, next); } catch(e) {}
      setCookie(COOKIE_KEY, next);
    });
  }

  document.addEventListener('DOMContentLoaded', function() {
    var links   = document.querySelectorAll('#bksh-nav a');
    var curPage = new URLSearchParams(window.location.search).get('page');
    links.forEach(function(a) {
      var p = new URL(a.href, window.location.origin).searchParams.get('page');
      if (p && p === curPage) a.classList.add('active');
    });
  });

  // Hamburger menu — direct, niet wachten op DOMContentLoaded
  var hamburger = document.getElementById('bksh-hamburger');
  var nav = document.getElementById('bksh-nav');

  function positionNav() {
    if (hamburger && nav && window.innerWidth <= 600) {
      var header = document.querySelector('.bksh-header');
      if (header) {
        var rect = header.getBoundingClientRect();
        nav.style.top = (rect.bottom) + 'px';
      }
    }
  }

  function checkMobile() {
    if (!hamburger || !nav) return;
    if (window.innerWidth <= 600) {
      hamburger.style.display = 'flex';
      positionNav();
    } else {
      hamburger.style.display = 'none';
      nav.classList.remove('is-open');
      nav.style.top = '';
    }
  }

  checkMobile();
  window.addEventListener('resize', checkMobile);
  window.addEventListener('scroll', positionNav);

  if (hamburger) {
    hamburger.addEventListener('click', function(e) {
      e.stopPropagation();
      positionNav();
      nav.classList.toggle('is-open');
    });
  }

  document.querySelectorAll('#bksh-nav a').forEach(function(a) {
    a.addEventListener('click', function() { nav.classList.remove('is-open'); });
  });

  document.addEventListener('click', function(e) {
    if (nav && hamburger && !nav.contains(e.target) && !hamburger.contains(e.target)) {
      nav.classList.remove('is-open');
    }
  });
})();
