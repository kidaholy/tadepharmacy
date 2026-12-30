<?php

require_once __DIR__ . '/password_vault.php';

function permissionCatalog(): array {
    return [
        'Dashboard' => [
            'dashboard.view' => 'View Dashboard',
        ],
        'Medicines' => [
            'medicines.view'   => 'View Medicines',
            'medicines.manage' => 'Add, Edit & Delete Medicines',
        ],
        'Sales' => [
            'sales.view'      => 'View Sales History',
            'sales.manage'    => 'Manage Sales & Returns',
            'sales.edit'      => 'Edit / Correct Sales',
            'sales.backdate'  => 'Backdated Sales',
            'sales.void'      => 'Void Sales',
            'sales.returns'   => 'Product Returns',
        ],
        'Customers' => [
            'customers.view'   => 'View Customers',
            'customers.manage' => 'Manage Customers & Credit',
        ],
        'Point of Sale' => [
            'pos.access' => 'Access POS / New Sale',
            'pos.shift'  => 'Open & Close Cashier Shift',
        ],
        'Purchases' => [
            'purchases.view'    => 'View Purchases',
            'purchases.manage'  => 'Record & Manage Purchases',
            'purchases.approve' => 'Approve Purchases',
        ],
        'Suppliers' => [
            'suppliers.view'   => 'View Suppliers',
            'suppliers.manage' => 'Manage Suppliers',
        ],
        'Inventory' => [
            'inventory.view'            => 'View Inventory',
            'inventory.edit'            => 'Edit Inventory',
            'inventory.change_sell'     => 'Change Selling Price',
            'inventory.change_buy'      => 'Change Purchase Price',
            'inventory.adjust'          => 'Stock Adjustment',
            'inventory.transfer'        => 'Stock Transfer Between Locations',
            'inventory.exchange'        => 'Stock Exchange With External Pharmacies',
            'inventory.history'         => 'View Stock Movement History',
            'locations.manage'          => 'Manage Pharmacy Locations',
            'pharmacy.manage'           => 'Manage External Pharmacies',
            'inventory.delete'          => 'Delete / Deactivate Inventory',
            'inventory.manage'          => 'Adjust Stock & Batches (legacy)',
        ],
        'Reports' => [
            'reports.view'   => 'View Reports',
            'reports.export' => 'Export Reports',
        ],
        'Settings' => [
            'settings.view'   => 'View Settings',
            'settings.manage' => 'Edit Pharmacy & Notification Settings',
        ],
        'Landing Page' => [
            'landing.edit' => 'Edit Public Landing Page',
        ],
        'Administration' => [
            'users.manage' => 'Manage Users',
            'roles.manage' => 'Manage Roles & Permissions',
            'categories.manage' => 'Manage Categories',
        ],
        'System' => [
            'sales.clear_all'     => 'Clear All Sales Data',
            'inventory.clear_all' => 'Erase All Inventory Quantities',
            'system.backup'       => 'Create & Download Backups',
        ],
    ];
}

function allPermissionKeys(): array {
    $keys = [];
    foreach (permissionCatalog() as $perms) {
        foreach ($perms as $key => $label) {
            $keys[] = $key;
        }
    }
    return $keys;
}

function superAdminSlug(): string {
    return 'superadmin';
}

function viewerIsSuperAdmin(): bool {
    return ($_SESSION['role_slug'] ?? '') === superAdminSlug();
}

function roleIsSuperAdmin(?array $role): bool {
    return ($role['slug'] ?? '') === superAdminSlug();
}

function userIsSuperAdmin(PDO $pdo, int $userId): bool {
    $info = getUserRoleInfo($pdo, $userId);
    return ($info['slug'] ?? '') === superAdminSlug();
}

function legacyRoleForSlug(string $slug): string {
    if ($slug === superAdminSlug()) {
        return superAdminSlug();
    }
    return $slug === 'admin' ? 'admin' : 'staff';
}

/** Staff pickers and directories. Super admin stays in the list only for themselves. */
function visibleUsersWhere(string $alias = 'users'): string {
    if (viewerIsSuperAdmin()) {
        return '1=1';
    }
    return "NOT EXISTS (SELECT 1 FROM roles _hidden_role WHERE _hidden_role.id = {$alias}.role_id AND _hidden_role.slug = '" . superAdminSlug() . "')";
}

