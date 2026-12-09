<?php

declare(strict_types=1);

/*
 * ARC-04 / DUP-07: the one table of page routes and the permission each needs.
 * public/index.php checks the permission before it loads app/views/<route>.php (each view checks again: defence in
 * depth), and the sidebar (render.php) shows a link only when the same permission is held.
 * A route mapped to null is a page whose view does its own checks (sign-in only, or a permission chosen inside).
 * JSON and file endpoints (no view) are listed in fn_endpoints() in endpoints.php.
 */

/** @return array<string, string|null> route => permission */
function fn_page_routes(): array
{
    return [
        'dashboard' => 'dashboard.view',
        'setup' => null,
        'references' => null,
        'license' => 'admin.settings',
        'email-settings' => 'admin.settings',
        'api-settings' => 'admin.settings',
        'incoming-orders' => 'shipments.create',
        'shipment-templates' => 'shipments.templates',
        'new' => 'shipments.create',
        'shipments' => 'shipments.view',
        'detail' => 'shipments.view',
        'loading' => 'loading.view',
        'loading-scan' => 'loading.confirm',
        'print-docs' => 'shipments.print',
        'customers' => 'customers.view',
        'customers-review' => 'customers.view',
        'carriers' => 'carriers.view',
        'users' => 'admin.users',
        'settings' => 'admin.settings',
        'history' => 'history.view',
        'reports' => 'reports.view',
        'password' => null,
        'update-database' => 'admin.database',
        'system-update' => 'admin.updates',
        'integrity' => 'admin.integrity',
        'system-health' => 'admin.integrity',
        'page-setup' => 'admin.page_setup',
        'changelog' => null,
        'search' => null,
    ];
}

/** The permission a page route needs, or null (unknown route, or the view checks itself). */
function fn_route_permission(string $route): ?string
{
    return fn_page_routes()[$route] ?? null;
}

/** True when $route is a page served by a view. */
function fn_is_page_route(string $route): bool
{
    return array_key_exists($route, fn_page_routes());
}

/** @return array<string, string> old route names that still arrive from bookmarks => the route that serves them */
function fn_route_aliases(): array
{
    return ['view' => 'shipments'];
}

/**
 * ARC-02: the files that serve a page route, in execution order. A POST runs the route's request setup
 * (app/pages/<route>.php, when there is one) and its action (app/actions/<route>.php); every request then renders
 * app/views/<route>.php (which loads its setup itself with require_once, so it is never run twice). An action that
 * neither redirects nor exits falls through to the view in the same scope, as when the POST block sat in the view.
 * @return list<string>
 */
function fn_page_files(string $route, string $method): array
{
    $app = dirname(__DIR__);
    if (!preg_match('/^[a-z0-9-]+$/', $route) || !is_file($app . '/views/' . $route . '.php')) {
        return [$app . '/views/not-found.php'];
    }
    $files = [];
    if ($method === 'POST' && is_file($app . '/actions/' . $route . '.php')) {
        if (is_file($app . '/pages/' . $route . '.php')) {
            $files[] = $app . '/pages/' . $route . '.php';
        }
        $files[] = $app . '/actions/' . $route . '.php';
    }
    $files[] = $app . '/views/' . $route . '.php';
    return $files;
}
