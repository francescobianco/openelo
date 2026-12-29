<?php
/**
 * OpenElo - Main Router
 */

define('SRC_PATH', dirname(__DIR__) . '/src');

// Helper function for asset paths (adds 'public/' prefix when accessed from root index.php)
function asset($path) {
    return (defined('ROOT_MODE') && ROOT_MODE ? 'public/' : '') . $path;
}

require_once SRC_PATH . '/config.php';
require_once SRC_PATH . '/lang.php';
require_once SRC_PATH . '/db.php';

session_start();

// Instructor authentication (chess school platform)
require_once SRC_PATH . '/auth.php';

// Initialize language before any output (sets cookie if needed)
initLang();
$lang = getCurrentLang();
$page = $_GET['page'] ?? 'home';

// Valid pages
// --- Tournament platform (current mission, Dec 2026) ---
// Accounts (register/login/...) are shared with the school platform below.
$tournamentPages = [
    'home', 'register', 'login', 'logout', 'verify', 'forgot_password', 'reset_password',
    'dashboard', 'account', 'tournaments', 'tournament_manage', 'tournament', 'explore',
    'admin_invite', 'api_v1',
];

// --- LEGACY: chess school platform (Aug 2026 mission) ---
// Kept fully working and reachable by URL, just no longer linked in the main nav.
// Its rosters can still be imported into a tournament (tournament_manage, players tab).
$schoolPages = [
    'home_school', 'dashboard_school', 'classes', 'class_detail', 'students', 'student_detail',
];

// --- Legacy OpenELO rating system (circuits / clubs / players / matches) ---
// Kept fully working and reachable by URL, just no longer linked in the main nav.
// Nothing here has been removed: this business logic will likely come back into
// the school product (a school joins a circuit, students become rated players).
$legacyPages = [
    'home_rating', 'circuits', 'clubs', 'players', 'matches', 'circuit', 'club', 'player',
    'player_history', 'create', 'submit', 'confirm', 'match', 'deletion', 'contact',
    'about', 'security', 'api', 'favorites', 'formulas',
];

$validPages = array_merge($tournamentPages, $schoolPages, $legacyPages);

if (!in_array($page, $validPages)) {
    $page = 'home';
}

// API returns JSON, handle separately
if ($page === 'api') {
    require_once SRC_PATH . '/pages/api.php';
    exit;
}

// Tournament JSON API (personal API keys, see src/pages/api_v1.php)
if ($page === 'api_v1') {
    require_once SRC_PATH . '/pages/api_v1.php';
    exit;
}

// Logout is a pure side effect + redirect: no layout needed
if ($page === 'logout') {
    require_once SRC_PATH . '/pages/logout.php';
    exit;
}

// Is the visitor an authenticated instructor? Drives the navigation below.
$currentInstructor = currentInstructor();

// Start output buffering for page content
ob_start();
require_once SRC_PATH . '/pages/' . $page . '.php';
$content = ob_get_clean();
?>
<!DOCTYPE html>
<html lang="<?= $lang ?>">
<head>
<?= getenv('HEAD_CUSTOM_HTML') ?: '' ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= __('site_title') ?> - <?= __('site_tagline') ?></title>
    <meta name="description" content="<?= __('site_description') ?>">
    <link rel="icon" type="image/x-icon" href="<?= asset('favicon.ico') ?>">
    <link rel="manifest" href="<?= asset('manifest.json') ?>">
    <meta name="theme-color" content="#7FB236">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="OpenELO">
    <link rel="apple-touch-icon" href="<?= asset('logo.png') ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Nunito:wght@400;600;700;800;900&display=swap">
    <link rel="stylesheet" href="<?= asset('style.css') ?>">
