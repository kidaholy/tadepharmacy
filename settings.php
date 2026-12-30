<?php
require_once __DIR__ . '/layout.php';

$pdo = getDB();
$msg = '';
$error = '';
$telegramChats = [];
require_once __DIR__ . '/notifications_lib.php';
require_once __DIR__ . '/backup_lib.php';

$fields = [
    'pharmacy_name'    => ['label' => 'Pharmacy Name',    'type' => 'text'],
    'pharmacy_phone'   => ['label' => 'Phone Number',     'type' => 'tel'],
    'pharmacy_email'   => ['label' => 'Email',            'type' => 'email'],
    'pharmacy_address' => ['label' => 'Address',          'type' => 'textarea'],
    'currency'         => ['label' => 'Currency Code',    'type' => 'text', 'hint' => 'e.g. ETB, USD, EUR'],
    'tax_rate'         => ['label' => 'Tax Rate (%)',     'type' => 'number', 'hint' => 'Set to 0 for no tax'],
    'pharmacy_tax'     => ['label' => 'Tax / TIN Number', 'type' => 'text', 'hint' => 'Shown on purchase invoices'],
    'purchase_require_approval' => ['label' => 'Require purchase approval before receiving stock', 'type' => 'checkbox'],
    'receipt_footer'   => ['label' => 'Receipt Footer',  'type' => 'textarea'],
];

$notifyFields = [
    'telegram_enabled'      => ['label' => 'Enable Telegram Alerts', 'type' => 'checkbox'],
    'telegram_bot_token'    => ['label' => 'Telegram Bot Token',     'type' => 'text'],
    'telegram_chat_id'      => ['label' => 'Telegram Chat ID',       'type' => 'text'],
    'telegram_daily_report' => ['label' => 'Send daily report twice a day', 'type' => 'checkbox', 'default' => '1'],
    'telegram_report_time_1'=> ['label' => 'Morning report time',    'type' => 'time', 'default' => '09:00'],
    'telegram_report_time_2'=> ['label' => 'Evening report time',    'type' => 'time', 'default' => '18:00'],
];

