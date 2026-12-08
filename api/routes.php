<?php
/**
 * Route table. One line per endpoint; handlers live in the api/*.php module files.
 * Paths are relative to /api. Table 2.9 of the manuscript lists the core set.
 *
 * @var Router $router (provided by api_router())
 */
declare(strict_types=1);

require_once __DIR__ . '/health.php';

// --- System -----------------------------------------------------------------
$router->get('/health', 'health_check');

// --- Increment 1: accounts, residents, households ---------------------------
// (added in Increment 1)

// --- Increment 2: document types and requests -------------------------------
// (added in Increment 2)

// --- Increment 3: document generation and release --------------------------
// (added in Increment 3)

// --- Increment 4: reports, announcements, audit, backup ---------------------
// (added in Increment 4)
