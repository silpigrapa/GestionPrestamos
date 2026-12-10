<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/config/auth.php';

startAppSession();

header('Location: ' . (isAuthenticated() ? 'dashboard.php' : 'login.php'));
exit;