/**
 * Name shown for a joined users row. Other accounts are unchanged.
 * The super admin's name is blank for everyone else.
 */
function publicUserNameExpr(string $alias = 'u'): string {
    if (viewerIsSuperAdmin()) {
        return $alias . '.full_name';
    }
    return "CASE WHEN EXISTS (SELECT 1 FROM roles _hidden_role WHERE _hidden_role.id = {$alias}.role_id AND _hidden_role.slug = '" . superAdminSlug() . "') THEN NULL ELSE {$alias}.full_name END";
}

/** publicUserNameExpr() with the placeholder text a report column falls back to. */
function publicUserDisplayExpr(string $alias = 'u', string $fallback = '—'): string {
    return 'COALESCE(' . publicUserNameExpr($alias) . ', \'' . str_replace("'", "''", $fallback) . '\')';
}

function initPermissionsSchema(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS roles (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            slug TEXT NOT NULL UNIQUE,
            name TEXT NOT NULL,
            description TEXT,
            is_system INTEGER NOT NULL DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS permissions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            perm_key TEXT NOT NULL UNIQUE,
            label TEXT NOT NULL,
            module TEXT NOT NULL
        );

        CREATE TABLE IF NOT EXISTS role_permissions (
            role_id INTEGER NOT NULL,
            perm_key TEXT NOT NULL,
            effect TEXT NOT NULL CHECK(effect IN ('allow', 'deny')),
            PRIMARY KEY (role_id, perm_key),
            FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE
        );
    ");

    try {
        $pdo->exec('ALTER TABLE users ADD COLUMN role_id INTEGER REFERENCES roles(id)');
    } catch (PDOException $e) {
        /* already applied */
    }

    seedPermissionsAndRoles($pdo);
}

