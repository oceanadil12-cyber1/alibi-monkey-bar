<?php
/**
 * Loads everything the admin panel needs. Included by admin/index.php only:
 * the guard below stops these files running if someone requests them directly
 * (admin/.htaccess also blocks the folder on Apache).
 */
if (!defined('ADMIN')) { http_response_code(403); exit('Forbidden'); }

// The same libraries the public site uses, so the admin edits exactly what the
// website reads (menu overrides, store settings, Small Bites) and the logs it writes.
require_once __DIR__ . '/../../api/lib.php';
require_once __DIR__ . '/../../api/chat-log.php';        // chat_log_conversations(), geo_distance()
require_once __DIR__ . '/../../api/menu.php';            // load_menu_base(), load_menu()
require_once __DIR__ . '/../../api/menu-overrides.php';  // read/write local menu overrides + store settings
require_once __DIR__ . '/../../api/happy-hour.php';      // small_bites_public(), small_bites_settings()
require_once __DIR__ . '/../../api/chat-settings.php';   // chat_settings(), chat_settings_save()
require_once __DIR__ . '/../../api/gift-cards-lib.php';  // gift cards: settings, codes, Square, emails
require_once __DIR__ . '/../../api/team-users.php';      // team accounts: who is signed in

require_once __DIR__ . '/store.php';
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/layout.php';

// URL prefixes, computed from the request so the panel works from any folder
// (and with or without a trailing slash on /admin).
define('ADMIN_BASE', rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/admin/index.php'), '/\\') . '/');
define('SITE_BASE', rtrim(dirname(rtrim(ADMIN_BASE, '/')), '/\\') . '/');

/** Where each section lives: page name => file in admin/inc/pages/ (the whitelist for ?page=). */
const ADMIN_PAGES = [
    'dashboard', 'orders', 'dine-in', 'table-qr', 'waiter-assistance', 'reservations', 'gift-cards', 'messages', 'subscribers',
    'chats', 'insights', 'knowledge', 'chat-settings', 'ai-keys', 'events', 'performers', 'menu', 'happy-hour', 'settings', 'activity', 'users', 'password',
];

/** Sections only the owner and Admin accounts can open (hidden from Staff, refused if typed in). */
const ADMIN_ONLY_PAGES = ['activity', 'users', 'password'];

/** Sections for the owner, Admin and Software Team accounts only (the chat's AI keys): hidden from Staff. */
const ADMIN_TECH_PAGES = ['ai-keys'];
