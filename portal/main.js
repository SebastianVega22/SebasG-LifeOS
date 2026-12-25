(function () {
  var apps = Array.isArray(window.VEYRADEV_APPS) ? window.VEYRADEV_APPS : [];
  var grid = document.getElementById('app-grid');
  var count = document.getElementById('app-count');
  var year = document.getElementById('year');

  if (count) {
    count.textContent = apps.length + (apps.length === 1 ? ' app' : ' apps');
  }
  if (year) {
    year.textContent = '© ' + new Date().getFullYear();
  }
  if (!grid) {
    return;
  }

  if (apps.length === 0) {
    grid.innerHTML =
      '<div class="app-card"><h3>Próximamente</h3><p>Las nuevas micro apps aparecerán aquí.</p></div>';
    return;
  }

  apps.forEach(function (app) {
    var card = document.createElement('article');
    card.className = 'app-card';
    card.style.setProperty('--accent', app.accent || '#3fbf8f');

    var tags = (app.tags || [])
      .map(function (tag) {
        return '<li>' + escapeHtml(tag) + '</li>';
      })
      .join('');

    card.innerHTML =
      '<div class="app-top">' +
      '<span class="app-icon" aria-hidden="true">' +
      escapeHtml(app.icon || app.name.slice(0, 1)) +
      '</span>' +
      '<span class="status">' +
      escapeHtml(app.status || 'online') +
      '</span>' +
      '</div>' +
      '<div>' +
      '<h3>' +
      escapeHtml(app.name) +
      '</h3>' +
      '<p>' +
      escapeHtml(app.description || '') +
      '</p>' +
      '</div>' +
      '<ul class="tags">' +
      tags +
      '</ul>' +
      '<a class="app-button" href="' +
      escapeHtml(app.url) +
      '">Abrir ' +
      escapeHtml(app.name) +
      ' <span aria-hidden="true">→</span></a>';

    grid.appendChild(card);
  });

  function escapeHtml(value) {
    return String(value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }
})();