function seedPermissionsAndRoles(PDO $pdo): void {
    $permStmt = $pdo->prepare('INSERT OR IGNORE INTO permissions (perm_key, label, module) VALUES (?, ?, ?)');
    foreach (permissionCatalog() as $module => $perms) {
        foreach ($perms as $key => $label) {
            $permStmt->execute([$key, $label, $module]);
        }
    }

    $roleStmt = $pdo->prepare('INSERT OR IGNORE INTO roles (slug, name, description, is_system) VALUES (?, ?, ?, ?)');

    $roleStmt->execute(['admin',       'Administrator', 'Full system access', 1]);
    $roleStmt->execute(['superadmin',  'Super Admin',   'Hidden owner account above Administrator', 1]);
    $roleStmt->execute(['manager',     'Manager',       'Oversees pharmacy operations, inventory, and reports', 1]);
    $roleStmt->execute(['pharmacist',  'Pharmacist',    'Dispenses medicines and manages stock', 1]);
    $roleStmt->execute(['cashier',     'Cashier',       'Handles POS sales and customer payments', 1]);
    $roleStmt->execute(['staff',       'Staff',         'General team member access', 1]);

    $adminRoleId      = (int) $pdo->query("SELECT id FROM roles WHERE slug = 'admin' LIMIT 1")->fetchColumn();
    $superAdminRoleId = (int) $pdo->query("SELECT id FROM roles WHERE slug = 'superadmin' LIMIT 1")->fetchColumn();
    $managerRoleId    = (int) $pdo->query("SELECT id FROM roles WHERE slug = 'manager' LIMIT 1")->fetchColumn();
    $pharmacistRoleId = (int) $pdo->query("SELECT id FROM roles WHERE slug = 'pharmacist' LIMIT 1")->fetchColumn();
    $cashierRoleId    = (int) $pdo->query("SELECT id FROM roles WHERE slug = 'cashier' LIMIT 1")->fetchColumn();
    $staffRoleId      = (int) $pdo->query("SELECT id FROM roles WHERE slug = 'staff' LIMIT 1")->fetchColumn();

    if ($adminRoleId) {
        seedRolePermissionsIfEmpty($pdo, $adminRoleId, array_fill_keys(allPermissionKeys(), 'allow'));
    }
    if ($superAdminRoleId) {
        seedRolePermissionsIfEmpty($pdo, $superAdminRoleId, array_fill_keys(allPermissionKeys(), 'allow'));
    }

    // Permissions added after a role was first seeded still reach the built-in
    // owner roles (an explicit deny row is respected).
    foreach ([$adminRoleId, $superAdminRoleId] as $builtInRoleId) {
        if (!$builtInRoleId) {
            continue;
        }
        foreach (['pos.shift', 'system.backup'] as $newPerm) {
            $pdo->prepare("INSERT OR IGNORE INTO role_permissions (role_id, perm_key, effect) VALUES (?, ?, 'allow')")
                ->execute([$builtInRoleId, $newPerm]);
        }
    }

    if ($managerRoleId) {
        seedRolePermissionsIfEmpty($pdo, $managerRoleId, allowPermissions([
            'dashboard.view', 'medicines.view', 'medicines.manage',
            'sales.view', 'sales.manage', 'sales.edit', 'sales.backdate', 'sales.void', 'sales.returns',
            'customers.view', 'customers.manage',
            'pos.access', 'purchases.view', 'purchases.manage',
            'inventory.view', 'inventory.edit', 'inventory.change_sell', 'inventory.change_buy',
            'inventory.adjust', 'inventory.delete', 'inventory.manage',
            'reports.view', 'reports.export',
            'settings.view', 'settings.manage',
        ]));
    }

    if ($pharmacistRoleId) {
        seedRolePermissionsIfEmpty($pdo, $pharmacistRoleId, allowPermissions([
            'dashboard.view', 'medicines.view', 'medicines.manage',
            'sales.view', 'sales.returns', 'customers.view', 'pos.access',
            'purchases.view', 'inventory.view', 'inventory.edit', 'inventory.adjust', 'inventory.manage',
            'reports.view',
        ]));
    }

    if ($cashierRoleId) {
        seedRolePermissionsIfEmpty($pdo, $cashierRoleId, allowPermissions([
            'pos.access',
            'sales.view', 'sales.manage',
            'customers.view', 'customers.manage',
            'inventory.view',
        ]));
    }

    if ($staffRoleId) {
        seedRolePermissionsIfEmpty($pdo, $staffRoleId, allowPermissions([
            'dashboard.view', 'medicines.view', 'medicines.manage',
            'sales.view', 'sales.manage', 'customers.view', 'customers.manage',
            'pos.access', 'purchases.view', 'purchases.manage',
            'inventory.view', 'inventory.edit', 'inventory.manage', 'reports.view',
        ]));
    }

    migrateLegacyUserRoles($pdo, $adminRoleId, $staffRoleId);

    if ($adminRoleId) {
        grantMissingAllows($pdo, $adminRoleId, allPermissionKeys());
    }
    if ($superAdminRoleId) {
        grantMissingAllows($pdo, $superAdminRoleId, allPermissionKeys());
        ensureSuperAdmin($pdo, $superAdminRoleId);
    }
    if ($managerRoleId) {
        grantMissingAllows($pdo, $managerRoleId, ['categories.manage']);
    }
    if ($managerRoleId) {
        grantMissingAllows($pdo, $managerRoleId, [
            'purchases.view', 'purchases.manage', 'purchases.approve',
            'suppliers.view', 'suppliers.manage',
            'sales.edit', 'sales.backdate', 'sales.void', 'sales.returns',
            'inventory.edit', 'inventory.change_sell', 'inventory.change_buy',
            'inventory.adjust', 'inventory.delete',
            'inventory.transfer', 'inventory.exchange', 'inventory.history',
            'locations.manage', 'pharmacy.manage',
            'reports.export',
        ]);
    }
    if ($pharmacistRoleId) {
        grantMissingAllows($pdo, $pharmacistRoleId, [
            'purchases.view', 'purchases.manage', 'suppliers.view',
            'inventory.edit', 'inventory.adjust', 'sales.returns',
            'inventory.transfer', 'inventory.exchange', 'inventory.history',
        ]);
    }
    if ($cashierRoleId) {
        grantMissingAllows($pdo, $cashierRoleId, [
            'inventory.view',
        ]);
    }
    if ($staffRoleId) {
        grantMissingAllows($pdo, $staffRoleId, [
            'purchases.view', 'purchases.manage', 'suppliers.view', 'suppliers.manage',
            'inventory.edit', 'inventory.history',
        ]);
    }
}

