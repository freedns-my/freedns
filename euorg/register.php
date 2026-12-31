<?php
declare(strict_types=1);

/** Legacy EU.org interface URL: the interface is now called 极简UI and lives under /minimal/. */

require dirname(__DIR__) . '/inc/bootstrap.php';

$query = (string)($_SERVER['QUERY_STRING'] ?? '');
redirect(url('minimal/register.php') . ($query !== '' ? '?' . $query : ''));
