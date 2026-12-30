<?php
/**
 * Settings for the Tade Pharmacy site (public_html).
 *
 * Addis Hiwot Pharmacy has its own config.addis-hiwot.php, deployed to
 * public_html/addis-hiwot/config.php. deploy.sh never uploads data/, so each
 * site keeps its own database, password-vault key and backups.
 *
 * Leave 'data_dir' out to keep data in this folder's own data/ directory.
 * It can also be an absolute path outside the website folder (better protected).
 */
return [
    'pharmacy_name' => 'TADE PHARMACY',
    'pharmacy_logo' => 'public/tade pharmacy.jpeg',
    // 'data_dir'     => __DIR__ . '/data',
    // 'session_name' => 'TADE_PHARMACY_SESSION',
];
