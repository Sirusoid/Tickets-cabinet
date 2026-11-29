<?php
// includes/sidebar.php
// Модуль бокового меню. Header перед подключением устанавливает $sidebar_active = $active_menu (опционально).

require_once __DIR__ . '/settings_manager.php';
require_once __DIR__ . '/permissions.php';

$active = $sidebar_active ?? null;
$currentPath = (string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$settingsPages = function_exists('settings_pages_map') ? settings_pages_map() : [];
$isSettingsPath = strpos($currentPath, '/settings/') === 0;
$currentRole = trim((string)($_SESSION['user']['role'] ?? ''));
$isAllowed = function ($permKey, $fallback = false) use ($pdo) {
  if ($permKey === null || $permKey === '') {
    return (string)($_SESSION['user']['role'] ?? '') === 'admin';
  }
  return isset($pdo) && $pdo instanceof PDO
    ? user_has_permission($pdo, (string)$permKey, (bool)$fallback)
    : false;
};

// Основное меню (простые ссылки)
$menu = [
  ['id'=>'dashboard','href'=>'/dashboard.php','label'=>'Панель','perm'=>'dashboard','icon'=>'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M3 13h8V3H3v10zM3 21h8v-6H3v6zM13 21h8V11h-8v10zM13 3v6h8V3h-8z" fill="currentColor"/></svg>'],
  ['id'=>'reports','href'=>'/reports/sales.php','label'=>'Отчёты','perm'=>'reports','icon'=>'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 19V5M4 19h16M8 16v-5M12 16V7M16 16v-8M20 16v-4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>'],
  ['id'=>'sales_analytics','href'=>'/reports/analytics.php','label'=>'Аналитика','perm'=>'sales_analytics','icon'=>'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 19V5M4 19h16M8 16v-5M12 16V9M16 16V6M20 16v-3" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><path d="m7 8 4-3 4 2 4-4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>'],
  ['id'=>'cash','href'=>'/cash/index.php','label'=>'Касса','perm'=>'cash','icon'=>'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M3 7h18v10H3z" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><path d="M7 11h10M7 15h6" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><rect x="16" y="3" width="5" height="4" rx="1" fill="currentColor"/></svg>'],
  ['id'=>'cashier_manual','href'=>'/admin/cashier_manual.php','label'=>'Руководство кассира','perm'=>'cashier_manual','icon'=>'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 4.5A2.5 2.5 0 0 1 7.5 2H19v18H7.5A2.5 2.5 0 0 0 5 22.5v-18z" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/><path d="M8 6h7M8 10h7M8 14h5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>'],
  ['id'=>'schedule','href'=>'/schedule/list.php','label'=>'Расписание','perm'=>'schedule','icon'=>'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M7 11h10M7 15h6M3 7h18M8 3v4M16 3v4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>'],
  ['id'=>'events','href'=>'/events/list.php','label'=>'Спектакли','perm'=>'events','icon'=>'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 7h16v10H4z" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>'],
  ['id'=>'tickets','href'=>'/tickets/list.php','label'=>'Билеты','perm'=>'tickets','icon'=>'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M21 10V7a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v3a2 2 0 0 1 0 4v3a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-3a2 2 0 0 1 0-4z" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>'],
  ['id'=>'scanner','href'=>'/scanner.php','label'=>'Сканер QR','perm'=>'scanner','icon'=>'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 4h5v2H6v3H4V4zm11 0h5v5h-2V6h-3V4zM4 15h2v3h3v2H4v-5zm14 0h2v5h-5v-2h3v-3zM8 8h3v3H8V8zm5 0h3v3h-3V8zm-5 5h3v3H8v-3zm5 0h3v3h-3v-3z" fill="currentColor"/></svg>'],
  ['id'=>'promo_codes','href'=>'/promo_codes.php','label'=>'Промокоды','perm'=>'promo_codes','icon'=>'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M20.6 13.4 13.4 20.6a2 2 0 0 1-2.8 0L3.4 13.4a2 2 0 0 1 0-2.8l7.2-7.2A2 2 0 0 1 12 2.8h7a2 2 0 0 1 2 2v7a2 2 0 0 1-.4 1.6z" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/><circle cx="16" cy="8" r="1.4" fill="currentColor"/></svg>'],
  ['id'=>'refunds','href'=>'/refunds/list.php','label'=>'Возвраты','perm'=>'refunds','icon'=>'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 7h12a4 4 0 1 1-4 4H8M4 7l3-3M4 7l3 3M20 17H8a4 4 0 1 1 4-4h4M20 17l-3-3M20 17l-3 3" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>'],
  ['id'=>'customers','href'=>'/customers/list.php','label'=>'Клиенты','perm'=>'customers','icon'=>'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M16 20v-1.5c0-2.2-1.8-4-4-4H7c-2.2 0-4 1.8-4 4V20M9.5 10.5a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM17 3.5a3.5 3.5 0 1 1 0 7M17 14.5h1c2.2 0 4 1.8 4 4V20" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>'],
  ['id'=>'actors','href'=>'/actors/list.php','label'=>'Актёры','perm'=>'actors','icon'=>'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 2a4 4 0 1 0 0 8 4 4 0 0 0 0-8zm-7 18c0-3.866 3.582-7 8-7s8 3.134 8 7v1H5v-1z" fill="currentColor"/></svg>'],
  ['id'=>'halls','href'=>'/halls/list.php','label'=>'Залы','perm'=>'halls','icon'=>'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M3 21h18M5 3v18M19 3v18" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>'],
  ['id'=>'error_logs','href'=>'/admin/error_logs.php','label'=>'Логи ошибок','perm'=>'error_logs','icon'=>'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3 3 20h18L12 3z" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/><path d="M12 9v5M12 17h.01" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>'],
];
if ($currentRole === 'admin') {
  $menu[] = ['id'=>'bcc_refunds','href'=>'/admin/bcc_refunds.php','label'=>'Возвраты BCC','perm'=>null,'icon'=>'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2" stroke="currentColor" stroke-width="1.5"/><path d="M3 10h18M9 15H6m0 0 2-2m-2 2 2 2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>'];
  $menu[] = ['id'=>'audit','href'=>'/admin/audit.php','label'=>'Журнал действий','perm'=>null,'icon'=>'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M6 3h12a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z" stroke="currentColor" stroke-width="1.5"/><path d="M8 8h8M8 12h8M8 16h5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>'];
  $menu[] = ['id'=>'email_test','href'=>'/admin/email_test.php','label'=>'Тест email','perm'=>null,'icon'=>'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 6h16v12H4z" stroke="currentColor" stroke-width="1.5"/><path d="m4 7 8 6 8-6" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>'];
  $menu[] = ['id'=>'maintenance','href'=>'/admin/maintenance.php','label'=>'Обслуживание','perm'=>null,'icon'=>'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>'];
}

$settingsPermMap = [
  'general' => 'settings_general',
  'interface' => 'settings_interface',
  'tickets' => 'settings_tickets',
  'discounts' => 'settings_discounts',
  'payment' => 'settings_payment',
  'notifications' => 'settings_notifications',
  'email' => 'settings_email',
  'security' => 'settings_security',
  'users' => 'settings_users',
  'permissions' => 'settings_permissions',
];

$allowedSettingsLinks = [];
foreach ($settingsPages as $slug => $cfg) {
  $perm = $settingsPermMap[$slug] ?? null;
  if ($isAllowed($perm, false)) {
    $allowedSettingsLinks[$slug] = $cfg;
  }
}

$hasSettingsLinks = !empty($allowedSettingsLinks);
$isSettingsExpanded = $isSettingsPath ? 'true' : 'false';
?>
<aside class="admin-sidebar" id="admin-sidebar" aria-hidden="false">
  <div class="sidebar-inner">
    <div class="sidebar-menu-wrap">
      <button
        type="button"
        id="sidebar-scroll-up"
        class="sidebar-scroll-btn sidebar-scroll-btn--up"
        aria-label="Прокрутить меню вверх"
        aria-hidden="true"
        tabindex="-1"
        title="Прокрутить вверх"
      >
        <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
          <path d="M6 15l6-6 6 6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
      </button>

      <nav class="sidebar-menu" id="sidebar-menu" role="navigation" aria-label="Главная навигация">
        <?php foreach ($menu as $item):
          if (!$isAllowed($item['perm'] ?? null, false)) {
            continue;
          }
          $isActive = ($active === $item['id']) ? ' is-active' : '';
        ?>
          <a role="button" href="<?= h($item['href']) ?>" class="sidebar-button<?= $isActive ?>" data-menu-id="<?= h($item['id']) ?>" data-tooltip="<?= h($item['label']) ?>" aria-label="<?= h($item['label']) ?>">
            <span class="sidebar-button__icon" aria-hidden="true"><?= $item['icon'] ?></span>
            <span class="sidebar-button__label"><?= h($item['label']) ?></span>
          </a>
        <?php endforeach; ?>
      </nav>

      <button
        type="button"
        id="sidebar-scroll-down"
        class="sidebar-scroll-btn sidebar-scroll-btn--down"
        aria-label="Прокрутить меню вниз"
        aria-hidden="true"
        tabindex="-1"
        title="Прокрутить вниз"
      >
        <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
          <path d="M6 9l6 6 6-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
      </button>
    </div>

    <!-- Нижняя группа: Настройки и Выход -->
    <div class="sidebar-bottom">
      <?php if ($hasSettingsLinks): ?>
      <button
        type="button"
        id="sidebar-settings-toggle"
        class="sidebar-button sidebar-button--muted sidebar-settings-toggle<?= ($active === 'settings' || $isSettingsPath ? ' is-active' : '') ?>"
        aria-expanded="<?= h($isSettingsExpanded) ?>"
        aria-controls="sidebar-settings-submenu"
        data-tooltip="Настройки"
        aria-label="Настройки"
      >
        <span class="sidebar-button__icon" aria-hidden="true">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 15.5A3.5 3.5 0 1 0 12 8.5a3.5 3.5 0 0 0 0 7z" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09a1.65 1.65 0 0 0-1-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09c.67 0 1.2-.5 1.51-1a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06c.5.5 1.2.67 1.82.33.5-.28 1.1-.44 1.51-1V3a2 2 0 0 1 4 0v.09c.41.56 1.01.72 1.51 1 .62.34 1.32.17 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06c-.28.5-.44 1.1-.33 1.82.28.5.44 1.1 1 1.51H21a2 2 0 0 1 0 4h-.09c-.56 0-1.2.5-1.51 1z" stroke="currentColor" stroke-width="1.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
        </span>
        <span class="sidebar-button__label">Настройки</span>
        <span class="sidebar-settings-toggle__caret" aria-hidden="true">▾</span>
      </button>
      <?php endif; ?>

      <?php if ($hasSettingsLinks): ?>
        <div
          id="sidebar-settings-submenu"
          class="sidebar-submenu<?= $isSettingsExpanded !== 'true' ? ' is-collapsed' : '' ?>"
          aria-label="Разделы настроек"
        >
          <?php foreach ($allowedSettingsLinks as $slug => $cfg):
            $path = (string)($cfg['path'] ?? '#');
            $subActive = $currentPath === $path;
          ?>
            <a href="<?= h($path) ?>" class="sidebar-submenu__link<?= $subActive ? ' is-active' : '' ?>">
              <?= h($cfg['label'] ?? $slug) ?>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <form id="logoutForm" method="post" action="/logout.php" style="margin:0;">
        <input type="hidden" name="csrf_token" value="<?= h($csrf_token ?? '') ?>">
        <button id="logoutButton" type="button" class="sidebar-button sidebar-button--muted" style="width:100%; text-align:left; border:none; background:transparent;" data-tooltip="Выход" aria-label="Выход">
          <span class="sidebar-button__icon" aria-hidden="true">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M16 17l5-5-5-5M21 12H9" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><path d="M13 19H6a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2h7" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
          </span>
          <span class="sidebar-button__label">Выход</span>
        </button>
      </form>
    </div>
  </div>
  <button
    type="button"
    id="sidebar-resize-handle"
    class="sidebar-resize-handle"
    aria-label="Свернуть или изменить ширину меню"
    aria-expanded="true"
    title="Клик — свернуть в иконки или развернуть; перетаскивание — изменить ширину"
  >
    <svg class="sidebar-resize-handle__icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
      <path d="M15 6l-6 6 6 6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
    </svg>
  </button>
  <div id="sidebar-tooltip" class="sidebar-tooltip" role="tooltip" aria-hidden="true"></div>
</aside>

<script>
(function(){
  var toggle = document.getElementById('sidebar-toggle');
  var sidebar = document.getElementById('admin-sidebar');
  var menuEl = document.getElementById('sidebar-menu');
  var scrollUpBtn = document.getElementById('sidebar-scroll-up');
  var scrollDownBtn = document.getElementById('sidebar-scroll-down');
  var resizeHandle = document.getElementById('sidebar-resize-handle');
  var tooltipEl = document.getElementById('sidebar-tooltip');
  var settingsToggle = document.getElementById('sidebar-settings-toggle');
  var settingsSubmenu = document.getElementById('sidebar-settings-submenu');

  var STORAGE_COLLAPSED_KEY = 'zhassahna_sidebar_collapsed';
  var STORAGE_WIDTH_KEY = 'zhassahna_sidebar_width';
  var STORAGE_SCROLL_KEY = 'zhassahna_sidebar_scroll_top';
  var DEFAULT_WIDTH = 220;
  var MIN_WIDTH = 170;
  var MAX_WIDTH = 360;
  var COLLAPSE_DRAG_THRESHOLD = 125;
  var TOOLTIP_DELAY_MS = 80;

  var mobileSidebarQuery = typeof window.matchMedia === 'function'
    ? window.matchMedia('(max-width: 768px)')
    : null;

  function isMobileViewport() {
    return mobileSidebarQuery ? mobileSidebarQuery.matches : window.innerWidth <= 768;
  }

  function clampWidth(width) {
    return Math.max(MIN_WIDTH, Math.min(MAX_WIDTH, Math.round(width)));
  }

  function readSavedWidth() {
    try {
      var raw = window.localStorage ? window.localStorage.getItem(STORAGE_WIDTH_KEY) : null;
      var parsed = raw ? parseInt(raw, 10) : NaN;
      return Number.isFinite(parsed) ? clampWidth(parsed) : DEFAULT_WIDTH;
    } catch (e) {
      return DEFAULT_WIDTH;
    }
  }

  function readSavedCollapsed() {
    try {
      return window.localStorage ? window.localStorage.getItem(STORAGE_COLLAPSED_KEY) === '1' : false;
    } catch (e) {
      return false;
    }
  }

  function writeStorage(key, value) {
    try {
      if (window.localStorage) {
        window.localStorage.setItem(key, value);
      }
    } catch (e) {
      // Ignore storage errors in restricted contexts.
    }
  }

  function readSavedScrollTop() {
    try {
      var raw = window.localStorage ? window.localStorage.getItem(STORAGE_SCROLL_KEY) : null;
      var parsed = raw ? parseInt(raw, 10) : NaN;
      return Number.isFinite(parsed) && parsed > 0 ? parsed : 0;
    } catch (e) {
      return 0;
    }
  }

  function saveSidebarScrollTop() {
    if (!menuEl) {
      return;
    }
    writeStorage(STORAGE_SCROLL_KEY, String(Math.max(0, Math.round(menuEl.scrollTop))));
  }

  var savedWidth = readSavedWidth();

  function applyDesktopWidth(width) {
    document.documentElement.style.setProperty('--sidebar-width', clampWidth(width) + 'px');
  }

  function setCollapsedState(collapsed, persist) {
    if (!sidebar) {
      return;
    }
    var isCollapsed = Boolean(collapsed);
    var isMobile = isMobileViewport();

    document.body.classList.toggle('sidebar-collapsed', isCollapsed);
    sidebar.setAttribute('aria-hidden', isMobile && isCollapsed ? 'true' : 'false');

    var expandedAttr = isCollapsed ? 'false' : 'true';
    if (toggle) {
      toggle.setAttribute('aria-expanded', expandedAttr);
    }
    if (resizeHandle) {
      resizeHandle.setAttribute('aria-expanded', expandedAttr);
      resizeHandle.setAttribute(
        'title',
        isCollapsed
          ? 'Клик — развернуть меню; потяните вправо — задать ширину'
          : 'Клик — свернуть в иконки; перетаскивание — изменить ширину'
      );
    }

    if (persist && !isMobile) {
      writeStorage(STORAGE_COLLAPSED_KEY, isCollapsed ? '1' : '0');
    }

    if (!isCollapsed || isMobile) {
      hideSidebarTooltip();
    }

    if (typeof window.requestAnimationFrame === 'function') {
      window.requestAnimationFrame(updateScrollButtons);
    } else {
      updateScrollButtons();
    }
  }

  var tooltipTimer = null;
  var activeTooltipTarget = null;

  function hideSidebarTooltip() {
    if (tooltipTimer) {
      clearTimeout(tooltipTimer);
      tooltipTimer = null;
    }
    activeTooltipTarget = null;
    if (tooltipEl) {
      tooltipEl.classList.remove('is-visible');
      tooltipEl.setAttribute('aria-hidden', 'true');
    }
  }

  function showSidebarTooltip(target) {
    if (!tooltipEl || !target || isMobileViewport() || !document.body.classList.contains('sidebar-collapsed')) {
      return;
    }
    var text = target.getAttribute('data-tooltip');
    if (!text) {
      return;
    }
    var rect = target.getBoundingClientRect();
    if (rect.height <= 0 || rect.width <= 0) {
      return;
    }
    tooltipEl.textContent = text;
    tooltipEl.style.left = Math.round(rect.right + 10) + 'px';
    tooltipEl.style.top = Math.round(rect.top + rect.height / 2) + 'px';
    tooltipEl.setAttribute('aria-hidden', 'false');
    tooltipEl.classList.add('is-visible');
  }

  function scheduleSidebarTooltip(target) {
    if (!tooltipEl || !target || isMobileViewport() || !document.body.classList.contains('sidebar-collapsed')) {
      return;
    }
    if (activeTooltipTarget === target && tooltipEl.classList.contains('is-visible')) {
      return;
    }
    if (tooltipTimer) {
      clearTimeout(tooltipTimer);
    }
    activeTooltipTarget = target;
    tooltipTimer = setTimeout(function() {
      tooltipTimer = null;
      if (activeTooltipTarget === target) {
        showSidebarTooltip(target);
      }
    }, TOOLTIP_DELAY_MS);
  }

  if (sidebar && tooltipEl) {
    sidebar.addEventListener('mouseover', function(event) {
      var btn = event.target && event.target.closest ? event.target.closest('.sidebar-button[data-tooltip]') : null;
      if (!btn || !sidebar.contains(btn)) {
        return;
      }
      if (event.relatedTarget && btn.contains(event.relatedTarget)) {
        return;
      }
      scheduleSidebarTooltip(btn);
    });

    sidebar.addEventListener('mouseout', function(event) {
      var btn = event.target && event.target.closest ? event.target.closest('.sidebar-button[data-tooltip]') : null;
      if (!btn) {
        return;
      }
      if (event.relatedTarget && btn.contains(event.relatedTarget)) {
        return;
      }
      if (activeTooltipTarget === btn) {
        hideSidebarTooltip();
      }
    });

    sidebar.addEventListener('focusin', function(event) {
      var btn = event.target && event.target.closest ? event.target.closest('.sidebar-button[data-tooltip]') : null;
      if (btn && sidebar.contains(btn)) {
        scheduleSidebarTooltip(btn);
      }
    });

    sidebar.addEventListener('focusout', function(event) {
      var btn = event.target && event.target.closest ? event.target.closest('.sidebar-button[data-tooltip]') : null;
      if (btn && activeTooltipTarget === btn) {
        hideSidebarTooltip();
      }
    });

    sidebar.addEventListener('click', hideSidebarTooltip);
  }

  function setScrollButtonVisible(btn, visible) {
    if (!btn) {
      return;
    }
    btn.classList.toggle('is-visible', visible);
    btn.setAttribute('aria-hidden', visible ? 'false' : 'true');
    btn.tabIndex = visible ? 0 : -1;
  }

  function updateScrollButtons() {
    if (!menuEl || !scrollUpBtn || !scrollDownBtn) {
      return;
    }
    var maxScroll = menuEl.scrollHeight - menuEl.clientHeight;
    if (maxScroll <= 2) {
      setScrollButtonVisible(scrollUpBtn, false);
      setScrollButtonVisible(scrollDownBtn, false);
      return;
    }
    var atTop = menuEl.scrollTop <= 2;
    var atBottom = menuEl.scrollTop >= maxScroll - 2;
    setScrollButtonVisible(scrollUpBtn, !atTop);
    setScrollButtonVisible(scrollDownBtn, !atBottom);
  }

  function scrollMenuBy(direction) {
    if (!menuEl) {
      return;
    }
    var step = Math.max(120, Math.round(menuEl.clientHeight * 0.6)) * direction;
    if (typeof menuEl.scrollBy === 'function') {
      menuEl.scrollBy({ top: step, behavior: 'smooth' });
    } else {
      menuEl.scrollTop += step;
    }
  }

  function ensureActiveItemVisible() {
    if (!menuEl) {
      return false;
    }
    var activeLink = menuEl.querySelector('.sidebar-button.is-active');
    if (!activeLink) {
      return false;
    }
    var menuRect = menuEl.getBoundingClientRect();
    var itemRect = activeLink.getBoundingClientRect();
    if (menuRect.height <= 0 || itemRect.height <= 0) {
      return false;
    }
    var padding = 10;
    if (itemRect.top >= menuRect.top + padding && itemRect.bottom <= menuRect.bottom - padding) {
      return false;
    }
    if (itemRect.top < menuRect.top + padding) {
      menuEl.scrollTop = Math.max(0, menuEl.scrollTop - (menuRect.top + padding - itemRect.top));
      return true;
    }
    if (itemRect.bottom > menuRect.bottom - padding) {
      menuEl.scrollTop = Math.max(0, menuEl.scrollTop + (itemRect.bottom - (menuRect.bottom - padding)));
      return true;
    }
    return false;
  }

  function restoreSidebarScroll() {
    if (!menuEl) {
      return;
    }
    var savedScroll = readSavedScrollTop();
    if (savedScroll > 0) {
      menuEl.scrollTop = savedScroll;
    }
    if (ensureActiveItemVisible()) {
      saveSidebarScrollTop();
    }
    updateScrollButtons();
  }

  if (menuEl && scrollUpBtn && scrollDownBtn) {
    scrollUpBtn.addEventListener('click', function() {
      scrollMenuBy(-1);
    });
    scrollDownBtn.addEventListener('click', function() {
      scrollMenuBy(1);
    });
    menuEl.addEventListener('scroll', function() {
      hideSidebarTooltip();
      updateScrollButtons();
      saveSidebarScrollTop();
    }, { passive: true });
    menuEl.addEventListener('click', function(event) {
      if (event.target && event.target.closest && event.target.closest('.sidebar-button')) {
        saveSidebarScrollTop();
      }
    });
    window.addEventListener('pagehide', saveSidebarScrollTop);
    window.addEventListener('beforeunload', saveSidebarScrollTop);
    window.addEventListener('resize', updateScrollButtons);

    if (typeof ResizeObserver === 'function') {
      var menuResizeObserver = new ResizeObserver(updateScrollButtons);
      menuResizeObserver.observe(menuEl);
    }
  }

  if (settingsToggle && settingsSubmenu) {
    settingsToggle.addEventListener('click', function(){
      if (!isMobileViewport() && document.body.classList.contains('sidebar-collapsed')) {
        setCollapsedState(false, true);
        settingsToggle.setAttribute('aria-expanded', 'true');
        settingsSubmenu.classList.remove('is-collapsed');
        return;
      }
      var expanded = settingsToggle.getAttribute('aria-expanded') === 'true';
      settingsToggle.setAttribute('aria-expanded', expanded ? 'false' : 'true');
      settingsSubmenu.classList.toggle('is-collapsed', expanded);
    });
  }

  if (toggle && sidebar) {
    toggle.addEventListener('click', function(){
      var nextCollapsed = !document.body.classList.contains('sidebar-collapsed');
      setCollapsedState(nextCollapsed, !isMobileViewport());
    });
  }

  if (resizeHandle && sidebar) {
    var suppressNextClick = false;

    resizeHandle.addEventListener('pointerdown', function(event) {
      if (isMobileViewport()) {
        return;
      }
      if (typeof event.button === 'number' && event.button !== 0) {
        return;
      }

      event.preventDefault();
      var startX = event.clientX;
      var startCollapsed = document.body.classList.contains('sidebar-collapsed');
      var startWidth = startCollapsed ? 68 : sidebar.getBoundingClientRect().width;
      var didDrag = false;

      function onPointerMove(moveEvent) {
        var dx = moveEvent.clientX - startX;
        if (!didDrag && Math.abs(dx) >= 4) {
          didDrag = true;
          document.body.classList.add('sidebar-resizing');
        }
        if (!didDrag) {
          return;
        }

        var pointerWidth = startWidth + dx;
        if (pointerWidth < COLLAPSE_DRAG_THRESHOLD) {
          setCollapsedState(true, false);
          return;
        }

        var nextWidth = clampWidth(pointerWidth);
        if (document.body.classList.contains('sidebar-collapsed')) {
          setCollapsedState(false, false);
        }
        savedWidth = nextWidth;
        applyDesktopWidth(nextWidth);
      }

      function onPointerUp() {
        window.removeEventListener('pointermove', onPointerMove);
        window.removeEventListener('pointerup', onPointerUp);
        window.removeEventListener('pointercancel', onPointerUp);
        document.body.classList.remove('sidebar-resizing');

        if (didDrag) {
          suppressNextClick = true;
          writeStorage(STORAGE_WIDTH_KEY, String(savedWidth));
          writeStorage(STORAGE_COLLAPSED_KEY, document.body.classList.contains('sidebar-collapsed') ? '1' : '0');
        }
      }

      window.addEventListener('pointermove', onPointerMove);
      window.addEventListener('pointerup', onPointerUp);
      window.addEventListener('pointercancel', onPointerUp);
    });

    resizeHandle.addEventListener('click', function() {
      if (suppressNextClick) {
        suppressNextClick = false;
        return;
      }
      var nextCollapsed = !document.body.classList.contains('sidebar-collapsed');
      setCollapsedState(nextCollapsed, true);
    });
  }

  if (sidebar) {
    applyDesktopWidth(savedWidth);
    if (isMobileViewport()) {
      setCollapsedState(true, false);
    } else {
      setCollapsedState(readSavedCollapsed(), false);
    }
    restoreSidebarScroll();
    if (typeof window.requestAnimationFrame === 'function') {
      window.requestAnimationFrame(restoreSidebarScroll);
    }

    var onMediaChange = function(event) {
      if (event.matches) {
        setCollapsedState(true, false);
      } else {
        applyDesktopWidth(savedWidth);
        setCollapsedState(readSavedCollapsed(), false);
      }
    };

    if (mobileSidebarQuery && typeof mobileSidebarQuery.addEventListener === 'function') {
      mobileSidebarQuery.addEventListener('change', onMediaChange);
    } else if (mobileSidebarQuery && typeof mobileSidebarQuery.addListener === 'function') {
      mobileSidebarQuery.addListener(onMediaChange);
    } else {
      window.addEventListener('resize', function() {
        if (isMobileViewport()) {
          setCollapsedState(true, false);
        }
      });
    }
  }
})();
</script>
