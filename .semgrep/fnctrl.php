<?php

// Fixtures for `semgrep --test .semgrep/tests`: every "ruleid" line must be reported, every "ok" line must not.
// ruleid: fnctrl-echoed-request-data
echo $_GET['q'];
// ok: fnctrl-echoed-request-data
echo h($_GET['q']);
// ok: fnctrl-echoed-request-data
echo json_encode(['q' => $_GET['q']]);
$page = (int)$_GET['page'];
// ok: fnctrl-echoed-request-data
echo $page;
$term = $_POST['term'];
// ruleid: fnctrl-request-data-in-sql-text
db()->prepare("SELECT * FROM customers WHERE company LIKE '%" . $term . "%'");
// ok: fnctrl-request-data-in-sql-text
db()->prepare('SELECT * FROM customers WHERE company LIKE ?')->execute(['%' . $term . '%']);
// ruleid: fnctrl-request-data-in-sql-text
pdo_query(db(), 'SELECT * FROM shipments ORDER BY ' . $_GET['sort']);
// ok: fnctrl-request-data-in-sql-text
pdo_query(db(), 'SELECT * FROM shipments LIMIT ' . (int)$_GET['limit']);
// ruleid: fnctrl-include-from-request
require __DIR__ . '/lang/' . $_GET['lang'] . '.php';
// ok: fnctrl-include-from-request
require __DIR__ . '/lang/' . lang_code($_GET['lang']) . '.php';
