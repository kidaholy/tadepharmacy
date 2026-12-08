<?php
require_once __DIR__ . '/auth.php';
requireAuth();

$currentPage = basename($_SERVER['PHP_SELF'], '.php');
if (str_starts_with($currentPage, 'report_')) {
    $currentPage = 'reports';
}
if ($currentPage === 'investment') {
    $currentPage = 'reports';
}
if ($currentPage === 'purchase_invoice') {
    $currentPage = 'purchases';
}
if (($_GET['action'] ?? '') === 'add') {
    if ($currentPage === 'purchases') $currentPage = 'purchases_add';
    if ($currentPage === 'customers') $currentPage = 'customers_add';
    if ($currentPage === 'suppliers') $currentPage = 'suppliers_add';
}

$pagePermissions = pagePermissionMap();
$addPagePerms = [
    'purchases_add' => 'purchases.manage',
    'customers_add' => 'customers.manage',
    'suppliers_add' => 'suppliers.manage',
];
$requiredPerm = $pagePermissions[$currentPage] ?? ($addPagePerms[$currentPage] ?? null);
if ($requiredPerm !== null) {
    $allowed = is_array($requiredPerm) ? canAny($requiredPerm) : can($requiredPerm);
    if (!$allowed) {
        redirectHome();
    }
}

$pharmacyName = getSetting('pharmacy_name', 'TADE PHARMACY');
$user = currentUser();

$navItems = [];
$navDefs = [
    ['page' => 'index',         'icon' => 'grid-2x2',         'label' => 'Dashboard',     'perm' => 'dashboard.view'],
    ['page' => 'medicines',     'icon' => 'pill',              'label' => 'Medicines',     'perm' => 'medicines.view'],
    [
        'page' => 'sales', 'icon' => 'shopping-cart', 'label' => 'Sales', 'perm' => 'sales.view',
        'children' => [
            ['page' => 'pos', 'icon' => 'plus', 'label' => 'New Sale', 'perm' => 'pos.access'],
            ['page' => 'shift', 'icon' => 'clock', 'label' => 'Cashier Shift', 'perm' => 'pos.shift'],
        ],
    ],
    [
        'page' => 'customers', 'icon' => 'users', 'label' => 'Customers', 'perm' => 'customers.view',
        'children' => [
            ['page' => 'customers_add', 'icon' => 'plus', 'label' => 'New Customer', 'perm' => 'customers.manage', 'href' => 'customers.php?action=add'],
        ],
    ],
    [
        'page' => 'purchases', 'icon' => 'package-open', 'label' => 'Purchases', 'perm' => 'purchases.view',
        'children' => [
            ['page' => 'purchases_add', 'icon' => 'plus', 'label' => 'New Purchase', 'perm' => 'purchases.manage', 'href' => 'purchases.php?action=add'],
        ],
    ],
    [
        'page' => 'suppliers', 'icon' => 'truck', 'label' => 'Suppliers', 'perm' => ['suppliers.view', 'purchases.view'],
        'children' => [
            ['page' => 'suppliers_add', 'icon' => 'plus', 'label' => 'New Supplier', 'perm' => 'suppliers.manage', 'href' => 'suppliers.php?action=add'],
        ],
    ],
    [
        'page' => 'inventory', 'icon' => 'boxes', 'label' => 'Inventory', 'perm' => 'inventory.view',
        'children' => [
            ['page' => 'stock_adjustment', 'icon' => 'sliders-horizontal', 'label' => 'Stock Adjustment', 'perm' => 'inventory.adjust'],
            ['page' => 'stock_transfer', 'icon' => 'truck', 'label' => 'Stock Transfer', 'perm' => 'inventory.transfer'],
            ['page' => 'stock_exchange', 'icon' => 'arrow-right-left', 'label' => 'Stock Exchange', 'perm' => 'inventory.exchange'],
            ['page' => 'stock_movement_history', 'icon' => 'history', 'label' => 'Stock Movement History', 'perm' => 'inventory.history'],
            ['page' => 'locations', 'icon' => 'map-pin', 'label' => 'Locations', 'perm' => 'locations.manage'],
            ['page' => 'external_pharmacies', 'icon' => 'handshake', 'label' => 'External Pharmacies', 'perm' => 'pharmacy.manage'],
        ],
    ],
    ['page' => 'reports',       'icon' => 'chart-column',       'label' => 'Reports',       'perm' => 'reports.view'],
    ['page' => 'landing_cms',   'icon' => 'layout-template',   'label' => 'Landing Page',  'perm' => 'landing.edit'],
    ['page' => 'administrator', 'icon' => 'shield',            'label' => 'Administrator', 'perm' => ['users.manage', 'roles.manage', 'categories.manage']],
    ['page' => 'settings',      'icon' => 'settings',          'label' => 'Settings',      'perm' => 'settings.view'],
];
foreach ($navDefs as $item) {
    $perm = $item['perm'];
    $allowed = is_array($perm) ? canAny($perm) : can($perm);
    if (!$allowed) {
        continue;
    }
    $children = [];
    foreach ($item['children'] ?? [] as $child) {
        $cPerm = $child['perm'];
        $cOk = is_array($cPerm) ? canAny($cPerm) : can($cPerm);
        if ($cOk) {
            unset($child['perm']);
            $children[] = $child;
        }
    }
    unset($item['perm'], $item['children']);
    $item['children'] = $children;
    $navItems[] = $item;
}