$receiptFields = [
    'receipt_show_preview'     => ['label' => 'Show Receipt Preview after sale', 'type' => 'checkbox', 'default' => '1', 'hint' => 'Show the receipt screen after completing a sale. When OFF the cashier returns straight to New Sale.'],
    'receipt_auto_print'       => ['label' => 'Auto Print Receipt',             'type' => 'checkbox', 'default' => '1', 'hint' => 'Automatically open the print dialog for a new sale (requires the receipt preview to be shown).'],
    'receipt_print_after_sale' => ['label' => 'Print After Completed Sale',      'type' => 'checkbox', 'default' => '0', 'hint' => 'Trigger printing immediately when a sale completes. Both this and Auto Print must be ON to auto-print.'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!can('settings.manage')) {
        flashSet('error', 'You do not have permission to edit settings.');
        header('Location: settings.php');
        exit;
    }
    if (($_POST['act'] ?? '') === 'backup_create') {
        if (!can('system.backup')) {
            $error = 'You do not have permission to create backups.';
        } else {
            $created = backupCreate();
            if (!empty($created['ok'])) {
                $msg = 'Backup created: ' . $created['file'] . ' (' . backupHumanSize((int) $created['size']) . ')';
            } else {
                $error = (string) ($created['error'] ?? 'Backup failed.');
            }
        }
    } elseif (($_POST['act'] ?? '') === 'test_notify') {
        $results = sendNotification("<b>TADE Pharmacy test</b>\nIf you received this, notification settings are working.");
        if (!$results) {
            $error = 'Enable Telegram first, save settings, then send a test.';
        } else {
            $parts = [];
            foreach ($results as $channel => $result) {
                $label = ucfirst($channel);
                $parts[] = !empty($result['ok'])
                    ? "$label: sent"
                    : "$label: " . ($result['error'] ?? 'failed');
            }
            $okCount = count(array_filter($results, static fn($r) => !empty($r['ok'])));
            if ($okCount > 0) {
                $msg = implode(' · ', $parts);
            } else {
                $error = implode(' · ', $parts);
            }
        }
    } elseif (($_POST['act'] ?? '') === 'find_telegram_chat') {
        $found = findTelegramChats();
        if (empty($found['ok'])) {
            $error = $found['error'] ?? 'Could not find Telegram chats.';
        } elseif (empty($found['chats'])) {
            $error = 'No chat found yet. Open your bot in Telegram (not BotFather), tap Start, send hello, then click Find chat ID again.';
        } else {
            $telegramChats = $found['chats'];
            if (count($telegramChats) === 1) {
                $pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('telegram_chat_id', ?)")
                    ->execute([$telegramChats[0]['id']]);
                clearSettingsCache();
                $msg = 'Chat ID saved: ' . $telegramChats[0]['id'] . ' (' . $telegramChats[0]['name'] . '). You can send a test now.';
            } else {
                $msg = 'Select a chat ID below, then save.';
            }
        }
    } elseif (($_POST['act'] ?? '') === 'use_telegram_chat') {
        $chatId = preg_replace('/\s+/', '', trim($_POST['chat_id'] ?? ''));
        if ($chatId === '' || !preg_match('/^-?\d+$/', $chatId)) {
            $error = 'Invalid chat ID.';
        } else {
            $pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('telegram_chat_id', ?)")
                ->execute([$chatId]);
            clearSettingsCache();
            $msg = 'Chat ID saved: ' . $chatId . '. You can send a test now.';
        }
    } elseif (($_POST['act'] ?? '') === 'send_daily_report') {
        $results = sendDailyReportNow($pdo, 'manual');
        if (!$results) {
            $error = 'Enable Telegram first, save settings, then send a daily report.';
        } else {
            $tg = $results['telegram'] ?? ['ok' => false, 'error' => 'failed'];
            if (!empty($tg['ok'])) {
                $msg = 'Daily report sent to Telegram.';
            } else {
                $error = 'Telegram: ' . ($tg['error'] ?? 'failed');
            }
        }
    } else {
        $form = $_POST['form'] ?? '';
        $toSave = match ($form) {
            'notify'  => $notifyFields,
            'receipt' => $receiptFields,
            default   => $fields,
        };
        $stmt = $pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)");
        foreach ($toSave as $key => $def) {
            if ($def['type'] === 'checkbox') {
                $val = isset($_POST[$key]) && $_POST[$key] !== '0' ? '1' : '0';
            } else {
                $val = trim($_POST[$key] ?? '');
            }
            if (($def['type'] ?? '') === 'time' && !preg_match('/^\d{2}:\d{2}$/', $val)) {
                $val = $def['default'] ?? '09:00';
            }
            $stmt->execute([$key, $val]);
        }
        clearSettingsCache();
        $msg = 'Settings saved successfully!';
    }
}

// Reload
$settings = [];
foreach (array_merge($fields, $notifyFields, $receiptFields) as $key => $def) {
    $fallback = $def['default'] ?? ($def['type'] === 'checkbox' ? '0' : '');
    $settings[$key] = getSetting($key, $fallback);
}

// DB stats
$dbStats = [
    'Medicines'  => $pdo->query("SELECT COUNT(*) FROM medicines")->fetchColumn(),
    'Batches'    => $pdo->query("SELECT COUNT(*) FROM batches")->fetchColumn(),
    'Sales'      => $pdo->query("SELECT COUNT(*) FROM sales")->fetchColumn(),
    'Customers'  => $pdo->query("SELECT COUNT(*) FROM customers")->fetchColumn(),
    'Purchases'  => $pdo->query("SELECT COUNT(*) FROM purchases")->fetchColumn(),
];

renderHead('Settings');
renderSidebar();
?>
<div id="sidebarOverlay" class="overlay-bg" onclick="toggleSidebar()"></div>
<div class="main-content">
<?php renderTopbar('Settings', 'System configuration'); ?>
<div class="page-body">

