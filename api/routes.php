<?php
/**
 * Route table. One line per endpoint; handlers live in the api/*.php module files.
 * Paths are relative to /api. Table 2.9 of the manuscript lists the core set.
 *
 * @var Router $router (provided by api_router())
 */
declare(strict_types=1);

require_once __DIR__ . '/health.php';
require_once __DIR__ . '/residents.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/users.php';
require_once __DIR__ . '/households.php';
require_once __DIR__ . '/document_types.php';
require_once __DIR__ . '/requests.php';
require_once __DIR__ . '/documents.php';
require_once __DIR__ . '/reports.php';
require_once __DIR__ . '/announcements.php';
require_once __DIR__ . '/audit_trail.php';
require_once __DIR__ . '/backup.php';

// --- System -----------------------------------------------------------------
$router->get('/health', 'health_check');

// --- Increment 1: accounts, residents, households ---------------------------
$router->post('/register', 'auth_register');
$router->post('/login', 'auth_login');
$router->post('/logout', 'auth_logout');
$router->get('/me', 'auth_me');
$router->patch('/me/profile', 'auth_update_profile');
$router->post('/me/password', 'auth_change_password');

$router->get('/users', 'users_index');
$router->post('/users', 'users_store');
$router->patch('/users/{id:int}', 'users_update');
$router->post('/users/{id:int}/reset-password', 'users_reset_password');

$router->get('/residents', 'residents_index');
$router->post('/residents', 'residents_store');
$router->post('/residents/merge', 'residents_merge');
$router->get('/residents/{id:int}', 'residents_show');
$router->patch('/residents/{id:int}', 'residents_update');
$router->get('/residents/{id:int}/duplicates', 'residents_duplicates');
$router->post('/residents/{id:int}/verify', 'residents_verify');
$router->get('/residents/{id:int}/id-file', 'residents_id_file');

$router->get('/households', 'households_index');
$router->post('/households', 'households_store');
$router->get('/households/{id:int}', 'households_show');
$router->patch('/households/{id:int}', 'households_update');
$router->post('/households/{id:int}/members', 'households_add_member');
$router->delete('/households/{id:int}/members/{resident_id:int}', 'households_remove_member');

// --- Increment 2: document types and requests -------------------------------
$router->get('/document-types', 'document_types_index');
$router->post('/document-types', 'document_types_store');
$router->patch('/document-types/{id:int}', 'document_types_update');

$router->get('/requests', 'requests_index');
$router->post('/requests', 'requests_store');
$router->get('/requests/{reference}', 'requests_show');
$router->post('/requests/{id:int}/attachments', 'requests_add_attachments');
$router->post('/requests/{id:int}/resubmit', 'requests_resubmit');
$router->patch('/requests/{id:int}/status', 'requests_change_status');
$router->patch('/requests/{id:int}/urgent', 'requests_mark_urgent');
$router->get('/attachments/{id:int}', 'attachments_show');

// --- Increment 3: document generation and release --------------------------
$router->post('/documents/{request_id:int}/generate', 'documents_generate');
$router->get('/documents/{issuance_id:int}', 'documents_show');
$router->get('/documents/{issuance_id:int}/print', 'documents_print');
$router->post('/documents/{issuance_id:int}/release', 'documents_release');

// --- Increment 4: reports, announcements, audit, backup ---------------------
$router->get('/reports/summary', 'reports_summary');
$router->get('/reports/transactions', 'reports_transactions');
$router->get('/reports/purok', 'reports_purok');
$router->get('/reports/awaiting-signature', 'reports_awaiting_signature');

$router->get('/announcements', 'announcements_index');
$router->post('/announcements', 'announcements_store');
$router->patch('/announcements/{id:int}', 'announcements_update');

$router->get('/audit', 'audit_index');
$router->get('/audit/actions', 'audit_actions');

$router->post('/backup', 'backup_create');
$router->get('/backups', 'backups_index');
$router->get('/backups/{name}', 'backups_download');
$router->post('/restore', 'backup_restore');