function renderHead(string $title = '', string $bodyClass = ''): void {
    global $pharmacyName;
    $full = $title ? "$title — $pharmacyName" : $pharmacyName;
    echo "<!DOCTYPE html>\n<html lang=\"en\">\n<head>\n";
    echo "<meta charset=\"UTF-8\">\n";
    echo "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\">\n";
    $csrf = htmlspecialchars(csrfToken(), ENT_QUOTES);
    echo '<meta name="csrf-token" content="' . $csrf . "\">\n";
    echo '<script>(function(){var t=' . json_encode($csrf) . ';window.__csrfToken=t;'
        . 'function add(f){if(!f||!f.tagName||f.tagName.toLowerCase()!==\"form\"){return;}'
        . 'var m=(f.getAttribute(\"method\")||\"get\").toLowerCase();if(m!==\"post\"){return;}'
        . 'if(f.querySelector(\'input[name=_csrf]\')){return;}'
        . 'var i=document.createElement(\"input\");i.type=\"hidden\";i.name=\"_csrf\";i.value=t;f.appendChild(i);}'
        . 'document.addEventListener(\"submit\",function(e){add(e.target);},true);'
        . 'document.addEventListener(\"DOMContentLoaded\",function(){Array.prototype.forEach.call(document.querySelectorAll(\"form\"),add);});'
        . 'var of=window.fetch;if(of){window.fetch=function(input,init){init=init||{};'
        . 'var meth=String(init.method||\"GET\").toUpperCase();if(meth===\"POST\"||meth===\"PUT\"||meth===\"DELETE\"){'
        . 'var h=new Headers(init.headers||{});if(!h.has(\"X-CSRF-Token\")){h.set(\"X-CSRF-Token\",t);}init.headers=h;}return of.call(this,input,init);};}'
        . 'var oo=XMLHttpRequest.prototype.open,os=XMLHttpRequest.prototype.send;'
        . 'XMLHttpRequest.prototype.open=function(m){this.__csrfMeth=String(m||\"GET\").toUpperCase();return oo.apply(this,arguments);};'
        . 'XMLHttpRequest.prototype.send=function(){try{if(this.__csrfMeth===\"POST\"||this.__csrfMeth===\"PUT\"||this.__csrfMeth===\"DELETE\"){this.setRequestHeader(\"X-CSRF-Token\",t);}}catch(err){}return os.apply(this,arguments);};'
        . '})();</script>' . "\n";
    echo "<title>$full</title>\n";
    echo "<link rel=\"preconnect\" href=\"https://fonts.googleapis.com\">\n";
    echo "<link href=\"https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap\" rel=\"stylesheet\">\n";
    echo "<script src=\"https://unpkg.com/lucide@0.460.0\" defer></script>\n";
    echo "<link rel=\"stylesheet\" href=\"assets/style.css?v=" . filemtime(__DIR__ . '/assets/style.css') . "\">\n";
    renderPharmacyFavicon();
    echo "</head>\n";
    $cls = $bodyClass ? ' class="' . htmlspecialchars($bodyClass) . '"' : '';
    echo "<body$cls>\n";
}

