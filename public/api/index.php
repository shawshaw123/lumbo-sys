<?php
// Forwards every /api/* request to the real front controller, which lives outside the web root.
require __DIR__ . '/../../api/index.php';
