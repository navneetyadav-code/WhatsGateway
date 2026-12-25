<?php

declare(strict_types=1);

// Route contract: / is always the public homepage (even when signed in),
// /dashboard is the dashboard Overview, and login lands on /dashboard via
// the legacy ?page=dashboard clean-URL redirect. Offline source checks.

function dr_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    echo "PASS: {$message}\n";
}

$index = (string) file_get_contents(dirname(__DIR__) . '/public/index.php');
$home = (string) file_get_contents(dirname(__DIR__) . '/src/pages/home.php');
$login = (string) file_get_contents(dirname(__DIR__) . '/src/pages/login.php');

dr_assert(str_contains($index, "\$page = 'home';"), 'root route resolves to homepage');
dr_assert(!str_contains($index, "current_user() !== null ? 'dashboard'"), 'root does not force signed-in users to dashboard');
dr_assert(!str_contains($index, "\$targetPage === 'dashboard' ? ''"), 'legacy dashboard link redirects to /dashboard, not root');
dr_assert(preg_match("/\\\$dashboardPages = \\['dashboard',/", $index) === 1, '/dashboard is a dashboard (auth-required) page');
dr_assert(str_contains($home, 'href="/dashboard">Open dashboard</a>'), 'homepage nav offers Dashboard when signed in');
dr_assert(str_contains($login, "redirect_to('index.php?page=dashboard')"), 'login success lands on dashboard');
