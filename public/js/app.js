(function () {
    var root = document.documentElement;
    var toggle = document.getElementById('navToggle');
    var nav = document.getElementById('sideNav');
    var overlay = document.getElementById('navOverlay');
    var themeButton = document.getElementById('themeToggle');
    var search = document.getElementById('tableSearch');

    // Theme preference is stored locally in this browser only.
    var savedTheme = null;
    try { savedTheme = localStorage.getItem('bhims-theme'); } catch (e) {}
    if (savedTheme === 'dark' || savedTheme === 'light') root.setAttribute('data-theme', savedTheme);
    function updateThemeIcon() {
        if (!themeButton) return;
        var dark = root.getAttribute('data-theme') === 'dark';
        themeButton.innerHTML = '<span class="theme-glyph">' + (dark ? '☀' : '☾') + '</span>';
        themeButton.setAttribute('aria-label', dark ? 'Switch to light theme' : 'Switch to dark theme');
    }
    
function updateThemeIcon() {
    if (!themeButton) return;

    var dark = root.getAttribute('data-theme') === 'dark';

    themeButton.innerHTML =
        '<span class="theme-glyph" aria-hidden="true">' +
        (dark ? '☀' : '☾') +
        '</span>';

    themeButton.setAttribute(
        'aria-label',
        dark ? 'Switch to light mode' : 'Switch to dark mode'
    );

    themeButton.setAttribute('aria-pressed', dark ? 'true' : 'false');
}
    

    function closeNav() {
        if (nav) nav.classList.remove('open');
        if (overlay) overlay.classList.remove('show');
    }
    if (toggle && nav && overlay) {
        toggle.addEventListener('click', function () {
            nav.classList.toggle('open');
            overlay.classList.toggle('show');
        });
        overlay.addEventListener('click', closeNav);
        nav.querySelectorAll('a').forEach(function (a) { a.addEventListener('click', closeNav); });
    }

    // Quick client-side filtering for the visible data tables; no data is sent anywhere.
    if (search) {
        search.addEventListener('input', function () {
            var query = search.value.trim().toLowerCase();
            document.querySelectorAll('.table-wrap table').forEach(function (table) {
                table.querySelectorAll('tr').forEach(function (row, index) {
                    if (index === 0) return;
                    row.hidden = query && !row.textContent.toLowerCase().includes(query);
                });
            });
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === '/' && !/INPUT|TEXTAREA|SELECT/.test(document.activeElement.tagName)) {
                event.preventDefault(); search.focus();
            }
            if (event.key === 'Escape' && document.activeElement === search) {
                search.value = ''; search.dispatchEvent(new Event('input')); search.blur();
            }
        });
    }
})();
document.addEventListener('submit', function (event) {
    var form = event.target;
    if (form && form.dataset.confirm && !window.confirm(form.dataset.confirm)) event.preventDefault();
});