<?php if ($msg): ?><div class="alert alert-success auto-hide"><i data-lucide="check-circle"></i><?= htmlspecialchars($msg) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-danger"><i data-lucide="alert-circle"></i><?= htmlspecialchars($error) ?></div><?php endif; ?>
<?php $flash = flashGet(); if ($flash): ?>
<div class="alert alert-<?= $flash['type'] === 'success' ? 'success' : 'danger' ?> auto-hide">
  <i data-lucide="<?= $flash['type'] === 'success' ? 'check-circle' : 'alert-circle' ?>"></i>
  <?= htmlspecialchars($flash['message']) ?>
</div>
<?php endif; ?>

<div class="grid-2">
  <!-- Settings Form -->
  <div class="card">
    <div class="card-header"><span class="card-title">Pharmacy Information</span></div>
    <form method="POST">
      <input type="hidden" name="form" value="pharmacy">
      <?php foreach ($fields as $key => $def): ?>
      <div class="form-group">
        <label><?= htmlspecialchars($def['label']) ?><?= isset($def['hint']) ? ' <span style="color:var(--text-300);font-weight:400;text-transform:none;font-size:11px;">(' . $def['hint'] . ')</span>' : '' ?></label>
        <?php if ($def['type'] === 'textarea'): ?>
          <textarea name="<?= $key ?>"><?= htmlspecialchars($settings[$key]) ?></textarea>
        <?php elseif ($def['type'] === 'checkbox'): ?>
          <label style="display:flex;align-items:center;gap:10px;cursor:pointer;text-transform:none;">
            <input type="checkbox" name="<?= $key ?>" value="1" <?= $settings[$key] === '1' ? 'checked' : '' ?> style="width:auto;">
            Enable
          </label>
        <?php else: ?>
          <input type="<?= $def['type'] ?>" name="<?= $key ?>" value="<?= htmlspecialchars($settings[$key]) ?>">
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
      <div class="form-actions">
        <button type="submit" class="btn btn-primary"><i data-lucide="save"></i> Save Settings</button>
      </div>
    </form>
  </div>

  <div style="display:flex;flex-direction:column;gap:20px;">
  <!-- Sales / POS → Receipt Settings -->
  <div class="card">
    <div class="card-header"><span class="card-title">Sales / POS — Receipt Settings</span></div>
    <form method="POST">
      <input type="hidden" name="form" value="receipt">
      <?php foreach ($receiptFields as $key => $def): ?>
      <div class="form-group">
        <label style="display:flex;align-items:flex-start;gap:10px;cursor:pointer;">
          <input type="checkbox" name="<?= $key ?>" value="1" <?= $settings[$key] === '1' ? 'checked' : '' ?> style="width:auto;margin-top:2px;">
          <span>
            <?= htmlspecialchars($def['label']) ?>
            <?php if (isset($def['hint'])): ?><span style="display:block;color:var(--text-300);font-weight:400;font-size:11px;margin-top:2px;"><?= htmlspecialchars($def['hint']) ?></span><?php endif; ?>
          </span>
        </label>
      </div>
      <?php endforeach; ?>
      <div class="form-group">
        <label>Default Tax Rate (%) <span style="color:var(--text-300);font-weight:400;font-size:11px;">(used automatically in the POS cart)</span></label>
        <input type="number" name="tax_rate" min="0" max="100" step="0.01" value="<?= htmlspecialchars($settings['tax_rate']) ?>">
      </div>
      <div class="form-actions">
        <button type="submit" class="btn btn-primary"><i data-lucide="receipt"></i> Save Receipt Settings</button>
      </div>
    </form>
  </div>

  <!-- Notifications -->
  <div class="card">
    <div class="card-header"><span class="card-title">Notification Settings</span></div>
    <form method="POST">
      <input type="hidden" name="form" value="notify">
      <?php foreach ($notifyFields as $key => $def): ?>
      <div class="form-group">
        <?php if ($def['type'] === 'checkbox'): ?>
        <label style="display:flex;align-items:center;gap:10px;cursor:pointer;">
          <input type="checkbox" name="<?= $key ?>" value="1" <?= $settings[$key] === '1' ? 'checked' : '' ?> style="width:auto;">
          <?= htmlspecialchars($def['label']) ?>
        </label>
        <?php else: ?>
        <label><?= htmlspecialchars($def['label']) ?></label>
        <input type="<?= $def['type'] ?>" name="<?= $key ?>" value="<?= htmlspecialchars($settings[$key]) ?>">
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
      <div class="form-actions">
        <button type="submit" class="btn btn-primary"><i data-lucide="bell"></i> Save Notifications</button>
      </div>
    </form>
    <form method="POST" style="margin-top:10px;display:flex;gap:10px;flex-wrap:wrap;">
      <input type="hidden" name="act" value="find_telegram_chat">
      <button type="submit" class="btn btn-ghost"><i data-lucide="search"></i> Find chat ID</button>
    </form>
    <form method="POST" style="margin-top:10px;">
      <input type="hidden" name="act" value="test_notify">
      <button type="submit" class="btn btn-ghost"><i data-lucide="send"></i> Send test notification</button>
    </form>
    <form method="POST" style="margin-top:10px;">
      <input type="hidden" name="act" value="send_daily_report">
      <button type="submit" class="btn btn-ghost"><i data-lucide="clipboard-list"></i> Send daily report now</button>
    </form>
    <?php if ($telegramChats): ?>
    <div style="margin-top:14px;display:flex;flex-direction:column;gap:8px;">
      <?php foreach ($telegramChats as $chat): ?>
      <form method="POST" style="display:flex;justify-content:space-between;align-items:center;gap:10px;padding:10px;border:1px solid var(--border);border-radius:8px;">
        <input type="hidden" name="act" value="use_telegram_chat">
        <input type="hidden" name="chat_id" value="<?= htmlspecialchars($chat['id']) ?>">
        <div>
          <strong><?= htmlspecialchars($chat['name']) ?></strong>
          <div style="font-size:12px;color:var(--text-300);"><?= htmlspecialchars($chat['type']) ?> · <?= htmlspecialchars($chat['id']) ?></div>
        </div>
        <button type="submit" class="btn btn-primary btn-sm">Use this ID</button>
      </form>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <p style="font-size:12px;color:var(--text-300);margin-top:12px;">
      Instant alerts: new credit sale, credit due tomorrow, overdue credit, low stock, out of stock.
      Daily reports (sales, credit, inventory, top products) go out at the two times above whenever the system is open.
    </p>
  </div>

  <?php if (can('system.backup')): ?>
  <?php $backupFiles = backupList(); ?>
  <!-- Backups -->
  <div class="card">
    <div class="card-header"><span class="card-title">Backups</span></div>
    <form method="POST" style="padding:0 16px 12px;">
      <input type="hidden" name="act" value="backup_create">
      <button class="btn btn-primary" style="width:100%;"><i data-lucide="archive"></i> Create backup now</button>
    </form>
    <p style="font-size:12px;color:var(--text-300);padding:0 16px 12px;margin:0;">
      Snapshots are written to <code><?= htmlspecialchars(appDataDirLabel()) ?>/backups</code> together with a copy of the password-vault key.
      Download one regularly so a copy lives off this computer.
    </p>
    <div style="display:flex;flex-direction:column;gap:8px;padding:0 16px 16px;">
      <?php if (!$backupFiles): ?>
      <span style="font-size:13px;color:var(--text-300);">No backups yet.</span>
      <?php endif; ?>
      <?php foreach ($backupFiles as $b): ?>
      <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;padding:10px;border:1px solid var(--border);border-radius:8px;flex-wrap:wrap;">
        <div>
          <div style="font-size:13px;font-weight:600;"><?= htmlspecialchars($b['name']) ?></div>
          <div style="font-size:11px;color:var(--text-300);"><?= htmlspecialchars(date('d M Y, H:i', $b['time'])) ?> · <?= backupHumanSize($b['size']) ?><?= $b['has_key'] ? ' · vault key included' : '' ?></div>
        </div>
        <div style="display:flex;gap:6px;align-items:center;">
          <a href="backup_download.php?file=<?= urlencode($b['name']) ?>" class="btn btn-ghost btn-sm">Download</a>
          <?php if (viewerIsSuperAdmin()): ?>
          <form method="POST" action="backup_restore.php" onsubmit="return confirm('Restore <?= htmlspecialchars($b['name'], ENT_QUOTES) ?>? The current database is copied aside first and everyone is signed out.')">
            <input type="hidden" name="backup" value="<?= htmlspecialchars($b['name']) ?>">
            <button class="btn btn-danger btn-sm">Restore</button>
          </form>
          <?php endif; ?>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php if (viewerIsSuperAdmin()): ?>
    <p style="font-size:11px;color:var(--text-300);padding:0 16px 16px;margin:0;">Restoring replaces all data with the snapshot and signs everyone out. Only the super admin can restore.</p>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <!-- DB Stats & Info -->
    <div class="card">
      <div class="card-header"><span class="card-title">Database Summary</span></div>
      <div style="display:flex;flex-direction:column;gap:12px;">
        <?php foreach ($dbStats as $label => $count): ?>
        <div style="display:flex;justify-content:space-between;align-items:center;padding:10px 0;border-bottom:1px solid var(--border);">
          <span style="color:var(--text-200);font-size:14px;"><?= $label ?></span>
          <span class="badge badge-blue"><?= number_format($count) ?> records</span>
        </div>
        <?php endforeach; ?>
      </div>
    </div>

    <div class="card">
      <div class="card-header"><span class="card-title">System Info</span></div>
      <div style="display:flex;flex-direction:column;gap:10px;font-size:13px;">
        <div style="display:flex;justify-content:space-between;"><span style="color:var(--text-300);">PHP Version</span><span style="color:var(--accent2);"><?= PHP_VERSION ?></span></div>
        <div style="display:flex;justify-content:space-between;"><span style="color:var(--text-300);">SQLite Version</span><span style="color:var(--accent2);"><?= SQLite3::version()['versionString'] ?></span></div>
        <div style="display:flex;justify-content:space-between;"><span style="color:var(--text-300);">Database File</span><span style="color:var(--text-200);font-size:11px;"><?= htmlspecialchars(appDataDirLabel()) ?>/pharmacy.db</span></div>
        <div style="display:flex;justify-content:space-between;"><span style="color:var(--text-300);">DB Size</span><span style="color:var(--accent2);"><?= file_exists(DB_PATH) ? number_format(filesize(DB_PATH)/1024, 1) . ' KB' : '—' ?></span></div>
        <div style="display:flex;justify-content:space-between;"><span style="color:var(--text-300);">Server Time</span><span style="color:var(--text-200);"><?= date('Y-m-d H:i:s') ?></span></div>
      </div>
    </div>

    <?php if (can('sales.clear_all') || can('inventory.clear_all')): ?>
    <div class="card" style="border-color:rgba(242,95,92,0.3);">
      <div class="card-header"><span class="card-title" style="color:var(--danger);">Danger Zone</span></div>
      <p style="font-size:13px;color:var(--text-300);margin-bottom:16px;">These actions are irreversible. Proceed with caution.</p>
      <div style="display:flex;flex-direction:column;gap:10px;">
        <?php if (can('inventory.clear_all')): ?>
        <form method="POST" action="actions.php" onsubmit="return confirm('Erase ALL inventory quantities? Every batch and quantity will be removed. Product names, categories, suppliers, locations and settings stay. This cannot be undone!')">
          <input type="hidden" name="act" value="clear_inventory">
          <button type="submit" class="btn btn-danger" style="width:100%;">
            <i data-lucide="package-x"></i> Erase All Inventory Quantities
          </button>
        </form>
        <?php endif; ?>
        <?php if (can('sales.clear_all')): ?>
        <form method="POST" action="actions.php" onsubmit="return confirm('Clear ALL sales data? This cannot be undone!')">
          <input type="hidden" name="act" value="clear_sales">
          <button type="submit" class="btn btn-danger" style="width:100%;">
            <i data-lucide="trash-2"></i> Clear All Sales Data
          </button>
        </form>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
  </div>
</div>

</div></div>
<?php renderFooter(); ?>