</head>
<body>
    <!-- Mobile menu overlay -->
    <div class="mobile-overlay" id="mobile-overlay" onclick="toggleMobileMenu()"></div>

    <div class="sticky-top">
    <?php if (APP_ENV !== ''): ?>
    <div class="env-banner"><?= $lang === 'it'
        ? 'Ambiente di ' . APP_ENV . ' identificato dalla chiave "' . strtoupper(APP_ENV) . '" — I dati potranno essere persi o cancellati senza preavviso'
        : ucfirst(APP_ENV) . ' environment identified by key "' . strtoupper(APP_ENV) . '" — Data may be lost or deleted without notice'
    ?></div>
    <?php endif; ?>

    <header class="header">
        <div class="header-inner">
            <a href="./" class="logo">
                <img src="<?= asset('logo.png') ?>" alt="OpenELO Logo" class="logo-img">
                <span class="logo-text">Open<span>ELO</span></span>
            </a>
            <div class="mobile-actions">
                <?php if ($currentInstructor): ?>
                <a href="?page=dashboard" class="nav-submit-btn <?= $page === 'dashboard' ? 'active' : '' ?>"><?= __('nav_dashboard') ?></a>
                <?php else: ?>
                <a href="?page=register" class="nav-submit-btn <?= $page === 'register' ? 'active' : '' ?>"><?= __('nav_register') ?></a>
                <?php endif; ?>
                <?php /* LEGACY (rating system) mobile CTA - kept for reference:
                <a href="?page=submit" class="nav-submit-btn <?= $page === 'submit' ? 'active' : '' ?>"><?= __('nav_submit_result') ?></a>
                */ ?>
                <button class="hamburger" id="hamburger" onclick="toggleMobileMenu()" aria-label="Menu">
                    <span></span>
                    <span></span>
                    <span></span>
                </button>
            </div>
            <nav class="nav" id="mobile-nav">
                <a href="./" class="nav-mobile-logo">
                    <img src="<?= asset('logo.png') ?>" alt="OpenELO Logo" style="height: 36px; width: 36px; vertical-align: middle;">
                    <span style="font-size: 1.3rem; font-weight: 900; color: var(--text-primary);">Open<span style="color: var(--brand-orange);">ELO</span></span>
                </a>
                <div class="nav-links">
                    <?php if ($currentInstructor): ?>
                    <!-- Tournament area (logged-in organizer) -->
                    <a href="?page=dashboard" <?= $page === 'dashboard' ? 'class="active"' : '' ?>><?= __('nav_dashboard') ?></a>
                    <a href="?page=tournaments" <?= in_array($page, ['tournaments', 'tournament_manage']) ? 'class="active"' : '' ?>><?= __('nav_tournaments') ?></a>
                    <a href="?page=explore" <?= in_array($page, ['explore', 'tournament']) ? 'class="active"' : '' ?>><?= __('nav_public_tournaments') ?></a>
                    <?php /* LEGACY (school mission) navigation - pages still live at these URLs:
                    <a href="?page=dashboard_school" <?= $page === 'dashboard_school' ? 'class="active"' : '' ?>><?= __('nav_dashboard') ?></a>
                    <a href="?page=classes" <?= in_array($page, ['classes', 'class_detail']) ? 'class="active"' : '' ?>><?= __('nav_classes') ?></a>
                    <a href="?page=students" <?= in_array($page, ['students', 'student_detail']) ? 'class="active"' : '' ?>><?= __('nav_students') ?></a>
                    */ ?>
                    <a href="?page=account" <?= $page === 'account' ? 'class="active"' : '' ?>><?= __('nav_account') ?></a>
                    <a href="?page=logout"><?= __('nav_logout') ?></a>
                    <?php else: ?>
                    <!-- Visitor -->
                    <a href="?page=explore" <?= in_array($page, ['explore', 'tournament']) ? 'class="active"' : '' ?>><?= __('nav_public_tournaments') ?></a>
                    <?php /* The About page still tells the rating-system story: unlinked from the
                            main nav until it is rewritten for the school mission (still live at
                            ?page=about and still linked in the footer):
                    <a href="?page=about" <?= $page === 'about' ? 'class="active"' : '' ?>><?= $lang === 'it' ? 'Chi Siamo' : 'About' ?></a>
                    */ ?>
                    <a href="?page=login" <?= $page === 'login' ? 'class="active"' : '' ?>><?= __('nav_login') ?></a>
                    <a href="?page=register" class="nav-submit-btn <?= $page === 'register' ? 'active' : '' ?>"><?= __('nav_register') ?></a>
                    <?php endif; ?>

                    <?php /* LEGACY (rating system) navigation - the pages are still live at these URLs,
                            they are just not part of the school-platform navigation any more:
                    <a href="?page=circuits" <?= $page === 'circuits' || $page === 'circuit' ? 'class="active"' : '' ?>><?= __('nav_circuits') ?></a>
                    <a href="?page=clubs" <?= $page === 'clubs' || $page === 'club' ? 'class="active"' : '' ?>><?= __('nav_clubs') ?></a>
                    <a href="?page=players" <?= $page === 'players' || $page === 'player' ? 'class="active"' : '' ?>><?= __('nav_players') ?></a>
                    <a href="?page=matches" <?= $page === 'matches' || $page === 'match' ? 'class="active"' : '' ?>><?= __('nav_matches') ?></a>
                    <a href="?page=create" <?= $page === 'create' ? 'class="active"' : '' ?>><?= __('nav_create') ?></a>
                    <a href="?page=submit" class="nav-submit-btn <?= $page === 'submit' ? 'active' : '' ?>"><?= __('nav_submit_result') ?></a>
                    */ ?>
                </div>
                <?php // Language switcher: hidden while FORCE_LANG pins the site to one language (we ship IT-only for now) ?>
                <?php if (!defined('FORCE_LANG') || FORCE_LANG === ''): ?>
                <div class="nav-separator"></div>
                <select class="lang-select" onchange="changeLang(this.value)">
                    <option value="en" <?= $lang === 'en' ? 'selected' : '' ?>>English</option>
                    <option value="it" <?= $lang === 'it' ? 'selected' : '' ?>>Italiano</option>
                </select>
                <?php endif; ?>
                <div id="pwa-install-block" class="pwa-install-block">
                    <div class="pwa-install-block-header">
                        <img src="<?= asset('logo.png') ?>" alt="OpenELO" class="pwa-install-block-logo">
                        <div>
                            <div class="pwa-install-block-name">Open<span>ELO</span></div>
                            <div class="pwa-install-block-sub">
                                <?= $lang === 'it' ? 'App gratuita' : 'Free app' ?>
                            </div>
                        </div>
                    </div>
                    <p class="pwa-install-block-desc">
                        <?= $lang === 'it'
                            ? 'Aggiungi OpenELO alla schermata home: accesso immediato con un tap, come una vera app.'
                            : 'Add OpenELO to your home screen for instant one-tap access, just like a native app.' ?>
                    </p>
                    <button id="pwa-install-btn" class="pwa-install-btn" style="display:none;" onclick="pwaInstall()">
                        <?= $lang === 'it' ? '🏠 Installa l\'app' : '🏠 Install the app' ?>
                    </button>
                    <p id="pwa-ios-hint" class="pwa-ios-hint" style="display:none;">
                        <?= $lang === 'it'
                            ? '&#8679; Tocca <strong>Condividi</strong> poi <strong>"Aggiungi a Home"</strong>'
                            : '&#8679; Tap <strong>Share</strong> then <strong>"Add to Home Screen"</strong>' ?>
                    </p>
                </div>
            </nav>
        </div>
    </header>
    </div>

    <main>
        <?= $content ?>
    </main>

    <footer class="footer">
        <p>
            <img src="<?= asset('logo.png') ?>" alt="OpenELO" style="height: 18px; width: 18px; vertical-align: middle; margin-right: 0; margin-top: -4px"> <strong style="color: #fff;">Open<span style="color: var(--brand-orange);">ELO</span></strong> <?= __('footer_text') ?><br class="footer-break"> <a href="https://github.com/francescobianco/openelo"><?= __('footer_github') ?></a>
            ~
            <a href="?page=about"><?= $lang === 'it' ? 'Chi Siamo' : 'About' ?></a>
            ~
            <a href="?page=formulas"><?= $lang === 'it' ? 'Formule e Circuiti' : 'Formulas & Circuits' ?></a>
            ~
            <a href="?page=contact"><?= $lang === 'it' ? 'Contatti' : 'Contact' ?></a>
            ~
            <a href="?page=security"><?= $lang === 'it' ? 'Sicurezza & Privacy' : 'Security & Privacy' ?></a>
        </p>
        <?php if (!defined('FORCE_LANG') || FORCE_LANG === ''): ?>
        <div class="footer-lang-select">
            <select class="lang-select" onchange="changeLang(this.value)">
                <option value="en" <?= $lang === 'en' ? 'selected' : '' ?>>English</option>
                <option value="it" <?= $lang === 'it' ? 'selected' : '' ?>>Italiano</option>
            </select>
        </div>
        <?php endif; ?>
    </footer>

    <script>
    // PWA install
    var _pwaPrompt = null;
    window.addEventListener('beforeinstallprompt', function(e) {
        e.preventDefault();
        _pwaPrompt = e;
        var btn = document.getElementById('pwa-install-btn');
        if (btn) btn.style.display = 'flex';
    });
    function pwaInstall() {
        if (!_pwaPrompt) return;
        _pwaPrompt.prompt();
        _pwaPrompt.userChoice.then(function() { _pwaPrompt = null; });
        var btn = document.getElementById('pwa-install-btn');
        if (btn) btn.style.display = 'none';
    }
    // If already installed as standalone, hide the whole install block
    var isStandalone = window.navigator.standalone || window.matchMedia('(display-mode: standalone)').matches;
    if (isStandalone) {
        var block = document.getElementById('pwa-install-block');
        if (block) block.style.display = 'none';
    }

    // iOS Safari hint (no beforeinstallprompt support)
    var isIos = /iphone|ipad|ipod/i.test(navigator.userAgent) && !window.navigator.standalone;
    if (isIos) {
        var hint = document.getElementById('pwa-ios-hint');
        if (hint) hint.style.display = 'block';
    }

    function changeLang(lang) {
        const url = new URL(window.location.href);
        url.searchParams.set('lang', lang);
        window.location.href = url.toString();
    }

    // Mobile menu toggle
    function toggleMobileMenu() {
        const nav = document.getElementById('mobile-nav');
        const hamburger = document.getElementById('hamburger');
        const overlay = document.getElementById('mobile-overlay');

        nav.classList.toggle('active');
        hamburger.classList.toggle('active');
        overlay.classList.toggle('active');

        if (nav.classList.contains('active')) {
            document.body.style.overflow = 'hidden';
        } else {
            document.body.style.overflow = '';
        }
    }

    // Modal management
    function openModal(modalId) {
        const modal = document.getElementById(modalId);
        if (modal) {
            modal.classList.add('active');
            document.body.style.overflow = 'hidden';
        }
    }

    function closeModal(modalId) {
        const modal = document.getElementById(modalId);
        if (modal) {
            modal.classList.remove('active');
            document.body.style.overflow = '';
        }
    }

    // Build mobile tab dropdowns from .tabs elements
    document.addEventListener('DOMContentLoaded', function() {
        document.querySelectorAll('.tabs').forEach(function(tabs) {
            var active = tabs.querySelector('.tab.active');
            if (!active) return;

            var dropdown = document.createElement('div');
            dropdown.className = 'tabs-dropdown';

            var trigger = document.createElement('button');
            trigger.className = 'tabs-dropdown-trigger';
            trigger.innerHTML = active.textContent.trim() + '<span class="tabs-chevron">&#9660;</span>';

            var menu = document.createElement('div');
            menu.className = 'tabs-dropdown-menu';

            tabs.querySelectorAll('.tab').forEach(function(link) {
                var a = document.createElement('a');
                a.href = link.href;
                a.textContent = link.textContent.trim();
                if (link.classList.contains('active')) a.classList.add('active');
                menu.appendChild(a);
            });

            trigger.addEventListener('click', function(e) {
                e.stopPropagation();
                menu.classList.toggle('open');
                trigger.classList.toggle('open');
            });

            document.addEventListener('click', function() {
                menu.classList.remove('open');
                trigger.classList.remove('open');
            });

            dropdown.appendChild(trigger);
            dropdown.appendChild(menu);
            tabs.parentNode.insertBefore(dropdown, tabs);
        });
    });

    // Close modal on overlay click
    document.addEventListener('click', function(e) {
        if (e.target.classList.contains('modal-overlay')) {
            closeModal(e.target.id);
        }
    });

    // Close modal on Escape key
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            const activeModal = document.querySelector('.modal-overlay.active');
            if (activeModal) {
                closeModal(activeModal.id);
            }
        }
    });

    // ── Favorites ────────────────────────────────────────────────
    function getCookie(name) {
        var v = document.cookie.match('(^|;) ?' + name + '=([^;]*)(;|$)');
        return v ? v[2] : null;
    }

    var FAV_COOKIE = 'openelo_favorites';

    function getFavs() {
        try { return JSON.parse(decodeURIComponent(getCookie(FAV_COOKIE) || '{}')) || {}; }
        catch(e) { return {}; }
    }

    function saveFavs(obj) {
        var d = new Date();
        d.setFullYear(d.getFullYear() + 10);
        document.cookie = FAV_COOKIE + '=' + encodeURIComponent(JSON.stringify(obj)) + ';expires=' + d.toUTCString() + ';path=/;SameSite=Lax';
    }

    function hasFavs() {
        var f = getFavs();
        return Object.keys(f).some(function(k) { return f[k] && f[k].length > 0; });
    }

    function toggleFavorite(type, id) {
        var f = getFavs();
        if (!f[type]) f[type] = [];
        var idx = f[type].indexOf(id);
        var adding = idx === -1;
        if (adding) f[type].push(id); else f[type].splice(idx, 1);
        if (f[type].length === 0) delete f[type];
        saveFavs(f);
        document.querySelectorAll('[data-fav-type="' + type + '"][data-fav-id="' + id + '"]').forEach(function(btn) {
            btn.classList.toggle('fav-active', adding);
            btn.textContent = adding ? '★' : '☆';
            btn.title = adding
                ? (document.documentElement.lang === 'it' ? 'Rimuovi dai preferiti' : 'Remove from favorites')
                : (document.documentElement.lang === 'it' ? 'Aggiungi ai preferiti' : 'Add to favorites');
        });
        updateHomeCTA();
    }

    function shareCurrentPage() {
        var url = window.location.href;
        var title = document.title;
        if (navigator.share) {
            navigator.share({ title: title, url: url });
        } else {
            navigator.clipboard.writeText(url).then(function() {
                var lang = document.documentElement.lang;
                alert(lang === 'it' ? 'Link copiato!' : 'Link copied!');
            });
        }
    }

    function updateHomeCTA() {
        var btn = document.getElementById('home-create-btn');
        if (!btn) return;
        if (hasFavs()) {
            btn.href = '?page=favorites';
            btn.textContent = document.documentElement.lang === 'it' ? '★ I tuoi preferiti' : '★ Your favorites';
        } else {
            btn.href = '?page=create&highlight=circuit';
            btn.textContent = btn.getAttribute('data-original-text') || btn.textContent;
        }
    }

    document.addEventListener('DOMContentLoaded', function() {
        // Restore star states
        var f = getFavs();
        document.querySelectorAll('[data-fav-type]').forEach(function(btn) {
            var type = btn.getAttribute('data-fav-type');
            var id = parseInt(btn.getAttribute('data-fav-id'));
            if (f[type] && f[type].indexOf(id) !== -1) {
                btn.classList.add('fav-active');
                btn.textContent = '★';
                btn.title = document.documentElement.lang === 'it' ? 'Rimuovi dai preferiti' : 'Remove from favorites';
            }
        });
        // Save original CTA text for toggle-back
        var ctaBtn = document.getElementById('home-create-btn');
        if (ctaBtn) ctaBtn.setAttribute('data-original-text', ctaBtn.textContent.trim());
        updateHomeCTA();
        // PWA: if standalone and has favs, go to favorites
        var isStandalone = window.navigator.standalone || window.matchMedia('(display-mode: standalone)').matches;
        if (isStandalone && hasFavs() && window.location.search === '') {
            window.location.replace('?page=favorites');
        }
    });
    </script>
<?= getenv('FOOTER_CUSTOM_HTML') ?: '' ?>
</body>
</html>
