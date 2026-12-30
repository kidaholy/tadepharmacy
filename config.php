<?php
/**
 * Settings for THIS installation only.
 *
 * To run another pharmacy from a second copy of the system:
 *   1. Copy the code files to a new folder or domain (for example /otherpharmacy).
 *   2. Do NOT copy data/pharmacy.db, data/pharmacy.db-wal, data/pharmacy.db-shm,
 *      data/password_vault.key, or data/backups/.
 *   3. Change pharmacy_name and pharmacy_logo below. Put the logo image file in public/.
 *   4. Open the new site in a browser. A fresh empty database is created with
 *      the default admin login: admin / admin123. Change that password at once.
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