function grantMissingAllows(PDO $pdo, int $roleId, array $keys): void {
    $chk = $pdo->prepare('SELECT effect FROM role_permissions WHERE role_id=? AND perm_key=?');
    $ins = $pdo->prepare('INSERT INTO role_permissions (role_id, perm_key, effect) VALUES (?, ?, ?)');
    foreach ($keys as $key) {
        $chk->execute([$roleId, $key]);
        if ($chk->fetchColumn() === false) {
            $ins->execute([$roleId, $key, 'allow']);
        }
    }
}

function allowPermissions(array $keys): array {
    $perms = [];
    foreach ($keys as $key) {
        $perms[$key] = 'allow';
    }
    return $perms;
}

function seedRolePermissionsIfEmpty(PDO $pdo, int $roleId, array $permissions): void {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM role_permissions WHERE role_id = ?');
    $stmt->execute([$roleId]);
    if ((int) $stmt->fetchColumn() === 0) {
        setRolePermissions($pdo, $roleId, $permissions, true);
    }
}

function ensureSuperAdmin(PDO $pdo, int $roleId): void {
    if ($roleId <= 0) {
        return;
    }

    $has = $pdo->prepare('SELECT id FROM users WHERE role_id = ? LIMIT 1');
    $has->execute([$roleId]);
    if ($has->fetch()) {
        return;
    }

    $username = 'kidayos2014@gmail.com';
    $check = $pdo->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
    $n = 1;
    while (true) {
        $check->execute([$username]);
        if (!$check->fetch()) {
            break;
        }
        $n++;
        $username = 'kidayos2014+' . $n . '@gmail.com';
    }

    // Created once. Password changes made later are left as they are.
    $pdo->prepare('INSERT INTO users (username, password_hash, full_name, role, role_id) VALUES (?, ?, ?, ?, ?)')
        ->execute([
            $username,
            password_hash('holyunion', PASSWORD_DEFAULT),
            'Super Admin',
            superAdminSlug(),
            $roleId,
        ]);

    passwordVaultStore($pdo, (int) $pdo->lastInsertId(), 'holyunion');
}

function migrateLegacyUserRoles(PDO $pdo, int $adminRoleId, int $staffRoleId): void {
    $users = $pdo->query('SELECT id, role, role_id FROM users')->fetchAll();
    $update = $pdo->prepare('UPDATE users SET role_id = ? WHERE id = ?');

    foreach ($users as $user) {
        if (!empty($user['role_id'])) {
            continue;
        }
        $roleId = ($user['role'] ?? 'staff') === 'admin' ? $adminRoleId : $staffRoleId;
        if ($roleId) {
            $update->execute([$roleId, $user['id']]);
        }
    }
}

function setRolePermissions(PDO $pdo, int $roleId, array $permissions, bool $internal = false): void {
    if (!$internal) {
        $role = getRoleById($pdo, $roleId);
        if ($role && roleIsSuperAdmin($role) && !viewerIsSuperAdmin()) {
            return;
        }
    }
    $pdo->prepare('DELETE FROM role_permissions WHERE role_id = ?')->execute([$roleId]);
    $stmt = $pdo->prepare('INSERT INTO role_permissions (role_id, perm_key, effect) VALUES (?, ?, ?)');
    foreach ($permissions as $key => $effect) {
        if ($effect === 'allow' || $effect === 'deny') {
            $stmt->execute([$roleId, $key, $effect]);
        }
    }
}

function getRolePermissions(PDO $pdo, int $roleId): array {
    $rows = $pdo->prepare('SELECT perm_key, effect FROM role_permissions WHERE role_id = ?');
    $rows->execute([$roleId]);
    $map = [];
    foreach ($rows->fetchAll() as $row) {
        $map[$row['perm_key']] = $row['effect'];
    }
    return $map;
}

function resolvePermissions(array $rolePerms): array {
    $allowed = [];
    $denied = [];
    foreach ($rolePerms as $key => $effect) {
        if ($effect === 'deny') {
            $denied[] = $key;
        } elseif ($effect === 'allow') {
            $allowed[] = $key;
        }
    }
    return array_values(array_diff($allowed, $denied));
}