function renderSidebar(): void {
    global $currentPage, $navItems, $pharmacyName, $user;

    $renderLink = static function (array $item, bool $child = false) use ($currentPage): void {
        $active = ($currentPage === $item['page']) ? ' active' : '';
        $cls = $child ? 'nav-item nav-subitem' . $active : 'nav-item' . $active;
        $href = $item['href'] ?? ($item['page'] . '.php');
        echo '<a href="' . htmlspecialchars($href) . '" class="' . $cls . '">';
        echo '<i data-lucide="' . htmlspecialchars($item['icon']) . '"></i>';
        echo '<span>' . htmlspecialchars($item['label']) . '</span>';
        echo '</a>';
    };

    echo '<aside class="sidebar" id="sidebar">';
    echo '<div class="sidebar-logo">';
    renderPharmacyLogo();
    echo '<div class="logo-text"><span class="logo-main">' . htmlspecialchars($pharmacyName) . '</span><span class="logo-sub">Management System</span></div>';
    echo '</div>';
    echo '<nav class="sidebar-nav">';
    foreach ($navItems as $item) {
        $children = $item['children'] ?? [];
        if ($children) {
            $groupActive = ($currentPage === $item['page']);
            foreach ($children as $child) {
                if ($currentPage === $child['page']) {
                    $groupActive = true;
                    break;
                }
            }
            $subId = 'nav-sub-' . $item['page'];
            echo '<div class="nav-group' . ($groupActive ? ' is-current' : '') . '" data-group="' . htmlspecialchars($item['page']) . '">';
            echo '<div class="nav-group-row">';
            $renderLink($item, false);
            echo '<button type="button" class="nav-caret" aria-expanded="true" aria-controls="' . $subId . '" aria-label="Toggle ' . htmlspecialchars($item['label']) . ' submenu"><i data-lucide="chevron-down"></i></button>';
            echo '</div>';
            echo '<div class="nav-sub" id="' . $subId . '">';
            foreach ($children as $child) {
                $renderLink($child, true);
            }
            echo '</div></div>';
        } else {
            $renderLink($item, false);
        }
    }
    echo '</nav>';
    echo '<div class="sidebar-footer">';
    if ($user) {
        echo '<div class="sidebar-user">';
        echo '<div class="sidebar-user-avatar"><i data-lucide="user"></i></div>';
        echo '<div class="sidebar-user-info">';
        echo '<span class="sidebar-user-name">' . htmlspecialchars($user['full_name']) . '</span>';
        echo '<span class="sidebar-user-role">' . htmlspecialchars($user['role_name'] ?? ucfirst($user['role'])) . '</span>';
        echo '</div>';
        echo '</div>';
        echo '<a href="logout.php" class="sidebar-logout"><i data-lucide="log-out"></i> Logout</a>';
    }
    echo '<div class="sidebar-time" id="sidebarTime"></div>';
    echo '</div>';
    echo '</aside>';
}

function renderTopbar(string $title, string $subtitle = ''): void {
    global $user;
    echo '<div class="topbar">';
    echo '<button class="menu-toggle" onclick="toggleSidebar()"><i data-lucide="menu"></i></button>';
    echo '<div class="topbar-title"><h1>' . htmlspecialchars($title) . '</h1>';
    if ($subtitle) echo '<p>' . htmlspecialchars($subtitle) . '</p>';
    echo '</div>';
    echo '<div class="topbar-right">';
    echo '<div class="topbar-date" id="topbarDate"></div>';
    if ($user) {
        echo '<div class="topbar-user">';
        echo '<span>' . htmlspecialchars($user['full_name']) . '</span>';
        echo '<a href="logout.php" class="btn btn-ghost btn-sm" title="Logout"><i data-lucide="log-out"></i></a>';
        echo '</div>';
    }
    echo '</div>';
    echo '</div>';
}

function renderFooter(): void {
    echo '<script src="assets/app.js"></script>';
    echo '</body></html>';
}
?>
