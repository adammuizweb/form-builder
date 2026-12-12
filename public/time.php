<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

echo json_encode(['now_ms' => (int)floor(microtime(true) * 1000)], JSON_THROW_ON_ERROR);
exit;