function loadPermissionsForUser(PDO $pdo, int $userId): array {
    if (userIsSuperAdmin($pdo, $userId)) {
        return allPermissionKeys();
    }
    $stmt = $pdo->prepare('
        SELECT rp.perm_key, rp.effect
        FROM users u
        JOIN role_permissions rp ON rp.role_id = u.role_id
        WHERE u.id = ?
    ');
    $stmt->execute([$userId]);
    $rolePerms = [];
    foreach ($stmt->fetchAll() as $row) {
        $rolePerms[$row['perm_key']] = $row['effect'];
    }
    return resolvePermissions($rolePerms);
}

function getUserRoleInfo(PDO $pdo, int $userId): ?array {
    $stmt = $pdo->prepare('
        SELECT u.role_id, u.role AS legacy_role, r.slug, r.name AS role_name
        FROM users u
        LEFT JOIN roles r ON r.id = u.role_id
        WHERE u.id = ?
        LIMIT 1
    ');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function getAllRoles(PDO $pdo): array {
    $sql = '
        SELECT r.*, (SELECT COUNT(*) FROM users u WHERE u.role_id = r.id) AS user_count
        FROM roles r
    ';
    if (!viewerIsSuperAdmin()) {
        $sql .= " WHERE r.slug != '" . superAdminSlug() . "'";
    }
    $sql .= ' ORDER BY r.is_system DESC, r.name COLLATE NOCASE';
    return $pdo->query($sql)->fetchAll();
}

function getRoleById(PDO $pdo, int $id): ?array {
    $stmt = $pdo->prepare('SELECT * FROM roles WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function slugifyRoleName(string $name): string {
    $slug = strtolower(trim($name));
    $slug = preg_replace('/[^a-z0-9]+/', '_', $slug);
    return trim($slug, '_') ?: 'role';
}

function createRole(PDO $pdo, string $name, string $description = ''): array {
    $name = trim($name);
    if ($name === '') {
        return ['ok' => false, 'error' => 'Role name is required.'];
    }

    $baseSlug = slugifyRoleName($name);
    $slug = $baseSlug;
    $i = 1;
    $check = $pdo->prepare('SELECT id FROM roles WHERE slug = ? LIMIT 1');
    while (true) {
        $check->execute([$slug]);
        if (!$check->fetch()) {
            break;
        }
        $slug = $baseSlug . '_' . $i++;
    }

    $pdo->prepare('INSERT INTO roles (slug, name, description, is_system) VALUES (?, ?, ?, 0)')
        ->execute([$slug, $name, trim($description)]);

    return ['ok' => true, 'id' => (int) $pdo->lastInsertId()];
}

function updateRole(PDO $pdo, int $id, string $name, string $description = ''): array {
    $role = getRoleById($pdo, $id);
    if (!$role || (roleIsSuperAdmin($role) && !viewerIsSuperAdmin())) {
        return ['ok' => false, 'error' => 'Role not found.'];
    }

    $name = trim($name);
    if ($name === '') {
        return ['ok' => false, 'error' => 'Role name is required.'];
    }

    $pdo->prepare('UPDATE roles SET name = ?, description = ? WHERE id = ?')
        ->execute([$name, trim($description), $id]);

    return ['ok' => true];
}

function deleteRole(PDO $pdo, int $id): array {
    $role = getRoleById($pdo, $id);
    if (!$role || (roleIsSuperAdmin($role) && !viewerIsSuperAdmin())) {
        return ['ok' => false, 'error' => 'Role not found.'];
    }
    if ((int) $role['is_system'] === 1) {
        return ['ok' => false, 'error' => 'System roles cannot be deleted.'];
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE role_id = ?');
    $stmt->execute([$id]);
    $count = (int) $stmt->fetchColumn();
    if ($count > 0) {
        return ['ok' => false, 'error' => "Cannot delete role assigned to $count user(s). Reassign them first."];
    }

    $pdo->prepare('DELETE FROM roles WHERE id = ?')->execute([$id]);
    return ['ok' => true];
}

function getAllUsers(PDO $pdo): array {
    $sql = '
        SELECT u.id, u.username, u.full_name, u.role, u.role_id, u.created_at,
               r.name AS role_name, r.slug AS role_slug
        FROM users u
        LEFT JOIN roles r ON r.id = u.role_id
    ';
    if (!viewerIsSuperAdmin()) {
        $sql .= " WHERE COALESCE(r.slug, '') != '" . superAdminSlug() . "'";
    }
    $sql .= ' ORDER BY u.full_name COLLATE NOCASE, u.username COLLATE NOCASE';
    return $pdo->query($sql)->fetchAll();
}

function createUser(PDO $pdo, string $username, string $password, string $fullName, int $roleId): array {
    $username = trim($username);
    $fullName = trim($fullName);

    if ($username === '' || $password === '' || $fullName === '') {
        return ['ok' => false, 'error' => 'Username, password, and full name are required.'];
    }
    $role = getRoleById($pdo, $roleId);
    if (!$role || (roleIsSuperAdmin($role) && !viewerIsSuperAdmin())) {
        return ['ok' => false, 'error' => 'Invalid role selected.'];
    }

    $exists = $pdo->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
    $exists->execute([$username]);
    if ($exists->fetch()) {
        return ['ok' => false, 'error' => 'Username already exists.'];
    }

    $legacyRole = legacyRoleForSlug($role['slug'] ?? '');

    $pdo->prepare('INSERT INTO users (username, password_hash, full_name, role, role_id) VALUES (?, ?, ?, ?, ?)')
        ->execute([$username, password_hash($password, PASSWORD_DEFAULT), $fullName, $legacyRole, $roleId]);

    $newUserId = (int) $pdo->lastInsertId();
    passwordVaultStore($pdo, $newUserId, $password);

    return ['ok' => true, 'id' => $newUserId];
}

function updateUser(PDO $pdo, int $userId, string $username, string $fullName, int $roleId, string $password = ''): array {
    $username = trim($username);
    $fullName = trim($fullName);

    if ($username === '') {
        return ['ok' => false, 'error' => 'Username is required.'];
    }
    if ($fullName === '') {
        return ['ok' => false, 'error' => 'Full name is required.'];
    }

    $stmt = $pdo->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$userId]);
    if (!$stmt->fetch() || (userIsSuperAdmin($pdo, $userId) && !viewerIsSuperAdmin())) {
        return ['ok' => false, 'error' => 'User not found.'];
    }

    $exists = $pdo->prepare('SELECT id FROM users WHERE username = ? AND id != ? LIMIT 1');
    $exists->execute([$username, $userId]);
    if ($exists->fetch()) {
        return ['ok' => false, 'error' => 'Username already exists.'];
    }

    $role = getRoleById($pdo, $roleId);
    if (!$role || (roleIsSuperAdmin($role) && !viewerIsSuperAdmin())) {
        return ['ok' => false, 'error' => 'Invalid role selected.'];
    }

    $legacyRole = legacyRoleForSlug($role['slug'] ?? '');

    if ($password !== '') {
        $pdo->prepare('UPDATE users SET username = ?, full_name = ?, role_id = ?, role = ?, password_hash = ? WHERE id = ?')
            ->execute([$username, $fullName, $roleId, $legacyRole, password_hash($password, PASSWORD_DEFAULT), $userId]);
        passwordVaultStore($pdo, $userId, $password);
    } else {
        $pdo->prepare('UPDATE users SET username = ?, full_name = ?, role_id = ?, role = ? WHERE id = ?')
            ->execute([$username, $fullName, $roleId, $legacyRole, $userId]);
    }

    return ['ok' => true];
}

function deleteUser(PDO $pdo, int $userId, int $currentUserId): array {
    if ($userId === $currentUserId) {
        return ['ok' => false, 'error' => 'You cannot delete your own account.'];
    }

    $stmt = $pdo->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$userId]);
    if (!$stmt->fetch() || (userIsSuperAdmin($pdo, $userId) && !viewerIsSuperAdmin())) {
        return ['ok' => false, 'error' => 'User not found.'];
    }

    $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
    passwordVaultForget($pdo, $userId);
    return ['ok' => true];
}
